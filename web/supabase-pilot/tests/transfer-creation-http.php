<?php declare(strict_types=1);
// Focused HTTP fixture only. No hosted financial writes or browser checks.
$jar=tempnam(sys_get_temp_dir(),'sanie-transfer-');$log=tempnam(sys_get_temp_dir(),'sanie-transfer-');$server=null;$checks=0;
function transferRequest(string $path,?array $body=null,bool $form=false):array{
 global $jar;$c=curl_init('http://127.0.0.1:8098'.$path);
 curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_COOKIEFILE=>$jar,CURLOPT_COOKIEJAR=>$jar,CURLOPT_HTTPHEADER=>['X-Fixture: website-transaction-mutation','Origin: http://127.0.0.1:8098','Content-Type: '.($form?'application/x-www-form-urlencoded':'application/json')]]);
 if($body!==null)curl_setopt_array($c,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$form?http_build_query($body):json_encode($body)]);
 $raw=curl_exec($c);$status=curl_getinfo($c,CURLINFO_RESPONSE_CODE);curl_close($c);return [$status,$raw?:''];
}
function transferCheck(bool $ok):void{global $checks;if(!$ok)throw new RuntimeException('Transfer HTTP check '.($checks+1));++$checks;}
try{
 $probe=@fsockopen('127.0.0.1',8098,$errno,$error,0.2);if($probe){fclose($probe);throw new RuntimeException('Fixture port busy');}
 $server=proc_open([PHP_BINARY,'-S','127.0.0.1:8098',__DIR__.'/fixture-router.php'],[0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,dirname(__DIR__,3));
 if(!is_resource($server))throw new RuntimeException('Fixture unavailable');
 for($i=0;$i<30;$i++){usleep(100000);if(transferRequest('/pilot/login')[0]===200)break;}
 [$status,$html]=transferRequest('/pilot/login');preg_match('/name="csrf" value="([a-f0-9]+)"/',$html,$match);
 transferCheck(transferRequest('/pilot/login',['csrf'=>$match[1],'email'=>'fixture@example.test','password'=>'correct'],true)[0]===303);
 [$status,$html]=transferRequest('/sanie/frontend/index.html');preg_match('/"csrf":"([a-f0-9]+)"/',$html,$match);transferCheck($status===200&&str_contains($html,'"transfer":true'));
 $path='/sanie/backend/api/transactions/mutate';$source='22222222-2222-4222-8222-000000000001';$destination='22222222-2222-4222-8222-000000000002';
 $input=['action'=>'transfer','id'=>'88888888-8888-4888-8888-000000000301','request_id'=>'88888888-8888-4888-8888-000000000311','data_generation'=>1,'from_account_id'=>$source,'to_account_id'=>$destination,'amount'=>'25.01','fee'=>'0.00','fee_category_id'=>null,'date'=>(new DateTimeImmutable('now',new DateTimeZone('Asia/Kathmandu')))->format('Y-m-d'),'description'=>'Synthetic web transfer','csrf'=>$match[1]];
 [$status,$raw]=transferRequest($path,$input);transferCheck($status===200&&json_decode($raw,true)['data']['id']===$input['id']);
 [$status,$raw]=transferRequest($path,$input);transferCheck($status===200&&json_decode($raw,true)['data']['replayed']===true);
 transferCheck(transferRequest($path,array_replace($input,['amount'=>'26.01']))[0]===409);
 [$status,$raw]=transferRequest('/sanie/backend/api/transactions/query');$data=json_decode($raw,true)['data'];$accounts=array_column($data['options']['accounts'],null,'id');
 transferCheck($status===200&&$accounts[$source]['balance']==='74.99'&&$accounts[$destination]['balance']==='125.01');
 transferCheck(count($data['transactions'])===1&&$data['transactions'][0]['type']==='transfer');
 transferCheck($data['summary']['total_income']==='0.00'&&$data['summary']['total_expense']==='0.00'&&$data['summary']['net_cash_flow']==='0.00');
 [$status,$raw]=transferRequest('/sanie/backend/api/dashboard?start_date='.substr($input['date'],0,7).'-01&end_date='.$input['date']);$data=json_decode($raw,true)['data']??[];
 transferCheck($status===200&&$data['total_balance']==='200.00'&&$data['statistics']['total_income']==='0.00'&&$data['statistics']['total_expense']==='0.00');
 echo "$checks PASS transfer HTTP creation/replay, both account balances, single history record and exclusion from income/expense/dashboard flow totals.\n";
}finally{
 if(is_resource($server)){proc_terminate($server);proc_close($server);}
 foreach([$jar,$log] as $file)if(is_file($file))unlink($file);
}
