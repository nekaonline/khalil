<?php
declare(strict_types=1);
header('X-Content-Type-Options: nosniff');header('Referrer-Policy: strict-origin-when-cross-origin');header('X-Frame-Options: DENY');header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; font-src 'self'; media-src 'self' https:; connect-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self' https://payment.zarinpal.com");
function startupFailure(Throwable $error): never {
 $reference=bin2hex(random_bytes(6));
 error_log('[ARAM '.$reference.'] '.$error->getMessage());
 http_response_code(503);header('Cache-Control: no-store');header('Retry-After: 300');
 if(parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)==='/api') {
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode(['error'=>'پیکربندی یا اتصال سایت کامل نیست؛ گزارش خطای هاست را بررسی کنید.','reference'=>$reference],JSON_UNESCAPED_UNICODE);
 } else {
  header('Content-Type: text/html; charset=utf-8');
  echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>بررسی راه‌اندازی آرام</title><body style="background:#faf9f5;color:#294d39;font-family:Tahoma,sans-serif;line-height:2;padding:8vw"><main style="max-width:650px;margin:auto;padding:30px;background:white;border-radius:18px;border:1px solid #e0e6db"><h1 style="font-size:23px">راه‌اندازی سایت هنوز کامل نیست.</h1><p>فایل خصوصی config.local.php، اتصال دیتابیس، نسخه و افزونه‌های PHP و دسترسی پوشه var را مطابق راهنمای نصب بررسی کنید.</p><p>جزئیات فنی فقط در گزارش خطای هاست ثبت شده است؛ رمزها را در صفحه عمومی منتشر نکنید.</p><p>کد پیگیری: <bdi>'.$reference.'</bdi></p></main></body></html>';
 }
 exit;
}
try {
 $bootstrap=null;
 foreach([__DIR__.'/../src/bootstrap.php',__DIR__.'/../aram/src/bootstrap.php'] as $candidate) {
  if(is_file($candidate)){$bootstrap=$candidate;break;}
 }
 if($bootstrap===null)throw new RuntimeException('ARAM_PATH: private aram/src/bootstrap.php was not found beside public_html.');
 require_once $bootstrap;
} catch(Throwable $error) {startupFailure($error);}
set_exception_handler('startupFailure');
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(preg_match('~^/assets/[a-zA-Z0-9_./%\[\]-]+$~',$path)) {$real=realpath(__DIR__.urldecode($path));if($real&&str_starts_with($real,__DIR__.'/assets/')&&is_file($real)) {if(PHP_SAPI==='cli-server')return false;$mime=(new finfo(FILEINFO_MIME_TYPE))->file($real);$ext=pathinfo($real,PATHINFO_EXTENSION);header('Content-Type: '.(['css'=>'text/css','js'=>'application/javascript','woff2'=>'font/woff2'][$ext]??$mime));readfile($real);exit;}}
if(preg_match('~^/media/([a-f0-9]{40}\.(jpg|png|webp|gif|mp4|webm|mp3|ogg|wav|m4a|pdf|txt))$~',$path,$m)) {
 $file=ROOT.'/var/uploads/'.$m[1];if(!is_file($file)){http_response_code(404);exit;}$size=filesize($file);$mime=(new finfo(FILEINFO_MIME_TYPE))->file($file);header('Content-Type: '.$mime);header('Accept-Ranges: bytes');header('Cache-Control: public,max-age=86400');$start=0;$end=$size-1;
 if(isset($_SERVER['HTTP_RANGE'])){if(!preg_match('/^bytes=(\d*)-(\d*)$/',$_SERVER['HTTP_RANGE'],$r)){http_response_code(416);exit;}if($r[1]==='')$start=max(0,$size-(int)$r[2]);else{$start=(int)$r[1];if($r[2]!=='')$end=min($end,(int)$r[2]);}if($start>$end||$start>=$size){http_response_code(416);header('Content-Range: bytes */'.$size);exit;}http_response_code(206);header("Content-Range: bytes $start-$end/$size");}
 header('Content-Length: '.($end-$start+1));$fp=fopen($file,'rb');fseek($fp,$start);$remaining=$end-$start+1;while($remaining>0&&!feof($fp)){$buf=fread($fp,min(65536,$remaining));echo $buf;$remaining-=strlen($buf);}fclose($fp);exit;
}
if($path==='/robots.txt'){header('Content-Type: text/plain');echo 'User-agent: *'."\n".(setting('robots_index')==='1'?'Allow: /':'Disallow: /')."\nDisallow: /api\nDisallow: /admin\n";if(envv('APP_URL'))echo 'Sitemap: '.envv('APP_URL').'/sitemap.xml';exit;}
if($path==='/sitemap.xml'){header('Content-Type: application/xml; charset=utf-8');$base=rtrim(envv('APP_URL','http://localhost:8000'),'/');echo '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>'.htmlspecialchars($base).'/</loc></url>';foreach(rows("SELECT id FROM articles WHERE status='published'") as $a)echo '<url><loc>'.htmlspecialchars($base).'/?article='.$a['id'].'</loc></url>';echo '</urlset>';exit;}
ini_set('session.use_strict_mode','1');session_name('aram_session');session_save_path(ROOT.'/var/sessions');session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>!demo(),'httponly'=>true,'samesite'=>'Lax']);if(!session_start())throw new RuntimeException('ARAM_SESSION: cannot start the private session.');
if(empty($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(32));
if(isset($_SESSION['user'])) {$current=one('SELECT id,name,email,role,active,password FROM users WHERE id=?',[$_SESSION['user']['id']]);if(!$current||!$current['active']||!hash_equals($_SESSION['auth_epoch']??'',setting('_auth_epoch'))||!hash_equals($_SESSION['auth_stamp']??'',hash('sha256',$current['password'])))unset($_SESSION['user'],$_SESSION['auth_stamp']);else{unset($current['active'],$current['password']);$_SESSION['user']=$current;}}
if($path==='/api'){header('Cache-Control: no-store');require ROOT.'/src/api.php';exit;}
if(!in_array($path,['/','/admin','/booking','/portal'])){http_response_code(404);echo 'صفحه یافت نشد. <a href="/">بازگشت به آرام</a>';exit;}
header('Cache-Control: no-store');
$title=setting('site_title');$desc=setting('seo_description');if(isset($_GET['article'])){$a=one("SELECT title,seo_title,seo_description,excerpt FROM articles WHERE id=? AND status='published'",[(int)$_GET['article']]);if($a){$title=($a['seo_title']?:$a['title']).' | آرام';$desc=$a['seo_description']?:$a['excerpt'];}}
function e($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
?><!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#456853"><meta name="description" content="<?=e($desc)?>"><meta name="robots" content="<?=setting('robots_index')==='1'&&$path==='/'&&!isset($_GET['receipt'])?'index,follow':'noindex,nofollow'?>"><meta property="og:title" content="<?=e($title)?>"><meta property="og:description" content="<?=e($desc)?>"><meta name="csrf-token" content="<?=e($_SESSION['csrf'])?>"><title><?=e($title)?></title><link rel="icon" href="/assets/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/assets/bootstrap.rtl.min.css"><link rel="stylesheet" href="/assets/bootstrap-icons.css"><link rel="stylesheet" href="/assets/style.css?v=<?=e(ARAM_VERSION)?>"><script src="/assets/bootstrap.bundle.min.js" defer></script><script src="/assets/app.js?v=<?=e(ARAM_VERSION)?>" defer></script><script src="/assets/clinic.js?v=<?=e(ARAM_VERSION)?>" defer></script><script src="/assets/institution.js?v=<?=e(ARAM_VERSION)?>" defer></script></head>
<body><div id="app"><div class="initial-load"><span class="brand-icon">آ</span><p>کمی مکث، برای حال بهتر…</p><div class="spinner-border spinner-border-sm" role="status"><span class="visually-hidden">در حال بارگذاری</span></div></div></div><div id="toast-area" aria-live="polite"></div><div class="modal fade" id="mainModal" tabindex="-1" aria-labelledby="modalTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content"><div class="modal-header"><h5 class="modal-title" id="modalTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button></div><div class="modal-body" id="modalBody"></div></div></div></div><noscript>برای استفاده از رزرو آنلاین، جاوااسکریپت را فعال کنید.</noscript></body></html>
