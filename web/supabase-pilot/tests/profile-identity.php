<?php declare(strict_types=1);
require dirname(__DIR__).'/src/Foundation.php';
require dirname(__DIR__).'/src/ProfileIdentity.php';
use SanIE\Pilot\{ProfileIdentity as Identity,Transport,Failure};
$checks=0;
function identityCheck(bool $ok):void{global $checks;if(!$ok)throw new RuntimeException('Identity check '.($checks+1));++$checks;}
$name=Identity::name(['first_name'=>'  Mira  ','last_name'=>'  Shrestha '],['full_name'=>'Wrong Metadata']);
identityCheck($name===['first_name'=>'Mira','last_name'=>'Shrestha','full_name'=>'Mira Shrestha']);
identityCheck(Identity::name(null,['full_name'=>'Asha Rai'])['first_name']==='Asha');
identityCheck(Identity::name(['first_name'=>''],['first_name'=>'Nima','last_name'=>'Lama'])['full_name']==='Nima Lama');
identityCheck(Identity::name(null,['name'=>'Tara Singh'])['full_name']==='Tara Singh');
identityCheck(Identity::name(null,['full_name'=>'Supabase','first_name'=>'Nima'])['first_name']==='Nima');
foreach([[],['first_name'=>'Supabase'],['full_name'=>' SUPABASE User ']] as $metadata)identityCheck(Identity::name(null,$metadata)===['first_name'=>'','last_name'=>'','full_name'=>'Your profile']);
$owner='11111111-1111-4111-8111-111111111111';$_SESSION['auth']=['access'=>'synthetic-token'];
$transport=new class($owner) implements Transport {
 public bool $unavailable=false,$foreign=false;
 public function __construct(private string $owner){}
 public function request(string $method,string $path,?array $body=null,?string $token=null):array{
  if($method!=='GET'||$token!=='synthetic-token'||$body!==null)throw new RuntimeException('Wrong profile transport');
  parse_str(parse_url($path,PHP_URL_QUERY),$q);
  if($q!==['id'=>'eq.'.$this->owner,'select'=>'id,first_name,last_name','limit'=>'2'])throw new RuntimeException('Wrong profile query');
  if($this->unavailable)throw new Failure(503);
  return [['id'=>$this->foreign?'other-owner':$this->owner,'first_name'=>'Mira','last_name'=>'Shrestha']];
 }
};
$user=['id'=>$owner,'user_metadata'=>['full_name'=>'Fallback Name']];
identityCheck(Identity::read($transport,$user)['full_name']==='Mira Shrestha');
$transport->foreign=true;identityCheck(Identity::read($transport,$user)['full_name']==='Fallback Name');
$transport->unavailable=true;identityCheck(Identity::read($transport,$user)['full_name']==='Fallback Name');
echo "$checks PASS canonical profile priority, name/metadata/neutral fallbacks, placeholder exclusion and authenticated owner-scoped read.\n";
