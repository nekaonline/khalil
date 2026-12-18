<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/booking.php';
require_once __DIR__.'/access.php';
require_once __DIR__.'/secure-data.php';
require_once __DIR__.'/sms.php';
require_once __DIR__.'/otp.php';
require_once __DIR__.'/clinical-api.php';
function respond($data,int $status=200): never {http_response_code($status);header('Content-Type: application/json; charset=utf-8');echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);exit;}
function fail(string $m,int $s=400): never {respond(['error'=>$m],$s);}
function admin(): void {if(!rolePermissions(role()))fail('دسترسی کارکنان لازم است.',403);}
function rate(string $key,int $max=15,int $window=900): void {
 $k=hash('sha256',$key.($_SERVER['REMOTE_ADDR']??'cli'));$now=time();$reset=$now+$window;
 if(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') {
  query('INSERT INTO rate_limits(rate_key,hits,reset_at) VALUES(?,1,?) ON DUPLICATE KEY UPDATE hits=IF(reset_at<=?,1,hits+1),reset_at=IF(reset_at<=?,?,reset_at)',[$k,$reset,$now,$now,$reset]);
 } else {
  query('INSERT INTO rate_limits(rate_key,hits,reset_at) VALUES(?,1,?) ON CONFLICT(rate_key) DO UPDATE SET hits=CASE WHEN rate_limits.reset_at<=? THEN 1 ELSE rate_limits.hits+1 END,reset_at=CASE WHEN rate_limits.reset_at<=? THEN ? ELSE rate_limits.reset_at END',[$k,$reset,$now,$now,$reset]);
 }
 if((int)one('SELECT hits FROM rate_limits WHERE rate_key=?',[$k])['hits']>$max)fail('تعداد درخواست زیاد است. کمی بعد تلاش کنید.',429);
}
function readJsonBody(): array {
 $raw=file_get_contents('php://input');
 if(strlen($raw)>2*1024*1024)fail('حجم درخواست بیش از حد مجاز است.',413);
 try{$data=json_decode($raw,true,64,JSON_THROW_ON_ERROR);}catch(JsonException $e){fail('ساختار JSON معتبر نیست.');}
 if(!is_array($data)||!str_starts_with(ltrim($raw),'{'))fail('بدنه درخواست باید یک شیء JSON باشد.');
 return $data;
}
function nums(string $v): string {return str_replace(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩'],['0','1','2','3','4','5','6','7','8','9','0','1','2','3','4','5','6','7','8','9'],$v);}
function zarinpal(string $endpoint,array $payload): array {
 $ch=curl_init('https://payment.zarinpal.com/pg/v4/payment/'.$endpoint.'.json');curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($payload),CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>25]);$body=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);if(!$body||$code!==200) throw new RuntimeException('ارتباط با درگاه برقرار نشد.');$r=json_decode($body,true);if(empty($r['data']['code'])) throw new RuntimeException('درگاه درخواست را نپذیرفت. تنظیمات پذیرنده بررسی شود.');return $r['data'];
}
$action=$_GET['action']??'';
try {
 foreach($_GET as $value)if(!is_scalar($value))fail('پارامتر آدرس معتبر نیست.');
 if($action==='payment_callback') {
  $authority=substr((string)($_GET['Authority']??''),0,100);$b=one('SELECT * FROM bookings WHERE authority=? AND gateway=?',[$authority,'zarinpal']);if(!$b)fail('تراکنش شناخته نشد.',404);
  if($b['paid_at']!==null){header('Location: /?receipt='.$b['token']);exit;}
  if(($_GET['Status']??'')==='OK') {try{$r=zarinpal('verify',['merchant_id'=>envv('ZARINPAL_MERCHANT_ID'),'amount'=>(int)$b['amount']*10,'authority'=>$authority]);if(in_array((int)$r['code'],[100,101]))settle($b['token'],(string)($r['ref_id']??$authority));else query("UPDATE bookings SET status='failed' WHERE token=? AND status='pending'",[$b['token']]);}catch(Throwable $e){error_log($e->getMessage());}}
  else query("UPDATE bookings SET status='failed' WHERE token=? AND status='pending'",[$b['token']]);
  header('Location: /?receipt='.$b['token']);exit;
 }
 $isPost=$_SERVER['REQUEST_METHOD']==='POST';$p=[];
 if($isPost){if(!hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF_TOKEN']??''))fail('نشست معتبر نیست. صفحه را تازه کنید.',403);$p=str_contains($_SERVER['CONTENT_TYPE']??'','application/json')?readJsonBody():$_POST;}
 foreach($p as $key=>$value){if(in_array($key,['data','times'],true))continue;if(!is_scalar($value)&&$value!==null)fail('ساختار فیلدهای درخواست معتبر نیست.');$p[$key]=$value===null?'':(string)$value;}
 $writes=['login','register','logout','reserve','pay','demo_pay','contact','admin_save','admin_delete','admin_upload','admin_backup','admin_restore','admin_slots','admin_slot_save','admin_cancel','admin_user','admin_gateway'];if(in_array($action,$writes,true)&&!$isPost)fail('روش درخواست مجاز نیست.',405);
 expireHolds();
 authorizeLegacy($action,$p);
 if(institutionRoutes($action,$p)||otpRoutes($action,$p)||clinicalRoutes($action,$p))exit;
 switch($action) {
 case 'bootstrap':
  $settings=[];foreach(rows('SELECT * FROM settings') as $s)if(!str_starts_with($s['name'],'_'))$settings[$s['name']]=$s['value'];
  respond(['schedule_doctors'=>in_array('slots',rolePermissions(role()),true)?rows('SELECT id,name FROM practitioners WHERE active=1 ORDER BY sort_order,id'):[],'doctors'=>publicPractitioners(),'permissions'=>rolePermissions(role()),'otp_available'=>smsReady()||(demo()&&envv('SMS_DRIVER')==='sandbox'),'version'=>ARAM_VERSION,'csrf'=>$_SESSION['csrf'],'user'=>$_SESSION['user']??null,'demo'=>demo(),'server_time'=>time(),'settings'=>$settings,'categories'=>rows('SELECT * FROM categories'),'slides'=>rows('SELECT * FROM slides WHERE active=1 ORDER BY sort_order,id'),'articles'=>rows("SELECT id,title,slug,excerpt,category_id,image,kind,created_at FROM articles WHERE status='published' ORDER BY featured DESC,created_at DESC"),'gateways'=>['demo'=>demo(),'zarinpal'=>setting('zarinpal_enabled')==='1'&&envv('ZARINPAL_MERCHANT_ID')!==''&&envv('APP_URL')!=='','bale'=>false]]);
 case 'article': $a=one("SELECT a.*,c.name category FROM articles a LEFT JOIN categories c ON c.id=a.category_id WHERE a.id=? AND a.status='published'",[(int)($_GET['id']??0)]);if(!$a)fail('مطلب یافت نشد.',404);respond($a);
 case 'slots':
  $from=$_GET['from']??date('Y-m-d');$to=$_GET['to']??date('Y-m-d',strtotime('+30 days'));if(!validDate($from)||!validDate($to)||$to<$from||strtotime($to)-strtotime($from)>100*86400)fail('بازه تاریخ معتبر نیست.');
  $doctor=(int)($_GET['doctor_id']??0);$where=$doctor?' AND s.doctor_id=?':'';$params=[$from,$to];if($doctor)$params[]=$doctor;
  $slots=rows("SELECT s.id,s.doctor_id,p.name doctor_name,s.visit_date,s.visit_time,s.duration,s.price,s.visit_type,s.enabled,s.booked,s.hold_until FROM slots s JOIN practitioners p ON p.id=s.doctor_id LEFT JOIN users u ON u.id=p.user_id WHERE s.visit_date>=? AND s.visit_date<=? AND s.enabled=1 AND p.active=1 AND (p.user_id IS NULL OR (p.published=1 AND u.active=1 AND u.role='doctor'))".$where.' ORDER BY s.visit_date,s.visit_time,s.doctor_id',$params);foreach($slots as &$s){$s['available']=!(int)$s['booked']&&((int)$s['hold_until']<=time())&&strtotime($s['visit_date'].' '.$s['visit_time'])>time();unset($s['hold_until'],$s['booked']);}respond($slots);
 case 'reserve':
  rate('reserve',20);$name=trim($p['name']??'');$phone=nums(trim($p['phone']??''));$email=trim($p['email']??'');if(mb_strlen($name)<3||mb_strlen($name)>120||!preg_match('/^09[0-9]{9}$/',$phone)||($email&&!filter_var($email,FILTER_VALIDATE_EMAIL))||empty($p['consent']))fail('نام، شماره موبایل معتبر و پذیرش قوانین لازم است.');
  $token=bin2hex(random_bytes(24));lockStart();
  try {
   $slot=one('SELECT * FROM slots WHERE id=?'.(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),[(int)($p['slot_id']??0)]);
   if(!$slot||strtotime($slot['visit_date'].' '.$slot['visit_time'])<=time()||!$slot['enabled'])throw new RuntimeException('این نوبت قابل رزرو نیست.');
   $practitioner=one('SELECT p.*,u.active user_active,u.role user_role FROM practitioners p LEFT JOIN users u ON u.id=p.user_id WHERE p.id=?',[$slot['doctor_id']]);
   if(!$practitioner||!$practitioner['active']||($practitioner['user_id']&&(!$practitioner['published']||!$practitioner['user_active']||$practitioner['user_role']!=='doctor')))throw new RuntimeException('پزشک انتخاب‌شده در حال حاضر پذیرش ندارد.');
   $verified=currentId()?one('SELECT user_id FROM identities WHERE user_id=? AND phone=?',[currentId(),$phone]):null;
   $until=time()+900;
   $s=query('UPDATE slots SET hold_token=?,hold_until=? WHERE id=? AND enabled=1 AND booked=0 AND (hold_until IS NULL OR hold_until<=?)',[$token,$until,$slot['id'],time()]);if(!$s->rowCount())throw new RuntimeException('این ساعت همین حالا رزرو شد. ساعت دیگری انتخاب کنید.');
   query("INSERT INTO bookings(token,slot_id,name,phone,email,user_id,status,amount,created_at,expires_at,doctor_id,phone_verified_at) VALUES(?,?,?,?,?,?,'pending',?,?,?,?,?)",[$token,$slot['id'],$name,$phone,$email,$_SESSION['user']['id']??null,$slot['price'],time(),$until,$slot['doctor_id'],$verified?time():null]);commitTx();
  }catch(PDOException $e){rollbackTx();throw $e;}catch(RuntimeException $e){rollbackTx();fail($e->getMessage(),409);}
  $_SESSION['booking_tokens'][$token]=true;$booking=one('SELECT * FROM bookings WHERE token=?',[$token]);$notification=notifyBooking($booking);respond(['token'=>$token,'expires_at'=>$until,'amount'=>(int)$slot['price'],...$notification]);
 case 'receipt':
  $token=(string)($_GET['token']??'');$b=one('SELECT b.*,p.name doctor_name,s.visit_date,s.visit_time,s.duration,s.visit_type FROM bookings b JOIN slots s ON s.id=b.slot_id LEFT JOIN practitioners p ON p.id=b.doctor_id WHERE b.token=?',[$token]);if(!$b)fail('رسید پیدا نشد.',404);$b['tracking_code']=trackingCode((int)$b['id']);unset($b['authority'],$b['user_id']);respond($b);
 case 'pay':
  rate('pay',20);$token=(string)($p['token']??'');$b=one('SELECT * FROM bookings WHERE token=?',[$token]);if(!$b||(empty($_SESSION['booking_tokens'][$token])&&(!(int)$b['user_id']||(int)$b['user_id']!==currentId())))fail('برای پرداخت از همین مرورگر رزرو کنید.',403);if($b['status']==='paid')respond(['paid'=>true]);if($b['expires_at']<=time()||!in_array($b['status'],['pending','failed']))fail('مهلت رزرو پایان یافته است.');
  $gateway=$p['gateway']??'';if($gateway==='demo'&&demo()){query("UPDATE bookings SET gateway='demo' WHERE token=?",[$token]);respond(['demo'=>true]);}
  if($gateway!=='zarinpal'||setting('zarinpal_enabled')!=='1'||!envv('ZARINPAL_MERCHANT_ID')||!envv('APP_URL'))fail('این درگاه هنوز توسط مدیر فعال نشده است.');
  if($b['gateway']==='zarinpal'&&!empty($b['authority']))respond(['url'=>'https://payment.zarinpal.com/pg/StartPay/'.rawurlencode($b['authority'])]);
  $r=zarinpal('request',['merchant_id'=>envv('ZARINPAL_MERCHANT_ID'),'amount'=>(int)$b['amount']*10,'description'=>'نوبت مشاوره آرام #'.$b['id'],'callback_url'=>rtrim(envv('APP_URL'),'/').'/api?action=payment_callback','metadata'=>['mobile'=>$b['phone'],'email'=>$b['email']]]);if((int)$r['code']!==100)fail('ایجاد پرداخت امکان‌پذیر نشد.');query("UPDATE bookings SET gateway='zarinpal',authority=? WHERE token=?",[$r['authority'],$token]);respond(['url'=>'https://payment.zarinpal.com/pg/StartPay/'.rawurlencode($r['authority'])]);
 case 'demo_pay':
  if(!demo())fail('حالت آزمایشی غیرفعال است.',403);$token=(string)($p['token']??'');if(empty($_SESSION['booking_tokens'][$token]))fail('دسترسی مجاز نیست.',403);$b=one('SELECT * FROM bookings WHERE token=?',[$token]);if(!$b||$b['gateway']!=='demo'||!in_array($b['status'],['pending','failed'])||$b['expires_at']<=time())fail('این رزرو قابل پرداخت نیست.');
  if(($p['result']??'')==='success'){settle($token,'DEMO-'.time());}else query("UPDATE bookings SET status='failed' WHERE token=?",[$token]);respond(['ok'=>true]);
 case 'login':
  rate('login',10);$u=one('SELECT * FROM users WHERE email=?',[strtolower(trim($p['email']??''))]);if(!$u||!$u['active']||!password_verify($p['password']??'',$u['password']))fail('اطلاعات ورود صحیح نیست.',401);session_regenerate_id(true);establishLogin($u);audit('login');respond(['user'=>$_SESSION['user']]);
 case 'register':
  rate('register',5);$email=strtolower(trim($p['email']??''));$name=trim($p['name']??'');$password=$p['password']??'';if(strlen($email)>190||!filter_var($email,FILTER_VALIDATE_EMAIL)||(strlen($password)<12||strlen($password)>72)||mb_strlen($name)<3||mb_strlen($name)>120)fail('نام، ایمیل و رمز عبور بین ۱۲ تا ۷۲ بایت وارد کنید.');if(one('SELECT id FROM users WHERE email=?',[$email]))fail('این ایمیل قبلاً ثبت شده است.');query('INSERT INTO users(name,email,password,created_at) VALUES(?,?,?,?)',[$name,$email,password_hash($password,PASSWORD_DEFAULT),time()]);respond(['ok'=>true]);
 case 'logout':unset($_SESSION['user'],$_SESSION['auth_stamp']);session_regenerate_id(true);respond(['ok'=>true]);
 case 'my_bookings':if(empty($_SESSION['user']))fail('ابتدا وارد شوید.',401);respond(rows('SELECT b.token,b.id,b.status,b.amount,p.name doctor_name,s.visit_date,s.visit_time FROM bookings b JOIN slots s ON s.id=b.slot_id LEFT JOIN practitioners p ON p.id=b.doctor_id WHERE b.user_id=? ORDER BY b.id DESC',[$_SESSION['user']['id']]));
 case 'contact':rate('contact',5);$name=trim($p['name']??'');$msg=trim($p['message']??'');$email=trim($p['email']??'');if(!$name||mb_strlen($name)>120||mb_strlen($msg)<10||mb_strlen($msg)>5000||!filter_var($email,FILTER_VALIDATE_EMAIL))fail('همه فیلدها و یک پیام حداقل ۱۰ کاراکتری وارد کنید.');query('INSERT INTO messages(name,email,message,created_at) VALUES(?,?,?,?)',[$name,$email,$msg,time()]);respond(['ok'=>true]);
 case 'admin_data':
  admin();$type=$_GET['type']??'dashboard';$tables=['articles','categories','slides','media','messages','audit'];
  if(in_array($type,$tables))respond(rows("SELECT * FROM $type ORDER BY id DESC LIMIT 500"));
  if($type==='users')respond(rows('SELECT id,name,email,role,active,created_at FROM users ORDER BY id DESC'));
  if($type==='bookings'||$type==='finance'){$list=rows('SELECT b.*,p.name doctor_name,s.visit_date,s.visit_time,s.visit_type FROM bookings b JOIN slots s ON s.id=b.slot_id LEFT JOIN practitioners p ON p.id=b.doctor_id ORDER BY b.id DESC LIMIT 1000');if(role()!=='admin')foreach($list as &$b)unset($b['token'],$b['authority']);unset($b);respond($list);}
  if($type==='slots')respond(rows('SELECT s.*,p.name doctor_name FROM slots s LEFT JOIN practitioners p ON p.id=s.doctor_id ORDER BY visit_date DESC,visit_time LIMIT 1000'));
  if($type==='backups'){ $files=glob(ROOT.'/var/backups/*.json');rsort($files);respond(array_map(fn($f)=>['name'=>basename($f),'size'=>filesize($f),'time'=>filemtime($f)],$files)); }
  if($type==='dashboard')respond(['revenue'=>(int)(one("SELECT SUM(amount) total FROM bookings WHERE paid_at IS NOT NULL")['total']??0),'paid'=>(int)one("SELECT COUNT(*) total FROM bookings WHERE status='paid'")['total'],'pending'=>(int)one("SELECT COUNT(*) total FROM bookings WHERE status IN ('pending','failed')")['total'],'articles'=>(int)one('SELECT COUNT(*) total FROM articles')['total'],'users'=>(int)one('SELECT COUNT(*) total FROM users')['total'],'distribution'=>rows('SELECT status,COUNT(*) total FROM bookings GROUP BY status'),'recent'=>rows('SELECT b.id,b.name,b.status,b.amount,s.visit_date,s.visit_time FROM bookings b JOIN slots s ON s.id=b.slot_id ORDER BY b.id DESC LIMIT 6'),'messages'=>rows('SELECT * FROM messages ORDER BY id DESC LIMIT 4')]);
  fail('بخش یافت نشد.',404);
 case 'admin_save':
  admin();$type=$p['type']??'';$data=$p['data']??[];if(!is_array($data))fail('ساختار اطلاعات معتبر نیست.');foreach($data as $value)if(!is_scalar($value)&&$value!==null)fail('مقدار تو در تو مجاز نیست.');$id=(int)($p['id']??0);
  $allow=['articles'=>['title','slug','excerpt','body','category_id','image','kind','media','status','featured','seo_title','seo_description'],'categories'=>['name'],'slides'=>['title','subtitle','tag','image','button_text','button_link','sort_order','active']];
  if($type==='settings'){ $known=array_column(rows('SELECT name FROM settings'),'name');foreach($data as $k=>$v)if(!str_starts_with((string)$k,'_')&&in_array($k,$known,true)&&is_scalar($v))query('UPDATE settings SET value=? WHERE name=?',[(string)$v,$k]);audit('settings.update');respond(['ok'=>true]); }
  if(!isset($allow[$type]))fail('نوع داده مجاز نیست.');$d=array_intersect_key($data,array_flip($allow[$type]));
  if($type==='articles'){if(empty($d['title'])||empty($d['slug']))fail('عنوان و نامک لازم است.');$d['body']=cleanHtml($d['body']??'');if(!preg_match('/^[\p{L}\p{N}_-]+$/u',$d['slug']))fail('نامک فقط شامل حروف، عدد و خط تیره باشد.');if(!in_array($d['status']??'published',['published','draft']))fail('وضعیت معتبر نیست.');}
  if(($type==='categories'&&empty($d['name']))||($type==='slides'&&empty($d['title'])))fail('عنوان لازم است.');
  if($id){$cols=implode(',',array_map(fn($k)=>"$k=?",array_keys($d)));query("UPDATE $type SET $cols WHERE id=?",[...array_values($d),$id]);}
  else {if($type==='articles')$d['created_at']=time();$cols=implode(',',array_keys($d));$qs=implode(',',array_fill(0,count($d),'?'));query("INSERT INTO $type($cols) VALUES($qs)",array_values($d));$id=(int)db()->lastInsertId();}
  audit($type.'.save',(string)$id);respond(['ok'=>true,'id'=>$id]);
 case 'admin_delete':
  admin();$type=$p['type']??'';$id=(int)($p['id']??0);if(!in_array($type,['articles','categories','slides','messages','media','slots']))fail('حذف مجاز نیست.');
  if($type==='slots'){
   lockStart();try{$slot=one('SELECT id FROM slots WHERE id=?'.(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),[$id]);if(!$slot){rollbackTx();fail('ساعت موردنظر یافت نشد.',404);}if(one('SELECT id FROM bookings WHERE slot_id=?',[$id])){rollbackTx();fail('ساعت دارای سابقه رزرو قابل حذف نیست؛ آن را غیرفعال کنید.');}query('DELETE FROM slots WHERE id=?',[$id]);audit('slots.delete',(string)$id);commitTx();}catch(Throwable $e){rollbackTx();throw $e;}respond(['ok'=>true]);
  }
  if($type==='categories')query('UPDATE articles SET category_id=NULL WHERE category_id=?',[$id]);
  if($type==='media'){/* Retain underlying file for historical content and backups; remove only from library. */}
  query("DELETE FROM $type WHERE id=?",[$id]);audit($type.'.delete',(string)$id);respond(['ok'=>true]);
 case 'admin_upload':
  admin();$f=$_FILES['file']??null;if(!$f||$f['error']!==UPLOAD_ERR_OK)fail('آپلود ناموفق؛ محدودیت حجم سرور را بررسی کنید.');if($f['size']>50*1024*1024)fail('حداکثر حجم فایل ۵۰ مگابایت است.');$mime=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);$exts=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif','video/mp4'=>'mp4','video/webm'=>'webm','audio/mpeg'=>'mp3','audio/ogg'=>'ogg','audio/wav'=>'wav','audio/x-wav'=>'wav','audio/mp4'=>'m4a','application/pdf'=>'pdf','text/plain'=>'txt'];if(!isset($exts[$mime]))fail('فقط تصویر، MP4، WebM، صوت، متن ساده یا PDF مجاز است. SVG و فایل اجرایی مجاز نیست.');
  $file=bin2hex(random_bytes(20)).'.'.$exts[$mime];if(!move_uploaded_file($f['tmp_name'],ROOT.'/var/uploads/'.$file))fail('ذخیره فایل ناموفق بود.');$path='/media/'.$file;query('INSERT INTO media(name,path,mime,size,created_at) VALUES(?,?,?,?,?)',[mb_substr(basename($f['name']),0,240),$path,$mime,$f['size'],time()]);audit('media.upload',$file);respond(['path'=>$path,'mime'=>$mime]);
 case 'admin_slots':
  admin();$doctor=bookingPractitioner((int)($p['doctor_id']??0));$doctorId=(int)$doctor['id'];$from=$p['from']??'';$to=$p['to']??$from;$times=$p['times']??[];$price=(int)($p['price']??0);$duration=(int)($p['duration']??50);
  if(!validDate($from)||!validDate($to)||strtotime($from)<strtotime('today')||$to<$from||strtotime($to)-strtotime($from)>90*86400||!is_array($times)||count($times)>24||!$times||$price<1000||$price>100000000||$duration<10||$duration>180)fail('بازه حداکثر ۹۰ روز، ساعات معتبر و مبلغ معتبر انتخاب کنید.');
  foreach($times as $t)if(!is_string($t)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$t))fail('ساعت نامعتبر است.');
  $count=0;lockStart();
  try {
   lockSchedule();
   for($d=strtotime($from);$d<=strtotime($to);$d=strtotime('+1 day',$d)) {
    if(!empty($p['skip_friday'])&&date('w',$d)==5)continue;
    foreach(array_unique($times) as $t) {
     $date=date('Y-m-d',$d);if(one('SELECT id FROM slots WHERE visit_date=? AND visit_time=? AND doctor_id=?',[$date,$t,$doctorId]))continue;
     ensureSlotFits($date,$t,$duration,0,$doctorId);
     query('INSERT INTO slots(visit_date,visit_time,price,duration,visit_type,doctor_id) VALUES(?,?,?,?,?,?)',[$date,$t,$price,$duration,($p['visit_type']??'office')==='online'?'online':'office',$doctorId]);$count++;
    }
   }
   audit('slots.create',(string)$count);commitTx();
  }catch(DomainException $e){rollbackTx();fail($e->getMessage(),409);}catch(Throwable $e){rollbackTx();throw $e;}
  respond(['ok'=>true,'count'=>$count]);
 case 'admin_slot_save':
  admin();$price=(int)($p['price']??0);$duration=(int)($p['duration']??50);
  if($price<1000||$price>100000000||$duration<10||$duration>180)fail('هزینه یا مدت جلسه معتبر نیست.');
  lockStart();try {
   lockSchedule();
   $slot=one('SELECT * FROM slots WHERE id=?'.(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),[(int)($p['id']??0)]);
   if(!$slot||$slot['booked']||(int)$slot['hold_until']>time())throw new DomainException('نوبت قطعی یا دارای رزرو موقت قابل تغییر نیست.');
   if(!empty($p['enabled']))ensureSlotFits($slot['visit_date'],$slot['visit_time'],$duration,(int)$slot['id'],(int)$slot['doctor_id']);
   query('UPDATE slots SET price=?,duration=?,visit_type=?,enabled=? WHERE id=?',[$price,$duration,($p['visit_type']??'office')==='online'?'online':'office',(int)!empty($p['enabled']),$slot['id']]);
   audit('slots.update',(string)$slot['id']);commitTx();
  }catch(DomainException $e){rollbackTx();fail($e->getMessage(),409);}catch(Throwable $e){rollbackTx();throw $e;}
  respond(['ok'=>true]);
 case 'admin_cancel':
  admin();lockStart();try{$b=one('SELECT * FROM bookings WHERE id=?'.(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),[(int)$p['id']]);if(!$b||in_array($b['status'],['cancelled','expired']))throw new RuntimeException('رزرو قابل لغو نیست.');query("UPDATE bookings SET status='cancelled' WHERE id=?",[$b['id']]);query('UPDATE slots SET booked=0,hold_token=NULL,hold_until=NULL WHERE id=? AND hold_token=?',[$b['slot_id'],$b['token']]);audit('booking.cancel',(string)$b['id']);commitTx();}catch(Throwable $e){rollbackTx();throw $e;}respond(['ok'=>true,'notice'=>'رزرو لغو شد؛ در صورت پرداخت، بازپرداخت باید جداگانه از درگاه پیگیری شود.']);
 case 'admin_user':
  admin();$id=(int)($p['id']??0);$role=$p['role']??'user';if(!in_array($role,['admin','doctor','secretary','accountant','writer','patient','user'],true))fail('نقش کاربر معتبر نیست.');$active=(int)!empty($p['active']);$name=trim($p['name']??'');$email=strtolower(trim($p['email']??''));if(mb_strlen($name)<3||mb_strlen($name)>120||strlen($email)>190||!filter_var($email,FILTER_VALIDATE_EMAIL))fail('نام و ایمیل معتبر لازم است.');if($id===$_SESSION['user']['id']&&($role!=='admin'||!$active))fail('حساب خودتان را غیرفعال یا تنزل ندهید.');$password=$p['password']??'';if((!$id||$password)&&(strlen($password)<12||strlen($password)>72))fail('رمز بین ۱۲ تا ۷۲ بایت باشد.');if($id){query('UPDATE users SET name=?,email=?,role=?,active=? WHERE id=?',[$name,$email,$role,$active,$id]);if($password)query('UPDATE users SET password=? WHERE id=?',[password_hash($password,PASSWORD_DEFAULT),$id]);}else query('INSERT INTO users(name,email,password,role,active,created_at) VALUES(?,?,?,?,?,?)',[$name,$email,password_hash($password,PASSWORD_DEFAULT),$role,$active,time()]);audit('users.save',(string)$id);respond(['ok'=>true]);
 case 'admin_gateway':admin();respond(['zarinpal_configured'=>(bool)envv('ZARINPAL_MERCHANT_ID'),'app_url_configured'=>(bool)envv('APP_URL'),'bale_status'=>'درگاه بله تا دریافت مستندات رسمی و اطلاعات پذیرنده، قابل فعال‌سازی نیست. آدرس شبکه اجتماعی بله مستقل از درگاه است.']);
 case 'admin_backup':admin();$f=backupCreate();audit('backup.create',$f);respond(['file'=>$f]);
 case 'admin_export':
  admin();$where=[];$params=[];$status=$_GET['status']??'all';if(in_array($status,['paid','pending','failed','expired','cancelled','review'],true)){$where[]='b.status=?';$params[]=$status;}foreach(['from'=>'>=','to'=>'<='] as $key=>$operator){$date=$_GET[$key]??'';if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)){$where[]='s.visit_date'.$operator.'?';$params[]=$date;}}$q=trim($_GET['q']??'');if($q!==''){$where[]='(b.name LIKE ? OR b.phone LIKE ? OR CAST(b.id AS CHAR) LIKE ?)';array_push($params,'%'.$q.'%','%'.$q.'%','%'.$q.'%');}$sql='SELECT b.*,s.visit_date,s.visit_time FROM bookings b JOIN slots s ON s.id=b.slot_id'.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY b.id DESC';$stmt=query($sql,$params);header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="aram-finance-'.date('Ymd').'.csv"');echo "\xEF\xBB\xBF";$fp=fopen('php://output','w');fputcsv($fp,['شماره','نام','موبایل','تاریخ میلادی','ساعت ایران','تومان','وضعیت','درگاه','پیگیری'],',','"','');while($b=$stmt->fetch()){$values=[$b['id'],$b['name'],$b['phone'],$b['visit_date'],$b['visit_time'],$b['amount'],$b['status'],$b['gateway'],$b['reference']];$values=array_map(function($v){$s=(string)($v??'');return preg_match('/^[=+\-@\t\r]/',$s)?"'".$s:$s;},$values);fputcsv($fp,$values,',','"','');}fclose($fp);exit;
 case 'admin_download':
  admin();$f=basename($_GET['file']??'');if(!preg_match('/^aram-[a-zA-Z0-9-]+\.json$/',$f)||!is_file(ROOT.'/var/backups/'.$f))fail('فایل یافت نشد.',404);header('Content-Type: application/json');header('Content-Disposition: attachment; filename="'.$f.'"');readfile(ROOT.'/var/backups/'.$f);exit;
 case 'admin_restore':
  admin();if(($p['confirm']??'')!=='بازگردانی')fail('عبارت تأیید صحیح نیست.');if(!password_verify($p['password']??'',one('SELECT password FROM users WHERE id=?',[$_SESSION['user']['id']])['password']))fail('رمز عبور مدیر نادرست است.',403);
  $f=basename($p['file']??'');if(!preg_match('/^aram-[a-zA-Z0-9-]+\.json$/',$f)||!is_file(ROOT.'/var/backups/'.$f))fail('نسخه پشتیبان معتبر نیست.');$data=json_decode(file_get_contents(ROOT.'/var/backups/'.$f),true);$tables=clinicalBackupTables();if(($data['format']??'')!=='aram-3'||array_keys($data['tables']??[])!==$tables)fail('ساختار نسخه پشتیبان معتبر نیست.');if(!demo()){foreach($data['tables']['settings'] as $entry)if(($entry['name']??'')==='_installation_mode'&&($entry['value']??'')==='demo')fail('نسخه نمایشی را روی دیتابیس عملیاتی بازیابی نکنید.');foreach($data['tables']['users'] as $account)if(($account['email']??'')==='admin@example.com'&&password_verify('AramDemo!2026',$account['password']??''))fail('نسخه پشتیبان دارای حساب نمایشی است.');}if(!hash_equals(hash('sha256',envv('APP_KEY',demo()?'demo':'')),$data['key_fingerprint']??''))fail('کلید رمزگذاری این نسخه پشتیبان با سرور فعلی یکسان نیست.');backupCreate();db()->beginTransaction();try{foreach($tables as $table){query("DELETE FROM $table");foreach($data['tables'][$table] as $r){$cols=array_keys($r);foreach($cols as $c)if(!preg_match('/^[a-z_]+$/',$c))throw new RuntimeException('ستون نامعتبر');query("INSERT INTO $table(".implode(',',$cols).') VALUES('.implode(',',array_fill(0,count($cols),'?')).')',array_values($r));}}db()->commit();}catch(Throwable $e){db()->rollBack();throw $e;}query('UPDATE settings SET value=? WHERE name=?',[bin2hex(random_bytes(16)),'_auth_epoch']);query('DELETE FROM otp_challenges');query('DELETE FROM sms_jobs');audit('backup.restore',$f);unset($_SESSION['user'],$_SESSION['auth_stamp'],$_SESSION['booking_tokens'],$_SESSION['otp_challenges']);session_regenerate_id(true);respond(['ok'=>true]);
 default: fail('مسیر پیدا نشد.',404);
 }
} catch(PDOException $e){error_log($e->getMessage());fail('ثبت اطلاعات انجام نشد. احتمالاً مقدار تکراری یا ارتباط نامعتبر است.',409);}catch(Throwable $e){error_log($e->getMessage());fail('عملیات تکمیل نشد. تنظیمات یا گزارش سرور بررسی شود.',500);}
