<?php declare(strict_types=1);
// Isolated PHP fixture server; no browser or hosted calls.
$jar=tempnam(sys_get_temp_dir(),'sanie-create-');$log=tempnam(sys_get_temp_dir(),'sanie-create-');$server=null;$checks=0;
function requestCreation(string $path,?array $body=null,string $origin='http://127.0.0.1:8098',bool $form=false):array{
 global $jar;$c=curl_init('http://127.0.0.1:8098'.$path);
 curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>30,CURLOPT_COOKIEFILE=>$jar,CURLOPT_COOKIEJAR=>$jar,CURLOPT_HTTPHEADER=>['X-Fixture: website-transaction-mutation-create-only','Origin: '.$origin,'Content-Type: '.($form?'application/x-www-form-urlencoded':'application/json')]]);
 if($body!==null)curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$form?http_build_query($body):json_encode($body)]);
 $raw=curl_exec($c);$status=curl_getinfo($c,CURLINFO_RESPONSE_CODE);curl_close($c);return [$status,$raw?:''];
}
function verifyCreation(bool $ok):void{global $checks;if(!$ok)throw new RuntimeException('Creation HTTP assertion '.($checks+1));++$checks;}
try{
 $probe=@fsockopen('127.0.0.1',8098,$errno,$error,0.2);if($probe){fclose($probe);throw new RuntimeException('Fixture port busy');}
 $server=proc_open([PHP_BINARY,'-S','127.0.0.1:8098',__DIR__.'/fixture-router.php'],[0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,dirname(__DIR__,3));
 if(!is_resource($server))throw new RuntimeException('Fixture server unavailable');
 for($i=0;$i<30;$i++){usleep(100000);if(requestCreation('/pilot/login')[0]===200)break;}
 verifyCreation(requestCreation('/sanie/backend/api/transactions/query')[0]===401);
 [$status,$html]=requestCreation('/pilot/login');preg_match('/name="csrf" value="([a-f0-9]+)"/',$html,$match);
 verifyCreation(requestCreation('/pilot/login',['csrf'=>$match[1],'email'=>'fixture@example.test','password'=>'correct'],'http://127.0.0.1:8098',true)[0]===303);
 [$status,$html]=requestCreation('/sanie/frontend/index.html');preg_match('/"csrf":"([a-f0-9]+)"/',$html,$match);
 verifyCreation(str_contains($html,'"transaction_capabilities":{"create":true,"transfer":false,"update":false,"delete":false}'));
 $path='/sanie/backend/api/transactions/mutate';$income=['action'=>'create','id'=>'88888888-8888-4888-8888-000000000201','request_id'=>'88888888-8888-4888-8888-000000000211','data_generation'=>1,'type'=>'income','account_id'=>'22222222-2222-4222-8222-000000000001','category_id'=>'33333333-3333-4333-8333-000000000002','subcategory_id'=>null,'payment_method'=>'cash','amount'=>'25.00','date'=>(new DateTimeImmutable('now',new DateTimeZone('Asia/Kathmandu')))->format('Y-m-d'),'description'=>'Synthetic web income','csrf'=>$match[1]];
 verifyCreation(requestCreation($path,array_replace($income,['csrf'=>'invalid']))[0]===419);
 verifyCreation(requestCreation($path,$income,'http://foreign.test')[0]===419);
 verifyCreation(requestCreation($path,array_replace($income,['amount'=>'0.001']))[0]===400);
 verifyCreation(requestCreation($path,array_replace($income,['account_id'=>'99999999-9999-4999-8999-999999999999']))[0]===403);
 verifyCreation(requestCreation($path,$income)[0]===200);
 [$status,$raw]=requestCreation($path,$income);verifyCreation($status===200&&json_decode($raw,true)['data']['replayed']===true);
 verifyCreation(requestCreation($path,array_replace($income,['amount'=>'26.00']))[0]===409);
 $expense=array_replace($income,['id'=>'88888888-8888-4888-8888-000000000202','request_id'=>'88888888-8888-4888-8888-000000000212','type'=>'expense','category_id'=>'33333333-3333-4333-8333-000000000001','amount'=>'10.01','description'=>'Synthetic web expense']);
 verifyCreation(requestCreation($path,$expense)[0]===200);
 [$status,$raw]=requestCreation('/sanie/backend/api/transactions/query');$data=json_decode($raw,true)['data'];
 verifyCreation($status===200&&$data['summary']['transaction_count']===2&&$data['summary']['total_income']==='25.00'&&$data['summary']['total_expense']==='10.01'&&$data['summary']['net_cash_flow']==='14.99');
 verifyCreation($data['options']['accounts'][0]['balance']==='114.99');
 [$status,$raw]=requestCreation('/sanie/backend/api/dashboard?start_date='.substr($income['date'],0,7).'-01&end_date='.$income['date']);$dashboard=json_decode($raw,true)['data']??[];
 verifyCreation($status===200&&$dashboard['statistics']['total_income']==='25.00'&&$dashboard['statistics']['total_expense']==='10.01'&&$dashboard['total_balance']==='214.99');
 [$status,$raw]=requestCreation('/sanie/backend/api/transactions/report.pdf',['period'=>'overall','csrf'=>$match[1]]);verifyCreation($status===200&&str_starts_with($raw,'%PDF-'));
 verifyCreation(requestCreation($path,['action'=>'delete','id'=>$income['id'],'request_id'=>$income['request_id'],'data_generation'=>1,'expected_version'=>1,'csrf'=>$match[1]])[0]===405);
 [$status,$raw]=requestCreation('/sanie/backend/api/transactions/recovery');verifyCreation($status===200&&json_decode($raw,true)['data']['pending']===false);
 echo "$checks PASS create-only capability, auth, CSRF/origin, validation, ownership, income/expense, replay, history, balances, dashboard and PDF report checks; synthetic only.\n";
}finally{
 if(is_resource($server)){proc_terminate($server);proc_close($server);}
 foreach([$jar,$log] as $file)if(is_file($file))unlink($file);
}
