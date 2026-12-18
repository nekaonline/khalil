<?php
declare(strict_types=1);
if(!in_array(getenv('APP_ENV'),['demo','test'],true))throw new RuntimeException('Test environment required');
require __DIR__.'/../src/bootstrap.php';require ROOT.'/src/secure-data.php';require ROOT.'/src/sms.php';
function check(bool $value,string $message): void {if(!$value)throw new RuntimeException($message);}
$payload=melipayamakPayload('fixture-user','fixture-secret','1234','09123456789',['123456','15;bad']);
check(array_keys($payload)===['username','password','bodyId','to','text'],'Official template request fields');check($payload['text']==='123456;15 bad','Variable delimiter escaping');
check(melipayamakReference('{"RetStatus":1,"Value":"123456789012"}')==='123456789012','Accepted reference');
foreach(['{"RetStatus":1,"Value":"-6"}','{"RetStatus":0,"Value":"1234567890"}','{"Value":"1"}','not-json'] as $bad)check(melipayamakReference($bad)===null,'Provider error incorrectly accepted');
$plain='PRIVATE_SENSITIVE_TEST';$a=seal($plain,'context-a');$b=seal($plain,'context-a');check($a!==$b,'Randomized encryption');check(unseal($a,'context-a')===$plain,'Round trip');
$denied=false;try{unseal($a,'context-b');}catch(RuntimeException $e){$denied=true;}check($denied,'AAD must reject cross-record context');
$raw=base64_decode(substr($a,3));$raw[strlen($raw)-1]=chr(ord($raw[strlen($raw)-1])^1);$denied=false;try{unseal('v1:'.base64_encode($raw),'context-a');}catch(RuntimeException $e){$denied=true;}check($denied,'Ciphertext modification must fail');
check(!str_contains($a,$plain),'Plaintext leakage');
echo json_encode(['result'=>'PASS','checks'=>['Official MeliPayamak pattern payload and delimiter escaping','Provider failures rejected rather than marked sent','AES-GCM randomized roundtrip','Wrong record context and ciphertext tamper rejection']],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
