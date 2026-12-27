<?php declare(strict_types=1);
namespace SanIE\Pilot;

interface BudgetMutationTransport extends Transport {
    public function budgetRpc(string $rpc,array $arguments,string $token):array;
}
final class BudgetMutations {
    public static function enabled():bool {return getenv('SANIE_BUDGET_WRITES')==='1';}
    public static function input(array $in):array {
        $action=$in['action']??null;
        if(!in_array($action,['create','update','archive'],true))throw new Failure(400);
        $fields=['action','id','request_id','data_generation'];
        if($action!=='create')$fields[]='expected_version';
        if($action!=='archive')$fields=array_merge($fields,['name','amount','period','start_date','end_date','alert_threshold','category_id','subcategory_id']);
        if(array_diff(array_keys($in),$fields)||array_diff($fields,array_keys($in)))throw new Failure(400);
        foreach(['id','request_id'] as $key)if(!uuid($in[$key]??null))throw new Failure(400);
        foreach(['data_generation',...($action!=='create'?['expected_version']:[])] as $key)
            if(!is_int($in[$key])||$in[$key]<1||$in[$key]>=PHP_INT_MAX)throw new Failure(400);
        if($action==='archive')return $in;
        if(!is_string($in['name'])||strlen(trim($in['name']))<1||mb_strlen(trim($in['name']))>100)throw new Failure(400);
        $in['name']=trim($in['name']);
        if(!is_string($in['amount'])||!preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D',$in['amount'])||bccomp($in['amount'],'0',2)<=0)throw new Failure(400);
        $in['amount']=bcadd($in['amount'],'0',2);
        if(!in_array($in['period'],['daily','weekly','monthly','yearly'],true))throw new Failure(400);
        foreach(['start_date','end_date'] as $key){
            if(!is_string($in[$key])||!preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D',$in[$key]))throw new Failure(400);
            $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$in[$key]);
            if(!$date||$date->format('Y-m-d')!==$in[$key])throw new Failure(400);
        }
        if($in['end_date']<$in['start_date']||(!is_int($in['alert_threshold'])&&!is_float($in['alert_threshold']))||!is_finite((float)$in['alert_threshold'])||$in['alert_threshold']<0||$in['alert_threshold']>100)throw new Failure(400);
        foreach(['category_id','subcategory_id'] as $key)if($in[$key]!==null&&!uuid($in[$key]))throw new Failure(400);
        if($in['subcategory_id']!==null&&$in['category_id']===null)throw new Failure(400);
        return $in;
    }
    public static function arguments(array $in):array {
        $in=self::input($in);$args=['p_id'=>$in['id'],'p_request'=>$in['request_id'],'p_generation'=>$in['data_generation']];
        if($in['action']!=='create')$args['p_base_version']=$in['expected_version'];
        if($in['action']!=='archive')foreach(['name'=>'name','amount'=>'amount','period'=>'period','start_date'=>'start','end_date'=>'end','alert_threshold'=>'alert_threshold','category_id'=>'category','subcategory_id'=>'subcategory'] as $key=>$arg)$args['p_'.$arg]=$in[$key];
        return $args;
    }
    public static function validateRpc(string $rpc,array $args):void {
        if($rpc==='bulk_allocate_monthly_budgets'){
            $fields=['p_month','p_items','p_request','p_generation'];
            if(array_diff(array_keys($args),$fields)||array_diff($fields,array_keys($args)))throw new Failure(400);
            if(!is_string($args['p_month']??null)||!preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D',$args['p_month'])
                ||!is_array($args['p_items']??null)||count($args['p_items'])<1||count($args['p_items'])>500
                ||!uuid($args['p_request']??null)||!is_int($args['p_generation']??null)||$args['p_generation']<1)throw new Failure(400);
            return;
        }
        if(!preg_match('/^(create|update|archive)_budget$/D',$rpc,$match))throw new Failure(405);
        $map=['p_id'=>'id','p_request'=>'request_id','p_generation'=>'data_generation','p_base_version'=>'expected_version','p_name'=>'name','p_amount'=>'amount','p_period'=>'period','p_start'=>'start_date','p_end'=>'end_date','p_alert_threshold'=>'alert_threshold','p_category'=>'category_id','p_subcategory'=>'subcategory_id'];
        $in=['action'=>$match[1]];foreach($args as $key=>$value){if(!isset($map[$key]))throw new Failure(400);$in[$map[$key]]=$value;}self::input($in);
    }
    public static function change(Transport $transport,string $user,array $in):array {
        if(!self::enabled())throw new Failure(405);
        $in=self::input($in);
        if(!uuid($user)||($_SESSION['auth']['id']??null)!==$user||!is_string($_SESSION['auth']['access']??null))throw new Failure(401);
        if(!$transport instanceof BudgetMutationTransport)throw new Failure();
        $token=$_SESSION['auth']['access'];
        if($in['action']!=='create'){
            $rows=$transport->request('GET','/rest/v1/budgets?'.http_build_query(['id'=>'eq.'.$in['id'],'user_id'=>'eq.'.$user,'select'=>'id,user_id','limit'=>2]),null,$token);
            if(count($rows)!==1||($rows[0]['id']??null)!==$in['id']||($rows[0]['user_id']??null)!==$user)throw new Failure(404);
        }
        // Retain identical intent across retries; RPC receipts handle replay before version checks.
        $result=$transport->budgetRpc($in['action'].'_budget',self::arguments($in),$token);$row=$result['budget']??null;
        if(!is_array($row)||($row['id']??null)!==$in['id']||($row['user_id']??null)!==$user||!is_int($row['version']??null)||$row['version']<1||!is_bool($result['replayed']??null))throw new Failure(503,'UNKNOWN_OUTCOME');
        return ['id'=>$row['id'],'version'=>$row['version'],'replayed'=>$result['replayed']];
    }
    public static function error(array $error):?Failure {
        $codes=['VALIDATION_ERROR'=>400,'CONFLICT'=>409,'NOT_FOUND'=>404,'FORBIDDEN_REFERENCE'=>403,'DATA_GENERATION_MISMATCH'=>409,'IDEMPOTENCY_MISMATCH'=>409,'BUDGET_SCOPE_OVERLAP'=>409,'UNAUTHENTICATED'=>401];
        $message=$error['message']??null;
        if(($error['code']??null)==='P0001'&&is_string($message)&&isset($codes[$message]))return new Failure($codes[$message],$message);
        if(($error['code']??null)==='23505')return new Failure(409,'CONFLICT');
        return null;
    }
}
