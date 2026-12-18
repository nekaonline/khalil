<?php
declare(strict_types=1);
function otpRoutes(string $action,array $p): bool {
 if(!in_array($action,['otp_request','otp_verify'],true))return false;
 if($_SERVER['REQUEST_METHOD']!=='POST')fail('روش درخواست مجاز نیست.',405);
 if($action==='otp_request'){
  rate('otp.ip',8,600);$phone=nums(trim((string)($p['phone']??'')));$purpose=$p['purpose']??'login';
  if(!preg_match('/^09[0-9]{9}$/D',$phone)||!in_array($purpose,['login','recover'],true))fail('شماره موبایل یا هدف معتبر نیست.');
  rate('otp.phone.'.hash('sha256',$phone),1,60);
  if(!smsReady()&&!(demo()&&envv('SMS_DRIVER')==='sandbox'))fail('سرویس پیامک هنوز پیکربندی نشده است.',503);
  $booking=null;
  if($purpose==='recover'){$code=strtoupper(nums(preg_replace('/\s+/u','',(string)($p['tracking_code']??''))));$booking=one('SELECT b.id,b.phone FROM bookings b JOIN booking_tracking t ON t.booking_id=b.id WHERE t.code=? AND b.phone=?',[$code,$phone]);}
  $id=bin2hex(random_bytes(24));$code=(string)random_int(100000,999999);$expires=time()+180;
  $hash=hash_hmac('sha256',$id.'|'.$phone.'|'.$purpose.'|'.$code,medicalKey());
  // Bind to originating browser; purpose and booking are stored on server, never trusted at verification.
  query('INSERT INTO otp_challenges(id,phone,purpose,booking_id,code_hash,expires_at,created_at) VALUES(?,?,?,?,?,?,?)',[$id,$phone,$purpose,$booking['id']??null,$hash,$expires,time()]);
  $_SESSION['otp_challenges'][$id]=true;
  $send=$purpose==='login'||$booking!==null;
  if($send){$job=smsQueue('otp',$phone,[$code],$expires);$status=$job?smsDeliver($job):'disabled';if($status!=='sent'){query('UPDATE otp_challenges SET consumed=1 WHERE id=?',[$id]);fail('ارسال پیامک تأیید نشد؛ کمی بعد تلاش کنید.',503);}}
  respond(['challenge'=>$id,'expires_at'=>$expires,'message'=>'اگر اطلاعات معتبر باشد، کد برای شماره واردشده ارسال می‌شود.','sandbox'=>demo()&&envv('SMS_DRIVER')==='sandbox']);
 }
 rate('otp.verify',30,600);$id=(string)($p['challenge']??'');$code=nums((string)($p['code']??''));
 if(empty($_SESSION['otp_challenges'][$id])||!preg_match('/^[0-9]{6}$/D',$code))fail('کد یا نشست معتبر نیست.',400);
 lockStart();
 try{
  $challenge=one('SELECT * FROM otp_challenges WHERE id=?'.(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),[$id]);
  if(!$challenge||$challenge['consumed']||$challenge['expires_at']<=time()||$challenge['attempts']>=5){commitTx();fail('کد منقضی یا مصرف شده است.');}
  query('UPDATE otp_challenges SET attempts=attempts+1 WHERE id=?',[$id]);
  $expected=hash_hmac('sha256',$id.'|'.$challenge['phone'].'|'.$challenge['purpose'].'|'.$code,medicalKey());
  if(!hash_equals($challenge['code_hash'],$expected)){commitTx();fail('کد تأیید صحیح نیست.');}
  query('UPDATE otp_challenges SET consumed=1 WHERE id=?',[$id]);commitTx();
 }catch(Throwable $e){rollbackTx();throw $e;}
 unset($_SESSION['otp_challenges'][$id]);
 if($challenge['purpose']==='recover'){
  $b=one('SELECT b.*,s.visit_date,s.visit_time,s.duration,s.visit_type FROM bookings b JOIN slots s ON s.id=b.slot_id WHERE b.id=? AND b.phone=?',[$challenge['booking_id'],$challenge['phone']]);
  if(!$b)fail('رزرو پیدا نشد.');$_SESSION['booking_tokens'][$b['token']]=true;
  query('UPDATE bookings SET phone_verified_at=? WHERE id=?',[time(),$b['id']]);if(empty($b['user_id'])){ $identity=one('SELECT user_id FROM identities WHERE phone=?',[$b['phone']]);if($identity)query('UPDATE bookings SET user_id=? WHERE id=?',[$identity['user_id'],$b['id']]);}lockStart();try{linkConfirmedBooking((int)$b['id']);commitTx();}catch(Throwable $e){rollbackTx();throw $e;}audit('booking.recovered',(string)$b['id']);respond(['token'=>$b['token'],'expires_at'=>$b['expires_at'],'amount'=>$b['amount'],'status'=>$b['status'],'tracking_code'=>trackingCode((int)$b['id']),'slot'=>['doctor_id'=>$b['doctor_id'],'id'=>$b['slot_id'],'visit_date'=>$b['visit_date'],'visit_time'=>$b['visit_time'],'duration'=>$b['duration'],'visit_type'=>$b['visit_type'],'price'=>$b['amount']]]);
 }
 $user=one('SELECT u.* FROM users u JOIN identities i ON i.user_id=u.id WHERE i.phone=?',[$challenge['phone']]);
 if(!$user){
  $name=clinicalText($p['name']??'مراجع جدید',120);if(mb_strlen($name)<3)fail('نام کامل را وارد کنید.');
  lockStart();try{
   $user=one('SELECT u.* FROM users u JOIN identities i ON i.user_id=u.id WHERE i.phone=?',[$challenge['phone']]);
   if(!$user){$email='patient-'.bin2hex(random_bytes(12)).'@internal.invalid';$password=password_hash(bin2hex(random_bytes(32)),PASSWORD_DEFAULT);query("INSERT INTO users(name,email,password,role,created_at) VALUES(?,?,?,'patient',?)",[$name,$email,$password,time()]);$uid=(int)db()->lastInsertId();query('INSERT INTO identities(user_id,phone,verified_at) VALUES(?,?,?)',[$uid,$challenge['phone'],time()]);$user=one('SELECT * FROM users WHERE id=?',[$uid]);}commitTx();
  }catch(Throwable $e){rollbackTx();throw $e;}
 }
 if(!$user['active'])fail('حساب غیرفعال است.',403);
 establishLogin($user);$_SESSION['verified_phone']=$challenge['phone'];
 // Only unowned guest bookings are linked after proof of phone possession; existing ownership is never reassigned.
 query('UPDATE bookings SET user_id=? WHERE user_id IS NULL AND phone=?',[$user['id'],$challenge['phone']]);
 // Login proves phone possession, not acceptance of every booking someone else might have made.
 // Only reservations owned by this browser (or recovered with their exact tracking code) are verified.
 foreach(array_keys($_SESSION['booking_tokens']??[]) as $ownedToken)query('UPDATE bookings SET phone_verified_at=? WHERE token=? AND user_id=? AND phone=?',[time(),$ownedToken,$user['id'],$challenge['phone']]);
 lockStart();try{foreach(rows("SELECT id FROM bookings WHERE user_id=? AND phone=? AND phone_verified_at IS NOT NULL AND status='paid'",[$user['id'],$challenge['phone']]) as $confirmed)linkConfirmedBooking((int)$confirmed['id']);commitTx();}catch(Throwable $e){rollbackTx();throw $e;}
 audit('otp.login');respond(['user'=>$_SESSION['user']]);
}
