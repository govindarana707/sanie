<?php declare(strict_types=1);
$jar=tempnam(sys_get_temp_dir(),'sanie-budget-write-');$log=tempnam(sys_get_temp_dir(),'sanie-budget-write-');$server=null;$checks=0;
function request(string $path,string $mode='website-budget-mutation',?array $body=null,string $origin='http://127.0.0.1:8096',bool $form=false):array {
 global $jar;$curl=curl_init('http://127.0.0.1:8096'.$path);
 curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>5,CURLOPT_COOKIEFILE=>$jar,CURLOPT_COOKIEJAR=>$jar,CURLOPT_HTTPHEADER=>['X-Fixture: '.$mode,'Origin: '.$origin,'Content-Type: '.($form?'application/x-www-form-urlencoded':'application/json')]]);
 if($body!==null)curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$form?http_build_query($body):json_encode($body)]);
 $raw=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);return [$status,$raw?:''];
}
function check(bool $value):void{global $checks;if(!$value)throw new RuntimeException('Budget HTTP write check '.($checks+1));$checks++;}
try {
 $probe=@fsockopen('127.0.0.1',8096,$errno,$message,0.2);if($probe){fclose($probe);throw new RuntimeException('Port busy');}
 $server=proc_open([PHP_BINARY,'-S','127.0.0.1:8096',__DIR__.'/fixture-router.php'],[0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,dirname(__DIR__,3));
 if(!is_resource($server))throw new RuntimeException('Fixture unavailable');
 for($i=0;$i<20;$i++){usleep(100000);if(request('/pilot/login')[0]===200)break;}
 $path='/sanie/backend/api/budgets/mutate';check(request($path,'website-budget-mutation-off',[])[0]===405);
 [$status,$html]=request('/pilot/login');preg_match('/name="csrf" value="([a-f0-9]+)"/',$html,$match);check(isset($match[1]));
 check(request($path,'website-budget-mutation',['csrf'=>$match[1]])[0]===400);
 check(request('/pilot/login','website-budget-mutation',['csrf'=>$match[1],'email'=>'fixture@example.test','password'=>'correct'],'http://127.0.0.1:8096',true)[0]===303);
 [$status,$html]=request('/sanie/frontend/index.html');check($status===200);preg_match('/"csrf":"([a-f0-9]+)"/',$html,$match);check(isset($match[1]));check(str_contains($html,'"budget_writes_enabled":true'));
 $in=['action'=>'create','id'=>'88888888-8888-4888-8888-888888888888','request_id'=>'99999999-9999-4999-8999-999999999999','data_generation'=>1,'name'=>'Synthetic budget','amount'=>'100.01','period'=>'monthly','start_date'=>'2028-02-01','end_date'=>'2028-02-29','alert_threshold'=>80,'category_id'=>null,'subcategory_id'=>null,'csrf'=>$match[1]];
 check(request($path,'website-budget-mutation',array_replace($in,['csrf'=>'bad']))[0]===419);
 check(request($path,'website-budget-mutation',$in,'http://foreign.test')[0]===419);
 check(request($path,'website-budget-mutation',array_replace($in,['amount'=>'100.001']))[0]===400);
 [$status,$raw]=request($path,'website-budget-mutation-unknown',$in);check($status===503);
 [$status,$raw]=request($path,'website-budget-mutation',$in);check($status===200&&json_decode($raw,true)['data']['replayed']);
 [$status,$raw]=request($path,'website-budget-mutation-overlap',array_replace($in,['id'=>'77777777-7777-4777-8777-777777777776','request_id'=>'99999999-9999-4999-8999-999999999996']));$body=json_decode($raw,true);check($status===409&&($body['code']??null)==='BUDGET_SCOPE_OVERLAP'&&($body['message']??null)==='A budget already exists for the selected category, subcategory, and date range.');
 [$status,$raw]=request($path,'website-budget-mutation',array_replace($in,['amount'=>'100.02']));$body=json_decode($raw,true);check($status===409&&($body['code']??null)==='IDEMPOTENCY_MISMATCH');
 $update=array_replace($in,['action'=>'update','expected_version'=>1,'request_id'=>'99999999-9999-4999-8999-999999999998']);check(request($path,'website-budget-mutation',$update)[0]===200);
 $archive=array_intersect_key($in,array_flip(['id','data_generation','csrf']))+['action'=>'archive','expected_version'=>1,'request_id'=>'99999999-9999-4999-8999-999999999997'];check(request($path,'website-budget-mutation',$archive)[0]===200);
 check(request($path,'website-budget-mutation',array_replace($archive,['id'=>'77777777-7777-4777-8777-777777777777']))[0]===404);
 check(request('/sanie/backend/api/accounts','website-budget-mutation',[])[0]===405);
 check(request($path.'?unexpected=1','website-budget-mutation',$in)[0]===400);
 echo "$checks isolated HTTP Budget gate, CSRF/Origin, validation, create/update/archive, owner and unknown replay checks PASS; synthetic only.\n";
} finally {if(is_resource($server)){proc_terminate($server);proc_close($server);}foreach([$jar,$log] as $file)if(is_file($file))unlink($file);}
