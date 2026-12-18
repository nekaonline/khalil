<?php
declare(strict_types=1);
/** Adapter follows the official Melipayamak PHP SDK's REST BaseServiceNumber fields.
 * TLS verification is intentionally retained (unlike old SDK samples).
 * https://github.com/Melipayamak/melipayamak-php/blob/master/src/SmsRest.php
 */
function melipayamakPayload(string $username,string $password,string $body,string $phone,array $parameters): array {
 return ['username'=>$username,'password'=>$password,'bodyId'=>$body,'to'=>$phone,'text'=>implode(';',array_map(fn($v)=>str_replace([';',"\n","\r"],[' ',' ',' '],(string)$v),$parameters))];
}
function melipayamakReference(string $response): ?string {
 $json=json_decode($response,true);if(!is_array($json))return null;$value=(string)($json['Value']??'');
 return (int)($json['RetStatus']??0)===1&&preg_match('/^[0-9]{6,}$/D',$value)?$value:null;
}
function smsReady(): bool {return envv('SMS_DRIVER','disabled')==='melipayamak'&&envv('MELIPAYAMAK_USERNAME')!==''&&envv('MELIPAYAMAK_PASSWORD')!==''&&envv('MELIPAYAMAK_OTP_BODY_ID')!=='';}
function smsQueue(string $kind,string $phone,array $parameters,int $expires): int {
 $driver=envv('SMS_DRIVER','disabled');
 if($driver==='disabled')return 0;
 if($driver==='sandbox'&&!demo())throw new RuntimeException('Sandbox SMS is prohibited in production');
 $id=bin2hex(random_bytes(12));$data=['phone'=>$phone,'parameters'=>$parameters,'nonce'=>$id];
 query('INSERT INTO sms_jobs(kind,payload,status,created_at,expires_at) VALUES(?,?,?,?,?)',[$kind,sealJson($data,'sms:'.$kind),'queued',time(),$expires]);return (int)db()->lastInsertId();
}
function smsDeliver(int $id): string {
 $job=one('SELECT * FROM sms_jobs WHERE id=?',[$id]);if(!$job)return 'disabled';
 if($job['status']==='sent')return 'sent';
 if($job['expires_at']<=time()){query("UPDATE sms_jobs SET status='expired' WHERE id=? AND status<>'sent'",[$id]);return 'expired';}
 // Exactly one worker claims a job; ambiguous network failures are NOT retried automatically.
 if(!query("UPDATE sms_jobs SET status='sending',attempts=attempts+1,claimed_at=? WHERE id=? AND status='queued'",[time(),$id])->rowCount())return $job['status'];
 $driver=envv('SMS_DRIVER','disabled');
 if($driver==='sandbox'&&demo()){query("UPDATE sms_jobs SET status='sent',provider_ref='SANDBOX' WHERE id=?",[$id]);return 'sent';}
 try {
  if($driver!=='melipayamak')throw new RuntimeException('not_configured');
  $data=openJson($job['payload'],'sms:'.$job['kind']);$body=envv($job['kind']==='otp'?'MELIPAYAMAK_OTP_BODY_ID':'MELIPAYAMAK_BOOKING_BODY_ID');
  if(!$body||!envv('MELIPAYAMAK_USERNAME')||!envv('MELIPAYAMAK_PASSWORD'))throw new RuntimeException('not_configured');
  
  $ch=curl_init('https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber');
  curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query(melipayamakPayload(envv('MELIPAYAMAK_USERNAME'),envv('MELIPAYAMAK_PASSWORD'),$body,$data['phone'],$data['parameters'])),CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false]);
  $response=curl_exec($ch);$http=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
  if($response===false||$http!==200)throw new RuntimeException('transport_unknown');
  $value=melipayamakReference($response);
  if($value===null)throw new RuntimeException('provider_rejected');
  query("UPDATE sms_jobs SET status='sent',provider_ref=? WHERE id=?",[substr($value,0,100),$id]);return 'sent';
 }catch(Throwable $error){$safe=in_array($error->getMessage(),['not_configured','transport_unknown','provider_rejected'],true)?$error->getMessage():'internal_error';query("UPDATE sms_jobs SET status='failed',error_code=? WHERE id=?",[$safe,$id]);return 'failed';}
}
function smsSweep(): void {
 query("UPDATE sms_jobs SET status='unknown',error_code='worker_interrupted' WHERE status='sending' AND claimed_at<?",[time()-120]);
 foreach(rows("SELECT id FROM sms_jobs WHERE status='queued' AND expires_at>? ORDER BY id LIMIT 20",[time()]) as $job)smsDeliver((int)$job['id']);
 query("DELETE FROM sms_jobs WHERE expires_at<?",[time()-86400]);
 query('DELETE FROM otp_challenges WHERE expires_at<?',[time()-86400]);
}
function trackingCode(int $id): string {
 $existing=one('SELECT code FROM booking_tracking WHERE booking_id=?',[$id]);if($existing)return $existing['code'];
 $code=strtoupper(bin2hex(random_bytes(8)));query('INSERT INTO booking_tracking(booking_id,code) VALUES(?,?)',[$id,$code]);return $code;
}
function notifyBooking(array $booking): array {
 $code=trackingCode((int)$booking['id']);$job=0;$status='disabled';
 try{$job=smsQueue('booking',$booking['phone'],[$code,'15'],(int)$booking['expires_at']);if($job)$status=smsDeliver($job);}catch(Throwable $e){error_log('ARAM_SMS: booking notification unavailable');$status='failed';}
 return ['tracking_code'=>$code,'sms_status'=>$status];
}
