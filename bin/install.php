<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
try {
require __DIR__.'/../src/bootstrap.php';
echo 'Aram schema initialized. Driver: '.db()->getAttribute(PDO::ATTR_DRIVER_NAME).PHP_EOL;
echo 'Environment: '.(demo()?'DEMO - no real payment':'PRODUCTION').PHP_EOL;

} catch(Throwable $error) {
 fwrite(STDERR, 'Aram failed: '.$error->getMessage().PHP_EOL);
 exit(1);
}
