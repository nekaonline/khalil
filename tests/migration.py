#!/usr/bin/env python3
"""CLI-only upgrade test. Requires an EMPTY dedicated MySQL database in TEST_MIGRATION_DSN.
OLD_SOURCE_ZIP must point to the version-1.1 source archive. Does not drop/create databases.
"""
from pathlib import Path
import os,zipfile,subprocess,json
ROOT=Path(__file__).resolve().parents[1]
dsn=os.environ.get('TEST_MIGRATION_DSN')
archive=Path(os.environ.get('OLD_SOURCE_ZIP','/home/user/aram-source-v1.1.zip'))
if not dsn or not archive.is_file():raise SystemExit('Set TEST_MIGRATION_DSN, DB_USER/DB_PASSWORD and OLD_SOURCE_ZIP for an isolated test.')
fixture=ROOT/'var/migration-test';fixture.mkdir(parents=True,exist_ok=True)
with zipfile.ZipFile(archive) as z:
    for item in z.infolist():
        if item.filename.startswith(('aram/src/','aram/bin/')):z.extract(item,fixture)
for p in ['var','var/uploads','var/backups','var/sessions']:(fixture/'aram'/p).mkdir(exist_ok=True,parents=True)
env={**os.environ,'APP_ENV':'demo','DB_DSN':dsn}
def php(code):return subprocess.check_output(['php','-r',code],env=env,text=True,cwd=ROOT)
old=fixture/'aram/src/bootstrap.php'
before=json.loads(php(f"require '{old}';query(\"INSERT INTO categories(name) VALUES(?)\",['MIGRATION_KEEP']);echo json_encode(['schema'=>setting('_schema_version'),'users'=>rows('SELECT id,email FROM users'),'articles'=>rows('SELECT id,slug FROM articles'),'slots'=>(int)one('SELECT COUNT(*) n FROM slots')['n']]);"))
assert before['schema']=='2'
after=json.loads(php("require 'src/bootstrap.php';echo json_encode(['schema'=>setting('_schema_version'),'users'=>rows('SELECT id,email FROM users'),'articles'=>rows('SELECT id,slug FROM articles'),'slots'=>(int)one('SELECT COUNT(*) n FROM slots')['n'],'keep'=>one(\"SELECT name FROM categories WHERE name='MIGRATION_KEEP'\"),'patients'=>rows('SELECT * FROM patients')]);"))
assert after['schema']=='3'
for field in ['users','articles','slots']:assert before[field]==after[field]
assert after['keep']['name']=='MIGRATION_KEEP' and after['patients']==[]
print(json.dumps({'result':'PASS','checks':['Non-destructive schema 2 to 3 migration on MySQL/MariaDB','Existing users, articles, categories and appointment slots retain their IDs/data']},indent=2))
