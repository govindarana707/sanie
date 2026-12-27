<?php declare(strict_types=1);
// Authenticated synthetic profile bootstrap; no browser or hosted calls.
$jar=tempnam(sys_get_temp_dir(),'sanie-identity-');$log=tempnam(sys_get_temp_dir(),'sanie-identity-');$server=null;
function identityRequest(string $path,?array $body=null):array{
 global $jar;$c=curl_init('http://127.0.0.1:8098'.$path);
 curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_COOKIEFILE=>$jar,CURLOPT_COOKIEJAR=>$jar,CURLOPT_HTTPHEADER=>['X-Fixture: website-profile-mutation','Origin: http://127.0.0.1:8098']]);
 if($body!==null)curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($body)]);
 $html=curl_exec($c);$status=curl_getinfo($c,CURLINFO_RESPONSE_CODE);curl_close($c);return[$status,$html?:''];
}
try{
 $probe=@fsockopen('127.0.0.1',8098,$errno,$error,0.2);if($probe){fclose($probe);throw new RuntimeException('Fixture port busy');}
 $server=proc_open([PHP_BINARY,'-S','127.0.0.1:8098',__DIR__.'/fixture-router.php'],[0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,dirname(__DIR__,3));
 if(!is_resource($server))throw new RuntimeException('Fixture unavailable');
 for($i=0;$i<30;$i++){usleep(100000);if(identityRequest('/pilot/login')[0]===200)break;}
 [$status,$html]=identityRequest('/pilot/login');preg_match('/name="csrf" value="([a-f0-9]+)"/',$html,$match);
 if(identityRequest('/pilot/login',['csrf'=>$match[1],'email'=>'fixture@example.test','password'=>'correct'])[0]!==303)throw new RuntimeException('Fixture sign-in failed');
 [$status,$html]=identityRequest('/sanie/frontend/index.html');preg_match('/window.SANIE_LOCAL_PROVIDER=(.*?);<\/script>/',$html,$match);$bootstrap=json_decode($match[1]??'',true);
 if($status!==200||($bootstrap['first_name']??null)!=='Synthetic'||($bootstrap['full_name']??null)!=='Synthetic <profile>'||($bootstrap['debug']??null)!==false)throw new RuntimeException('Profile identity not wired into authenticated bootstrap');
 if(!preg_match('#assets/js/dashboard\.js\?v=[a-f0-9]{64}#',$html))throw new RuntimeException('Greeting asset is not content-versioned');
 echo "PASS authenticated profile-to-bootstrap names, escaped profile text, debug disabled and content-versioned greeting asset.\n";
}finally{
 if(is_resource($server)){proc_terminate($server);proc_close($server);}
 foreach([$jar,$log] as $file)if(is_file($file))unlink($file);
}
