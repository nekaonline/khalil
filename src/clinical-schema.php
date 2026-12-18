<?php
declare(strict_types=1);
function migrateClinical(): void {
 $mysql=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$id=$mysql?'INT PRIMARY KEY AUTO_INCREMENT':'INTEGER PRIMARY KEY AUTOINCREMENT';
 $defs=[
 'identities'=>'user_id INTEGER PRIMARY KEY,phone VARCHAR(11) NOT NULL UNIQUE,verified_at BIGINT NOT NULL',
 'otp_challenges'=>'id VARCHAR(48) PRIMARY KEY,phone VARCHAR(11) NOT NULL,purpose VARCHAR(20) NOT NULL,booking_id INTEGER,code_hash VARCHAR(64) NOT NULL,attempts INTEGER NOT NULL DEFAULT 0,expires_at BIGINT NOT NULL,consumed INTEGER NOT NULL DEFAULT 0,created_at BIGINT NOT NULL',
 'sms_jobs'=>"id $id,kind VARCHAR(30) NOT NULL,payload TEXT NOT NULL,status VARCHAR(20) NOT NULL,attempts INTEGER DEFAULT 0,provider_ref VARCHAR(100),error_code VARCHAR(50),created_at BIGINT NOT NULL,expires_at BIGINT NOT NULL,claimed_at BIGINT",
 'booking_tracking'=>'booking_id INTEGER PRIMARY KEY,code VARCHAR(24) NOT NULL UNIQUE',
 'patients'=>"id $id,user_id INTEGER UNIQUE,name VARCHAR(120) NOT NULL,phone VARCHAR(11) NOT NULL,doctor_id INTEGER,demographics TEXT NOT NULL,version INTEGER NOT NULL DEFAULT 1,created_at BIGINT NOT NULL,updated_at BIGINT NOT NULL",
 'patient_access'=>"id $id,patient_id INTEGER NOT NULL,user_id INTEGER NOT NULL,scope VARCHAR(30) NOT NULL,expires_at BIGINT,created_by INTEGER NOT NULL,UNIQUE(patient_id,user_id,scope)",
 'medical_profiles'=>'patient_id INTEGER PRIMARY KEY,payload TEXT NOT NULL,version INTEGER NOT NULL,updated_by INTEGER NOT NULL,updated_at BIGINT NOT NULL',
 'encounters'=>"id $id,patient_id INTEGER NOT NULL,author_id INTEGER NOT NULL,visit_date VARCHAR(10) NOT NULL,kind VARCHAR(30) NOT NULL,payload TEXT NOT NULL,public_summary TEXT NOT NULL,status VARCHAR(20) NOT NULL DEFAULT 'draft',published INTEGER NOT NULL DEFAULT 0,version INTEGER NOT NULL DEFAULT 1,parent_id INTEGER,signed_at BIGINT,created_at BIGINT NOT NULL,updated_at BIGINT NOT NULL",
 'record_versions'=>"id $id,patient_id INTEGER NOT NULL,entity VARCHAR(30) NOT NULL,entity_id INTEGER NOT NULL,version INTEGER NOT NULL,payload TEXT NOT NULL,actor_id INTEGER NOT NULL,created_at BIGINT NOT NULL",
 'clinical_files'=>"id $id,patient_id INTEGER NOT NULL,author_id INTEGER NOT NULL,name TEXT NOT NULL,mime VARCHAR(100) NOT NULL,size BIGINT NOT NULL,storage_key VARCHAR(64) NOT NULL,published INTEGER NOT NULL DEFAULT 0,created_at BIGINT NOT NULL",
 'consents'=>"id $id,patient_id INTEGER NOT NULL,actor_id INTEGER NOT NULL,kind VARCHAR(40) NOT NULL,status VARCHAR(20) NOT NULL,details TEXT NOT NULL,created_at BIGINT NOT NULL",
 'invoices'=>"id $id,patient_id INTEGER NOT NULL,booking_id INTEGER,title VARCHAR(200) NOT NULL,amount BIGINT NOT NULL,due_date VARCHAR(10),status VARCHAR(20) NOT NULL DEFAULT 'open',version INTEGER NOT NULL DEFAULT 1,created_by INTEGER NOT NULL,created_at BIGINT NOT NULL",
 'invoice_entries'=>"id $id,invoice_id INTEGER NOT NULL,kind VARCHAR(20) NOT NULL,amount BIGINT NOT NULL,reference VARCHAR(120),actor_id INTEGER NOT NULL,created_at BIGINT NOT NULL",
 'access_events'=>"id $id,actor_id INTEGER,patient_id INTEGER,action VARCHAR(60) NOT NULL,entity VARCHAR(60),created_at BIGINT NOT NULL"
 ];
 foreach($defs as $table=>$columns)db()->exec("CREATE TABLE IF NOT EXISTS $table ($columns)".($mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':''));
 if(!one('SELECT name FROM settings WHERE name=?',['_auth_epoch']))query('INSERT INTO settings(name,value) VALUES(?,?)',['_auth_epoch',bin2hex(random_bytes(16))]);
}
function clinicalBackupTables(): array {return ['settings','users','categories','articles','slides','slots','bookings','media','messages','audit','identities','booking_tracking','patients','patient_access','medical_profiles','encounters','record_versions','clinical_files','consents','invoices','invoice_entries','access_events','practitioners','care_links','physician_medical_profiles'];}
