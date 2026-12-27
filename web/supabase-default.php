<?php declare(strict_types=1);
// Localhost default: never include the legacy application/database bootstrap.
if (($_SERVER['HTTP_HOST']??'')!=='localhost' || !in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)) {
    http_response_code(404); exit('Not found');
}
ini_set('display_errors','0');
header('Cache-Control: no-store, private');
$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH);
if(in_array($path,['/sanie/','/sanie/index.html','/sanie/index.php'],true)) {
    if(!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)){http_response_code(405);exit;}
    header('Content-Type: text/html; charset=utf-8');
    // Retire only SanIE's frontend worker/cache. Never delete offline financial data.
    echo '<!doctype html><title>SanIE</title><p>Opening SanIE…</p><script>(async()=>{try{if("serviceWorker" in navigator){for(const r of await navigator.serviceWorker.getRegistrations())if(r.scope===location.origin+"/sanie/frontend/")await r.unregister();}if("caches" in window){for(const k of await caches.keys())if(k.startsWith("sanie-"))await caches.delete(k);}}finally{location.replace("/sanie/frontend/index.html"+location.hash);}})();</script><noscript>Enable JavaScript to open SanIE.</noscript>';
    exit;
}
try {
    // This entrypoint is loopback-only. Reuse the existing hosted project
    // config shared with password recovery; never load a service-role key.
    $file=dirname(__DIR__).'/supabase/.temp/phase3h/local-config.json';
    $data=json_decode((string)file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
    if(!is_array($data)||($data['SUPABASE_URL']??null)!=='https://jlimdkngjcbsxvqcgrah.supabase.co'||!is_string($data['SUPABASE_PUBLISHABLE_KEY']??null))throw new RuntimeException();
    $sanieDefaultEntry=['origin'=>'http://localhost','url'=>$data['SUPABASE_URL'],'key'=>$data['SUPABASE_PUBLISHABLE_KEY']];
    define('SANIE_DEFAULT_SUPABASE_ENTRY',true);
    require __DIR__.'/supabase-pilot/website-router.php';
} catch(Throwable $e) {
    http_response_code(503);header('Content-Type: application/json');echo '{"success":false,"message":"Supabase unavailable. No MySQL fallback."}';
} finally {unset($sanieDefaultEntry,$data);}
