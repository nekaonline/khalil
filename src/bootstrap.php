<?php
declare(strict_types=1);
ini_set('display_errors','0');
ini_set('log_errors','1');
date_default_timezone_set('Asia/Tehran');
const ROOT = __DIR__.'/..';
const ARAM_VERSION = '2.1.0';
const ARAM_SCHEMA_VERSION = '4';
require_once __DIR__.'/config.php';
require_once __DIR__.'/clinical-schema.php';
require_once __DIR__.'/institution.php';
validateConfiguration();
function db(): PDO {
 static $db=null; if($db) return $db;
 $dsn=envv('DB_DSN','sqlite:'.ROOT.'/var/aram.sqlite');
 if(!demo()&&!str_starts_with($dsn,'mysql:'))throw new RuntimeException('Production requires a MySQL DB_DSN environment variable');
 $db=new PDO($dsn,envv('DB_USER'),envv('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
 if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite') {$db->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=10000; PRAGMA foreign_keys=ON');}
 return $db;
}
function query(string $sql,array $p=[]): PDOStatement {$s=db()->prepare($sql);$s->execute($p);return $s;}
function rows(string $sql,array $p=[]): array {return query($sql,$p)->fetchAll();}
function one(string $sql,array $p=[]): ?array {return query($sql,$p)->fetch() ?: null;}
function setting(string $key,string $default=''): string {return one('SELECT value FROM settings WHERE name=?',[$key])['value']??$default;}
function installed(): bool {
 try {
  $version=one('SELECT value FROM settings WHERE name=?',['_schema_version']);
  if(($version['value']??'')!==ARAM_SCHEMA_VERSION)return false;
  if(!demo()&&setting('_installation_mode')==='demo')throw new RuntimeException('ARAM_CONFIG: a demo database cannot be used in production. Create a fresh production database.');
  return true;
 } catch(PDOException $e) {
  $state=$e->errorInfo[0]??'';
  if($state==='42S02'||str_contains($e->getMessage(),'no such table'))return false;
  throw $e;
 }
}
function init(): void {
 if(installed())return;
 $lock=fopen(ROOT.'/var/install.lock','c');
 if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('ARAM_STORAGE: cannot lock the installer.');
 try {
 if(installed())return;
 $mysql=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
 $id=$mysql?'INT PRIMARY KEY AUTO_INCREMENT':'INTEGER PRIMARY KEY AUTOINCREMENT';
 $defs=[
 'settings'=>'name VARCHAR(80) PRIMARY KEY,value TEXT NOT NULL',
 'users'=>"id $id,name VARCHAR(120) NOT NULL,email VARCHAR(190) NOT NULL UNIQUE,password VARCHAR(255) NOT NULL,role VARCHAR(20) NOT NULL DEFAULT 'user',active INTEGER NOT NULL DEFAULT 1,created_at BIGINT NOT NULL",
 'categories'=>"id $id,name VARCHAR(100) NOT NULL",
 'articles'=>"id $id,title VARCHAR(220) NOT NULL,slug VARCHAR(220) NOT NULL UNIQUE,excerpt TEXT NOT NULL,body TEXT NOT NULL,category_id INTEGER,image TEXT,kind VARCHAR(20) DEFAULT 'article',media TEXT,status VARCHAR(20) DEFAULT 'published',featured INTEGER DEFAULT 0,seo_title TEXT,seo_description TEXT,created_at BIGINT NOT NULL",
 'slides'=>"id $id,title VARCHAR(200) NOT NULL,subtitle TEXT,tag VARCHAR(120),image TEXT,button_text VARCHAR(100),button_link TEXT,sort_order INTEGER DEFAULT 0,active INTEGER DEFAULT 1",
 'slots'=>"id $id,visit_date VARCHAR(10) NOT NULL,visit_time VARCHAR(5) NOT NULL,duration INTEGER NOT NULL DEFAULT 50,price INTEGER NOT NULL,visit_type VARCHAR(20) NOT NULL DEFAULT 'office',enabled INTEGER DEFAULT 1,hold_token VARCHAR(64),hold_until BIGINT,booked INTEGER DEFAULT 0,UNIQUE(visit_date,visit_time)",
 'bookings'=>"id $id,token VARCHAR(64) NOT NULL UNIQUE,slot_id INTEGER NOT NULL,name VARCHAR(120) NOT NULL,phone VARCHAR(20) NOT NULL,email VARCHAR(190),user_id INTEGER,status VARCHAR(20) NOT NULL,amount INTEGER NOT NULL,gateway VARCHAR(30),authority VARCHAR(100),reference VARCHAR(100),created_at BIGINT NOT NULL,paid_at BIGINT,expires_at BIGINT NOT NULL",
 'media'=>"id $id,name VARCHAR(255) NOT NULL,path VARCHAR(255) NOT NULL,mime VARCHAR(100) NOT NULL,size BIGINT NOT NULL,created_at BIGINT NOT NULL",
 'messages'=>"id $id,name VARCHAR(120),email VARCHAR(190),message TEXT NOT NULL,created_at BIGINT NOT NULL",
 'audit'=>"id $id,user_id INTEGER,action VARCHAR(100) NOT NULL,details TEXT,created_at BIGINT NOT NULL",
 'rate_limits'=>'rate_key VARCHAR(100) PRIMARY KEY,hits INTEGER NOT NULL,reset_at BIGINT NOT NULL'
 ];
 foreach($defs as $table=>$cols) db()->exec("CREATE TABLE IF NOT EXISTS $table ($cols)".($mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':''));
 $hasSettings=one('SELECT name FROM settings LIMIT 1');
 if($hasSettings&&!demo()){$legacy=one('SELECT password FROM users WHERE email=?',['admin@example.com']);if($legacy&&password_verify('AramDemo!2026',$legacy['password']))throw new RuntimeException('ARAM_CONFIG: legacy demo credentials detected; do not reuse the demo database in production.');}
 if(!$hasSettings) {db()->beginTransaction();try{seed();db()->commit();}catch(Throwable $e){db()->rollBack();throw $e;}}
 migrateClinical();
 migrateInstitution();
 foreach(['_schema_version'=>ARAM_SCHEMA_VERSION,'_installation_mode'=>demo()?'demo':'production'] as $key=>$value) {
  if(one('SELECT name FROM settings WHERE name=?',[$key]))query('UPDATE settings SET value=? WHERE name=?',[$value,$key]);
  else query('INSERT INTO settings(name,value) VALUES(?,?)',[$key,$value]);
 }
 } finally {flock($lock,LOCK_UN);fclose($lock);}
}
function seed(): void {
 $pass=envv('ADMIN_PASSWORD',demo()?'AramDemo!2026':'');
 $email=envv('ADMIN_EMAIL',demo()?'admin@example.com':'');
 if(strlen($pass)<12||strlen($pass)>72||(!demo()&&($pass==='AramDemo!2026'||str_starts_with($pass,'CHANGE_ME'))))throw new RuntimeException('ARAM_CONFIG: set a unique ADMIN_PASSWORD of at least 12 characters for first installation.');
 if(!filter_var($email,FILTER_VALIDATE_EMAIL)||(!demo()&&$email==='admin@example.com'))throw new RuntimeException('ARAM_CONFIG: set your own valid ADMIN_EMAIL for first installation.');
 $settings=['site_title'=>'آرام | فضایی برای حال بهتر شما','doctor_name'=>'دکتر سارا احمدی','doctor_subtitle'=>'روانشناس بالینی و روان‌درمانگر','phone'=>'۰۲۱ ـ ۸۸۷۷ ۶۶۵۵','address'=>'تهران، خیابان ولیعصر، بالاتر از پارک ساعی، ساختمان آرام، طبقه ۳','email'=>'hello@example.com','instagram'=>'','telegram'=>'','bale'=>'','theme'=>'sage','hero_title'=>'حالِ خوب،\nاز یک گفت‌وگو شروع می‌شود.','hero_subtitle'=>'در فضایی امن، بدون قضاوت و با همراهی تخصصی، مسیر شناخت خودتان و زندگی آرام‌تر را آغاز کنید. تیم درمان مؤسسه در این مسیر کنار شماست.','home_sections'=>'services,about,articles,faq','articles_layout'=>'grid','slider_autoplay'=>'1','slider_interval'=>'7','seo_description'=>'روانشناسی و مشاوره فردی، زوج‌درمانی و رشد فردی. رزرو آنلاین نوبت با تقویم شمسی.','robots_index'=>'0','zarinpal_enabled'=>'0','bale_enabled'=>'0','price'=>'850000','booking_days'=>'30','auto_backup'=>'1','footer_copyright'=>'تمام حقوق این وب‌سایت محفوظ است.','designer'=>'طراحی و توسعه با آرام','base_url'=>'','cancellation_policy'=>'برای تغییر یا لغو نوبت، حداقل ۲۴ ساعت قبل با پذیرش تماس بگیرید. بازپرداخت پس از بررسی پذیرش و از مسیر درگاه انجام می‌شود.'];
 foreach($settings as $k=>$v) query('INSERT INTO settings(name,value) VALUES(?,?)',[$k,$v]);
 query('INSERT INTO users(name,email,password,role,created_at) VALUES(?,?,?,?,?)',['مدیر آرام',$email,password_hash($pass,PASSWORD_DEFAULT),'admin',time()]);
 foreach(['سلامت روان','روابط و خانواده','رشد فردی','ذهن‌آگاهی'] as $c) query('INSERT INTO categories(name) VALUES(?)',[$c]);
 $arts=[['چطور با اضطراب روزمره کنار بیاییم؟','anxiety', 'اضطراب بخشی از زندگی است؛ اما قرار نیست کنترل زندگی ما را در دست بگیرد. با چند تمرین ساده شروع کنیم.',1,'article-mind.jpg','شناخت اضطراب','اضطراب واکنش طبیعی ذهن و بدن به موقعیت‌های مبهم است. وقتی این واکنش مداوم باشد، بهتر است با یک متخصص صحبت کنید.','سه قدم کوچک','تنفس آهسته، نوشتن نگرانی‌ها و اختصاص زمانی کوتاه به پیاده‌روی، می‌توانند نقطه شروع باشند. هیچ تمرینی جایگزین ارزیابی فردی نیست.'],['هنر شنیدن؛ اولین قدم برای رابطه‌ای بهتر','listening','گاهی به جای پیدا کردن پاسخ مناسب، کافی است حضور داشته باشیم و واقعاً بشنویم.',2,'article-water.jpg','شنیدن با حضور','وقتی طرف مقابل حرف می‌زند، تلاش کنید بدون آماده کردن جواب، به تجربه او گوش دهید.','تمرین گفت‌وگو','آنچه شنیده‌اید را با زبان خود بازگو کنید و بپرسید آیا درست متوجه شده‌اید. اختلاف نظر با بی‌احترامی متفاوت است.'],['ذهن‌آگاهی؛ بازگشت به همین لحظه','mindfulness','چند دقیقه مکث در شلوغی روز، فرصتی برای ارتباط دوباره با خودمان و لحظه اکنون است.',4,'article-nature.jpg','در لحظه ماندن','ذهن‌آگاهی به معنای توجه آگاهانه و بدون قضاوت به تجربه اکنون است؛ قرار نیست ذهن را کاملاً خالی کنیم.','یک تمرین کوتاه','با چشمان باز یا بسته، پنج چیز را ببینید، چهار صدا را بشنوید و توجهتان را به تماس پاها با زمین برگردانید. اگر ناراحت شدید تمرین را متوقف کنید.']];
 foreach($arts as $a) query('INSERT INTO articles(title,slug,excerpt,body,category_id,image,featured,created_at) VALUES(?,?,?,?,?,?,?,?)',[$a[0],$a[1],$a[2],'<h2>'.$a[5].'</h2><p>'.$a[6].'</p><h2>'.$a[7].'</h2><p>'.$a[8].'</p><p>این مطلب نمونه و آموزشی است و جایگزین تشخیص یا درمان تخصصی نیست.</p>',$a[3],'/assets/'.$a[4],1,time()]);
 query('INSERT INTO slides(title,subtitle,tag,image,button_text,button_link,sort_order) VALUES(?,?,?,?,?,?,?)',[str_replace('\\n',"\n",$settings['hero_title']),$settings['hero_subtitle'],'اینجا، خودِ واقعی‌تان باشید.','/assets/therapist.jpg','رزرو اولین جلسه','booking',0]);
 query('INSERT INTO slides(title,subtitle,tag,image,button_text,button_link,sort_order) VALUES(?,?,?,?,?,?,?)',["گاهی، یک مکث\nآغاز یک تغییر است.",'با شناخت احساسات و الگوهای درونی، می‌توانیم با خودمان مهربان‌تر باشیم. برای شروع، لازم نیست همه پاسخ‌ها را بدانید.','قدم‌های کوچک، تغییرهای ماندگار','/assets/article-nature.jpg','آشنایی با خدمات','services',1]);
 if(demo()) for($i=1;$i<=30;$i++) {$date=date('Y-m-d',strtotime("+$i days"));if(date('w',strtotime($date))==='5') continue;foreach(['09:00','10:00','11:00','14:00','15:00','16:00','17:00'] as $t) query('INSERT INTO slots(visit_date,visit_time,price) VALUES(?,?,?)',[$date,$t,850000]);}
}
function validDate(string $value): bool {
 if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$parts))return false;
 return checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]);
}
function expireHolds(): void {
 $now=time();query("UPDATE bookings SET status='expired' WHERE status IN ('pending','failed') AND expires_at<=?",[$now]);
 query('UPDATE slots SET hold_token=NULL,hold_until=NULL WHERE booked=0 AND hold_until<=?',[$now]);
}
function audit(string $a,string $d=''): void {query('INSERT INTO audit(user_id,action,details,created_at) VALUES(?,?,?,?)',[$_SESSION['user']['id']??null,$a,$d,time()]);}
function cleanHtml(string $html): string {
 $doc=new DOMDocument();libxml_use_internal_errors(true);$doc->loadHTML('<?xml encoding="utf-8" ?><div>'.$html.'</div>',LIBXML_HTML_NOIMPLIED|LIBXML_HTML_NODEFDTD);libxml_clear_errors();
 $allowed=['div','p','br','strong','b','i','em','u','h2','h3','h4','ul','ol','li','blockquote','a','img','video','audio','source'];
 $walk=function($node) use (&$walk,$allowed) {foreach(iterator_to_array($node->childNodes) as $child) {if($child instanceof DOMElement) {if(!in_array(strtolower($child->tagName),$allowed,true)) {$node->removeChild($child);continue;}foreach(iterator_to_array($child->attributes) as $attr) {if(!in_array($attr->name,['href','src','alt','title','controls'],true)) $child->removeAttribute($attr->name);elseif(in_array($attr->name,['href','src'])&&!preg_match('~^(https?://|/(?!/)|mailto:)~i',$attr->value)) $child->removeAttribute($attr->name);}if(in_array($child->tagName,['audio','video'])) $child->setAttribute('controls','controls');$walk($child);}}};$walk($doc);return $doc->saveHTML();
}
function backupCreate(): string {
 $tables=clinicalBackupTables();$data=['format'=>'aram-3','key_fingerprint'=>hash('sha256',envv('APP_KEY',demo()?'demo':'')),'created_at'=>date('c'),'tables'=>[]];if(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')db()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');db()->beginTransaction();try{foreach($tables as $t)$data['tables'][$t]=rows("SELECT * FROM $t");db()->commit();}catch(Throwable $e){db()->rollBack();throw $e;}
 $file='aram-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.json';
 $json=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
 $destination=ROOT.'/var/backups/'.$file;$temporary=$destination.'.tmp';
 try{if(file_put_contents($temporary,$json,LOCK_EX)!==strlen($json))throw new RuntimeException('ARAM_BACKUP: incomplete backup write.');if(!chmod($temporary,0600)||!rename($temporary,$destination))throw new RuntimeException('ARAM_BACKUP: cannot finalize backup.');}finally{if(is_file($temporary))unlink($temporary);}
 return $file;
}
init();
