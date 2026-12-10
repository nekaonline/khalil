<?php
declare(strict_types=1);
function safePatient(array $p): array {return array_intersect_key($p,array_flip(['id','name','phone','doctor_id','user_id','version','created_at','updated_at']));}
function portalPatient(): ?array {return currentId()?one('SELECT * FROM patients WHERE user_id=?',[currentId()]):null;}
function allowedPatientRows(string $scope): array {
 if(in_array(role(),$scope==='billing'?['admin','accountant']:['admin','secretary'],true))return rows('SELECT * FROM patients ORDER BY id DESC LIMIT 500');
 if(role()!=='doctor')fail('دسترسی مجاز نیست.',403);
 return rows('SELECT DISTINCT p.* FROM patients p LEFT JOIN patient_access a ON a.patient_id=p.id WHERE p.doctor_id=? OR (a.user_id=? AND a.scope=? AND (a.expires_at IS NULL OR a.expires_at>?)) ORDER BY p.id DESC LIMIT 500',[currentId(),currentId(),$scope,time()]);
}
function noteView(array $n,bool $portal=false): array {
 $result=array_intersect_key($n,array_flip(['id','patient_id','author_id','visit_date','kind','status','published','version','parent_id','signed_at','created_at','updated_at']));
 $result['public_summary']=unseal($n['public_summary'],'summary:'.$n['patient_id']);
 if(!$portal)$result['data']=openJson($n['payload'],'encounter:'.$n['patient_id']);return $result;
}
function invoiceView(array $invoice): array {
 $entries=rows('SELECT * FROM invoice_entries WHERE invoice_id=? ORDER BY id',[$invoice['id']]);$received=0;
 foreach($entries as $entry)$received+=($entry['kind']==='refund'?-1:1)*(int)$entry['amount'];
 $invoice['entries']=$entries;$invoice['received']=$received;$invoice['balance']=(int)$invoice['amount']-$received;return $invoice;
}
function clinicalRoutes(string $action,array $p): bool {
 $actions=['patients_list','patient_save','patient_get','patient_assign','patient_grant','medical_save','encounter_save','encounter_sign','consent_save','clinical_upload','clinical_download','clinical_versions','portal','portal_profile','invoice_save','invoice_entry','billing_list','clinical_report','clinical_export','staff_identity','sms_status','clinical_visibility'];
 if(!in_array($action,$actions,true))return false;
 $writes=['patient_save','patient_assign','patient_grant','medical_save','encounter_save','encounter_sign','consent_save','clinical_upload','portal_profile','invoice_save','invoice_entry','staff_identity','clinical_visibility'];
 if(in_array($action,$writes,true)&&$_SERVER['REQUEST_METHOD']!=='POST')fail('روش درخواست مجاز نیست.',405);
 if(!currentId())fail('ابتدا وارد شوید.',401);
 if(!demo()&&envv('APP_KEY')==='')fail('پرونده پزشکی به کلید رمزگذاری خصوصی APP_KEY نیاز دارد؛ با مدیر سامانه هماهنگ کنید.',503);
 $id=(int)($p['patient_id']??$_GET['patient_id']??0);
 switch($action){
 case 'patients_list':requirePermission('patients');respond(array_map('safePatient',allowedPatientRows('clinical.read')));
 case 'patient_save':
  requirePermission('patients');$name=clinicalText($p['name']??'',120);$phone=nums($p['phone']??'');
  if(mb_strlen($name)<3||!preg_match('/^09[0-9]{9}$/D',$phone))fail('نام کامل و موبایل معتبر لازم است.');
  $demo=[];foreach(['birth_date','national_id','address','emergency_contact','emergency_phone','occupation','marital_status','gender'] as $k)$demo[$k]=clinicalText($p[$k]??'',1000);
  if($demo['birth_date']!==''&&!validDate($demo['birth_date']))fail('تاریخ تولد معتبر نیست.');
  if($id){$old=patientRecord($id,'demographics');if($old['phone']!==$phone)fail('تغییر شماره متصل به پرونده نیازمند فرایند احراز هویت جداگانه است.');if(!query('UPDATE patients SET name=?,demographics=?,version=version+1,updated_at=? WHERE id=? AND version=?',[$name,sealJson($demo,'demographics'),time(),$id,(int)($p['version']??0)])->rowCount())fail('پرونده هم‌زمان تغییر کرده؛ دوباره بارگذاری کنید.',409);}
  else{
   $identity=one('SELECT user_id FROM identities WHERE phone=?',[$phone]);$doctor=role()==='doctor'?currentId():null;
   query('INSERT INTO patients(user_id,name,phone,doctor_id,demographics,created_at,updated_at) VALUES(?,?,?,?,?,?,?)',[$identity['user_id']??null,$name,$phone,$doctor,sealJson($demo,'demographics'),time(),time()]);$id=(int)db()->lastInsertId();
  }
  accessEvent($id,'demographics.saved');respond(['ok'=>true,'id'=>$id]);
 case 'patient_assign':
  requirePermission('access');$doctor=(int)($p['doctor_id']??0);if(!one("SELECT id FROM users WHERE id=? AND role='doctor' AND active=1",[$doctor]))fail('پزشک فعال انتخاب کنید.');if(!one('SELECT id FROM patients WHERE id=?',[$id]))fail('پرونده یافت نشد.',404);query('UPDATE patients SET doctor_id=?,version=version+1,updated_at=? WHERE id=?',[$doctor,time(),$id]);accessEvent($id,'doctor.assigned',(string)$doctor);respond(['ok'=>true]);
 case 'patient_grant':
  requirePermission('access');$uid=(int)($p['user_id']??0);$scope=$p['scope']??'';
  if(!in_array($scope,['clinical.read','clinical.write','billing'],true)||!one("SELECT id FROM users WHERE id=? AND role='doctor' AND active=1",[$uid])||!one('SELECT id FROM patients WHERE id=?',[$id]))fail('پزشک، پرونده یا سطح دسترسی معتبر نیست.');
  $expires=($p['expires_at']??'')===''?null:(int)$p['expires_at'];if($expires!==null&&$expires<=time())fail('انقضای دسترسی باید در آینده باشد.');
  query('DELETE FROM patient_access WHERE patient_id=? AND user_id=? AND scope=?',[$id,$uid,$scope]);if(empty($p['revoke']))query('INSERT INTO patient_access(patient_id,user_id,scope,expires_at,created_by) VALUES(?,?,?,?,?)',[$id,$uid,$scope,$expires,currentId()]);accessEvent($id,empty($p['revoke'])?'access.granted':'access.revoked',$uid.':'.$scope);respond(['ok'=>true]);
 case 'patient_get':
  $patient=patientRecord($id,'demographics');$result=['patient'=>safePatient($patient),'demographics'=>openJson($patient['demographics'],'demographics')];
  if(role()==='doctor'){
   patientRecord($id,'clinical.read');$profile=one('SELECT * FROM medical_profiles WHERE patient_id=?',[$id]);$result['medical']=$profile?['data'=>openJson($profile['payload'],'medical:'.$id),'version'=>(int)$profile['version']]:['data'=>[],'version'=>0];
   $result['encounters']=array_map(fn($n)=>noteView($n),rows('SELECT * FROM encounters WHERE patient_id=? ORDER BY visit_date DESC,id DESC',[$id]));
   $result['files']=array_map(function($f)use($id){$f['name']=unseal($f['name'],'filename:'.$id);unset($f['storage_key']);return $f;},rows('SELECT * FROM clinical_files WHERE patient_id=? ORDER BY id DESC',[$id]));
   $result['consents']=array_map(function($c)use($id){$c['details']=unseal($c['details'],'consent:'.$id);return $c;},rows('SELECT * FROM consents WHERE patient_id=? ORDER BY id DESC',[$id]));
  }
  if(role()==='admin'){$result['grants']=rows('SELECT a.*,u.name FROM patient_access a JOIN users u ON u.id=a.user_id WHERE patient_id=?',[$id]);$result['doctors']=rows("SELECT id,name FROM users WHERE role='doctor' AND active=1");}
  accessEvent($id,'patient.viewed',role()==='doctor'?'clinical':'demographics');respond($result);
 case 'medical_save':
  patientRecord($id,'clinical.write');$data=[];foreach(['chief_complaint','medical_history','psychiatric_history','family_history','allergies','medications','substance_use','risk_assessment','diagnosis','treatment_plan','goals','follow_up','vitals'] as $k)$data[$k]=clinicalText($p[$k]??'');
  lockStart();try{$old=one('SELECT * FROM medical_profiles WHERE patient_id=?'.(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),[$id]);$version=(int)($old['version']??0);if($version!==(int)($p['version']??0)){rollbackTx();fail('نسخه پرونده تغییر کرده است.',409);}if($old){saveVersion($id,'medical',$id,$version,openJson($old['payload'],'medical:'.$id));query('UPDATE medical_profiles SET payload=?,version=version+1,updated_by=?,updated_at=? WHERE patient_id=?',[sealJson($data,'medical:'.$id),currentId(),time(),$id]);}else query('INSERT INTO medical_profiles(patient_id,payload,version,updated_by,updated_at) VALUES(?,?,1,?,?)',[$id,sealJson($data,'medical:'.$id),currentId(),time()]);accessEvent($id,'medical.saved');commitTx();}catch(Throwable $e){rollbackTx();throw $e;}respond(['ok'=>true,'version'=>$version+1]);
 case 'encounter_save':
  patientRecord($id,'clinical.write');$eid=(int)($p['id']??0);$date=$p['visit_date']??date('Y-m-d');if(!validDate($date))fail('تاریخ جلسه معتبر نیست.');$data=[];foreach(['subjective','objective','assessment','plan','mental_status','risk','interventions','outcome','next_visit'] as $k)$data[$k]=clinicalText($p[$k]??'');$summary=clinicalText($p['public_summary']??'');if(!array_filter($data,fn($v)=>$v!=='')&&$summary==='')fail('حداقل یک بخش یادداشت را تکمیل کنید.');$kind=$p['kind']??'session';if(!in_array($kind,['intake','session','followup','addendum'],true))fail('نوع جلسه معتبر نیست.');
  lockStart();try{
   if($eid){$old=one('SELECT * FROM encounters WHERE id=? AND patient_id=?'.(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),[$eid,$id]);if(!$old||$old['status']!=='draft'||(int)$old['author_id']!==currentId()){rollbackTx();fail('فقط پیش‌نویس خودتان قابل ویرایش است.',403);}if((int)$old['version']!==(int)($p['version']??0)){rollbackTx();fail('نسخه یادداشت تغییر کرده است.',409);}saveVersion($id,'encounter',$eid,(int)$old['version'],noteView($old));query('UPDATE encounters SET payload=?,public_summary=?,visit_date=?,kind=?,version=version+1,updated_at=? WHERE id=?',[sealJson($data,'encounter:'.$id),seal($summary,'summary:'.$id),$date,$kind,time(),$eid]);}
   else{$parent=(int)($p['parent_id']??0);if($parent&&!one("SELECT id FROM encounters WHERE id=? AND patient_id=? AND status='signed'",[$parent,$id])){rollbackTx();fail('یادداشت مرجع معتبر نیست.');}query('INSERT INTO encounters(patient_id,author_id,visit_date,kind,payload,public_summary,parent_id,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)',[$id,currentId(),$date,$kind,sealJson($data,'encounter:'.$id),seal($summary,'summary:'.$id),$parent?:null,time(),time()]);$eid=(int)db()->lastInsertId();}
   accessEvent($id,'encounter.saved',(string)$eid);commitTx();
  }catch(Throwable $e){rollbackTx();throw $e;}respond(['ok'=>true,'id'=>$eid]);
 case 'encounter_sign':
  patientRecord($id,'clinical.write');$eid=(int)($p['id']??0);$note=one('SELECT * FROM encounters WHERE id=? AND patient_id=?',[$eid,$id]);if(!$note||(int)$note['author_id']!==currentId()||$note['status']!=='draft')fail('این پیش‌نویس قابل نهایی‌سازی نیست.',403);
  $published=(int)!empty($p['published']);if($published&&trim(unseal($note['public_summary'],'summary:'.$id))==='')fail('خلاصه قابل‌نمایش بیمار را بنویسید.');
  if(!query("UPDATE encounters SET status='signed',published=?,signed_at=?,updated_at=?,version=version+1 WHERE id=? AND status='draft' AND version=?",[$published,time(),time(),$eid,(int)($p['version']??0)])->rowCount())fail('نسخه یادداشت تغییر کرده است.',409);accessEvent($id,'encounter.signed',(string)$eid);respond(['ok'=>true]);
 case 'consent_save':
  patientRecord($id,'clinical.write');$kind=$p['kind']??'';$status=$p['status']??'';if(!in_array($kind,['treatment','telehealth','data_sharing','emergency_contact'],true)||!in_array($status,['granted','revoked'],true))fail('نوع رضایت معتبر نیست.');query('INSERT INTO consents(patient_id,actor_id,kind,status,details,created_at) VALUES(?,?,?,?,?,?)',[$id,currentId(),$kind,$status,seal(clinicalText($p['details']??''),'consent:'.$id),time()]);accessEvent($id,'consent.recorded',$kind.':'.$status);respond(['ok'=>true]);
 case 'clinical_visibility':
  patientRecord($id,'clinical.write');$kind=$p['entity']??'';$eid=(int)($p['id']??0);$publish=(int)!empty($p['published']);
  if($kind==='encounter'){$n=one('SELECT * FROM encounters WHERE id=? AND patient_id=?',[$eid,$id]);if(!$n||$n['status']!=='signed'||($publish&&((int)$n['author_id']!==currentId()||trim(unseal($n['public_summary'],'summary:'.$id))==='')))fail('انتشار این یادداشت مجاز نیست.',403);query('UPDATE encounters SET published=?,version=version+1,updated_at=? WHERE id=?',[$publish,time(),$eid]);}
  elseif($kind==='file'){if(!one('SELECT id FROM clinical_files WHERE id=? AND patient_id=?',[$eid,$id]))fail('سند یافت نشد.',404);query('UPDATE clinical_files SET published=? WHERE id=?',[$publish,$eid]);}else fail('نوع رکورد معتبر نیست.');
  accessEvent($id,'visibility.changed',$kind.':'.$eid.':'.$publish);respond(['ok'=>true]);
 case 'clinical_versions':patientRecord($id,'clinical.read');$versions=rows('SELECT * FROM record_versions WHERE patient_id=? ORDER BY id DESC LIMIT 200',[$id]);foreach($versions as &$v)$v['data']=openJson($v['payload'],'version:'.$id.':'.$v['entity'].':'.$v['entity_id'].':'.$v['version']);unset($v);foreach($versions as &$v)unset($v['payload']);accessEvent($id,'versions.viewed');respond($versions);
 case 'clinical_upload':
  patientRecord($id,'clinical.write');$file=$_FILES['file']??null;if(!$file||$file['error']!==UPLOAD_ERR_OK||$file['size']>20*1024*1024)fail('فایل معتبر حداکثر ۲۰ مگابایت انتخاب کنید.');$mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);if(!in_array($mime,['application/pdf','image/jpeg','image/png','image/webp','text/plain'],true))fail('فقط PDF، تصویر یا متن ساده مجاز است.');$key=bin2hex(random_bytes(24));$encrypted=seal(file_get_contents($file['tmp_name']),'clinical-file:'.$id.':'.$key);$path=ROOT.'/var/clinical/'.$key.'.enc';if(file_put_contents($path,$encrypted,LOCK_EX)!==strlen($encrypted))fail('ذخیره فایل کامل نشد.',500);chmod($path,0600);query('INSERT INTO clinical_files(patient_id,author_id,name,mime,size,storage_key,published,created_at) VALUES(?,?,?,?,?,?,?,?)',[$id,currentId(),seal(mb_substr(basename($file['name']),0,200),'filename:'.$id),$mime,$file['size'],$key,(int)!empty($p['published']),time()]);accessEvent($id,'file.uploaded');respond(['ok'=>true]);
 case 'clinical_download':
  $file=one('SELECT * FROM clinical_files WHERE id=?',[(int)($_GET['id']??0)]);if(!$file)fail('فایل یافت نشد.',404);$id=(int)$file['patient_id'];$own=portalPatient();if($own&&(int)$own['id']===$id){if(!$file['published'])fail('فایل منتشر نشده است.',403);patientRecord($id,'portal');}else patientRecord($id,'clinical.read');$plain=unseal(file_get_contents(ROOT.'/var/clinical/'.$file['storage_key'].'.enc'),'clinical-file:'.$id.':'.$file['storage_key']);accessEvent($id,'file.downloaded',(string)$file['id']);header('Cache-Control: no-store, private');header('Content-Type: '.$file['mime']);header("Content-Disposition: attachment; filename=\"document\"; filename*=UTF-8''".rawurlencode(unseal($file['name'],'filename:'.$id)));header('Content-Length: '.strlen($plain));echo $plain;exit;
 case 'portal_profile':
  if(!in_array(role(),['patient','user'],true))fail('این بخش مخصوص بیمار است.',403);$identity=one('SELECT * FROM identities WHERE user_id=?',[currentId()]);if(!$identity)fail('ابتدا با موبایل تأییدشده وارد شوید.');$name=clinicalText($p['name']??'',120);if(mb_strlen($name)<3)fail('نام کامل لازم است.');$patient=portalPatient();if(!$patient){$unlinked=rows('SELECT * FROM patients WHERE phone=? AND user_id IS NULL',[$identity['phone']]);if(count($unlinked)>1)fail('چند پرونده قدیمی برای این موبایل موجود است؛ با پذیرش هماهنگ کنید.');if(count($unlinked)===1){query('UPDATE patients SET user_id=?,version=version+1,updated_at=? WHERE id=? AND user_id IS NULL',[currentId(),time(),$unlinked[0]['id']]);$patient=portalPatient();accessEvent((int)$patient['id'],'portal.phone_linked');}}if(!$patient){query('INSERT INTO patients(user_id,name,phone,demographics,created_at,updated_at) VALUES(?,?,?,?,?,?)',[currentId(),$name,$identity['phone'],sealJson([],'demographics'),time(),time()]);$id=(int)db()->lastInsertId();}else{$id=(int)$patient['id'];query('UPDATE patients SET name=?,version=version+1,updated_at=? WHERE id=?',[$name,time(),$id]);}query('UPDATE users SET name=? WHERE id=?',[$name,currentId()]);$_SESSION['user']['name']=$name;accessEvent($id,'portal.profile.saved');respond(['ok'=>true]);
 case 'portal':
  $patient=portalPatient();if(!$patient)respond(['patient'=>null,'encounters'=>[],'files'=>[],'invoices'=>[]]);$id=(int)$patient['id'];patientRecord($id,'portal');
  $notes=array_map(fn($n)=>noteView($n,true),rows("SELECT * FROM encounters WHERE patient_id=? AND status='signed' AND published=1 ORDER BY visit_date DESC,id DESC",[$id]));
  $files=rows('SELECT id,name,mime,size,created_at FROM clinical_files WHERE patient_id=? AND published=1 ORDER BY id DESC',[$id]);foreach($files as &$file)$file['name']=unseal($file['name'],'filename:'.$id);unset($file);
  $invoices=array_map('invoiceView',rows('SELECT * FROM invoices WHERE patient_id=? ORDER BY id DESC',[$id]));accessEvent($id,'portal.viewed');respond(['patient'=>safePatient($patient),'encounters'=>$notes,'files'=>$files,'invoices'=>$invoices]);
 case 'billing_list':
  requirePermission('billing');$patients=allowedPatientRows('billing');if($id){patientRecord($id,'billing');$invoices=array_map('invoiceView',rows('SELECT * FROM invoices WHERE patient_id=? ORDER BY id DESC',[$id]));accessEvent($id,'billing.viewed');}else $invoices=[];respond(['patients'=>array_map('safePatient',$patients),'invoices'=>$invoices]);
 case 'invoice_save':
  requirePermission('billing');patientRecord($id,'billing');$amount=(int)($p['amount']??0);$title=clinicalText($p['title']??'',200);$due=$p['due_date']??'';if($amount<1000||$amount>100000000||!$title||($due&&!validDate($due)))fail('عنوان، مبلغ و تاریخ معتبر وارد کنید.');$booking=(int)($p['booking_id']??0);if($booking){$patient=one('SELECT user_id,phone FROM patients WHERE id=?',[$id]);if(!one('SELECT id FROM bookings WHERE id=? AND (user_id=? OR phone=?)',[$booking,$patient['user_id'],$patient['phone']]))fail('رزرو متعلق به این بیمار نیست.');}query('INSERT INTO invoices(patient_id,booking_id,title,amount,due_date,created_by,created_at) VALUES(?,?,?,?,?,?,?)',[$id,$booking?:null,$title,$amount,$due?:null,currentId(),time()]);accessEvent($id,'invoice.created');respond(['ok'=>true]);
 case 'invoice_entry':
  requirePermission('billing');$invoiceId=(int)($p['invoice_id']??0);$invoice=one('SELECT * FROM invoices WHERE id=?',[$invoiceId]);if(!$invoice)fail('صورتحساب یافت نشد.',404);$id=(int)$invoice['patient_id'];patientRecord($id,'billing');$kind=$p['kind']??'';$amount=(int)($p['amount']??0);if(!in_array($kind,['payment','refund'],true)||$amount<=0)fail('نوع و مبلغ سند معتبر نیست.');lockStart();try{$invoice=one('SELECT * FROM invoices WHERE id=?'.(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),[$invoiceId]);$view=invoiceView($invoice);if(($kind==='payment'&&$amount>$view['balance'])||($kind==='refund'&&$amount>$view['received'])){rollbackTx();fail('مبلغ از مانده یا دریافتی بیشتر است.');}query('INSERT INTO invoice_entries(invoice_id,kind,amount,reference,actor_id,created_at) VALUES(?,?,?,?,?,?)',[$invoiceId,$kind,$amount,clinicalText($p['reference']??'',120),currentId(),time()]);$new=invoiceView($invoice);query('UPDATE invoices SET status=?,version=version+1 WHERE id=?',[$new['balance']===0?'paid':'open',$invoiceId]);accessEvent($id,'invoice.entry',$kind);commitTx();}catch(Throwable $e){rollbackTx();throw $e;}respond(['ok'=>true]);
 case 'staff_identity':
  requirePermission('users');$uid=(int)($p['user_id']??0);$phone=nums($p['phone']??'');if(!preg_match('/^09[0-9]{9}$/D',$phone)||!one("SELECT id FROM users WHERE id=? AND role IN ('admin','doctor','secretary','accountant','writer')",[$uid]))fail('کارمند یا موبایل معتبر نیست.');if(one('SELECT user_id FROM identities WHERE phone=? AND user_id<>?',[$phone,$uid]))fail('این موبایل به حساب دیگری متصل است.');query('DELETE FROM identities WHERE user_id=?',[$uid]);query('INSERT INTO identities(user_id,phone,verified_at) VALUES(?,?,?)',[$uid,$phone,time()]);audit('staff.phone.linked',(string)$uid);respond(['ok'=>true]);
 case 'sms_status':requirePermission('sms');respond(['configured'=>smsReady(),'driver'=>envv('SMS_DRIVER','disabled'),'jobs'=>rows('SELECT id,kind,status,attempts,provider_ref,error_code,created_at FROM sms_jobs ORDER BY id DESC LIMIT 100')]);
 case 'clinical_report':case 'clinical_export':
  requirePermission('reports');$type=$_GET['type']??'activity';$from=$_GET['from']??date('Y-m-01');$to=$_GET['to']??date('Y-m-d');if(!validDate($from)||!validDate($to)||$to<$from||strtotime($to)-strtotime($from)>366*86400)fail('بازه گزارش حداکثر یک سال باشد.');
  if($type==='activity'){
   if(role()!=='doctor')fail('گزارش بالینی فقط برای پزشک است.',403);$patients=allowedPatientRows('clinical.read');$ids=array_column($patients,'id');$result=[];
   if($ids){$qs=implode(',',array_fill(0,count($ids),'?'));$result=rows("SELECT e.id,e.patient_id,p.name,e.visit_date,e.kind,e.status,e.published,e.author_id FROM encounters e JOIN patients p ON p.id=e.patient_id WHERE e.patient_id IN ($qs) AND e.visit_date>=? AND e.visit_date<=? ORDER BY e.visit_date DESC,e.id DESC LIMIT 5000",[...$ids,$from,$to]);}
  }elseif($type==='care'){
   if(role()!=='doctor')fail('گزارش درمانی فقط برای پزشک است.',403);$patients=allowedPatientRows('clinical.read');$result=[];foreach($patients as $patient){$medical=one('SELECT * FROM medical_profiles WHERE patient_id=? AND updated_at>=? AND updated_at<?',[$patient['id'],strtotime($from),strtotime($to.' +1 day')]);if(!$medical)continue;$m=openJson($medical['payload'],'medical:'.$patient['id']);$result[]=['patient_id'=>$patient['id'],'name'=>$patient['name'],'diagnosis'=>$m['diagnosis']??'','goals'=>$m['goals']??'','follow_up'=>$m['follow_up']??'','risk_assessment'=>$m['risk_assessment']??'','updated_at'=>$medical['updated_at']];}
  }elseif($type==='billing'){
   $patients=allowedPatientRows('billing');$ids=array_column($patients,'id');$result=[];if($ids){$qs=implode(',',array_fill(0,count($ids),'?'));$raw=rows("SELECT i.*,p.name FROM invoices i JOIN patients p ON p.id=i.patient_id WHERE i.patient_id IN ($qs) AND i.created_at>=? AND i.created_at<? ORDER BY i.id DESC LIMIT 5000",[...$ids,strtotime($from),strtotime($to.' +1 day')]);foreach($raw as $invoice){$v=invoiceView($invoice);unset($v['entries']);$result[]=$v;}}
  }elseif($type==='access'){
   requirePermission('audit');$result=rows('SELECT id,actor_id,patient_id,action,entity,created_at FROM access_events WHERE created_at>=? AND created_at<? ORDER BY id DESC LIMIT 5000',[strtotime($from),strtotime($to.' +1 day')]);
  }else fail('نوع گزارش معتبر نیست.');
  $filter=(int)($_GET['patient_id']??0);if($filter)$result=array_values(array_filter($result,fn($r)=>(int)($r['patient_id']??0)===$filter));
  $status=$_GET['status']??'';if($status!=='')$result=array_values(array_filter($result,fn($r)=>($r['status']??'')===$status));
  accessEvent(null,'report.'.$type,$from.':'.$to);
  if($action==='clinical_export'){
   header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="aram-report.csv"');echo "\xEF\xBB\xBF";$fp=fopen('php://output','w');if($result)fputcsv($fp,array_keys($result[0]),',','"','');foreach($result as $r){$values=array_map(function($v){$v=(string)($v??'');return preg_match('/^[=+\-@\t\r]/',$v)?"'".$v:$v;},array_values($r));fputcsv($fp,$values,',','"','');}fclose($fp);exit;
  }respond(['type'=>$type,'from'=>$from,'to'=>$to,'rows'=>$result,'limit'=>5000,'count'=>count($result)]);
 }
 return true;
}
