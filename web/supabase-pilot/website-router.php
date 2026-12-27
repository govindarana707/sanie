<?php declare(strict_types=1);
// Same existing frontend and Dashboard API paths on an explicitly enabled isolated origin.
use SanIE\Pilot\{Auth,Config,Failure,HttpTransport,Reads,Sessions,WebsiteDashboardProvider};
$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH);
$defaultEntry=defined('SANIE_DEFAULT_SUPABASE_ENTRY')&&is_array($sanieDefaultEntry??null);
if ((!$defaultEntry && PHP_SAPI !== 'cli-server')
    || (!$defaultEntry && (getenv('SANIE_PILOT_ENABLED')!=='1' || getenv('SANIE_WEBSITE_PROVIDER')!=='supabase')) || !in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'],true)) {
    http_response_code(404); exit('Not found');
}
require_once __DIR__.'/src/Foundation.php';
require_once __DIR__.'/src/AccountManagement.php';
header('Cache-Control: no-store, private'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: same-origin'); header('X-Frame-Options: DENY');
// Match the existing frontend's inline handlers and approved CDN dependencies.
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://code.jquery.com https://cdn.datatables.net https://cdnjs.cloudflare.com; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdn.datatables.net https://cdnjs.cloudflare.com https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com https://cdnjs.cloudflare.com https://cdn.jsdelivr.net data:; img-src 'self' data: blob:; connect-src 'self' https://cdn.jsdelivr.net https://code.jquery.com https://cdn.datatables.net https://cdnjs.cloudflare.com https://fonts.googleapis.com https://fonts.gstatic.com; object-src 'none'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'");
try {
    $config=$defaultEntry
        ? new Config($sanieDefaultEntry['origin'],$sanieDefaultEntry['url'],$sanieDefaultEntry['key'],false,false)
        : Config::environment();
    $expectedHost=parse_url($config->origin,PHP_URL_HOST).(parse_url($config->origin,PHP_URL_PORT)?':'.parse_url($config->origin,PHP_URL_PORT):'');
    if (($_SERVER['HTTP_HOST']??'')!==$expectedHost) throw new Failure(403);
    if ($path==='/pilot/dashboard' && ($_SERVER['REQUEST_METHOD']??'GET')==='GET') {
        header('Location: /sanie/frontend/index.html#dashboard',true,303); exit;
    }
    if (str_starts_with((string)$path,'/pilot/')) { require __DIR__.'/index.php'; exit; }
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if (in_array($path,['/sanie/backend/api/auth/login','/sanie/backend/api/auth/logout'],true)) {
        if ($method!=='POST') throw new Failure(405);
        Sessions::start($config->origin);
        $input=json_decode(file_get_contents('php://input'),true);
        if (!is_array($input)) throw new Failure(400);
        Sessions::csrf(is_string($input['csrf']??null)?$input['csrf']:null,$_SERVER['HTTP_ORIGIN']??null,$config->origin);
        if (($_SERVER['HTTP_ORIGIN']??'')!==$config->origin) throw new Failure(419);
        $auth=new Auth($pilotFixtureTransport??new HttpTransport($config));
        if (str_ends_with($path,'/logout')) $auth->logout();
        else {
            if (!is_string($input['email']??null)||!is_string($input['password']??null)) throw new Failure(400);
            $auth->login(trim($input['email']),$input['password']);
            // login() already remotely verifies the returned token and confirmed identity.
        }
        header('Content-Type: application/json'); echo '{"success":true}'; exit;
    }
    if(preg_match('#^/sanie/backend/api/notifications/([^/]+)/read-state$#D',(string)$path,$notificationState)){
        // Gate precedes session validation and every upstream operation.
        if(!\SanIE\Pilot\NotificationReadState::enabled()||$method!=='POST')throw new Failure(405);
        if($_GET||!\SanIE\Pilot\uuid($notificationState[1]))throw new Failure(400);
        if((int)($_SERVER['CONTENT_LENGTH']??0)>2048)throw new Failure(400);
        $input=json_decode(file_get_contents('php://input'),true);if(!is_array($input))throw new Failure(400);
        Sessions::start($config->origin);
        Sessions::csrf(is_string($input['csrf']??null)?$input['csrf']:null,$_SERVER['HTTP_ORIGIN']??null,$config->origin);
        if(($_SERVER['HTTP_ORIGIN']??'')!==$config->origin)throw new Failure(419);
        unset($input['csrf']);$input=\SanIE\Pilot\NotificationReadState::input($input);
        $transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        $result=\SanIE\Pilot\NotificationReadState::change($transport,$user['id'],$notificationState[1],$input);
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/categories/mutate'){
        // The independent gate rejects OFF requests before authentication or Supabase.
        if(!\SanIE\Pilot\CategoryMutations::available()||$method!=='POST')throw new Failure(405);
        if($_GET||(int)($_SERVER['CONTENT_LENGTH']??0)>8192)throw new Failure(400);
        $raw=file_get_contents('php://input',false,null,0,8193);if(strlen($raw)>8192)throw new Failure(400);
        $input=json_decode($raw,true);if(!is_array($input))throw new Failure(400);
        Sessions::start($config->origin);
        Sessions::csrf(is_string($input['csrf']??null)?$input['csrf']:null,$_SERVER['HTTP_ORIGIN']??null,$config->origin);
        if(($_SERVER['HTTP_ORIGIN']??'')!==$config->origin)throw new Failure(419);
        unset($input['csrf']);$input=\SanIE\Pilot\CategoryMutations::input($input);\SanIE\Pilot\CategoryMutations::requireAllowed($input);
        $transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        $result=\SanIE\Pilot\CategoryRecovery::run($transport,$user['id'],$input);
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/categories/recovery'){
        if(!in_array($method,['GET','POST'],true)||($method==='POST'&&!\SanIE\Pilot\CategoryMutations::available()))throw new Failure(405);
        if($_GET)throw new Failure(400);Sessions::start($config->origin);
        $input=[];
        if($method==='POST'){
            $raw=file_get_contents('php://input',false,null,0,8193);if(strlen($raw)>8192)throw new Failure(400);$input=json_decode($raw,true);if(!is_array($input))throw new Failure(400);
            Sessions::csrf(is_string($input['csrf']??null)?$input['csrf']:null,$_SERVER['HTTP_ORIGIN']??null,$config->origin);if(($_SERVER['HTTP_ORIGIN']??'')!==$config->origin)throw new Failure(419);unset($input['csrf']);
            if(($input['operation']??null)==='prepare'){if(count($input)!==2||!is_array($input['input']??null))throw new Failure(400);$input['input']=\SanIE\Pilot\CategoryMutations::input($input['input']);\SanIE\Pilot\CategoryMutations::requireAllowed($input['input']);}
            elseif(($input['operation']??null)==='replay'){if(count($input)!==3||($input['confirm']??null)!==true||!\SanIE\Pilot\uuid($input['request_id']??null))throw new Failure(400);}
            else throw new Failure(400);
        }
        $transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        $result=$method==='GET'?\SanIE\Pilot\CategoryRecovery::inspect($transport,$user['id']):($input['operation']==='prepare'?\SanIE\Pilot\CategoryRecovery::prepare($user['id'],$input['input']):\SanIE\Pilot\CategoryRecovery::run($transport,$user['id'],null,$input['request_id']));
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/settings/profile'){
        if(!\SanIE\Pilot\ProfileWrites::enabled()||$method!=='POST')throw new Failure(405);
        if($_GET||(int)($_SERVER['CONTENT_LENGTH']??0)>8192)throw new Failure(400);
        $raw=file_get_contents('php://input',false,null,0,8193);if(strlen($raw)>8192)throw new Failure(400);
        $input=json_decode($raw,true);if(!is_array($input))throw new Failure(400);
        Sessions::start($config->origin);
        Sessions::csrf(is_string($input['csrf']??null)?$input['csrf']:null,$_SERVER['HTTP_ORIGIN']??null,$config->origin);
        if(($_SERVER['HTTP_ORIGIN']??'')!==$config->origin)throw new Failure(419);
        unset($input['csrf']);$input=\SanIE\Pilot\ProfileWrites::input($input);
        $transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        $result=\SanIE\Pilot\ProfileWrites::change($transport,$user['id'],$input);
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/budgets/mutate'){
        if(!\SanIE\Pilot\BudgetMutations::enabled()||$method!=='POST')throw new Failure(405);
        if($_GET)throw new Failure(400);
        $raw=file_get_contents('php://input',false,null,0,8193);if(strlen($raw)>8192)throw new Failure(400);
        $input=json_decode($raw,true);if(!is_array($input))throw new Failure(400);
        Sessions::start($config->origin);
        Sessions::csrf(is_string($input['csrf']??null)?$input['csrf']:null,$_SERVER['HTTP_ORIGIN']??null,$config->origin);
        if(($_SERVER['HTTP_ORIGIN']??'')!==$config->origin)throw new Failure(419);
        unset($input['csrf']);$input=\SanIE\Pilot\BudgetMutations::input($input);
        $transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        $result=\SanIE\Pilot\BudgetMutations::change($transport,$user['id'],$input);
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/budgets/excel/export'){
        if(!\SanIE\Pilot\BudgetMutations::enabled()||$method!=='GET')throw new Failure(405);
        if(array_diff(array_keys($_GET),['month'])||!is_string($_GET['month']??null))throw new Failure(400);
        Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        require_once __DIR__.'/src/BudgetExcel.php';
        $meta=\SanIE\Pilot\BudgetExcel::validateMonth($_GET['month']);
        $data=(new Reads($transport))->budgets($user['id']);
        $bytes=\SanIE\Pilot\BudgetExcel::exportWorkbook($data,$meta['month']);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="SanIE-Budgets-'.$meta['month'].'.xlsx"');
        header('Cache-Control: private, no-store');
        header('Content-Length: '.strlen($bytes));
        echo $bytes;exit;
    }
    if($path==='/sanie/backend/api/budgets/excel/preview'){
        if(!\SanIE\Pilot\BudgetMutations::enabled()||$method!=='POST')throw new Failure(405);
        if($_GET)throw new Failure(400);
        Sessions::start($config->origin);
        $csrf=$_SERVER['HTTP_X_CSRF_TOKEN']??($_POST['csrf']??null);
        Sessions::csrf(is_string($csrf)?$csrf:null,$_SERVER['HTTP_ORIGIN']??null,$config->origin);
        if(($_SERVER['HTTP_ORIGIN']??'')!==$config->origin)throw new Failure(419);
        $file=$_FILES['file']??null;
        if(!is_array($file)||($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name']??''))throw new Failure(400,'VALIDATION_ERROR');
        if((int)($file['size']??0)<=0||(int)$file['size']>2*1024*1024)throw new Failure(400,'VALIDATION_ERROR');
        if(strtolower(pathinfo((string)($file['name']??''),PATHINFO_EXTENSION))!=='xlsx')throw new Failure(400,'VALIDATION_ERROR');
        $bytes=file_get_contents($file['tmp_name']);
        if(!is_string($bytes))throw new Failure(400,'VALIDATION_ERROR');
        $transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        require_once __DIR__.'/src/BudgetExcel.php';
        $data=(new Reads($transport))->budgets($user['id']);
        $preview=\SanIE\Pilot\BudgetExcel::parseAndPreview($bytes,$data);
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$preview],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/budgets/excel/import'){
        if(!\SanIE\Pilot\BudgetMutations::enabled()||$method!=='POST')throw new Failure(405);
        if($_GET)throw new Failure(400);
        $raw=file_get_contents('php://input',false,null,0,262145);if(strlen($raw)>262144)throw new Failure(400,'VALIDATION_ERROR');
        $input=json_decode($raw,true);if(!is_array($input))throw new Failure(400,'VALIDATION_ERROR');
        Sessions::start($config->origin);
        Sessions::csrf(is_string($input['csrf']??null)?$input['csrf']:null,$_SERVER['HTTP_ORIGIN']??null,$config->origin);
        if(($_SERVER['HTTP_ORIGIN']??'')!==$config->origin)throw new Failure(419);
        unset($input['csrf']);
        require_once __DIR__.'/src/BudgetExcel.php';
        $validated=\SanIE\Pilot\BudgetExcel::validateImportInput($input);
        $transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        $result=\SanIE\Pilot\BudgetExcel::commitImport($transport,$user['id'],$validated);
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/transactions/mutate'){
        if($method!=='POST'||$_GET)throw new Failure(405);
        $raw=file_get_contents('php://input',false,null,0,8193);if(strlen($raw)>8192)throw new Failure(400);
        $input=json_decode($raw,true);if(!is_array($input))throw new Failure(400);
        Sessions::start($config->origin);Sessions::csrf(is_string($input['csrf']??null)?$input['csrf']:null,$_SERVER['HTTP_ORIGIN']??null,$config->origin);
        if(($_SERVER['HTTP_ORIGIN']??'')!==$config->origin)throw new Failure(419);unset($input['csrf']);
        $input=\SanIE\Pilot\TransactionMutations::input($input);if(!\SanIE\Pilot\TransactionMutations::allowed($input['action']))throw new Failure(405);
        $transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        $result=\SanIE\Pilot\TransactionRecovery::run($transport,$user['id'],$input);
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/transactions/recovery'){
        if($method!=='GET'||$_GET)throw new Failure(405);Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>\SanIE\Pilot\TransactionRecovery::inspect($transport,$user['id'])],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/tasks/mutate'){
        if($method!=='POST'||$_GET)throw new Failure(405);
        $raw=file_get_contents('php://input',false,null,0,65537);if(strlen($raw)>65536)throw new Failure(400,'VALIDATION_ERROR');
        $input=json_decode($raw,true);if(!is_array($input))throw new Failure(400,'VALIDATION_ERROR');
        Sessions::start($config->origin);Sessions::csrf(is_string($input['csrf']??null)?$input['csrf']:null,$_SERVER['HTTP_ORIGIN']??null,$config->origin);
        if(($_SERVER['HTTP_ORIGIN']??null)!==$config->origin)throw new Failure(419);unset($input['csrf']);
        $transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        $result=\SanIE\Pilot\TaskMutations::run($transport,$user['id'],$input);
        require_once __DIR__.'/src/WebsiteTasksProvider.php';
        $mapped=\SanIE\Pilot\WebsiteTasksProvider::map(['user_id'=>$user['id'],'tasks'=>[$result['task']]]);if(count($mapped)!==1)throw new Failure(503,'UNKNOWN_OUTCOME');
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>['task'=>$mapped[0],'replayed'=>$result['replayed']]],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/tasks/outcome'){
        if($method!=='GET'||$_GET)throw new Failure(405);Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>\SanIE\Pilot\TaskMutations::recover($transport,$user['id'])],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/transactions/report.pdf'){
        if($method!=='POST'||$_GET)throw new Failure(405);
        $raw=file_get_contents('php://input',false,null,0,8193);if(strlen($raw)>8192)throw new Failure(400);
        $input=json_decode($raw,true);if(!is_array($input))throw new Failure(400);
        Sessions::start($config->origin);Sessions::csrf(is_string($input['csrf']??null)?$input['csrf']:null,$_SERVER['HTTP_ORIGIN']??null,$config->origin);
        if(($_SERVER['HTTP_ORIGIN']??null)!==$config->origin)throw new Failure(419);unset($input['csrf']);
        $transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        require_once __DIR__.'/src/TransactionReportPdf.php';$report=\SanIE\Pilot\TransactionReportPdf::class;$range=$report::range($input);
        $history=(new Reads($transport))->dashboard($user['id'],$range['start'],$range['end'],true);
        $context=\SanIE\Pilot\TransactionMutations::context($transport,$user['id']);
        if($context['data_generation']!==$history['data_generation'])throw new Failure(409);
        $bytes=$report::pdf($report::data($history['transactions'],$range,$context));
        header('Content-Type: application/pdf');header('Content-Disposition: inline; filename="'.$report::filename($range).'"');header('Cache-Control: private, no-store');header('Content-Length: '.strlen($bytes));echo $bytes;exit;
    }
    if($path==='/sanie/backend/api/accounts/mutate'){
        require_once __DIR__.'/src/AccountManagement.php';
        if($method!=='POST'||!\SanIE\Pilot\AccountManagement::enabled())throw new Failure(405);
        if($_GET)throw new Failure(400);$raw=file_get_contents('php://input',false,null,0,8193);if(strlen($raw)>8192)throw new Failure(400);$input=json_decode($raw,true);if(!is_array($input))throw new Failure(400);
        Sessions::start($config->origin);Sessions::csrf(is_string($input['csrf']??null)?$input['csrf']:null,$_SERVER['HTTP_ORIGIN']??null,$config->origin);if(($_SERVER['HTTP_ORIGIN']??null)!==$config->origin)throw new Failure(419);unset($input['csrf']);
        $transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        $result=\SanIE\Pilot\AccountManagement::run($config,$transport,$user['id'],$input);
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/accounts/manage-context'){
        if($method!=='GET'||array_diff(array_keys($_GET),['id'])||(isset($_GET['id'])&&!\SanIE\Pilot\uuid($_GET['id'])))throw new Failure(400);
        Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        $result=\SanIE\Pilot\AccountManagement::context($transport,$user['id'],$_GET['id']??null);
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/accounts/outcome'){
        if($method!=='GET'||count($_GET)!==3||array_diff(array_keys($_GET),['request_id','generation','owner_id'])||!\SanIE\Pilot\uuid($_GET['owner_id']??null)||!\SanIE\Pilot\uuid($_GET['request_id']??null)||!is_string($_GET['generation']??null)||!preg_match('/^[1-9][0-9]{0,15}$/D',$_GET['generation']))throw new Failure(400);
        Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        if($_GET['owner_id']!==$user['id'])throw new Failure(401,'UNAUTHENTICATED');
        $result=\SanIE\Pilot\AccountManagement::outcome($config,$transport,$user['id'],$_GET['request_id'],(int)$_GET['generation']);
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/accounts/statement.pdf'){
        if($method!=='POST'||$_GET)throw new Failure(405);
        $raw=file_get_contents('php://input',false,null,0,8193);if(strlen($raw)>8192)throw new Failure(400);
        $input=json_decode($raw,true);if(!is_array($input))throw new Failure(400);
        Sessions::start($config->origin);Sessions::csrf(is_string($input['csrf']??null)?$input['csrf']:null,$_SERVER['HTTP_ORIGIN']??null,$config->origin);
        if(($_SERVER['HTTP_ORIGIN']??null)!==$config->origin)throw new Failure(419);unset($input['csrf']);
        require_once __DIR__.'/src/AccountStatementPdf.php';
        $range=\SanIE\Pilot\TransactionReportPdf::range($input);
        if(array_diff(array_keys($input),['account_id','period','date','month','year','from','to'])||!\SanIE\Pilot\uuid($input['account_id']??null))throw new Failure(400);
        $transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        $reads=new Reads($transport);$data=$reads->pilot($user['id']);$history=$reads->dashboard($user['id'],null,null,true,$data);
        if($data['data_generation']!==$history['data_generation'])throw new Failure(409);
        $statement=\SanIE\Pilot\AccountStatementPdf::data($data['accounts'],$history['transactions'],$input['account_id'],$range);
        $bytes=\SanIE\Pilot\AccountStatementPdf::pdf($statement);
        header('Content-Type: application/pdf');header('Content-Disposition: inline; filename="SanIE-Account-'.$range['period'].'-'.($range['start']??'overall').'.pdf"');header('Cache-Control: private, no-store');header('Content-Length: '.strlen($bytes));echo $bytes;exit;
    }
    if(in_array($path,['/sanie/backend/api/karobar/mutate','/sanie/backend/api/karobar/prepare','/sanie/backend/api/karobar/recovery','/sanie/backend/api/karobar/replay','/sanie/backend/api/karobar/mutation-context'],true)){
        if(!\SanIE\Pilot\KarobarMutations::available())throw new Failure(405);
        $context=str_ends_with($path,'/mutation-context');$inspect=str_ends_with($path,'/recovery')||$context;
        if($_GET||$method!==($inspect?'GET':'POST'))throw new Failure(405);
        $input=[];
        Sessions::start($config->origin);
        if(!$inspect){
            $raw=file_get_contents('php://input',false,null,0,8193);if(strlen($raw)>8192)throw new Failure(400,'VALIDATION_ERROR');
            $input=json_decode($raw,true);if(!is_array($input))throw new Failure(400,'VALIDATION_ERROR');
            Sessions::csrf(is_string($input['csrf']??null)?$input['csrf']:null,$_SERVER['HTTP_ORIGIN']??null,$config->origin);
            if(($_SERVER['HTTP_ORIGIN']??'')!==$config->origin)throw new Failure(419);unset($input['csrf']);
            if(str_ends_with($path,'/mutate')||str_ends_with($path,'/prepare')){$input=\SanIE\Pilot\KarobarMutations::input($input);if(!\SanIE\Pilot\KarobarMutations::allowed($input['action']))throw new Failure(405);}
            elseif(count($input)!==1||!\SanIE\Pilot\uuid($input['request_id']??null))throw new Failure(400,'VALIDATION_ERROR');
        }
        $transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();
        if($context){$profile=\SanIE\Pilot\KarobarMutations::row($transport,$user['id'],'profiles',$user['id']);$accounts=$transport->request('GET','/rest/v1/accounts?'.http_build_query(['user_id'=>'eq.'.$user['id'],'deleted_at'=>'is.null','is_active'=>'eq.true','select'=>'id,user_id,name,is_active,deleted_at','limit'=>10001]),null,$_SESSION['auth']['access']);if(count($accounts)>10000)throw new Failure();foreach($accounts as$a)if(($a['user_id']??null)!==$user['id']||!\SanIE\Pilot\uuid($a['id']??null)||($a['is_active']??null)!==true||($a['deleted_at']??null)!==null||!is_string($a['name']??null))throw new Failure();header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>['data_generation'=>$profile['data_generation'],'accounts'=>$accounts,'capabilities'=>\SanIE\Pilot\KarobarMutations::capabilities()]],JSON_THROW_ON_ERROR);exit;}
        try{$result=$inspect?\SanIE\Pilot\KarobarRecovery::inspect($user['id']):(str_ends_with($path,'/replay')?\SanIE\Pilot\KarobarRecovery::replay($transport,$user['id'],$input['request_id']):(str_ends_with($path,'/prepare')?\SanIE\Pilot\KarobarRecovery::prepare($transport,$user['id'],$input):\SanIE\Pilot\KarobarRecovery::run($transport,$user['id'],$input)));}
        catch(Failure $e){http_response_code($e->status);header('Content-Type: application/json');echo json_encode(['success'=>false,'message'=>'Karobar change unavailable. Review saved request before retrying.','code'=>in_array($e->reason,['VALIDATION_ERROR','CONFLICT','NOT_FOUND','INVALID_STATE','INSUFFICIENT_FUNDS','FORBIDDEN_REFERENCE','DATA_GENERATION_MISMATCH','IDEMPOTENCY_MISMATCH','UNKNOWN_OUTCOME','PENDING_OUTCOME','READ_ONLY_RECOVERY_REQUIRED','RECOVERY_UNAVAILABLE'],true)?$e->reason:'UNAVAILABLE']);exit;}
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if ($method!=='GET') throw new Failure(405); // Other website mutation endpoints remain blocked.
    if($path==='/sanie/backend/api/settings'){
        if($_GET)throw new Failure(400);Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();if(session_status()===PHP_SESSION_ACTIVE&&!isset($pilotFixtureTransport))session_write_close();
        require_once __DIR__.'/src/WebsiteSettingsProvider.php';$result=\SanIE\Pilot\WebsiteSettingsProvider::read($transport,$user);
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if(in_array($path,['/sanie/backend/api/notifications','/sanie/backend/api/notifications/unread-count'],true)){
        require_once __DIR__.'/src/WebsiteNotificationsProvider.php';$provider=\SanIE\Pilot\WebsiteNotificationsProvider::class;
        $countOnly=str_ends_with($path,'/unread-count');if($countOnly&&$_GET)throw new Failure(400);$query=$provider::query($_GET);
        Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();if(session_status()===PHP_SESSION_ACTIVE&&!isset($pilotFixtureTransport))session_write_close();
        $result=$provider::read($transport,$user['id'],$query,$countOnly);
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/recurring-transactions'||preg_match('#^/sanie/backend/api/recurring-transactions/([0-9a-f-]{36})$#D',(string)$path,$recurringDetail)){
        if($_GET)throw new Failure(400);
        if(isset($recurringDetail[1])&&!\SanIE\Pilot\uuid($recurringDetail[1]))throw new Failure(400);
        Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();if(session_status()===PHP_SESSION_ACTIVE&&!isset($pilotFixtureTransport))session_write_close();
        require_once __DIR__.'/src/WebsiteRecurringProvider.php';$result=\SanIE\Pilot\WebsiteRecurringProvider::map((new Reads($transport))->recurring($user['id']));
        if(isset($recurringDetail[1])){$matches=array_values(array_filter($result,fn($r)=>$r['id']===$recurringDetail[1]));if(count($matches)!==1)throw new Failure(404);$result=$matches[0];}
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/people'||$path==='/sanie/backend/api/karobar'||in_array($path,['/sanie/backend/api/karobar/dashboard','/sanie/backend/api/karobar/reports','/sanie/backend/api/karobar/snapshot'],true)
        ||preg_match('#^/sanie/backend/api/people/([0-9a-f-]{36})(/ledger)?$#D',(string)$path,$personDetail)
        ||preg_match('#^/sanie/backend/api/karobar/([0-9a-f-]{36})$#D',(string)$path,$karobarDetail)){
        require_once __DIR__.'/src/WebsiteKarobarProvider.php';$provider=\SanIE\Pilot\WebsiteKarobarProvider::class;
        $allowed=$path==='/sanie/backend/api/people'?['status','search','page','limit']:
            (($path==='/sanie/backend/api/karobar'||isset($personDetail[2]))?['type','person_id','start_date','end_date','search','page','limit']:($path==='/sanie/backend/api/karobar/reports'?['report_type']:[]));
        $query=$provider::query($_GET,$allowed);
        if(isset($query['report_type'])&&$query['report_type']!=='all')throw new Failure(400);
        if(isset($personDetail[1])&&!\SanIE\Pilot\uuid($personDetail[1]))throw new Failure(400);
        if(isset($karobarDetail[1])&&!\SanIE\Pilot\uuid($karobarDetail[1]))throw new Failure(400);
        Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();if(session_status()===PHP_SESSION_ACTIVE&&!isset($pilotFixtureTransport))session_write_close();
        $mapped=$provider::map((new Reads($transport))->karobar($user['id']));
        if(isset($personDetail[1])){
            if(isset($query['person_id'])&&$query['person_id']!==$personDetail[1])throw new Failure(400);
            $person=$provider::person($mapped,$personDetail[1],$query);$result=isset($personDetail[2])?$person:$person['person'];
        }elseif(isset($karobarDetail[1])){
            $found=array_values(array_filter($mapped['transactions'],fn($r)=>$r['id']===$karobarDetail[1]));if(count($found)!==1)throw new Failure(404);$result=$found[0];
        }else $result=match($path){'/sanie/backend/api/people'=>$provider::page($mapped['people'],$query,'people'),'/sanie/backend/api/karobar'=>$provider::page($mapped['transactions'],$query,'transactions'),'/sanie/backend/api/karobar/dashboard'=>$mapped['overview'],'/sanie/backend/api/karobar/snapshot'=>array_diff_key($mapped,['histories'=>true]),default=>$mapped['reports']};
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/tasks'||$path==='/sanie/backend/api/tasks/deleted'
        ||preg_match('#^/sanie/backend/api/tasks/([0-9a-f-]{36})$#D',(string)$path,$taskDetail)){
        if($_GET)throw new Failure(400);
        if(isset($taskDetail[1])&&!\SanIE\Pilot\uuid($taskDetail[1]))throw new Failure(400);
        Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();if(session_status()===PHP_SESSION_ACTIVE&&!isset($pilotFixtureTransport))session_write_close();
        $deleted=$path==='/sanie/backend/api/tasks/deleted';
        require_once __DIR__.'/src/WebsiteTasksProvider.php';
        $result=\SanIE\Pilot\WebsiteTasksProvider::map((new Reads($transport))->tasks($user['id'],$deleted),$deleted);
        if(isset($taskDetail[1])){
            $matches=array_values(array_filter($result,fn($task)=>$task['id']===$taskDetail[1]));
            if(count($matches)!==1)throw new Failure(404);$result=$matches[0];
        }
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/goals'||preg_match('#^/sanie/backend/api/goals/([0-9a-f-]{36})(/contributions)?$#D',(string)$path,$goalDetail)){
        if($_GET)throw new Failure(400);
        if(isset($goalDetail[1])&&!\SanIE\Pilot\uuid($goalDetail[1]))throw new Failure(400);
        Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();if(session_status()===PHP_SESSION_ACTIVE&&!isset($pilotFixtureTransport))session_write_close();
        require_once __DIR__.'/src/WebsiteGoalsProvider.php';
        $mapped=\SanIE\Pilot\WebsiteGoalsProvider::map((new Reads($transport))->goals($user['id']));$result=$mapped['goals'];
        if(isset($goalDetail[1])){
            $goal=null;foreach($mapped['goals'] as $row)if($row['id']===$goalDetail[1]){$goal=$row;break;}
            if($goal===null)throw new Failure(404);
            $result=isset($goalDetail[2])?$mapped['history'][$goal['id']]:$goal;
        }
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/budgets'){
        if(array_diff(array_keys($_GET),['month'])||!is_string($_GET['month']??null))throw new Failure(400);
        Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();if(session_status()===PHP_SESSION_ACTIVE&&!isset($pilotFixtureTransport))session_write_close();
        if(!preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D',$_GET['month']))throw new Failure(400);
        $monthStart=$_GET['month'].'-01';$monthEnd=(new DateTimeImmutable($monthStart,new DateTimeZone('Asia/Kathmandu')))->format('Y-m-t');
        $reads=new Reads($transport);$data=$reads->budgets($user['id'],true);$history=$reads->dashboard($user['id'],$monthStart,$monthEnd,true,$data);
        if($data['data_generation']!==$history['data_generation'])throw new Failure(409);
        require_once __DIR__.'/src/WebsiteBudgetsProvider.php';
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>(\SanIE\Pilot\WebsiteBudgetsProvider::month($data,$history['transactions'],$_GET['month'])+['data_generation'=>$data['data_generation']])],JSON_THROW_ON_ERROR);exit;
    }
    if($path==='/sanie/backend/api/categories'||$path==='/sanie/backend/api/subcategories'
        ||preg_match('#^/sanie/backend/api/categories/([0-9a-f-]{36})$#D',(string)$path,$categoryDetail)){
        Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();if(session_status()===PHP_SESSION_ACTIVE&&!isset($pilotFixtureTransport))session_write_close();
        $reads=new Reads($transport);$data=$reads->pilot($user['id'],true);$history=$reads->dashboard($user['id'],null,null,true,$data);
        if($data['data_generation']!==$history['data_generation'])throw new Failure(409);
        require_once __DIR__.'/src/WebsiteCategoriesProvider.php';
        $provider=\SanIE\Pilot\WebsiteCategoriesProvider::class;$rows=$provider::map($data,$history['transactions']);
        $stats=$provider::statistics($rows);
        if(isset($categoryDetail[1])){
            if(!\SanIE\Pilot\uuid($categoryDetail[1]))throw new Failure(400);
            $matches=array_values(array_filter($provider::filter($rows,['status'=>'']),fn($c)=>$c['id']===$categoryDetail[1]));
            if(count($matches)!==1)throw new Failure(404);$result=$matches[0];
        }elseif($path==='/sanie/backend/api/subcategories'){
            if(!\SanIE\Pilot\uuid($_GET['category_id']??null))throw new Failure(400);
            $result=[];foreach($provider::filter($rows,$_GET) as$c)if($c['id']===$_GET['category_id'])$result=$c['subcategories'];
        }else $result=$provider::filter($rows,$_GET);
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result,'statistics'=>$stats,'data_generation'=>$data['data_generation']],JSON_THROW_ON_ERROR);exit;
    }
    if(preg_match('#^/sanie/backend/api/accounts/([0-9a-f-]{36})/detail$#D',$path,$accountMatch)){
        if($_GET||!\SanIE\Pilot\uuid($accountMatch[1]))throw new Failure(400);
        Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();if(session_status()===PHP_SESSION_ACTIVE&&!isset($pilotFixtureTransport))session_write_close();
        $reads=new Reads($transport);$data=$reads->pilot($user['id']);$history=$reads->dashboard($user['id'],null,null,true,$data);
        if($data['data_generation']!==$history['data_generation'])throw new Failure(409);
        require_once __DIR__.'/src/AccountStatementPdf.php';
        $result=\SanIE\Pilot\AccountStatementPdf::data($data['accounts'],$history['transactions'],$accountMatch[1],\SanIE\Pilot\TransactionReportPdf::range(['period'=>'overall','account_id'=>$accountMatch[1]]));
        $result['account']['account_number']=\SanIE\Pilot\AccountManagement::accountNumber($transport,$user['id'],$accountMatch[1],$result['account']['version']);
        $result['rows']=array_slice($result['rows'],0,20);
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$result],JSON_THROW_ON_ERROR);exit;
    }
    if ($path==='/sanie/backend/api/accounts/overview') {
        Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();if(session_status()===PHP_SESSION_ACTIVE&&!isset($pilotFixtureTransport))session_write_close();
        $reads=new Reads($transport);$data=$reads->pilot($user['id']);$history=$reads->dashboard($user['id'],null,null,true,$data);
        if($data['data_generation']!==$history['data_generation'])throw new Failure(409);
        require_once __DIR__.'/src/WebsiteAccountsProvider.php';
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>\SanIE\Pilot\WebsiteAccountsProvider::overview($data['accounts'],$history['transactions'])],JSON_THROW_ON_ERROR);exit;
    }
    if ($path==='/sanie/backend/api/transactions/query' || preg_match('#^/sanie/backend/api/transactions/([0-9a-f-]{36})$#D',(string)$path,$detail)) {
        Sessions::start($config->origin);$transport=$pilotFixtureTransport??new HttpTransport($config);$user=(new Auth($transport))->user();if(session_status()===PHP_SESSION_ACTIVE&&!isset($pilotFixtureTransport))session_write_close();
        $history=(new Reads($transport))->dashboard($user['id'],null,null,true);
        require_once __DIR__.'/src/WebsiteTransactionsProvider.php';
        if(isset($detail[1])){
            if(!\SanIE\Pilot\uuid($detail[1]))throw new Failure(400);
            $data=null;foreach($history['transactions'] as $row)if($row['id']===$detail[1]){$data=$row;break;}
            if($data===null)throw new Failure(404);
        } else {
            $context=\SanIE\Pilot\TransactionMutations::context($transport,$user['id']);
            $metadata=(new Reads($transport))->transactionMetadata($user['id']);
            $byId=[];foreach($metadata as $r)$byId[$r['id']]=$r;
            $context['transfer_correction_capabilities']=\SanIE\Pilot\TransferCorrections::capabilities();
            foreach($history['transactions'] as &$r){$raw=$byId[$r['id']]??null;if(!$raw)throw new Failure(409);$r['ordinary_editable']=\SanIE\Pilot\TransactionMutations::ordinary($raw);$r['transfer_correctable']=\SanIE\Pilot\TransferCorrections::eligible($raw,$metadata);$r['payment_method']=$raw['payment_method'];}unset($r);
            $last=$transport->request('GET','/rest/v1/profiles?'.http_build_query(['id'=>'eq.'.$user['id'],'select'=>'id,data_generation','limit'=>2]),null,$_SESSION['auth']['access']);
            if(count($last)!==1||$last[0]['data_generation']!==$history['data_generation']||$context['data_generation']!==$history['data_generation'])throw new Failure(409,'DATA_GENERATION_MISMATCH');
            $data=\SanIE\Pilot\WebsiteTransactionsProvider::page($history['transactions'],$_GET)+['options'=>$context];
        }
        header('Content-Type: application/json');echo json_encode(['success'=>true,'data'=>$data],JSON_THROW_ON_ERROR);exit;
    }
    if ($path==='/sanie/backend/api/dashboard') {
        $dashboardStarted=microtime(true);
        $sessionStarted=microtime(true);
        Sessions::start($config->origin);
        \SanIE\Pilot\Timings::mark('session',$sessionStarted);
        $transport=$pilotFixtureTransport??new HttpTransport($config);
        $authStarted=microtime(true);
        $user=(new Auth($transport))->user();if(session_status()===PHP_SESSION_ACTIVE&&!isset($pilotFixtureTransport))session_write_close();
        \SanIE\Pilot\Timings::mark('authentication',$authStarted);
        $today=new DateTimeImmutable('now',new DateTimeZone('Asia/Kathmandu'));
        $start=$_GET['start_date']??$today->format('Y-m-01'); $end=$_GET['end_date']??$today->format('Y-m-t');
        if (!is_string($start)||!is_string($end)) throw new Failure(400);
        require_once __DIR__.'/src/WebsiteDashboardProvider.php';
        header('Content-Type: application/json');
        $result=(new Reads($transport))->dashboard($user['id'],$start,$end);
        $responseStarted=microtime(true);
        $json=json_encode(['success'=>true,'data'=>WebsiteDashboardProvider::map($result,$start,$end)],JSON_THROW_ON_ERROR);
        \SanIE\Pilot\Timings::mark('response',$responseStarted);
        \SanIE\Pilot\Timings::mark('dashboard',$dashboardStarted);
        \SanIE\Pilot\Timings::emit();
        echo $json; exit;
    }
    if ($path==='/sanie/frontend/' || $path==='/sanie/frontend/index.html') {
        Sessions::start($config->origin); $user=[];
        if (isset($_SESSION['auth'])) {
            try { $user=(new Auth($pilotFixtureTransport??new HttpTransport($config)))->user(); }
            catch (Failure $e) { if ($e->status!==401) throw $e; }
        }
        $html=file_get_contents(dirname(__DIR__,2).'/frontend/index.html');
        // Quick Add belongs to app.js: invalidate older capability bindings too.
        $html=preg_replace('#assets/js/app\.js(?:\?[^" ]*)?#','assets/js/app.js?v='.hash_file('sha256',dirname(__DIR__,2).'/frontend/assets/js/app.js'),$html);
        $html=preg_replace('#assets/js/dashboard\.js(?:\?[^" ]*)?#','assets/js/dashboard.js?v='.hash_file('sha256',dirname(__DIR__,2).'/frontend/assets/js/dashboard.js'),$html);
        $html=preg_replace('#assets/js/budgets\.js(?:\?[^" ]*)?#','assets/js/budgets.js?v='.hash_file('sha256',dirname(__DIR__,2).'/frontend/assets/js/budgets.js'),$html);
        // PWA installation is disabled on this isolated development origin.
        $html=str_replace('<link rel="manifest" href="manifest.webmanifest">','',$html);
        // Do not register a service worker or run legacy offline replay on this provider origin.
        $html=preg_replace('#<script defer src="assets/js/(?:sync-engine|pwa-controller|offline-storage)\.js[^" ]*"></script>#','',$html);
        require_once __DIR__.'/src/ProfileIdentity.php';
        $csrfToken=$_SESSION['csrf'];if(session_status()===PHP_SESSION_ACTIVE&&!isset($pilotFixtureTransport))session_write_close();
        $identity=\SanIE\Pilot\ProfileIdentity::read($pilotFixtureTransport??new HttpTransport($config),$user);
        $bootstrap=json_encode(['id'=>$user['id']??null,'csrf'=>$csrfToken,'account_metadata_writes_enabled'=>\SanIE\Pilot\AccountManagement::enabled(),'account_capabilities'=>\SanIE\Pilot\AccountManagement::capabilities(),'transaction_capabilities'=>\SanIE\Pilot\TransactionMutations::capabilities(),'karobar_capabilities'=>\SanIE\Pilot\KarobarMutations::capabilities(),'tasks_writes_enabled'=>\SanIE\Pilot\TaskMutations::enabled(),'budget_writes_enabled'=>\SanIE\Pilot\BudgetMutations::enabled(),'notification_read_state_enabled'=>\SanIE\Pilot\NotificationReadState::enabled(),'category_metadata_writes_enabled'=>\SanIE\Pilot\CategoryMutations::enabled(),'category_create_writes_enabled'=>\SanIE\Pilot\CategoryMutations::createEnabled(),'subcategory_create_writes_enabled'=>\SanIE\Pilot\CategoryMutations::subcategoryCreateEnabled(),'profile_writes_enabled'=>\SanIE\Pilot\ProfileWrites::enabled(),
            'first_name'=>$identity['first_name'],'last_name'=>$identity['last_name'],'full_name'=>$identity['full_name'],
            'debug'=>getenv('SANIE_WEBSITE_DEBUG')==='1',
            'email'=>is_string($user['email']??null)?$user['email']:''],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR);
        $bridgeVersion=hash_file('sha256',__DIR__.'/assets/website-provider.js');
        $txVersion=hash_file('sha256',__DIR__.'/assets/website-transactions.js');
        $accountsVersion=hash_file('sha256',__DIR__.'/assets/website-accounts.js');$accountManagementVersion=hash_file('sha256',__DIR__.'/assets/website-account-management.js');
        $categoriesVersion=hash_file('sha256',__DIR__.'/assets/website-categories.js');
        $categoryMutationsVersion=hash_file('sha256',__DIR__.'/assets/website-category-mutations.js');
        $budgetsVersion=hash_file('sha256',__DIR__.'/assets/website-budgets.js');
        $goalsVersion=hash_file('sha256',__DIR__.'/assets/website-goals.js');
        $tasksVersion=hash_file('sha256',__DIR__.'/assets/website-tasks.js');
        $settingsVersion=hash_file('sha256',__DIR__.'/assets/website-settings.js');
        $notificationsVersion=hash_file('sha256',__DIR__.'/assets/website-notifications.js');
        $recurringVersion=hash_file('sha256',__DIR__.'/assets/website-recurring.js');
        $karobarVersion=hash_file('sha256',__DIR__.'/assets/website-karobar.js');
        $bridgeUrl=defined('SANIE_DEFAULT_SUPABASE_ENTRY')?'/sanie/frontend/assets/js/website-provider.js':'/pilot/assets/website-provider.js';
        $html=str_replace('<!-- Application configuration, utilities, and services -->','<script>window.SANIE_LOCAL_PROVIDER='.$bootstrap.';</script><script defer src="'.$bridgeUrl.'?v='.$bridgeVersion.'"></script><script defer src="/sanie/frontend/assets/js/website-transactions.js?v='.$txVersion.'"></script><script defer src="/sanie/frontend/assets/js/website-accounts.js?v='.$accountsVersion.'"></script><script defer src="/sanie/frontend/assets/js/website-account-management.js?v='.$accountManagementVersion.'"></script><script defer src="/sanie/frontend/assets/js/website-categories.js?v='.$categoriesVersion.'"></script><script defer src="/sanie/frontend/assets/js/website-budgets.js?v='.$budgetsVersion.'"></script><!-- Application configuration, utilities, and services -->',$html);
        $html=str_replace('<!-- Application configuration, utilities, and services -->','<script defer src="/sanie/frontend/assets/js/website-category-mutations.js?v='.$categoryMutationsVersion.'"></script><script defer src="/sanie/frontend/assets/js/website-goals.js?v='.$goalsVersion.'"></script><!-- Application configuration, utilities, and services -->',$html);
        $html=str_replace('<!-- Application configuration, utilities, and services -->','<script defer src="/sanie/frontend/assets/js/website-tasks.js?v='.$tasksVersion.'"></script><!-- Application configuration, utilities, and services -->',$html);
        $html=str_replace('<!-- Application configuration, utilities, and services -->','<script defer src="/sanie/frontend/assets/js/website-karobar.js?v='.$karobarVersion.'"></script><!-- Application configuration, utilities, and services -->',$html);
        $html=str_replace('<!-- Application configuration, utilities, and services -->','<script defer src="/sanie/frontend/assets/js/website-recurring.js?v='.$recurringVersion.'"></script><!-- Application configuration, utilities, and services -->',$html);
        $html=str_replace('<!-- Application configuration, utilities, and services -->','<script defer src="/sanie/frontend/assets/js/website-settings.js?v='.$settingsVersion.'"></script><!-- Application configuration, utilities, and services -->',$html);
        $html=str_replace('<!-- Application configuration, utilities, and services -->','<script defer src="/sanie/frontend/assets/js/website-notifications.js?v='.$notificationsVersion.'"></script><!-- Application configuration, utilities, and services -->',$html);
        header('Content-Type: text/html; charset=utf-8'); echo $html; exit;
    }
    if (preg_match('#^/sanie/frontend/assets/(?:css|js|favicon|images|fonts)/[a-zA-Z0-9_./-]+\.(?:css|js|png|svg|ico|jpg|jpeg|webp|woff2?)$#D',(string)$path)
        && !str_contains($path,'..')) {
        $file=match($path){'/sanie/frontend/assets/js/website-settings.js'=>__DIR__.'/assets/website-settings.js','/sanie/frontend/assets/js/website-notifications.js'=>__DIR__.'/assets/website-notifications.js','/sanie/frontend/assets/js/website-recurring.js'=>__DIR__.'/assets/website-recurring.js','/sanie/frontend/assets/js/website-karobar.js'=>__DIR__.'/assets/website-karobar.js','/sanie/frontend/assets/js/website-tasks.js'=>__DIR__.'/assets/website-tasks.js','/sanie/frontend/assets/js/website-transactions.js'=>__DIR__.'/assets/website-transactions.js','/sanie/frontend/assets/js/website-accounts.js'=>__DIR__.'/assets/website-accounts.js','/sanie/frontend/assets/js/website-account-management.js'=>__DIR__.'/assets/website-account-management.js','/sanie/frontend/assets/js/website-categories.js'=>__DIR__.'/assets/website-categories.js','/sanie/frontend/assets/js/website-category-mutations.js'=>__DIR__.'/assets/website-category-mutations.js','/sanie/frontend/assets/js/website-budgets.js'=>__DIR__.'/assets/website-budgets.js','/sanie/frontend/assets/js/website-goals.js'=>__DIR__.'/assets/website-goals.js','/sanie/frontend/assets/js/website-provider.js'=>__DIR__.'/assets/website-provider.js',default=>dirname(__DIR__,2).substr($path,strlen('/sanie'))};
        if (!is_file($file)) throw new Failure(404);
        $ext=pathinfo($file,PATHINFO_EXTENSION);
        if(is_string($_GET['v']??null)&&preg_match('/^[a-f0-9]{64}$/D',$_GET['v'])&&hash_equals((string)hash_file('sha256',$file),$_GET['v']))header('Cache-Control: public, max-age=31536000, immutable');
        header('Content-Type: '.(['css'=>'text/css','js'=>'text/javascript','svg'=>'image/svg+xml','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','webp'=>'image/webp','ico'=>'image/x-icon','woff'=>'font/woff','woff2'=>'font/woff2'][$ext])); readfile($file); exit;
    }
    throw new Failure(404);
} catch (Failure $e) { http_response_code($e->status); if($e->status===419) header('HTTP/1.1 419 Form expired',true,419); header('Content-Type: application/json');$error=['success'=>false,'message'=>$e->status===401?'Sign-in required. Open /pilot/login.':'Local provider unavailable.'];if($path==='/sanie/backend/api/auth/login'&&$e->reason==='auth-invalid_credentials'){$error['code']='INVALID_CREDENTIALS';$error['message']='Email or password is incorrect.';}if(in_array($path,['/sanie/backend/api/tasks/mutate','/sanie/backend/api/tasks/outcome'],true)&&in_array($e->reason,['VALIDATION_ERROR','CONFLICT','NOT_FOUND','INVALID_STATE','UNAUTHENTICATED','UNKNOWN_OUTCOME','PENDING_OUTCOME','RECOVERY_UNAVAILABLE'],true))$error['code']=$e->reason;if(in_array($path,['/sanie/backend/api/categories/mutate','/sanie/backend/api/categories/recovery'],true)&&in_array($e->reason,['VALIDATION_ERROR','CONFLICT','NOT_FOUND','FORBIDDEN_REFERENCE','DATA_GENERATION_MISMATCH','IDEMPOTENCY_MISMATCH','INVALID_STATE','UNAUTHENTICATED','UNKNOWN_OUTCOME','RECOVERY_PENDING','RECOVERY_STALE','RECOVERY_UNAVAILABLE'],true))$error['code']=$e->reason;if(in_array($path,['/sanie/backend/api/transactions/mutate','/sanie/backend/api/transactions/recovery'],true)&&in_array($e->reason,['VALIDATION_ERROR','CONFLICT','NOT_FOUND','FORBIDDEN_REFERENCE','DATA_GENERATION_MISMATCH','IDEMPOTENCY_MISMATCH','INVALID_STATE','INSUFFICIENT_FUNDS','UNAUTHENTICATED','UNKNOWN_OUTCOME','PENDING_OUTCOME','READ_ONLY_RECOVERY_REQUIRED','RECOVERY_UNAVAILABLE'],true))$error['code']=$e->reason;if($path==='/sanie/backend/api/transactions/mutate'&&$e->status===400)$error['code']='VALIDATION_ERROR';if(str_starts_with($path,'/sanie/backend/api/accounts/')&&in_array($e->reason,['VALIDATION_ERROR','CONFLICT','DEFAULT_CONFLICT','DEFAULT_STATE_CONFLICT','DATA_GENERATION_MISMATCH','IDEMPOTENCY_MISMATCH','DUPLICATE_ACCOUNT','NONZERO_BALANCE','ACCOUNT_IN_USE','ACTIVE_RECURRING','REPLACEMENT_REQUIRED','INVALID_STATE','NOT_FOUND','UNAUTHENTICATED','UNKNOWN_OUTCOME'],true))$error['code']=$e->reason;if(in_array($path,['/sanie/backend/api/budgets/mutate','/sanie/backend/api/budgets/excel/preview','/sanie/backend/api/budgets/excel/import'],true)&&in_array($e->reason,['VALIDATION_ERROR','ZERO_BUDGET_MIGRATION_REQUIRED','CONFLICT','NOT_FOUND','FORBIDDEN_REFERENCE','DATA_GENERATION_MISMATCH','IDEMPOTENCY_MISMATCH','BUDGET_SCOPE_OVERLAP','UNAUTHENTICATED','UNKNOWN_OUTCOME'],true)){$error['code']=$e->reason;$error['message']=match($e->reason){'ZERO_BUDGET_MIGRATION_REQUIRED'=>'Zero-budget allocations (Rs 0.00) were rejected by the database. Apply migration 20261227210000_budget_zero_amount_support.sql and try again. No budgets were imported.','BUDGET_SCOPE_OVERLAP'=>'A budget already exists for the selected category, subcategory, and date range.','DATA_GENERATION_MISMATCH','CONFLICT'=>'Your budget data is out of date. Refresh and try again.','IDEMPOTENCY_MISMATCH'=>'This saved budget request conflicts with an earlier request. Use Recover pending budget.','VALIDATION_ERROR'=>'Check the budget details and try again.','FORBIDDEN_REFERENCE'=>'The selected category or subcategory is unavailable.','NOT_FOUND'=>'The budget no longer exists. Refresh and try again.','UNAUTHENTICATED'=>'Sign-in required. Open /pilot/login.',default=>'The budget request could not be confirmed. Recover the saved request before trying again.'};}echo json_encode($error); }
