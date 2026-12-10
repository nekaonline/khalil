<?php
declare(strict_types=1);
function medicalKey(): string {
 $hex=envv('APP_KEY');
 if(preg_match('/^[a-fA-F0-9]{64}$/D',$hex)){$key=hex2bin($hex);$stamp=ROOT.'/var/encryption-key.fingerprint';$digest=hash('sha256',$key);if(is_file($stamp)&&!hash_equals(trim(file_get_contents($stamp)),$digest))throw new RuntimeException('ARAM_KEY: encryption key differs from the existing private storage key; restore the original key.');if(!is_file($stamp)){if(file_put_contents($stamp,$digest,LOCK_EX)!==strlen($digest))throw new RuntimeException('Cannot store key fingerprint');chmod($stamp,0600);}return $key;}
 if(demo())return hash('sha256','aram-local-demo-key-not-for-production',true);
 throw new RuntimeException('ARAM_KEY: configure a random 64-character hex APP_KEY before using clinical records, SMS or OTP.');
}
function seal(string $plain,string $context): string {
 $iv=random_bytes(12);$tag='';$cipher=openssl_encrypt($plain,'aes-256-gcm',medicalKey(),OPENSSL_RAW_DATA,$iv,$tag,$context,16);
 if($cipher===false)throw new RuntimeException('Encryption failed');return 'v1:'.base64_encode($iv.$tag.$cipher);
}
function unseal(string $sealed,string $context): string {
 if(!str_starts_with($sealed,'v1:'))throw new RuntimeException('Invalid encrypted record');$raw=base64_decode(substr($sealed,3),true);
 if($raw===false||strlen($raw)<28)throw new RuntimeException('Corrupt encrypted record');$plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',medicalKey(),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),$context);
 if($plain===false)throw new RuntimeException('Record authentication failed');return $plain;
}
function sealJson(array $value,string $context): string {return seal(json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$context);}
function openJson(string $value,string $context): array {return json_decode(unseal($value,$context),true,64,JSON_THROW_ON_ERROR);}
function clinicalText($value,int $max=20000): string {if(!is_scalar($value)&&$value!==null)fail('مقدار متنی معتبر نیست.');$text=trim((string)$value);if(mb_strlen($text)>$max)fail('متن بیش از حد مجاز است.');return $text;}
function saveVersion(int $patient,string $entity,int $id,int $version,array $snapshot): void {
 query('INSERT INTO record_versions(patient_id,entity,entity_id,version,payload,actor_id,created_at) VALUES(?,?,?,?,?,?,?)',[$patient,$entity,$id,$version,sealJson($snapshot,'version:'.$patient.':'.$entity.':'.$id.':'.$version),currentId(),time()]);
}
