<?php
declare(strict_types=1);
// Local fake transport only. Never use this router for real accounts or deployment.
require_once dirname(__DIR__) . '/src/Foundation.php';
require_once dirname(__DIR__).'/src/AccountManagement.php';
require_once __DIR__.'/category-mutation-fixture.php';
require_once __DIR__.'/transaction-mutation-fixture.php';
require_once __DIR__.'/task-write-fixture.php';
use SanIE\Pilot\{Failure, BatchTransport, NotificationTransport, NotificationStateTransport};
putenv('SANIE_PILOT_ENABLED=1');
putenv('SANIE_PILOT_ORIGIN=http://' . (str_starts_with($_SERVER['HTTP_HOST']??'', 'localhost:')?'localhost':'127.0.0.1') . ':' . $_SERVER['SERVER_PORT']);
putenv('SUPABASE_URL=https://jlimdkngjcbsxvqcgrah.supabase.co');
putenv('SUPABASE_PUBLISHABLE_KEY=sb_publishable_fixture');
$mode = $_SERVER['HTTP_X_FIXTURE'] ?? '';
putenv('SANIE_CATEGORY_RECOVERY_SCOPE=fixture-'.getmypid());
header('X-Sanie-Recovery-Fixture-Pid: '.getmypid());
if(str_starts_with($mode,'website-')&&$mode!=='website-disabled'){
    putenv('SANIE_WEBSITE_FIXTURE=1');$mode=substr($mode,8);
}
$createOnlyFixture=str_starts_with($mode,'category-create-only');
$subcategoryCreateFixture=str_starts_with($mode,'subcategory-create-only');
if($createOnlyFixture||$subcategoryCreateFixture){
    $mode=str_replace(['subcategory-create-only','category-create-only'],'category-mutation',$mode);
    // Synthetic loopback fixture models the exact localhost:80 Apache context.
    $_SERVER['HTTP_HOST']='localhost';$_SERVER['SERVER_PORT']='80';
    putenv('SANIE_PILOT_ORIGIN=http://localhost');
    if($mode==='category-mutation-idle')register_shutdown_function(static function(){if(isset($_SESSION['auth']))$_SESSION['auth']['last']=time()-1800;});
}
if(str_starts_with($mode,'account-write')){putenv('SANIE_ACCOUNT_WEB_CONTRACT_VERIFIED=1');foreach(\SanIE\Pilot\AccountManagement::GATES as $gate)putenv($gate.'=1');putenv('SANIE_PILOT_ORIGIN=http://localhost');$_SERVER['HTTP_HOST']='localhost';$_SERVER['SERVER_PORT']='80';}else{putenv('SANIE_ACCOUNT_WEB_CONTRACT_VERIFIED=0');foreach(\SanIE\Pilot\AccountManagement::GATES as $gate)putenv($gate.'=0');}
if(str_starts_with($mode,'task-write')){putenv('SANIE_TASK_WRITES=1');putenv('SANIE_TASK_RECOVERY_SCOPE=fixture-'.getmypid());putenv('SANIE_PILOT_ORIGIN=http://localhost');$_SERVER['HTTP_HOST']='localhost';$_SERVER['SERVER_PORT']='80';}else putenv('SANIE_TASK_WRITES=0');
if ($mode === 'disabled') putenv('SANIE_PILOT_ENABLED=0');
if ($mode === 'secret') putenv('SUPABASE_PUBLISHABLE_KEY=sb_secret_fixture');
if (in_array($mode, ['idle', 'absolute', 'expire'], true)) {
    register_shutdown_function(static function () use ($mode): void {
        if (!isset($_SESSION['auth'])) return;
        if ($mode === 'idle') $_SESSION['auth']['last'] = time() - 1800;
        elseif ($mode === 'absolute') $_SESSION['auth']['started'] = time() - 43200;
        else $_SESSION['auth']['expires'] = 0;
    });
}
// The opt-in header controls this fake transport only, never the localhost hosted entry.
putenv('SANIE_NOTIFICATION_READ_STATE_WRITES='.(str_starts_with($mode,'notification-state')?'1':'0'));
putenv('SANIE_CATEGORY_METADATA_WRITES='.(str_starts_with($mode,'category-mutation')?'1':'0'));
putenv('SANIE_CATEGORY_CREATE_WRITES='.(($createOnlyFixture||$subcategoryCreateFixture)&&$mode!=='category-mutation-off'?'1':'0'));
putenv('SANIE_SUBCATEGORY_CREATE_WRITES='.($subcategoryCreateFixture&&$mode!=='category-mutation-off'?'1':'0'));
if($createOnlyFixture||$subcategoryCreateFixture)putenv('SANIE_CATEGORY_METADATA_WRITES=0');
putenv('SANIE_PROFILE_WRITES='.(str_starts_with($mode,'profile-mutation')?'1':'0'));
putenv('SANIE_BUDGET_WRITES='.(str_starts_with($mode,'budget-mutation')&&$mode!=='budget-mutation-off'?'1':'0'));
foreach(['SANIE_TRANSACTION_CREATE_WRITES','SANIE_TRANSFER_CREATE_WRITES','SANIE_TRANSACTION_EDIT_WRITES','SANIE_TRANSACTION_DELETE_WRITES'] as $gate)putenv($gate.'='.(str_starts_with($mode,'transaction-mutation')&&$mode!=='transaction-mutation-off'?'1':'0'));
if($mode==='transaction-mutation-create-only')foreach(['SANIE_TRANSFER_CREATE_WRITES','SANIE_TRANSACTION_EDIT_WRITES','SANIE_TRANSACTION_DELETE_WRITES'] as $gate)putenv($gate.'=0');
putenv('SANIE_TRANSACTION_RECOVERY_SCOPE=fixture-'.getmypid());
require_once __DIR__.'/karobar-write-fixture.php';
$karobarWriteFixture=str_starts_with($mode,'karobar-write');
foreach(array_unique(\SanIE\Pilot\KarobarMutations::GATES)as$gate)putenv($gate.'='.($karobarWriteFixture?'1':'0'));
putenv('SANIE_KAROBAR_WEB_CONTRACT_VERIFIED='.($karobarWriteFixture?'1':'0'));
putenv('SANIE_KAROBAR_RECOVERY_SCOPE=fixture-'.getmypid());
if($karobarWriteFixture){putenv('SANIE_PILOT_ORIGIN=http://localhost');$_SERVER['HTTP_HOST']='localhost';$_SERVER['SERVER_PORT']='80';}
$pilotFixtureTransport = new class($mode) implements \SanIE\Pilot\KarobarMutationTransport, \SanIE\Pilot\AccountRpcTransport, \SanIE\Pilot\TaskMutationTransport, BatchTransport, NotificationTransport, NotificationStateTransport, \SanIE\Pilot\CategoryMutationTransport, \SanIE\Pilot\ProfileWriteTransport, \SanIE\Pilot\BudgetMutationTransport, \SanIE\Pilot\TransactionMutationTransport {
    use KarobarWriteFixture;
    use CategoryMutationFixture;
    use TransactionMutationFixture;
    use TaskWriteFixture;
    public function budgetRpc(string $rpc,array $args,string $token):array {
        \SanIE\Pilot\BudgetMutations::validateRpc($rpc,$args);
        if($this->mode==='budget-mutation-overlap')throw new Failure(409,'BUDGET_SCOPE_OVERLAP');
        $key=$args['p_request'];$old=$_SESSION['budget_fixture_receipts'][$key]??null;
        if($old&&$old!==[$rpc,$args])throw new Failure(409,'IDEMPOTENCY_MISMATCH');
        $_SESSION['budget_fixture_receipts'][$key]=[$rpc,$args];
        if($this->mode==='budget-mutation-unknown'&&!$old)throw new Failure(503,'UNKNOWN_OUTCOME');
        return ['budget'=>['id'=>$args['p_id'],'user_id'=>self::USER,'version'=>2],'replayed'=>$old!==null];
    }
    private const USER = '11111111-1111-4111-8111-111111111111';
    private int $profileReads = 0;
    public function __construct(private string $mode) {}
    public function profilePatch(string $user,array $desired,array $previous,string $token):array
    {
        if(!\SanIE\Pilot\ProfileWrites::enabled())throw new Failure(405);
        if($token!=='fixture-rotated-access'||$user!==self::USER)throw new Failure(401);
        \SanIE\Pilot\ProfileWrites::validatePath(\SanIE\Pilot\ProfileWrites::path($user,$desired,$previous),$desired);
        if($this->mode==='profile-mutation-unknown')throw new Failure(503);
        if($this->mode==='profile-mutation-conflict'){$_SESSION['profile_fixture']['first_name']='Concurrent';return[];}
        $_SESSION['profile_fixture']=array_replace($_SESSION['profile_fixture'],$desired,['updated_at'=>'2026-10-13T00:00:00.123456Z']);return[$_SESSION['profile_fixture']];
    }
    public function notificationState(string $id,string $user,?bool $desired,?int $version,string $token):array
    {
        if($token!=='fixture-rotated-access'||$user!==self::USER)throw new Failure(401);
        if($this->mode==='notification-state-network')throw new Failure(503);
        require_once __DIR__.'/notifications-fixture.php';
        $_SESSION['notification_fixture_rows']??=notificationsFixture();
        foreach($_SESSION['notification_fixture_rows']as&$r){
            if($r['id']!==$id||$r['user_id']!==$user||$r['deleted_at']!==null)continue;
            if($desired===null)return[$r];
            if($this->mode==='notification-state-conflict'){$r['version']++;return[];}
            if($r['version']!==$version||$r['is_read']===$desired)return[];
            $r['is_read']=$desired;$r['version']++;$r['updated_at']='2026-10-13T00:00:00Z';return[$r];
        }return[];
    }
    public function notificationReads(array $requests,string $token):array
    {
        if($this->mode==='outage')throw new Failure(503);
        if($token!=='fixture-rotated-access')throw new Failure(401);
        require_once __DIR__.'/notifications-fixture.php';
        return notificationFixtureReads($requests,self::USER,$this->mode);
    }
    public function readMany(array $paths,string $token):array
    {
        return array_map(fn($path)=>$this->request('GET',$path,null,$token),$paths);
    }
    public function accountRpc(string $rpc,array $args,string $owner):array {
        if(!str_starts_with($this->mode,'account-write'))throw new Failure(405);
        \SanIE\Pilot\AccountManagement::validateRpc($rpc,$args,$owner);
        if($owner!==self::USER||($_SESSION['auth']['id']??null)!==$owner)throw new Failure(401);
        if($this->mode==='account-write-loss')throw new Failure(503,'UNKNOWN_OUTCOME');
        if($this->mode==='account-write-conflict')throw new Failure(409,'CONFLICT');
        if($rpc==='website_account_outcome')return ['confirmed'=>false];
        return ['account'=>['id'=>$args['p_id'],'user_id'=>$this->mode==='account-write-forged'?'99999999-9999-4999-8999-999999999999':$owner,'version'=>2],'replayed'=>false];
    }
    public function request(string $method, string $path, ?array $body = null, ?string $token = null): array
    {
        if(str_starts_with($this->mode,'task-write')&&str_starts_with($path,'/rest/v1/tasks?')){parse_str(parse_url($path,PHP_URL_QUERY),$q);return $this->taskFixtureRead($q);}
        if ($path === '/auth/v1/token?grant_type=password') {
            $error = match ($this->mode) {
                'invalid-credentials' => [400, 'auth-invalid_credentials'],
                'unconfirmed-signin' => [400, 'auth-email_not_confirmed'],
                'rate-limited' => [429, 'auth-over_request_rate_limit'],
                'network-failure' => [503, 'auth-network-failure'],
                default => null,
            };
            if ($error !== null) throw new Failure($error[0], $error[1]);
        }
        if ($this->mode === 'outage') throw new Failure(503);
        if ($path === '/auth/v1/user') return ['id' => in_array($this->mode,['wrong-user','category-mutation-other-user'],true) ? '99999999-9999-4999-8999-999999999999' : self::USER,
            'email'=>'fixture@example.test','email_confirmed_at' => $this->mode === 'unconfirmed' ? null : '2026-01-01', 'is_anonymous' => $this->mode === 'anonymous'];
        if ($path === '/auth/v1/token?grant_type=password') {
            if (($body['password'] ?? '') === 'wrong') throw new Failure(400);
            return ['access_token' => 'fixture-access', 'refresh_token' => 'fixture-refresh', 'expires_in' => 1];
        }
        if ($path === '/auth/v1/token?grant_type=refresh_token') {
            if ($this->mode === 'invalid-refresh') throw new Failure(401);
            if (($body['refresh_token'] ?? '') !== 'fixture-refresh') throw new Failure(401);
            header('X-Fixture-Refreshed: yes');
            return ['access_token' => 'fixture-rotated-access', 'refresh_token' => 'fixture-rotated-refresh', 'expires_in' => 3600];
        }
        if ($path === '/auth/v1/logout?scope=local') {
            if ($this->mode === 'logout-outage') throw new Failure(503);
            return [];
        }
        if ($method !== 'GET' || !str_starts_with($path, '/rest/v1/') || $body !== null
            || $token !== 'fixture-rotated-access') throw new Failure();
        parse_str((string)parse_url($path, PHP_URL_QUERY), $query);
        $table = basename((string)parse_url($path, PHP_URL_PATH));
        if(str_starts_with($this->mode,'karobar-write')&&in_array($table,['profiles','people','accounts','karobar_transactions'],true))return $this->karobarFixtureRead($table,$query);
        if(str_starts_with($this->mode,'transaction-mutation')&&in_array($table,['profiles','accounts','categories','subcategories','transactions'],true))return $this->transactionFixtureRead($table,$query);
        $categoryTarget=$this->categoryFixtureTarget($table,$path);if($categoryTarget!==null)return$categoryTarget;
        if(str_starts_with($this->mode,'recurring')&&in_array($table,['recurring_transactions','accounts','categories','subcategories','transactions'],true)){
            require_once __DIR__.'/recurring-fixture.php';$data=recurringFixture();
            if($table==='transactions'&&($query['recurring_definition_id']??null)!=='not.is.null')throw new Failure();
            if(in_array($table,['recurring_transactions','accounts','transactions'],true)&&($query['user_id']??'')!=='eq.'.self::USER)throw new Failure();
            if($this->mode==='recurring-empty'&&in_array($table,['recurring_transactions','transactions'],true))return [];
            if($this->mode==='recurring-foreign')$data['recurring_transactions'][0]['user_id']='99999999-9999-4999-8999-999999999999';
            if($this->mode==='recurring-link')$data['subcategories'][0]['category_id']='99999999-9999-4999-8999-999999999999';
            return array_slice($data[$table],(int)($query['offset']??0),100);
        }
        if(str_starts_with($this->mode,'karobar')&&in_array($table,['people','karobar_transactions','accounts','transactions'],true)){
            require_once __DIR__.'/karobar-fixture.php';$data=karobarFixture();
            if(($query['user_id']??'')!=='eq.'.self::USER)throw new Failure();
            if($this->mode==='karobar-empty')return [];
            if($this->mode==='karobar-foreign')$data['people'][0]['user_id']='99999999-9999-4999-8999-999999999999';
            if($this->mode==='karobar-link')$data['transactions'][0]['amount']='99.00';
            return array_slice($data[$table],(int)($query['offset']??0),100);
        }
        if ($table === 'profiles') {
            if(str_starts_with($this->mode,'profile-mutation')){require_once __DIR__.'/settings-fixture.php';$_SESSION['profile_fixture']??=settingsFixture(self::USER);return[$_SESSION['profile_fixture']];}
            if (($query['id'] ?? '') !== 'eq.' . self::USER) throw new Failure();
            if(str_contains($query['select']??'','notification_preferences')){
                require_once __DIR__.'/settings-fixture.php';$r=settingsFixture(self::USER);
                if($this->mode==='settings-empty')return [];
                if($this->mode==='settings-foreign')$r['id']='99999999-9999-4999-8999-999999999999';
                if($this->mode==='settings-missing')unset($r['currency']);
                if($this->mode==='settings-unset'){$r['settings']=[];$r['notification_preferences']=[];}
                return [$r];
            }
            if ($this->mode === 'missing-profile') return [];
            return [['id' => self::USER, 'data_generation' => $this->mode === 'generation' && ++$this->profileReads > 1 ? 2 : 1]];
        }
        if($table==='tasks'){
            if(($query['user_id']??'')!=='eq.'.self::USER||!in_array($query['deleted_at']??'',['is.null','not.is.null'],true))throw new Failure();
            if($this->mode==='tasks-empty')return [];
            $day=new DateTimeImmutable('now',new DateTimeZone('Asia/Kathmandu'));$rows=[];
            for($i=1;$i<=104;$i++){
                $task=['id'=>sprintf('aaaaaaa1-aaaa-4aaa-8aaa-%012d',$i),'user_id'=>self::USER,
                    'task_type'=>$i%2?'general':'board_study','title'=>'<script>Task</script> '.$i,'content'=>'Cloud notes % _',
                    'category'=>null,'due_date'=>match($i){1=>$day->modify('-1 day')->format('Y-m-d'),2=>$day->format('Y-m-d'),3=>$day->modify('+1 day')->format('Y-m-d'),104=>null,default=>$day->modify('+2 days')->format('Y-m-d')},
                    'display_date_bs'=>$i%2?null:'2083-02-32','subject'=>$i%2?null:'Cloud Computing','unit_label'=>$i%2?null:'Unit 1',
                    'status'=>$i===2?'completed':($i===3?'in_progress':'pending'),'completed_at'=>$i===2?'2026-01-01T00:00:00Z':null,
                    'priority'=>$i===1?'urgent':'normal','reminder_at'=>null,'summary_url'=>$i===2?'https://example.test/summary':null,'seed_key'=>null,
                    'version'=>1,'created_at'=>'2026-01-01T00:00:00Z','updated_at'=>'2026-01-01T00:00:00Z','deleted_at'=>$i===103?'2026-01-01T00:00:00Z':null];
                if($this->mode==='foreign-task')$task['user_id']='99999999-9999-4999-8999-999999999999';
                if($this->mode==='invalid-task-date')$task['due_date']='2026-02-30';
                if($this->mode==='invalid-task-status')$task['status']='archived';
                if($this->mode==='missing-task-field')unset($task['summary_url']);
                if(($task['deleted_at']!==null)===($query['deleted_at']==='not.is.null'))$rows[]=$task;
            }
            if($this->mode==='duplicate-task')$rows[1]=$rows[0];
            return array_slice($rows,(int)($query['offset']??0),100);
        }
        if($table==='budgets'){
            if(($query['user_id']??'')!=='eq.'.self::USER)throw new Failure();
            if($this->mode==='budgets-empty')return [];
            $day=new DateTimeImmutable('now',new DateTimeZone('Asia/Kathmandu'));
            return [['id'=>'88888888-8888-4888-8888-888888888888','user_id'=>$this->mode==='foreign-budget'?'99999999-9999-4999-8999-999999999999':self::USER,'name'=>'<script>Budget</script>','amount'=>'50.00','category_id'=>$this->mode==='budget-missing-category'?'99999999-9999-4999-8999-999999999999':null,'subcategory_id'=>null,'period'=>'monthly','start_date'=>$day->format('Y-m-01'),'end_date'=>$day->format('Y-m-t'),'alert_threshold'=>80,'is_active'=>true,'version'=>1,'created_at'=>'2026-01-01T00:00:00Z','deleted_at'=>null]];
        }
        if($table==='goals'){
            if(($query['user_id']??'')!=='eq.'.self::USER)throw new Failure();
            if($this->mode==='goals-empty')return [];
            $rows=[];foreach(['active','paused','completed','active'] as $i=>$status)$rows[]=[
                'id'=>sprintf('99999999-9999-4999-8999-%012d',$i+1),'user_id'=>$this->mode==='foreign-goal'?'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa':self::USER,
                'name'=>'<script>Goal</script> '.$i,'target_amount'=>'100.00','initial_amount'=>'10.00','current_amount'=>'999.00',
                'deadline'=>'2000-01-01','icon'=>'laptop','color'=>null,'description'=>'Synthetic','status'=>$status,'version'=>1,
                'created_at'=>'2026-01-01T00:00:00Z','updated_at'=>'2026-01-01T00:00:00Z','deleted_at'=>$i===3?'2026-01-01T00:00:00Z':null];
            return $rows;
        }
        if ($table === 'accounts') {
            if (($query['user_id'] ?? '') !== 'eq.' . self::USER) throw new Failure();
            $rows = [];
            for ($i = 1; $i <= 101; $i++) $rows[] = ['id' => sprintf('22222222-2222-4222-8222-%012d', $i),
                'user_id' => $this->mode === 'foreign-account' ? '99999999-9999-4999-8999-999999999999' : self::USER,
                'name' => '<script>unsafe</script>', 'account_type' => 'cash', 'opening_balance' => '0',
                'balance' => $i === 1 ? '9999999999999.99' : '-0.01', 'currency' => 'NPR', 'version' => 1,
                'is_active' => true, 'is_default' => false, 'include_in_net_balance' => true,
                'include_in_savings' => false, 'deleted_at' => $i === 101 ? '2026-01-01' : null];
            if ($this->mode === 'dashboard-empty') $rows = [];
            if ($this->mode === 'dashboard-flags') {
                $rows[0]['include_in_net_balance'] = false;
                $rows[1]['include_in_savings'] = true;
                $rows[2]['account_type'] = 'savings'; $rows[2]['include_in_savings'] = true;
                $rows[3]['currency'] = 'USD'; $rows[4]['is_active'] = false;
                $rows[5]['deleted_at'] = '2026-01-01';
            }
            if(($query['select']??'')==='id,user_id,account_number,version'&&isset($query['id'])){
                $rows=array_values(array_filter($rows,fn($a)=>'eq.'.$a['id']===$query['id']));
                return array_map(fn($a)=>['id'=>$a['id'],'user_id'=>$a['user_id'],'account_number'=>'1234','version'=>$a['version']],$rows);
            }
            return array_slice($rows, (int)($query['offset']??0), 100);
        }
        if ($table === 'transactions') {
            if(str_contains($query['select']??'','goal_id')&&($query['transaction_type']??'')==='eq.goal_contribution'){
                if($this->mode==='goals-empty')return [];
                if(($query['transaction_type']??'')!=='eq.goal_contribution'||($query['goal_id']??'')!=='not.is.null'||($query['user_id']??'')!=='eq.'.self::USER)throw new Failure();
                $rows=[];foreach([['25.00',null,1],['50.00','2026-01-01T00:00:00Z',1],['95.00',null,2],['5.00',null,4]] as $i=>$item)$rows[]=[
                    'id'=>sprintf('77777777-7777-4777-8777-%012d',$i+1),'user_id'=>$this->mode==='foreign-goal-transaction'?'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa':self::USER,
                    'goal_id'=>$this->mode==='hidden-goal'?'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa':sprintf('99999999-9999-4999-8999-%012d',$item[2]),
                    'transaction_type'=>'goal_contribution','amount'=>$item[0],'transaction_date'=>'2026-01-01','description'=>'<script>contribution</script>',
                    'account_id'=>$this->mode==='hidden-goal-account'?'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa':'22222222-2222-4222-8222-000000000001',
                    'from_account_id'=>null,'to_account_id'=>null,'category_id'=>null,'subcategory_id'=>null,'version'=>1,
                    'created_at'=>'2026-01-01T00:00:00Z','updated_at'=>'2026-01-01T00:00:00Z','deleted_at'=>$item[1]];
                return $rows;
            }
            if (in_array($this->mode,['dashboard-empty','categories-empty'],true)) return [];
            $day = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kathmandu')))->format('Y-m-d');
            $rows = [];
            foreach ([['income','1000.00',null],['expense','20.00',null],['expense','1.00',null],
                ['transfer','500.00',null],['goal_contribution','12.00',null],['expense','300.00','2026-01-01']] as $i=>$item) {
                $rows[] = ['id'=>sprintf('77777777-7777-4777-8777-%012d',$i+1),
                    'user_id'=>$this->mode==='foreign-transaction'?'99999999-9999-4999-8999-999999999999':self::USER,
                    'transaction_type'=>$item[0],'amount'=>$item[1],'transaction_date'=>$day,'version'=>1,'deleted_at'=>$item[2],
                    'description'=>'<script>synthetic transaction</script>', 'account_id'=>$item[0]==='transfer'?null:'22222222-2222-4222-8222-000000000001',
                    'from_account_id'=>$item[0]==='transfer'?'22222222-2222-4222-8222-000000000001':null,
                    'to_account_id'=>$item[0]==='transfer'?'22222222-2222-4222-8222-000000000002':null,
                    'category_id'=>in_array($item[0],['income','expense'],true)?'33333333-3333-4333-8333-333333333333':null,
                    'subcategory_id'=>null,'created_at'=>$day.sprintf('T10:00:%02d.123456+00:00',$i), 'updated_at'=>$day.'T12:00:00+00:00','goal_id'=>null,'recurring_definition_id'=>null,'recurring_occurrence_date'=>null,'karobar_transaction_id'=>null,'transfer_parent_id'=>null,'payment_method'=>'cash'];
            }
            $dateFilter=$query['transaction_date']??'';
            if ($this->mode === 'recent-many') {
                $template=$rows[1]; $rows=[];
                for($i=1;$i<=13;$i++) $rows[]=array_replace($template,['id'=>sprintf('77777777-7777-4777-8777-%012d',$i),
                    'amount'=>'9999999999999.99','created_at'=>$day.sprintf('T10:00:%02d.123456+00:00',$i)]);
            }
            if ($this->mode === 'foreign-related-account') $rows[0]['account_id']='99999999-9999-4999-8999-999999999999';
            if ($this->mode === 'missing-related-category') $rows[0]['category_id']='99999999-9999-4999-8999-999999999999';
            if ($this->mode === 'duplicate-transaction') $rows[]=$rows[0];
            if ($this->mode === 'recent-order') {
                $rows=array_slice($rows,0,3);
                $rows[0]['transaction_date']=$day;
                $rows[0]['created_at']=$day.'T01:00:00+00:00';
                $rows[1]['created_at']=$day.'T10:00:00+05:45';
                $rows[2]['created_at']=$day.'T05:00:00+00:00';
            }
            if (str_starts_with($dateFilter,'eq.')) $rows=array_values(array_filter($rows,fn($r)=>$r['transaction_date']===substr($dateFilter,3)));
            elseif (str_starts_with($dateFilter,'gte.')) {
                preg_match('/transaction_date\.lte\.([0-9-]+)/',$query['and']??'',$end);
                $rows=array_values(array_filter($rows,fn($r)=>$r['transaction_date']>=substr($dateFilter,4) && $r['transaction_date']<=($end[1]??'9999-12-31')));
            }
            return $rows;
        }
        if(in_array($table,['categories','subcategories'],true)&&$this->mode==='categories-empty')return [];
        if ($table === 'categories') return [['id' => '33333333-3333-4333-8333-333333333333', 'user_id' => $this->mode==='foreign-category'?'99999999-9999-4999-8999-999999999999':null,
            'is_system' => true, 'name' => 'Shared', 'category_type' => 'expense', 'status' => 'active', 'icon'=>null,'color'=>null,'version' => 1, 'deleted_at' => null,'description'=>null,'is_pinned'=>false,'sort_order'=>0,'created_at'=>'2026-01-01T00:00:00Z']];
        if ($table === 'subcategories') return [['id' => '44444444-4444-4444-8444-444444444444', 'user_id' => $this->mode==='foreign-subcategory'?'99999999-9999-4999-8999-999999999999':null,
            'category_id' => $this->mode === 'missing-parent' ? '55555555-5555-4555-8555-555555555555' : '33333333-3333-4333-8333-333333333333',
            'name' => 'Child', 'status' => 'active', 'version' => 1, 'deleted_at' => null,'icon'=>null,'description'=>null,'sort_order'=>0,'created_at'=>'2026-01-01T00:00:00Z']];
        throw new Failure();
    }
};
if (in_array($mode,['website','website-disabled'],true) || getenv('SANIE_WEBSITE_FIXTURE')==='1') {
    putenv('SANIE_WEBSITE_PROVIDER='.($mode==='website-disabled'?'mysql':'supabase'));
    require dirname(__DIR__).'/website-router.php';
} else require dirname(__DIR__) . '/index.php';
