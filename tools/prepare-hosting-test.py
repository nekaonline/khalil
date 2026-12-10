#!/usr/bin/env python3
"""Prepare an ISOLATED Debian Apache/PHP test fixture. Does not create/drop a database.
Requires an EMPTY MySQL database and TEST_DB_PASSWORD; only writes under var/apache-test.
Never point this at production. Tests include a database restore and password change.
"""
from pathlib import Path
import os, shutil, subprocess
ROOT=Path(__file__).resolve().parents[1]
DEST=ROOT/'var/apache-test'
password=os.environ.get('TEST_DB_PASSWORD')
if not password:
    raise SystemExit('Set TEST_DB_PASSWORD for a dedicated EMPTY test database first.')
for folder in ['src','bin']:
    shutil.copytree(ROOT/folder,DEST/'aram'/folder,dirs_exist_ok=True)
shutil.copytree(ROOT/'public',DEST/'public_html',dirs_exist_ok=True)
(DEST/'aram/var').mkdir(parents=True,exist_ok=True)
(DEST/'aram/.htaccess').write_text('Require all denied\n')
config={
    'APP_ENV':'production',
    'APP_URL':'https://localhost:8443',
    'DB_DSN':os.environ.get('TEST_DB_DSN','mysql:host=127.0.0.1;dbname=aram_host_test;charset=utf8mb4'),
    'DB_USER':os.environ.get('TEST_DB_USER','aram'),
    'DB_PASSWORD':password,
    'ADMIN_EMAIL':'hosting-test@example.com',
    'ADMIN_PASSWORD':'HostingTest!2026_Secure',
    'ZARINPAL_MERCHANT_ID':'',
}
def literal(text): return "'"+text.replace('\\','\\\\').replace("'","\\'")+"'"
(DEST/'aram/config.local.php').write_text('<?php\nreturn [\n'+''.join(' '+literal(k)+'=>'+literal(v)+',\n' for k,v in config.items())+'];\n')
os.chmod(DEST/'aram/config.local.php',0o600)
if not (DEST/'tls.key').exists():
    subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-keyout',str(DEST/'tls.key'),'-out',str(DEST/'tls.crt'),'-days','2','-subj','/CN=localhost','-addext','subjectAltName=DNS:localhost,IP:127.0.0.1'],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
module_dir=Path('/usr/lib/apache2/modules')
modules=['mpm_prefork','authz_core','authz_host','dir','mime','rewrite','env','headers','ssl','socache_shmcb']
php_module=module_dir/'libphp8.4.so'
if not php_module.exists(): raise SystemExit('Install Debian apache2 + libapache2-mod-php8.4, or adapt this fixture for your test machine.')
import pwd,grp
user=pwd.getpwuid(os.getuid()).pw_name
group=grp.getgrgid(os.getgid()).gr_name
settings=f'''ServerRoot /etc/apache2
ServerName localhost
PidFile {DEST}/apache.pid
Listen 127.0.0.1:8443
'''+''.join(f'LoadModule {m}_module {module_dir}/mod_{m}.so\n' for m in modules)+f'''LoadModule php_module {php_module}
User {user}
Group {group}
ErrorLog {DEST}/apache-error.log
LogLevel warn
TypesConfig /etc/mime.types
DocumentRoot {DEST}/public_html
SSLEngine on
SSLCertificateFile {DEST}/tls.crt
SSLCertificateKeyFile {DEST}/tls.key
SSLSessionCache none
<FilesMatch "\\.php$">
 SetHandler application/x-httpd-php
</FilesMatch>
<Directory {DEST}/public_html>
 Options FollowSymLinks
 AllowOverride All
 Require all granted
 php_admin_flag opcache.enable Off
 php_admin_value upload_max_filesize 50M
 php_admin_value post_max_size 55M
</Directory>
'''
(DEST/'httpd.conf').write_text(settings)
print('Prepared a private Apache/HTTPS fixture; no database was created, dropped or cleared.')
print('The configured test database MUST be empty before the first run.')
print('Start: /usr/sbin/apache2 -f '+str(DEST/'httpd.conf')+' -DFOREGROUND')
print('Then: node tests/directadmin.cjs')
