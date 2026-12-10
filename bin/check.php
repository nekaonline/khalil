<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/../src/config.php';
echo 'Aram preflight (does NOT initialize or change the database)'.PHP_EOL;
echo 'PHP '.PHP_VERSION.PHP_EOL;
try {
 validateConfiguration();
 echo 'Configuration, PHP extensions and private storage: OK'.PHP_EOL;
 echo 'Mode: '.(demo()?'DEMO/TEST':'PRODUCTION').PHP_EOL;
 echo 'Available PDO drivers: '.implode(', ',PDO::getAvailableDrivers()).PHP_EOL;
 echo 'Database credentials are deliberately not printed.'.PHP_EOL;
 exit(0);
} catch(Throwable $e) {
 fwrite(STDERR,'FAILED: '.$e->getMessage().PHP_EOL);
 exit(1);
}
