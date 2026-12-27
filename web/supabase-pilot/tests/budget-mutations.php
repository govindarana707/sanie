<?php declare(strict_types=1);
require dirname(__DIR__).'/src/Foundation.php';
use SanIE\Pilot\{BudgetMutations as B,BudgetMutationTransport,Failure,Config,HttpTransport,Sessions};
$user='11111111-1111-4111-8111-111111111111';$id='88888888-8888-4888-8888-888888888888';
$_SESSION=['auth'=>['id'=>$user,'access'=>'synthetic'],'csrf'=>str_repeat('a',64)];
$input=['action'=>'create','id'=>$id,'request_id'=>'99999999-9999-4999-8999-999999999999','data_generation'=>1,'name'=>' Fixture ','amount'=>'9999999999999.99','period'=>'monthly','start_date'=>'2028-02-01','end_date'=>'2028-02-29','alert_threshold'=>80,'category_id'=>null,'subcategory_id'=>null];
$count=0;function check(bool $v):void{global $count;if(!$v)throw new RuntimeException('Budget check '.($count+1));$count++;}
function denied(callable $f,int $status):void{try{$f();throw new RuntimeException('Expected denial');}catch(Failure $e){check($e->status===$status);}}
$fake=new class($user) implements BudgetMutationTransport {
 public array $receipts=[];public int $writes=0;public bool $foreign=false,$lose=false;
 public function __construct(private string $user){}
 public function request(string $method,string $path,?array $body=null,?string $token=null):array{return [['id'=>'88888888-8888-4888-8888-888888888888','user_id'=>$this->foreign?'22222222-2222-4222-8222-222222222222':$this->user]];}
 public function budgetRpc(string $rpc,array $arguments,string $token):array{
  B::validateRpc($rpc,$arguments);$key=$arguments['p_request'];$saved=$this->receipts[$key]??null;
  if($saved&&$saved!==[$rpc,$arguments])throw new Failure(409,'IDEMPOTENCY_MISMATCH');
  if(!$saved){$this->receipts[$key]=[$rpc,$arguments];$this->writes++;}
  if($this->lose){$this->lose=false;throw new Failure(503,'UNKNOWN_OUTCOME');}
  return ['budget'=>['id'=>$arguments['p_id'],'user_id'=>$this->user,'version'=>2],'replayed'=>$saved!==null];
 }
};
putenv('SANIE_BUDGET_WRITES=0');denied(fn()=>B::change($fake,$user,$input),405);check($fake->writes===0);
putenv('SANIE_BUDGET_WRITES=1');$valid=B::input($input);check($valid['amount']==='9999999999999.99');check($valid['name']==='Fixture');
check(B::input(array_replace($input,['amount'=>'0.00']))['amount']==='0.00');
foreach([['amount'=>1.01],['amount'=>'-1.00'],['amount'=>'1.001'],['amount'=>'1e3'],['end_date'=>'2028-02-30'],['end_date'=>'2028-01-31'],['period'=>'quarterly'],['alert_threshold'=>101],['subcategory_id'=>$id],['id'=>'1'],['data_generation'=>0],['unexpected'=>true]] as $patch)denied(fn()=>B::input(array_replace($input,$patch)),400);
denied(fn()=>B::change($fake,'22222222-2222-4222-8222-222222222222',$input),401);
denied(fn()=>Sessions::csrf('bad','http://localhost','http://localhost'),419);
denied(fn()=>Sessions::csrf(str_repeat('a',64),'http://foreign.test','http://localhost'),419);
$fake->lose=true;denied(fn()=>B::change($fake,$user,$input),503);check($fake->writes===1);
$result=B::change($fake,$user,$input);check($result['replayed']&&$fake->writes===1);
denied(fn()=>B::change($fake,$user,array_replace($input,['amount'=>'5.00'])),409);
$update=array_replace($input,['action'=>'update','expected_version'=>2,'request_id'=>'99999999-9999-4999-8999-999999999998']);
$fake->foreign=true;denied(fn()=>B::change($fake,$user,$update),404);$fake->foreign=false;
check(B::change($fake,$user,$update)['id']===$id);
$archive=['action'=>'archive','id'=>$id,'request_id'=>'99999999-9999-4999-8999-999999999997','data_generation'=>1,'expected_version'=>2];check(B::change($fake,$user,$archive)['id']===$id);check(B::change($fake,$user,$archive)['replayed']);
$real=new HttpTransport(new Config('http://localhost','https://jlimdkngjcbsxvqcgrah.supabase.co','sb_publishable_fixture'));
denied(fn()=>$real->request('POST','/rest/v1/rpc/create_budget',B::arguments($input),'synthetic'),405);
check(B::error(['code'=>'P0001','message'=>'BUDGET_SCOPE_OVERLAP'])?->status===409);check(B::error(['code'=>'P0001','message'=>'private unknown body'])===null);check(B::input(array_replace($input,['alert_threshold'=>80.5]))['alert_threshold']===80.5);
putenv('SANIE_BUDGET_WRITES=0');denied(fn()=>$real->budgetRpc('create_budget',B::arguments($input),'synthetic'),405);
echo "$count Budget validation, precision, ownership, CSRF, gate, create/update/archive and lost-response replay checks PASS (synthetic only).\n";
