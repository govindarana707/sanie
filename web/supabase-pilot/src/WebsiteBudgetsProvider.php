<?php declare(strict_types=1);
namespace SanIE\Pilot;
final class WebsiteBudgetsProvider
{
    private static function date(mixed $value):string
    {
        if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value))throw new Failure();
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$value,new \DateTimeZone('Asia/Kathmandu'));
        if(!$d||$d->format('Y-m-d')!==$value)throw new Failure();return $value;
    }
    public static function month(array $data,array $transactions,string $month):array
    {
        if(!preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D',$month))throw new Failure(400);
        $start=$month.'-01';$end=(new \DateTimeImmutable($start,new \DateTimeZone('Asia/Kathmandu')))->format('Y-m-t');
        $cats=array_column($data['categories'],null,'id');$subs=array_column($data['subcategories'],null,'id');$accounts=array_column($data['accounts'],null,'id');$budgets=[];$catalog=[];
        foreach($data['budgets'] as$b){
            if(!is_bool($b['is_active'])||!is_string($b['amount'])||!preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D',$b['amount'])||bccomp($b['amount'],'0',2)<0
                ||!in_array($b['period'],['daily','weekly','monthly','yearly'],true)||!is_string($b['created_at'])||strtotime($b['created_at'])===false
                ||!is_numeric($b['alert_threshold'])||$b['alert_threshold']<0||$b['alert_threshold']>100)throw new Failure();
            $b['start_date']=self::date($b['start_date']);$b['end_date']=self::date($b['end_date']);if($b['end_date']<$b['start_date'])throw new Failure();
            $cat=$b['category_id']===null?null:($cats[$b['category_id']]??throw new Failure());
            $sub=$b['subcategory_id']===null?null:($subs[$b['subcategory_id']]??throw new Failure());
            if($cat&&$cat['category_type']!=='expense'||$sub&&(!$cat||$sub['category_id']!==$cat['id']))throw new Failure();

            $b['amount']=bcadd($b['amount'],'0',2);$b['category_name']=$cat['name']??null;$b['subcategory_name']=$sub['name']??null;
            $b['scope_label']=$cat?($cat['name'].($sub?' · '.$sub['name']:'')):'All expenses';
            foreach([$cat,$sub]as$relation)if($relation&&($relation['status']!=='active'||$relation['deleted_at']!==null))$b['scope_label'].=' · '.$relation['name'].' ('.($relation['deleted_at']!==null?'deleted':$relation['status']).')';
            $catalog[]=$b;
            if(!$b['is_active']||$b['deleted_at']!==null||$b['start_date']>$end||$b['end_date']<$start)continue;
            $budgets[]=$b;
        }
        usort($budgets,fn($a,$b)=>strcmp($b['start_date'],$a['start_date'])?:(strtotime($b['created_at'])<=>strtotime($a['created_at']))?:strcmp($a['id'],$b['id']));
        $spent=array_fill_keys(array_column($budgets,'id'),'0.00');$unique='0.00';$allocated='0.00';$count=0;
        foreach($transactions as$t){
            if($t['type']!=='expense'||$t['date']<$start||$t['date']>$end)continue;$matched=false;
            foreach($budgets as$b)if($t['date']>=$b['start_date']&&$t['date']<=$b['end_date']&&($b['category_id']===null||$t['category_id']===$b['category_id'])&&($b['subcategory_id']===null||$t['subcategory_id']===$b['subcategory_id'])){
                if(($accounts[$t['account_id']]['currency']??null)!=='NPR')throw new Failure(405);
                $spent[$b['id']]=bcadd($spent[$b['id']],$t['amount'],2);$matched=true;
            }
            if($matched){$unique=bcadd($unique,$t['amount'],2);$count++;}
        }
        $progress=[];foreach($budgets as$b){$allocated=bcadd($allocated,$b['amount'],2);$value=$spent[$b['id']];$pct=bccomp($b['amount'],'0',2)===0?(bccomp($value,'0',2)>0?'100.00':'0.00'):bcdiv(bcmul($value,'100',4),$b['amount'],2);$progress[]=['budget_id'=>$b['id'],'budget_amount'=>$b['amount'],'spent'=>$value,'remaining'=>bcsub($b['amount'],$value,2),'percentage'=>$pct,'is_over_budget'=>bccomp($value,$b['amount'],2)>0];}
        return ['catalog'=>$catalog,'budgets'=>$budgets,'progress'=>$progress,'summary'=>['allocated_budget'=>$allocated,'unique_spent'=>$unique,'remaining'=>bcsub($allocated,$unique,2),'budget_count'=>count($budgets),'transaction_count'=>$count],'start_date'=>$start,'end_date'=>$end];
    }
}
