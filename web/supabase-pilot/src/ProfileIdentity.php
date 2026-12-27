<?php declare(strict_types=1);
namespace SanIE\Pilot;

final class ProfileIdentity
{
    private static function clean(mixed $value):string
    {
        return is_string($value)?trim((string)preg_replace('/\s+/u',' ',$value)):'';
    }
    public static function name(?array $profile,array $metadata):array
    {
        $candidates=[[self::clean($profile['first_name']??null),self::clean($profile['last_name']??null)]];
        foreach(['full_name','name'] as $key){
            $full=self::clean($metadata[$key]??null);
            if($full!=='')$candidates[]=array_pad(explode(' ',$full,2),2,'');
        }
        $candidates[]=[self::clean($metadata['first_name']??null),self::clean($metadata['last_name']??null)];
        foreach($candidates as [$first,$last]){
            if($first===''||strcasecmp(explode(' ',$first)[0],'Supabase')===0)continue;
            return ['first_name'=>explode(' ',$first)[0],'last_name'=>$last,'full_name'=>trim($first.' '.$last)];
        }
        return ['first_name'=>'','last_name'=>'','full_name'=>'Your profile'];
    }
    public static function read(Transport $transport,array $user):array
    {
        $profile=null;
        if(isset($user['id'])){
            try{
                $rows=$transport->request('GET','/rest/v1/profiles?'.http_build_query(['id'=>'eq.'.$user['id'],'select'=>'id,first_name,last_name','limit'=>2]),null,$_SESSION['auth']['access']);
                if(count($rows)===1&&($rows[0]['id']??null)===$user['id'])$profile=$rows[0];
            }catch(Failure $e){if($e->status===401)throw $e;}
        }
        return self::name($profile,is_array($user['user_metadata']??null)?$user['user_metadata']:[]);
    }
}
