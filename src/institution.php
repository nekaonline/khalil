<?php
declare(strict_types=1);
/** Multi-practitioner scheduling and verified, confirmed care relationships. */
function migrateInstitution(): void {
 $mysql=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$id=$mysql?'INT PRIMARY KEY AUTO_INCREMENT':'INTEGER PRIMARY KEY AUTOINCREMENT';$suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
 db()->exec("CREATE TABLE IF NOT EXISTS practitioners(id $id,user_id INTEGER UNIQUE,name VARCHAR(120) NOT NULL,specialty VARCHAR(200) NOT NULL,bio TEXT NOT NULL,image VARCHAR(255) NOT NULL,license_number VARCHAR(100) NOT NULL DEFAULT '',published INTEGER NOT NULL DEFAULT 0,active INTEGER NOT NULL DEFAULT 1,sort_order INTEGER NOT NULL DEFAULT 0,created_at BIGINT NOT NULL)".$suffix);
 db()->exec("CREATE TABLE IF NOT EXISTS care_links(booking_id INTEGER PRIMARY KEY,patient_id INTEGER NOT NULL,doctor_user_id INTEGER NOT NULL,created_at BIGINT NOT NULL)".$suffix);
 db()->exec("CREATE TABLE IF NOT EXISTS physician_medical_profiles(patient_id INTEGER NOT NULL,doctor_id INTEGER NOT NULL,payload TEXT NOT NULL,version INTEGER NOT NULL,updated_by INTEGER NOT NULL,updated_at BIGINT NOT NULL,PRIMARY KEY(patient_id,doctor_id))".$suffix);
 $columns=function(string $table)use($mysql):array{return $mysql?array_column(rows("SHOW COLUMNS FROM $table"),'Field'):array_column(rows("PRAGMA table_info($table)"),'name');};
 if(!in_array('doctor_id',$columns('slots'),true))db()->exec('ALTER TABLE slots ADD COLUMN doctor_id INTEGER NOT NULL DEFAULT 0');
 // Check index state independently so an interrupted MySQL ALTER can safely resume.
 if($mysql){$indexes=rows('SHOW INDEX FROM slots');$hasScoped=false;foreach($indexes as $idx){if($idx['Key_name']==='slots_doctor_date_time')$hasScoped=true;if(!$idx['Non_unique']&&$idx['Seq_in_index']==1&&$idx['Column_name']==='visit_date'&&preg_match('/^[a-zA-Z0-9_]+$/D',$idx['Key_name']))db()->exec('ALTER TABLE slots DROP INDEX `'.$idx['Key_name'].'`');}if(!$hasScoped)db()->exec('CREATE UNIQUE INDEX slots_doctor_date_time ON slots(doctor_id,visit_date,visit_time)');}
 else{
  $legacyIndex=false;foreach(rows('PRAGMA index_list(slots)') as $idx){if(!$idx['unique'])continue;$name=str_replace("'","''",$idx['name']);$fields=array_column(rows("PRAGMA index_info('$name')"),'name');if($fields===['visit_date','visit_time'])$legacyIndex=true;}
  if($legacyIndex){db()->beginTransaction();try{
   db()->exec("CREATE TABLE slots_multi(id INTEGER PRIMARY KEY AUTOINCREMENT,visit_date VARCHAR(10) NOT NULL,visit_time VARCHAR(5) NOT NULL,duration INTEGER NOT NULL DEFAULT 50,price INTEGER NOT NULL,visit_type VARCHAR(20) NOT NULL DEFAULT 'office',enabled INTEGER DEFAULT 1,hold_token VARCHAR(64),hold_until BIGINT,booked INTEGER DEFAULT 0,doctor_id INTEGER NOT NULL DEFAULT 0,UNIQUE(doctor_id,visit_date,visit_time))");
   db()->exec('INSERT INTO slots_multi SELECT id,visit_date,visit_time,duration,price,visit_type,enabled,hold_token,hold_until,booked,doctor_id FROM slots');db()->exec('DROP TABLE slots');db()->exec('ALTER TABLE slots_multi RENAME TO slots');db()->commit();
  }catch(Throwable $e){db()->rollBack();throw $e;}}
 }
 if(!in_array('doctor_id',$columns('bookings'),true))db()->exec('ALTER TABLE bookings ADD COLUMN doctor_id INTEGER NOT NULL DEFAULT 0');
 if(!in_array('phone_verified_at',$columns('bookings'),true))db()->exec('ALTER TABLE bookings ADD COLUMN phone_verified_at BIGINT');
 if(!one('SELECT id FROM practitioners LIMIT 1'))query('INSERT INTO practitioners(name,specialty,bio,image,published,created_at) VALUES(?,?,?,?,0,?)',[setting('doctor_name','پزشک قبلی مؤسسه'),setting('doctor_subtitle','پزشک'),'پروفایل منتقل‌شده از نسخه قبل؛ مدیر باید حساب پزشک و اطلاعات معرفی را تکمیل و منتشر کند.','/assets/therapist.jpg',time()]);
 $legacy=(int)one('SELECT id FROM practitioners ORDER BY id LIMIT 1')['id'];query('UPDATE slots SET doctor_id=? WHERE doctor_id=0',[$legacy]);query('UPDATE bookings SET doctor_id=(SELECT doctor_id FROM slots WHERE slots.id=bookings.slot_id) WHERE doctor_id=0');
 $insert=$mysql?'INSERT IGNORE':'INSERT OR IGNORE';db()->exec("$insert INTO physician_medical_profiles(patient_id,doctor_id,payload,version,updated_by,updated_at) SELECT patient_id,updated_by,payload,version,updated_by,updated_at FROM medical_profiles");
}
function publicPractitioners(): array {return rows("SELECT p.id,p.name,p.specialty,p.bio,p.image,p.license_number FROM practitioners p JOIN users u ON u.id=p.user_id WHERE p.active=1 AND p.published=1 AND u.active=1 AND u.role='doctor' ORDER BY p.sort_order,p.id");}
function bookingPractitioner(int $id=0): array {
 if(!$id){$all=rows('SELECT * FROM practitioners WHERE active=1 ORDER BY id');if(count($all)!==1)fail('پزشک را انتخاب کنید.');$id=(int)$all[0]['id'];}
 $p=one('SELECT * FROM practitioners WHERE id=? AND active=1',[$id]);if(!$p)fail('پزشک فعال معتبر انتخاب کنید.');return $p;
}
function hasConfirmedCare(int $patient,int $doctor): bool {
 return (bool)one("SELECT c.booking_id FROM care_links c JOIN bookings b ON b.id=c.booking_id WHERE c.patient_id=? AND c.doctor_user_id=? AND b.status='paid' LIMIT 1",[$patient,$doctor]);
}
function linkConfirmedBooking(int $bookingId): void {
 $b=one("SELECT b.*,p.user_id doctor_user_id,u.active doctor_active,u.role doctor_role FROM bookings b JOIN practitioners p ON p.id=b.doctor_id LEFT JOIN users u ON u.id=p.user_id WHERE b.id=?",[$bookingId]);
 if(!$b||$b['status']!=='paid'||!$b['doctor_user_id']||!$b['doctor_active']||$b['doctor_role']!=='doctor'||!$b['phone_verified_at'])return;
 $identity=one('SELECT * FROM identities WHERE user_id=? AND phone=?'.(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),[$b['user_id'],$b['phone']]);if(!$identity)return;
 $patient=one('SELECT * FROM patients WHERE user_id=?',[$b['user_id']]);
 if(!$patient){$matching=rows('SELECT * FROM patients WHERE phone=?',[$b['phone']]);if(count($matching)>1||(count($matching)===1&&$matching[0]['user_id'])){query('INSERT INTO access_events(actor_id,patient_id,action,entity,created_at) VALUES(NULL,NULL,?,?,?)',['care.identity_review',(string)$bookingId,time()]);return;}
  if($matching){query('UPDATE patients SET user_id=?,version=version+1,updated_at=? WHERE id=? AND user_id IS NULL',[$b['user_id'],time(),$matching[0]['id']]);}
  else query('INSERT INTO patients(user_id,name,phone,doctor_id,demographics,created_at,updated_at) VALUES(?,?,?,?,?,?,?)',[$b['user_id'],$b['name'],$b['phone'],$b['doctor_user_id'],sealJson([],'demographics'),time(),time()]);
  $patient=one('SELECT * FROM patients WHERE user_id=?',[$b['user_id']]);
 }
 if(!$patient)return;
 if(!one('SELECT booking_id FROM care_links WHERE booking_id=?',[$bookingId])){query('INSERT INTO care_links(booking_id,patient_id,doctor_user_id,created_at) VALUES(?,?,?,?)',[$bookingId,$patient['id'],$b['doctor_user_id'],time()]);query('INSERT INTO access_events(actor_id,patient_id,action,entity,created_at) VALUES(NULL,?,?,?,?)',[$patient['id'],'care.confirmed',$b['doctor_user_id'].':'.$bookingId,time()]);}
}
function institutionRoutes(string $action,array $p): bool {
 if($action==='doctors'){respond(publicPractitioners());}
 if($action==='doctor_agenda'){requirePermission('agenda');$list=rows("SELECT b.id,b.name,b.phone,b.status,b.amount,s.visit_date,s.visit_time,s.duration,p.name doctor_name FROM bookings b JOIN slots s ON s.id=b.slot_id JOIN practitioners p ON p.id=b.doctor_id WHERE p.user_id=? ORDER BY s.visit_date DESC,s.visit_time DESC LIMIT 1000",[currentId()]);respond($list);}
 if(!in_array($action,['practitioners_admin','practitioner_save'],true))return false;
 requirePermission('users');
 if($action==='practitioners_admin')respond(['practitioners'=>rows('SELECT * FROM practitioners ORDER BY sort_order,id'),'users'=>rows("SELECT id,name FROM users WHERE role='doctor' AND active=1")]);
 if($_SERVER['REQUEST_METHOD']!=='POST')fail('روش درخواست مجاز نیست.',405);
 $id=(int)($p['id']??0);$uid=(int)($p['user_id']??0);$name=clinicalText($p['name']??'',120);$specialty=clinicalText($p['specialty']??'',200);$bio=clinicalText($p['bio']??'',20000);$license=clinicalText($p['license_number']??'',100);$image=clinicalText($p['image']??'',255);
 if(mb_strlen($name)<3||!$specialty||!one("SELECT id FROM users WHERE id=? AND role='doctor' AND active=1",[$uid]))fail('نام، تخصص و حساب فعال پزشک لازم است.');
 if($image!==''&&!preg_match('~^/(assets/[a-zA-Z0-9_./-]+|media/[a-f0-9]{40}\.(jpg|png|webp|gif))$~D',$image))fail('تصویر را از رسانه‌های محلی انتخاب کنید.');
 if(one('SELECT id FROM practitioners WHERE user_id=? AND id<>?',[$uid,$id]))fail('این حساب به پزشک دیگری متصل است.');
 $values=[$uid,$name,$specialty,$bio,$image?:'/assets/therapist.jpg',$license,(int)!empty($p['published']),(int)!empty($p['active']),(int)($p['sort_order']??0)];
 if($id){$old=one('SELECT * FROM practitioners WHERE id=?',[$id]);if(!$old)fail('پزشک یافت نشد.',404);if($old['user_id']&&(int)$old['user_id']!==$uid&&one('SELECT id FROM bookings WHERE doctor_id=? LIMIT 1',[$id]))fail('حساب پزشک دارای سابقه رزرو قابل جابه‌جایی نیست؛ پروفایل تازه بسازید.');query('UPDATE practitioners SET user_id=?,name=?,specialty=?,bio=?,image=?,license_number=?,published=?,active=?,sort_order=? WHERE id=?',[...$values,$id]);}
 else{query('INSERT INTO practitioners(user_id,name,specialty,bio,image,license_number,published,active,sort_order,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)',[...$values,time()]);$id=(int)db()->lastInsertId();}
 audit('practitioner.saved',(string)$id);respond(['ok'=>true,'id'=>$id]);
}
