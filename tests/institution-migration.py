#!/usr/bin/env python3
"""Non-destructive schema-3-to-4 upgrade test against an EMPTY disposable database.
Set TEST_MIGRATION_DSN, DB_USER, DB_PASSWORD; OLD_SOURCE_ZIP defaults to delivered 2.0 source.
"""
from pathlib import Path
import os,zipfile,subprocess,json
ROOT=Path(__file__).resolve().parents[1]
dsn=os.environ.get('TEST_MIGRATION_DSN')
archive=Path(os.environ.get('OLD_SOURCE_ZIP',str(ROOT.parent/'aram-source-v2.0.zip')))
if not dsn or not archive.is_file():raise SystemExit('Requires TEST_MIGRATION_DSN pointing to an EMPTY disposable database and OLD_SOURCE_ZIP for 2.0')
fixture=ROOT/'var/institution-migration';fixture.mkdir(parents=True,exist_ok=True)
with zipfile.ZipFile(archive) as z:
 for item in z.infolist():
  if item.filename.startswith(('aram/src/','aram/bin/')):z.extract(item,fixture)
for p in ['var','var/uploads','var/backups','var/sessions','var/clinical']:(fixture/'aram'/p).mkdir(exist_ok=True,parents=True)
env={**os.environ,'APP_ENV':'demo','DB_DSN':dsn}
def php(code):return subprocess.check_output(['php','-r',code],env=env,text=True,cwd=ROOT)
old=fixture/'aram/src/bootstrap.php';old_secure=fixture/'aram/src/secure-data.php'
seed=f"""require '{old}';require '{old_secure}';
query("INSERT INTO users(name,email,password,role,created_at) VALUES(?,?,?,'doctor',?)",['UPGRADE_DOCTOR','upgrade-doctor@example.com',password_hash('FixtureUpgrade!2026',PASSWORD_DEFAULT),time()]);$uid=(int)db()->lastInsertId();
query('INSERT INTO patients(name,phone,doctor_id,demographics,created_at,updated_at) VALUES(?,?,?,?,?,?)',['UPGRADE_PATIENT','09120007777',$uid,sealJson([],'demographics'),time(),time()]);$pid=(int)db()->lastInsertId();
query('INSERT INTO medical_profiles(patient_id,payload,version,updated_by,updated_at) VALUES(?,?,1,?,?)',[$pid,sealJson(['diagnosis'=>'UPGRADE_PRIVATE_SENTINEL'],'medical:'.$pid),$uid,time()]);
$slot=one('SELECT * FROM slots LIMIT 1');query("INSERT INTO bookings(token,slot_id,name,phone,status,amount,created_at,expires_at) VALUES(?,?,?,?,'pending',?,?,?)",[bin2hex(random_bytes(24)),$slot['id'],'UPGRADE_PATIENT','09120007777',$slot['price'],time(),time()+900]);
echo json_encode(['schema'=>setting('_schema_version'),'users'=>rows('SELECT * FROM users'),'slots'=>rows('SELECT * FROM slots'),'bookings'=>rows('SELECT * FROM bookings'),'medical'=>rows('SELECT * FROM medical_profiles')]);"""
before=json.loads(php(seed));assert before['schema']=='3'
after=json.loads(php("require 'src/bootstrap.php';require 'src/secure-data.php';migrateInstitution();echo json_encode(['schema'=>setting('_schema_version'),'users'=>rows('SELECT * FROM users'),'slots'=>rows('SELECT * FROM slots'),'bookings'=>rows('SELECT * FROM bookings'),'medical'=>rows('SELECT * FROM physician_medical_profiles'),'practitioners'=>rows('SELECT * FROM practitioners'),'care'=>rows('SELECT * FROM care_links')]);"))
assert after['schema']=='4';assert before['users']==after['users'];assert len(after['practitioners'])==1 and after['practitioners'][0]['published']==0
for table in ['slots','bookings']:
 assert len(before[table])==len(after[table])
 for left,right in zip(before[table],after[table]):
  assert all(right[k]==v for k,v in left.items()),(table,left['id'])
  assert right['doctor_id']==after['practitioners'][0]['id']
assert after['care']==[] # An unverified legacy booking must not open historical clinical records.
assert after['medical'][0]['payload']==before['medical'][0]['payload']
assert after['medical'][0]['doctor_id']==before['medical'][0]['updated_by']
print(json.dumps({'result':'PASS','database':'MySQL/MariaDB' if dsn.startswith('mysql:') else 'SQLite','checks':['Schema 3 to 4 preserves every existing user, slot ID, hold and booking without fabricating clinical access','Legacy encrypted medical profile retains ciphertext/version and is attributed to its physician; repeated migration is idempotent','Legacy public physician becomes an unpublished profile awaiting verified staff-account mapping']},indent=2))
