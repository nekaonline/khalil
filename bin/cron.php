<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
try {
require __DIR__.'/../src/bootstrap.php';
require ROOT.'/src/secure-data.php';
require ROOT.'/src/sms.php';
$lock=fopen(ROOT.'/var/cron.lock','c');
if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit;
try {
 expireHolds();
 smsSweep();
 query('DELETE FROM rate_limits WHERE reset_at<?',[time()-86400]);
 $stamp=ROOT.'/var/last-backup-date';
 if(setting('auto_backup')==='1'&&(!is_file($stamp)||trim(file_get_contents($stamp))!==date('Y-m-d'))) {
  $file=backupCreate();file_put_contents($stamp,date('Y-m-d'),LOCK_EX);
  echo 'Created '.$file.PHP_EOL;
  $files=glob(ROOT.'/var/backups/aram-*.json');rsort($files);
  foreach(array_slice($files,30) as $old) if(filemtime($old)<time()-7*86400)unlink($old);
 }
 echo 'Expired holds and rate limits cleaned at '.date('c').PHP_EOL;
} finally {flock($lock,LOCK_UN);fclose($lock);}

} catch(Throwable $error) {
 fwrite(STDERR, 'Aram failed: '.$error->getMessage().PHP_EOL);
 exit(1);
}
