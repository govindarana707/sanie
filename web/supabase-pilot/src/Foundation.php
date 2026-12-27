<?php
declare(strict_types=1);

namespace SanIE\Pilot;

// Fixed labels and durations only; never include URLs, identities or response bodies.
final class Timings
{
    private static array $entries = [];
    public static function mark(string $label, float $started): void
    {
        self::duration($label,(microtime(true)-$started)*1000);
    }
    public static function duration(string $label,float $milliseconds):void
    {
        if (getenv('SANIE_DASHBOARD_TIMINGS') === '1') self::$entries[] = $label . ';dur=' . number_format(max(0,$milliseconds), 2, '.', '');
    }
    public static function emit(): void
    {
        if (self::$entries) header('Server-Timing: ' . implode(', ', self::$entries));
    }
}

final class Failure extends \RuntimeException
{
    public function __construct(public readonly int $status = 503, public readonly ?string $reason = null)
    {
        parent::__construct('Pilot request unavailable.'); // Never retain an upstream body or credentials.
    }
}

final class Config
{
    public function __construct(public readonly string $origin, public readonly string $url, public readonly string $key, public readonly bool $localDevelopment = false, public readonly bool $syncAcceptance = false)
    {
        $validOrigin = $syncAcceptance
            ? ($localDevelopment && $origin === 'http://localhost:58480')
            : ($localDevelopment
            ? $origin === 'http://localhost'
            : ($origin === 'https://sanie.govindarana.com.np' || preg_match('#^http://(?:127\.0\.0\.1|localhost)(?::[0-9]{2,5})?$#D', $origin)));
        $validUrl = $syncAcceptance
            ? ($localDevelopment && $url === 'http://127.0.0.1:58421')
            : ($localDevelopment
            ? $url === 'http://127.0.0.1:55421'
            : $url === 'https://jlimdkngjcbsxvqcgrah.supabase.co');
        if (!$validOrigin || !$validUrl || preg_match('/[\r\n]/', $key)) {
            throw new Failure();
        }
        $parts = explode('.', $key);
        $claims = count($parts) === 3 ? json_decode((string)base64_decode(strtr($parts[1], '-_', '+/'), true), true) : null;
        if (!preg_match('/^sb_publishable_[A-Za-z0-9_-]+$/D', $key)
            && !(is_array($claims) && ($claims['role'] ?? '') === 'anon')) {
            throw new Failure();
        }
    }

    public static function environment(): self
    {
        // No implicit .env loading, legacy bootstrap or service-role fallback.
        $localDevelopment = getenv('SANIE_LOCAL_SUPABASE_ONLY') === '1';
        return new self((string)getenv('SANIE_PILOT_ORIGIN'), (string)getenv('SUPABASE_URL'),
            (string)getenv('SUPABASE_PUBLISHABLE_KEY'), $localDevelopment, getenv('SANIE_LOCAL_SYNC_ACCEPTANCE') === '1');
    }
}

interface Transport
{
    public function request(string $method, string $path, ?array $body = null, ?string $token = null): array;
}

interface BatchTransport extends Transport
{
    public function readMany(array $paths, string $token): array;
}
interface NotificationTransport extends Transport
{
    // Each descriptor is [owned notification path, headers-only count].
    public function notificationReads(array $requests,string $token):array;
}

require_once __DIR__.'/PasswordRecovery.php';
require_once __DIR__.'/NotificationReadState.php';
require_once __DIR__.'/CategoryMutations.php';
require_once __DIR__.'/CategoryRecovery.php';
require_once __DIR__.'/ProfileWrites.php';
require_once __DIR__.'/BudgetMutations.php';
require_once __DIR__.'/TransactionMutations.php';
require_once __DIR__.'/TransferCorrections.php';
require_once __DIR__.'/TransactionRecovery.php';
require_once __DIR__.'/TaskMutations.php';
require_once __DIR__.'/KarobarMutations.php';
require_once __DIR__.'/KarobarRecovery.php';

final class HttpTransport implements BatchTransport, NotificationTransport, NotificationStateTransport, CategoryMutationTransport, ProfileWriteTransport, BudgetMutationTransport, TransactionMutationTransport, TaskMutationTransport, KarobarMutationTransport
{
    private ?\CurlMultiHandle $multi = null;
    private array $handles = [];
    public function karobarWrite(array $in,string $owner,string $token):array
    {
        [$method,$path,$body]=KarobarMutations::wire($in,$owner);
        return $this->execute([[$method,$path,$body,$token,false,false,false,false,false,false,true]])[0];
    }
    public function __construct(private readonly Config $config) {}

    private function curlSecurityOptions(): array
    {
        return [
            CURLOPT_PROTOCOLS => $this->config->localDevelopment ? CURLPROTO_HTTP : CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => !$this->config->localDevelopment,
            CURLOPT_SSL_VERIFYHOST => $this->config->localDevelopment ? 0 : 2,
        ];
    }

    public function request(string $method, string $path, ?array $body = null, ?string $token = null): array
    {
        return $this->execute([[$method, $path, $body, $token]])[0];
    }
    public function notificationReads(array $requests,string $token):array
    {
        if(count($requests)<1||count($requests)>2)throw new Failure();
        foreach($requests as$r)if(!is_array($r)||count($r)!==2||!is_string($r[0])||!str_starts_with($r[0],'/rest/v1/notifications?')||!is_bool($r[1]))throw new Failure(405);
        return $this->execute(array_map(fn($r)=>[$r[1]?'HEAD':'GET',$r[0],null,$token,true],$requests));
    }

    public function notificationState(string $id,string $user,?bool $desired,?int $version,string $token):array
    {
        if(!NotificationReadState::enabled())throw new Failure(405);
        $path=NotificationReadState::path($id,$user,$desired,$version);
        return $this->execute([[$desired===null?'GET':'PATCH',$path,$desired===null?null:['is_read'=>$desired],$token,false,true]])[0];
    }

    public function categoryRpc(string $rpc,array $arguments,string $token):array
    {
        if(!CategoryMutations::rpcAllowed($rpc))throw new Failure(405);
        CategoryMutations::validateRpc($rpc,$arguments);
        return $this->execute([['POST','/rest/v1/rpc/'.$rpc,$arguments,$token,false,false,true]])[0];
    }

    public function budgetRpc(string $rpc,array $arguments,string $token):array
    {
        if(!BudgetMutations::enabled())throw new Failure(405);
        BudgetMutations::validateRpc($rpc,$arguments);
        return $this->execute([['POST','/rest/v1/rpc/'.$rpc,$arguments,$token,false,false,false,false,true]])[0];
    }

    public function profilePatch(string $user,array $desired,array $previous,string $token):array
    {
        if(!ProfileWrites::enabled())throw new Failure(405);
        $path=ProfileWrites::path($user,$desired,$previous);
        return $this->execute([['PATCH',$path,$desired,$token,false,false,false,true]])[0];
    }

    public function transactionRpc(string $rpc,array $arguments,string $token):array
    {
        TransactionMutations::validateRpc($rpc,$arguments);
        return $this->execute([['POST','/rest/v1/rpc/'.$rpc,$arguments,$token,false,false,false,false,false,true]])[0];
    }

    public function readMany(array $paths, string $token): array
    {
        if (count($paths) > 5) throw new Failure();
        foreach ($paths as $path) {
            if (!is_string($path) || !preg_match('#^/rest/v1/(?:profiles|accounts|categories|subcategories|transactions|budgets|goals|tasks|people|karobar_transactions|recurring_transactions)\?#D', $path)) throw new Failure(405);
        }
        return $this->execute(array_map(static fn($path)=>['GET',$path,null,$token],$paths));
    }

    public function taskWrite(array $input,string $owner,string $token):array
    {
        [$method,$path,$body]=TaskMutations::wire($input,$owner);
        if(($_SESSION['auth']['id']??null)!==$owner||!hash_equals($_SESSION['auth']['access']??'',$token))throw new Failure(401);
        $h=curl_init($this->config->url.$path);
        curl_setopt_array($h,array_replace([CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_POSTFIELDS=>json_encode($body,JSON_THROW_ON_ERROR),CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Prefer: return=representation','apikey: '.$this->config->key,'Authorization: Bearer '.$token],CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15],$this->curlSecurityOptions()));
        $raw=curl_exec($h);$status=curl_getinfo($h,CURLINFO_RESPONSE_CODE);$error=curl_errno($h);curl_close($h);
        if(!is_string($raw)||$error!==0)throw new Failure(503,'UNKNOWN_OUTCOME');
        if($status<200||$status>=300){$e=json_decode($raw,true);$code=$e['code']??null;if($code==='23505')throw new Failure(409,'CONFLICT');if($code==='42501'||in_array($status,[401,403],true))throw new Failure($status===401?401:403,'UNAUTHENTICATED');if(in_array($code,['23514','22007','22008','22001','22P02'],true))throw new Failure(400,'VALIDATION_ERROR');throw new Failure(503,'UNKNOWN_OUTCOME');}
        $out=json_decode($raw,true,64,JSON_THROW_ON_ERROR);if(!is_array($out)||!array_is_list($out))throw new Failure(503,'UNKNOWN_OUTCOME');return $out;
    }

    private function prepare(\CurlHandle $ch, string $method, string $path, ?array $body, ?string $token, bool $count=false,bool $notificationState=false,bool $categoryMutation=false,bool $profileMutation=false,bool $budgetMutation=false,bool $transactionMutation=false,bool $karobarMutation=false): bool
    {
        $auth = ($method === 'GET' && $path === '/auth/v1/user') || ($method === 'POST'
            && in_array($path, ['/auth/v1/token?grant_type=password', '/auth/v1/token?grant_type=refresh_token',
                '/auth/v1/logout?scope=local'], true));
        $recovery = ($method === 'POST' && $path === '/auth/v1/recover?redirect_to='.rawurlencode(PasswordRecovery::callbackUrl($this->config->origin))
                && is_string($body['email']??null) && is_string($body['code_challenge']??null) && ($body['code_challenge_method']??null)==='s256')
            || ($method==='POST' && $path==='/auth/v1/token?grant_type=pkce' && is_string($body['auth_code']??null) && is_string($body['code_verifier']??null))
            || ($method==='PUT' && $path==='/auth/v1/user' && $token!==null && array_keys($body??[])===['password']);
        $auth = $auth || $recovery;
        $read = ($method === 'GET' && preg_match('#^/rest/v1/(?:profiles|accounts|categories|subcategories|transactions|budgets|goals|tasks|people|karobar_transactions|recurring_transactions)\?#D', $path))
            ||(TransferCorrections::verified()&&$method==='GET'&&preg_match('#^/rest/v1/rpc/get_transfer_mutation_receipt\?#D',$path))
            ||($count&&in_array($method,['GET','HEAD'],true)&&str_starts_with($path,'/rest/v1/notifications?'));
        $write=$notificationState&&NotificationReadState::enabled()&&$method==='PATCH'&&str_starts_with($path,'/rest/v1/notifications?')&&count($body??[])===1&&is_bool($body['is_read']??null);
        $stateRead=$notificationState&&NotificationReadState::enabled()&&$method==='GET'&&str_starts_with($path,'/rest/v1/notifications?')&&$body===null;
        $categoryWrite=$categoryMutation&&CategoryMutations::available()&&$method==='POST'&&preg_match('#^/rest/v1/rpc/((?:create|update|archive)_(?:category|subcategory))$#D',$path,$categoryRpc)&&CategoryMutations::rpcAllowed($categoryRpc[1])&&$body!==null;
        if($categoryWrite)CategoryMutations::validateRpc($categoryRpc[1],$body);
        $profileWrite=$profileMutation&&ProfileWrites::enabled()&&$method==='PATCH'&&str_starts_with($path,'/rest/v1/profiles?')&&$body!==null;
        if($profileWrite)ProfileWrites::validatePath($path,$body);
        $budgetWrite=$budgetMutation&&BudgetMutations::enabled()&&$method==='POST'&&preg_match('#^/rest/v1/rpc/(create_budget|update_budget|archive_budget|bulk_allocate_monthly_budgets)$#D',$path,$budgetRpc)&&$body!==null;
        if($budgetWrite)BudgetMutations::validateRpc($budgetRpc[1],$body);
        $transactionWrite=$transactionMutation&&$method==='POST'&&preg_match('#^/rest/v1/rpc/(create_income|create_expense|create_transfer|update_transaction|delete_transaction|update_transfer|delete_transfer)$#D',$path,$transactionRpc)&&$body!==null;
        if($transactionWrite)TransactionMutations::validateRpc($transactionRpc[1],$body);
        $karobarWrite=$karobarMutation&&KarobarMutations::available()&&$body!==null&&(
            ($method==='POST'&&preg_match('#^/rest/v1/rpc/(create_person|remove_karobar_person|create_karobar_transaction|delete_karobar_entry)$#D',$path))
            ||($method==='PATCH'&&str_starts_with($path,'/rest/v1/people?')));
        if (!$auth && !$read && !$write && !$stateRead && !$categoryWrite && !$profileWrite && !$budgetWrite && !$transactionWrite && !$karobarWrite) throw new Failure(405);
        if(($write||$stateRead||$categoryWrite||$profileWrite||$budgetWrite||$transactionWrite||$karobarWrite)&&$token===null)throw new Failure(401);
        if ($read && ($token === null || $body !== null)) throw new Failure(401);
        if ($token !== null && ($token === '' || preg_match('/[\r\n]/', $token))) throw new Failure(401);
        $headers = ['apikey: ' . $this->config->key, 'Content-Type: application/json', 'Accept: application/json'];
        if($count)$headers[]='Prefer: count=exact';
        if($write||$profileWrite||($karobarWrite&&$method==='PATCH'))$headers[]='Prefer: return=representation';
        if ($token !== null) $headers[] = 'Authorization: Bearer ' . $token;
        // Reset headers, method and body; the request-scoped multi pool retains connections.
        curl_reset($ch);
        curl_setopt_array($ch, array_replace([CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_URL => $this->config->url . $path,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15],
            $this->curlSecurityOptions()));
        if($method==='HEAD')curl_setopt($ch,CURLOPT_NOBODY,true);
        curl_setopt($ch, CURLOPT_PIPEWAIT, true);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        return (bool)$auth;
    }

    private function execute(array $requests): array
    {
        $multi=$this->multi ??= curl_multi_init();
        curl_multi_setopt($multi,CURLMOPT_PIPELINING,CURLPIPE_MULTIPLEX);
        $active=[];$auth=[];$results=[];$errors=[];$counts=[];
        try {
            // Validate every request before starting any network operation.
            foreach ($requests as $i=>[$method,$path,$body,$token]) {
                $ch=$this->handles[$i] ??= curl_init();
                $auth[$i]=$this->prepare($ch,$method,$path,$body,$token,$requests[$i][4]??false,$requests[$i][5]??false,$requests[$i][6]??false,$requests[$i][7]??false,$requests[$i][8]??false,$requests[$i][9]??false,$requests[$i][10]??false);
                if($requests[$i][4]??false)curl_setopt($ch,CURLOPT_HEADERFUNCTION,static function($handle,string $line)use(&$counts,$i):int{
                    if(preg_match('/^HTTP\//i',$line))unset($counts[$i]);
                    if(preg_match('/^Content-Range:\s*(?:\d+-\d+|\*)\/(\d+)\s*$/iD',trim($line),$m)){
                        $value=filter_var($m[1],FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);if($value!==false)$counts[$i]=$value;
                    }return strlen($line);
                });
            }
            foreach ($requests as $i=>$request) {
                $ch=$this->handles[$i];
                if(curl_multi_add_handle($multi,$ch)!==CURLM_OK)throw new Failure();
                $active[$i]=$ch;
            }
            do {
                $code=curl_multi_exec($multi,$running);
                if($code!==CURLM_OK)throw new Failure();
                while($info=curl_multi_info_read($multi))$errors[spl_object_id($info['handle'])]=$info['result'];
                if($running && curl_multi_select($multi,0.5)===-1)usleep(1000);
            } while($running);
            foreach ($active as $i=>$ch) {
                $label=$auth[$i]?match($requests[$i][1]){
                    '/auth/v1/user'=>'auth_user',
                    '/auth/v1/token?grant_type=refresh_token'=>'auth_refresh',
                    '/auth/v1/token?grant_type=password'=>'auth_login',
                    default=>'auth_logout'
                }:explode('?',substr($requests[$i][1],strlen('/rest/v1/')))[0];
                // libcurl duration is per transfer, excluding time waiting for other batch members.
                foreach ([$label=>CURLINFO_TOTAL_TIME,'connect'=>CURLINFO_APPCONNECT_TIME,
                    $label.'_dns'=>CURLINFO_NAMELOOKUP_TIME,$label.'_tcp'=>CURLINFO_CONNECT_TIME,
                    $label.'_firstbyte'=>CURLINFO_STARTTRANSFER_TIME] as $metric=>$info)
                    Timings::mark($metric,microtime(true)-(float)curl_getinfo($ch,$info));
                Timings::duration($label.'_tls',1000*((float)curl_getinfo($ch,CURLINFO_APPCONNECT_TIME)-(float)curl_getinfo($ch,CURLINFO_CONNECT_TIME)));
                Timings::duration($label.'_wait',1000*((float)curl_getinfo($ch,CURLINFO_STARTTRANSFER_TIME)-(float)curl_getinfo($ch,CURLINFO_PRETRANSFER_TIME)));
                $raw=($errors[spl_object_id($ch)]??CURLE_OK)===CURLE_OK?curl_multi_getcontent($ch):false;
                $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
                if($requests[$i][4]??false){
                    if(!isset($counts[$i])||$raw===false)throw new Failure();
                    $rows=($requests[$i][0]==='HEAD'&&$status>=200&&$status<300)||$status===416?[]:$this->decode($raw,$status,false);
                    $results[$i]=['rows'=>$rows,'count'=>$counts[$i]];
                }else $results[$i]=$this->decode($raw,$status,$auth[$i],$requests[$i][6]??false,$requests[$i][8]??false,$requests[$i][9]??false,$requests[$i][10]??false);
            }
            return $results;
        } finally {
            foreach($active as $ch)curl_multi_remove_handle($multi,$ch);
        }
    }

    private function decode(string|false $raw, int $status, bool $auth,bool $categoryMutation=false,bool $budgetMutation=false,bool $transactionMutation=false,bool $karobarMutation=false): array
    {
        $decodeStarted=microtime(true);
        if ($raw === false) throw new Failure(503, ($categoryMutation||$budgetMutation||$transactionMutation||$karobarMutation)?'UNKNOWN_OUTCOME':'auth-network-failure');
        if ($status < 200 || $status >= 300) {
            // Retain only documented fixed codes; never retain upstream messages/bodies.
            $error = json_decode($raw, true);
            if($categoryMutation||$budgetMutation||$transactionMutation||$karobarMutation){$mapped=is_array($error)?(($transactionMutation||$karobarMutation)?TransactionMutations::error($error):($budgetMutation?BudgetMutations::error($error):CategoryMutations::error($error))):null;throw $mapped??new Failure(503,'UNKNOWN_OUTCOME');}
            $allowed = ['invalid_credentials', 'email_not_confirmed', 'over_request_rate_limit',
                'over_email_send_rate_limit', 'user_banned', 'signup_disabled'];
            $code = null;
            // Older GoTrue responses pair numeric code with string error_code.
            // Only a recognized string code may override the generic failure.
            foreach (['code', 'error_code'] as $field) {
                $candidate = is_array($error) ? ($error[$field] ?? null) : null;
                if (is_string($candidate) && in_array($candidate, $allowed, true)) { $code = $candidate; break; }
            }
            throw new Failure($status ?: 503, $auth && in_array($code, $allowed, true) ? 'auth-' . $code : null);
        }
        if ($raw === '' && $status === 204) return [];
        // Preserve PostgreSQL numeric(15,2) text before json_decode can turn it into a float.
        $raw = preg_replace('/("(?:balance|opening_balance|amount|target_amount|initial_amount|current_amount)"\s*:\s*)(-?\d+(?:\.\d+)?)(?=\s*[,}])/', '$1"$2"', $raw);
        try { $data = json_decode((string)$raw, true, 64, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new Failure(); }
        if (!is_array($data)) throw new Failure();
        Timings::mark('decode',$decodeStarted);
        return $data;
    }
}

final class Sessions
{
    public const NAME = 'sanie_phase2_pilot';
    private static function cookieName(): string
    {
        return getenv('SANIE_LOCAL_SYNC_ACCEPTANCE') === '1' ? 'sanie_sync_acceptance' : self::NAME;
    }

    public static function start(string $origin): void
    {
        if (session_status() !== PHP_SESSION_NONE) throw new Failure();
        // PHP file sessions hold an exclusive lock across verification/refresh and reads.
        // This serializes rotating refresh tokens for this browser session.
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR .
            (getenv('SANIE_LOCAL_SYNC_ACCEPTANCE') === '1' ? 'sanie-sync-acceptance-sessions' : 'sanie-phase2-pilot-sessions');
        if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) throw new Failure();
        $real = realpath($path);
        $root = realpath(dirname(__DIR__, 3));
        if (!$real || !$root || str_starts_with(strtolower($real), strtolower($root) . DIRECTORY_SEPARATOR)) throw new Failure();
        ini_set('session.save_handler', 'files');
        session_save_path($real);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_maxlifetime', '43200');
        session_name(self::cookieName());
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => str_starts_with($origin, 'https://'),
            'httponly' => true, 'samesite' => 'Lax']);
        if (!session_start()) throw new Failure();
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function csrf(?string $value, ?string $origin, string $expectedOrigin): void
    {
        if ($value === null || $value === '') throw new Failure(419, 'missing-form-token');
        if (!is_string($_SESSION['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $value)) {
            throw new Failure(419, isset($_COOKIE[self::cookieName()]) ? 'session-token-mismatch' : 'missing-session-cookie');
        }
        if ($origin !== null && $origin !== $expectedOrigin) throw new Failure(419, 'origin-mismatch');
    }

    public static function clear(): void
    {
        unset($_SESSION['auth']);
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        $cookie = session_get_cookie_params();
        setcookie(self::cookieName(), '', ['expires' => time() - 3600, 'path' => $cookie['path'],
            'secure' => $cookie['secure'], 'httponly' => true, 'samesite' => 'Lax']);
        session_destroy();
    }
}

final class Auth
{
    public function __construct(private readonly Transport $transport) {}

    private function identity(string $token, ?string $expected = null): array
    {
        $user = $this->transport->request('GET', '/auth/v1/user', null, $token);
        if (!uuid($user['id'] ?? null) || empty($user['email_confirmed_at'])
            || ($user['is_anonymous'] ?? false) || ($expected !== null && $expected !== $user['id'])) throw new Failure(401);
        return $user;
    }

    private function tokenPair(array $data): array
    {
        if (!is_string($data['access_token'] ?? null) || $data['access_token'] === ''
            || !is_string($data['refresh_token'] ?? null) || $data['refresh_token'] === ''
            || !is_int($data['expires_in'] ?? null) || $data['expires_in'] <= 0
            || preg_match('/[\r\n]/', $data['access_token'] . $data['refresh_token'])) throw new Failure(401);
        return ['access' => $data['access_token'], 'refresh' => $data['refresh_token'],
            'expires' => time() + $data['expires_in']];
    }

    public function login(string $email, string $password): void
    {
        // Failed account switching must not leave an earlier user's session authenticated.
        unset($_SESSION['auth']);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '' || strlen($password) > 4096) throw new Failure(400);
        if (time() < ($_SESSION['login_after'] ?? 0)) throw new Failure(429);
        $_SESSION['login_after'] = time() + 2;
        try {
            $data = $this->transport->request('POST', '/auth/v1/token?grant_type=password', ['email' => $email, 'password' => $password]);
        } catch (Failure $e) {
            throw new Failure($e->status, $e->reason ?? 'login-auth-response');
        }
        try { $pair = $this->tokenPair($data); }
        catch (Failure $e) { throw new Failure($e->status, 'login-token-validation'); }
        try { $user = $this->identity($pair['access']); }
        catch (Failure $e) { throw new Failure($e->status, 'login-identity-validation'); }
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        $_SESSION['auth'] = $pair + ['id' => $user['id'], 'started' => time(), 'last' => time()];
    }

    public function user(): array
    {
        $auth = $_SESSION['auth'] ?? null;
        // An unauthenticated private GET must not invalidate an open login form.
        // Rotate only when clearing an actual expired/invalid authenticated session.
        if (!is_array($auth)) {
            unset($_SESSION['auth']);
            throw new Failure(401, 'protected-session-missing');
        }
        if (time() - $auth['last'] >= 1800 || time() - $auth['started'] >= 43200) {
            Sessions::clear(); throw new Failure(401, 'protected-session-expired');
        }
        try {
            if ($auth['expires'] <= time() + 60) {
                $pair = $this->tokenPair($this->transport->request('POST', '/auth/v1/token?grant_type=refresh_token',
                    ['refresh_token' => $auth['refresh']]));
                // Save the entire rotated pair together while holding the session lock.
                // Even if user verification times out, do not retry the old refresh token.
                $_SESSION['auth'] = array_replace($auth, $pair);
            }
            $user = $this->identity($_SESSION['auth']['access'], $auth['id']);
            $_SESSION['auth']['last'] = time();
            return $user;
        } catch (Failure $e) {
            if (in_array($e->status, [400, 401, 403], true)) Sessions::clear();
            throw new Failure($e->status, 'protected-auth-validation');
        }
    }

    public function logout(): void
    {
        try {
            if (isset($_SESSION['auth']['access'])) {
                $this->transport->request('POST', '/auth/v1/logout?scope=local', null, $_SESSION['auth']['access']);
            }
        } catch (Failure) {
            // Revocation outage must not prevent local logout. No token or error-body logging.
        } finally { Sessions::destroy(); }
    }
}

function uuid(mixed $value): bool
{
    return is_string($value) && (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $value);
}

final class Reads
{
    private const FIELDS = [
        'profiles' => 'id,data_generation',
        'accounts' => 'id,user_id,name,account_type,opening_balance,balance,currency,is_active,is_default,include_in_net_balance,include_in_savings,version,deleted_at',
        'categories' => 'id,user_id,name,category_type,is_system,status,icon,color,version,deleted_at',
        'subcategories' => 'id,user_id,category_id,name,status,version,deleted_at',
        'transactions' => 'id,user_id,transaction_type,amount,transaction_date,description,account_id,from_account_id,to_account_id,category_id,subcategory_id,created_at,updated_at,version,deleted_at',
        'budgets' => 'id,user_id,category_id,subcategory_id,name,amount,period,start_date,end_date,alert_threshold,is_active,version,created_at,deleted_at',
        'goals' => 'id,user_id,name,target_amount,initial_amount,current_amount,deadline,icon,color,description,status,version,created_at,updated_at,deleted_at',
        'tasks' => 'id,user_id,task_type,title,content,category,due_date,display_date_bs,subject,unit_label,status,completed_at,priority,reminder_at,summary_url,seed_key,version,created_at,updated_at,deleted_at',
        'recurring_transactions' => 'id,user_id,account_id,category_id,subcategory_id,amount,transaction_type,frequency,day_of_month,day_of_week,start_date,end_date,next_occurrence,description,notes,is_active,version,created_at,updated_at,deleted_at',
        'people' => 'id,user_id,name,person_type,phone,email,address,photo_path,notes,status,version,created_at,updated_at,deleted_at',
        'karobar_transactions' => 'id,user_id,person_id,transaction_type,amount,account_id,expense_transaction_id,income_transaction_id,payment_method,client_request_id,version,description,transaction_date,due_date,created_at,updated_at,deleted_at',
    ];

    public function __construct(private readonly Transport $transport) {}

    public function transactionMetadata(string $user):array
    {
        if(!uuid($user)||($_SESSION['auth']['id']??null)!==$user)throw new Failure(401);
        return $this->rows('transactions',$user,$_SESSION['auth']['access'],[],true,true,true);
    }

    private function rows(string $table, string $user, string $token, array $filters = [], bool $metadata = false, bool $karobarMetadata = false, bool $recurringMetadata = false): array
    {
        $all = [];
        $fields=self::FIELDS[$table];
        if($metadata&&$table==='transactions')$fields.=',goal_id';
        if($recurringMetadata&&$table==='transactions')$fields.=',recurring_definition_id,recurring_occurrence_date';
        if($karobarMetadata&&$table==='transactions')$fields.=',karobar_transaction_id,transfer_parent_id,payment_method';
        if($metadata&&in_array($table,['categories','subcategories'],true))$fields.=($table==='categories'?',description,is_pinned,sort_order,created_at':',icon,description,sort_order,created_at');
        for ($offset = 0; $offset < 10000; $offset += 100) {
            $path=$this->readPath($table,$user,$filters,$fields,$offset);
            if(array_key_exists($path,$this->prefetched)){$page=$this->prefetched[$path];unset($this->prefetched[$path]);}
            else $page = $this->transport->request('GET', $path, null, $token);
            if (!array_is_list($page) || count($page) > 100) throw new Failure();
            foreach ($page as $row) {
                if (!is_array($row) || !uuid($row['id'] ?? null)) throw new Failure();
                foreach (explode(',', $fields) as $field) {
                    if (!array_key_exists($field, $row)) throw new Failure();
                }
                if ($table !== 'profiles') {
                    if (!is_int($row['version']) || $row['version'] < 1 || (!in_array($table,['transactions','tasks','karobar_transactions','recurring_transactions'],true) && !is_string($row['name']))
                        || ($row['deleted_at'] !== null && !is_string($row['deleted_at']))) throw new Failure();
                }
                if ($table === 'profiles') $owned = $row['id'] === $user;
                elseif ($table === 'categories') $owned = ($row['user_id'] ?? null) === $user
                    || (($row['user_id'] ?? null) === null && ($row['is_system'] ?? null) === true);
                elseif ($table === 'subcategories') $owned = ($row['user_id'] ?? null) === $user || ($row['user_id'] ?? null) === null;
                else $owned = ($row['user_id'] ?? null) === $user;
                if (!$owned || isset($all[$row['id']])) throw new Failure();
                if ($table === 'accounts') {
                    if (!in_array($row['account_type'], ['cash','bank','esewa','khalti','ime_pay','wallet','credit_card','savings','current'], true)
                        || !is_string($row['currency']) || !preg_match('/^[A-Z]{3}$/D', $row['currency'])) throw new Failure();
                    foreach (['is_active','is_default','include_in_net_balance','include_in_savings'] as $flag) {
                        if (!is_bool($row[$flag])) throw new Failure();
                    }
                } elseif ($table === 'categories') {
                    foreach (['icon','color'] as $field) if ($row[$field] !== null && !is_string($row[$field])) throw new Failure();
                    if (!is_bool($row['is_system']) || $row['is_system'] !== ($row['user_id'] === null)
                        || !in_array($row['category_type'], ['income','expense'], true)) throw new Failure();
                }
                if (in_array($table, ['categories','subcategories'], true)
                    && !in_array($row['status'], ['active','archived','deleted'], true)) throw new Failure();
                if($metadata&&in_array($table,['categories','subcategories'],true)){
                    if(!is_int($row['sort_order'])||!is_string($row['created_at'])||strtotime($row['created_at'])===false
                        ||($row['description']!==null&&!is_string($row['description']))
                        ||($row['icon']!==null&&!is_string($row['icon']))
                        ||($table==='categories'&&!is_bool($row['is_pinned'])))throw new Failure();
                }
                $all[$row['id']] = $row;
            }
            if (count($page) < 100) return array_values($all);
        }
        // Never label a truncated page set as a successful comparison.
        throw new Failure();
    }

    private array $prefetched = [];
    private array $dashboardFilters = [];

    private function readPath(string $table,string $user,array $filters,string $fields,int $offset=0):string
    {
        $query=['select'=>$fields,'order'=>'id.asc','limit'=>'100','offset'=>(string)$offset]+$filters;
        if($table==='profiles')$query['id']='eq.'.$user;
        elseif(in_array($table,['accounts','transactions','budgets','goals','tasks','people','karobar_transactions','recurring_transactions'],true))$query['user_id']='eq.'.$user;
        elseif($table==='categories')$query['or']='(user_id.eq.'.$user.',is_system.eq.true)';
        else $query['or']='(user_id.eq.'.$user.',user_id.is.null)';
        return '/rest/v1/'.$table.'?'.http_build_query($query);
    }

    public function budgets(string $user, bool $skipFinalProfileCheck = false):array
    {
        if (!uuid($user) || ($_SESSION['auth']['id'] ?? null) !== $user) throw new Failure(401);
        $token = $_SESSION['auth']['access'];
        $profile = $this->rows('profiles', $user, $token);
        if (count($profile) !== 1 || !is_int($profile[0]['data_generation'] ?? null) || $profile[0]['data_generation'] < 1) throw new Failure();
        if ($this->transport instanceof BatchTransport) {
            $paths = [];
            foreach (['accounts', 'categories', 'subcategories', 'budgets'] as $table) {
                $paths[] = $this->readPath($table, $user, [], self::FIELDS[$table]);
            }
            $pages = $this->transport->readMany($paths, $token);
            if (count($pages) !== 4) throw new Failure();
            $this->prefetched = array_combine($paths, $pages);
        }
        $accounts = $this->rows('accounts', $user, $token);
        $categories = $this->rows('categories', $user, $token);
        $subcategories = $this->rows('subcategories', $user, $token);
        $budgets = $this->rows('budgets', $user, $token);
        foreach ($accounts as &$account) {
            foreach (['balance', 'opening_balance'] as $field) {
                $value = $account[$field] ?? null;
                if (!is_string($value) || !preg_match('/^-?\d{1,13}(?:\.\d{1,2})?$/D', $value)) throw new Failure();
                $account[$field] = bcadd($value, '0', 2);
            }
        }
        unset($account);
        $parents = array_column($categories, null, 'id');
        foreach ($subcategories as $row) {
            if (!isset($parents[$row['category_id'] ?? ''])) throw new Failure();
        }
        if (!$skipFinalProfileCheck) {
            $after = $this->rows('profiles', $user, $token);
            if (count($after) !== 1 || $after[0]['data_generation'] !== $profile[0]['data_generation']) throw new Failure(409);
        }
        return ['user_id' => $user, 'data_generation' => $profile[0]['data_generation'],
            'accounts' => $accounts, 'categories' => $categories, 'subcategories' => $subcategories,
            'budgets' => $budgets,
            'comparison' => 'Canonical server reads only. Mobile-device convergence remains a manual check; no MySQL comparison.'];
    }

    public function recurring(string $user):array
    {
        if(!uuid($user)||($_SESSION['auth']['id']??null)!==$user)throw new Failure(401);
        $token=$_SESSION['auth']['access'];$profile=$this->rows('profiles',$user,$token);
        if(count($profile)!==1||!is_int($profile[0]['data_generation']??null)||$profile[0]['data_generation']<1)throw new Failure();
        if($this->transport instanceof BatchTransport){
            $paths=[];foreach(['recurring_transactions','accounts','categories','subcategories','transactions'] as $table)
                $paths[]=$this->readPath($table,$user,$table==='transactions'?['recurring_definition_id'=>'not.is.null']:[],self::FIELDS[$table].($table==='transactions'?',recurring_definition_id,recurring_occurrence_date':''));
            $pages=$this->transport->readMany($paths,$token);if(count($pages)!==5)throw new Failure();
            $this->prefetched=array_combine($paths,$pages);
        }
        $data=['user_id'=>$user,'data_generation'=>$profile[0]['data_generation']];
        foreach(['recurring_transactions','accounts','categories','subcategories','transactions'] as $table)$data[$table]=$this->rows($table,$user,$token,$table==='transactions'?['recurring_definition_id'=>'not.is.null']:[],false,false,$table==='transactions');
        $after=$this->rows('profiles',$user,$token);
        if(count($after)!==1||$after[0]['data_generation']!==$profile[0]['data_generation'])throw new Failure(409);
        return $data;
    }

    public function karobar(string $user):array
    {
        if(!uuid($user)||($_SESSION['auth']['id']??null)!==$user)throw new Failure(401);
        $token=$_SESSION['auth']['access'];$profile=$this->rows('profiles',$user,$token);
        if(count($profile)!==1||!is_int($profile[0]['data_generation']??null)||$profile[0]['data_generation']<1)throw new Failure();
        if($this->transport instanceof BatchTransport){
            $paths=[];foreach(['people','karobar_transactions','accounts','transactions'] as $table)
                $paths[]=$this->readPath($table,$user,[],self::FIELDS[$table].($table==='transactions'?',karobar_transaction_id,transfer_parent_id,payment_method':''));
            $pages=$this->transport->readMany($paths,$token);if(count($pages)!==4)throw new Failure();
            $this->prefetched=array_combine($paths,$pages);
        }
        $data=['user_id'=>$user,'data_generation'=>$profile[0]['data_generation']];
        foreach(['people','karobar_transactions','accounts','transactions'] as $table)$data[$table]=$this->rows($table,$user,$token,[],false,$table==='transactions');
        $after=$this->rows('profiles',$user,$token);
        if(count($after)!==1||$after[0]['data_generation']!==$profile[0]['data_generation'])throw new Failure(409);
        return $data;
    }

    public function tasks(string $user, bool $deleted = false):array
    {
        if(!uuid($user)||($_SESSION['auth']['id']??null)!==$user)throw new Failure(401);
        $token=$_SESSION['auth']['access'];$profile=$this->rows('profiles',$user,$token);
        if(count($profile)!==1||!is_int($profile[0]['data_generation']??null)||$profile[0]['data_generation']<1)throw new Failure();
        $tasks=$this->rows('tasks',$user,$token,['deleted_at'=>$deleted?'not.is.null':'is.null']);
        $after=$this->rows('profiles',$user,$token);
        if(count($after)!==1||$after[0]['data_generation']!==$profile[0]['data_generation'])throw new Failure(409);
        return ['user_id'=>$user,'tasks'=>$tasks,'data_generation'=>$profile[0]['data_generation']];
    }

    public function goals(string $user):array
    {
        if(!uuid($user)||($_SESSION['auth']['id']??null)!==$user)throw new Failure(401);
        $token=$_SESSION['auth']['access'];$profile=$this->rows('profiles',$user,$token);
        if(count($profile)!==1||!is_int($profile[0]['data_generation']??null)||$profile[0]['data_generation']<1)throw new Failure();
        $filters=['transaction_type'=>'eq.goal_contribution','goal_id'=>'not.is.null'];
        if($this->transport instanceof BatchTransport){
            $paths=[$this->readPath('goals',$user,[],self::FIELDS['goals']),$this->readPath('transactions',$user,$filters,self::FIELDS['transactions'].',goal_id'),$this->readPath('accounts',$user,[],self::FIELDS['accounts'])];
            $pages=$this->transport->readMany($paths,$token);if(count($pages)!==3)throw new Failure();
            $this->prefetched=array_combine($paths,$pages);
        }
        $goals=$this->rows('goals',$user,$token);
        $transactions=$this->rows('transactions',$user,$token,$filters,true);
        $accounts=$this->rows('accounts',$user,$token);
        $after=$this->rows('profiles',$user,$token);
        if(count($after)!==1||$after[0]['data_generation']!==$profile[0]['data_generation'])throw new Failure(409);
        return ['user_id'=>$user,'data_generation'=>$profile[0]['data_generation'],'goals'=>$goals,'transactions'=>$transactions,'accounts'=>$accounts];
    }

    public function pilot(string $user, bool $categoryMetadata = false): array
    {
        return $this->snapshot($user,$categoryMetadata,false);
    }

    private function snapshot(string $user, bool $categoryMetadata, bool $dashboardRead): array
    {
        if (!uuid($user) || ($_SESSION['auth']['id'] ?? null) !== $user) throw new Failure(401);
        $token = $_SESSION['auth']['access'];
        $profile = $this->rows('profiles', $user, $token);
        if (count($profile) !== 1 || !is_int($profile[0]['data_generation'] ?? null) || $profile[0]['data_generation'] < 1) throw new Failure();
        if($dashboardRead && $this->transport instanceof BatchTransport){
            $paths=[];
            foreach(['accounts','categories','subcategories'] as $table)$paths[]=$this->readPath($table,$user,[],self::FIELDS[$table]);
            foreach($this->dashboardFilters as $filters)$paths[]=$this->readPath('transactions',$user,$filters,self::FIELDS['transactions']);
            $pages=$this->transport->readMany($paths,$token);
            if(count($pages)!==count($paths))throw new Failure();
            $this->prefetched=array_combine($paths,$pages);
        }
        $accounts = $this->rows('accounts', $user, $token);
        $categories = $this->rows('categories', $user, $token, [], $categoryMetadata);
        $subcategories = $this->rows('subcategories', $user, $token, [], $categoryMetadata);
        foreach ($accounts as &$account) {
            foreach (['balance', 'opening_balance'] as $field) {
                $value = $account[$field] ?? null;
                if (!is_string($value) || !preg_match('/^-?\d{1,13}(?:\.\d{1,2})?$/D', $value)) throw new Failure();
                $account[$field] = bcadd($value, '0', 2);
            }
        }
        unset($account);
        $parents = array_column($categories, null, 'id');
        foreach ($subcategories as $row) {
            if (!isset($parents[$row['category_id'] ?? ''])) throw new Failure();
        }
        // Separate calls are not a transaction snapshot. Detect profile generation changes.
        // Dashboard's final check brackets all tables, including transactions.
        if(!$dashboardRead){
            $after = $this->rows('profiles', $user, $token);
            if (count($after) !== 1 || $after[0]['data_generation'] !== $profile[0]['data_generation']) throw new Failure(409);
        }
        return ['user_id' => $user, 'data_generation' => $profile[0]['data_generation'],
            'accounts' => $accounts, 'categories' => $categories, 'subcategories' => $subcategories,
            'comparison' => 'Canonical server reads only. Mobile-device convergence remains a manual check; no MySQL comparison.'];
    }

    public function dashboard(string $user, ?string $startDate = null, ?string $endDate = null, bool $history = false, ?array $baseData = null): array
    {
        if (!uuid($user) || ($_SESSION['auth']['id'] ?? null) !== $user) throw new Failure(401);
        $day = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Kathmandu'));
        $start = $startDate ?? ($history ? '0001-01-01' : $day->format('Y-m-01'));
        $end = $endDate ?? ($history ? '9999-12-31' : $day->format('Y-m-t'));
        foreach ([$start, $end] as $date) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new Failure(400);
        }
        if ($start > $end || (!$history && (strtotime($end)-strtotime($start)) > 3660*86400)) throw new Failure(400);
        $this->dashboardFilters=[['transaction_date'=>'gte.'.$start,'and'=>'(transaction_date.lte.'.$end.')']];
        if($day->format('Y-m-d')<$start||$day->format('Y-m-d')>$end)$this->dashboardFilters[]=['transaction_date'=>'eq.'.$day->format('Y-m-d')];
        if($baseData!==null && ($baseData['user_id']??null)!==$user)throw new Failure(401);
        $data=$baseData??$this->snapshot($user,false,true);
        $transactions = $this->rows('transactions', $user, $_SESSION['auth']['access'],
            ['transaction_date' => 'gte.' . $start, 'and' => '(transaction_date.lte.' . $end . ')']);
        $aggregationStarted = microtime(true);
        $summary = ['net_balance'=>'0.00','account_savings'=>'0.00','income'=>'0.00','expense'=>'0.00','today_expense'=>'0.00'];
        $counts = ['income_count'=>0,'expense_count'=>0,'today_expense_count'=>0];
        $recent = [];
        $accountMap = array_column($data['accounts'],null,'id');
        $categoryMap = array_column($data['categories'],null,'id');
        $subcategoryMap = array_column($data['subcategories'],null,'id');
        $active = [];
        foreach ($data['accounts'] as $account) {
            if ($account['deleted_at'] !== null || !$account['is_active']) continue;
            $active[] = $account;
            // No exchange-rate inference or cached-balance recomputation.
            if ($account['currency'] !== 'NPR') continue;
            if ($account['include_in_net_balance']) $summary['net_balance'] = bcadd($summary['net_balance'], $account['balance'], 2);
            if ($account['account_type'] === 'savings' || $account['include_in_savings'])
                $summary['account_savings'] = bcadd($summary['account_savings'], $account['balance'], 2);
        }
        foreach ($transactions as $row) {
            if (!is_string($row['amount']) || !preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D', $row['amount'])
                || !in_array($row['transaction_type'], ['income','expense','transfer','goal_contribution'], true)
                || !is_string($row['transaction_date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $row['transaction_date'])) throw new Failure();
            if ($row['deleted_at'] !== null) continue;
            if ($row['transaction_date'] < $start || $row['transaction_date'] > $end) throw new Failure();
            if ($row['description'] !== null && !is_string($row['description'])) throw new Failure();
            foreach (['account_id','from_account_id','to_account_id'] as $field) {
                if ($row[$field] !== null && (!uuid($row[$field]) || !isset($accountMap[$row[$field]]))) throw new Failure();
            }
            foreach (['category_id'=>$categoryMap,'subcategory_id'=>$subcategoryMap] as $field=>$map) {
                if ($row[$field] !== null && (!uuid($row[$field]) || !isset($map[$row[$field]]))) throw new Failure();
            }
            if ($row['subcategory_id'] !== null && $subcategoryMap[$row['subcategory_id']]['category_id'] !== $row['category_id']) throw new Failure();
            foreach (['created_at','updated_at'] as $field) {
                if (!is_string($row[$field]) || !preg_match('/^\d{4}-\d{2}-\d{2}T/', $row[$field])) throw new Failure();
                try { new \DateTimeImmutable($row[$field]); } catch (\Exception) { throw new Failure(); }
            }
            $recent[] = $row + ['type'=>$row['transaction_type'],'date'=>$row['transaction_date'],
                'category_name'=>$categoryMap[$row['category_id']]['name']??null,
                'category_icon'=>$categoryMap[$row['category_id']]['icon']??null,
                'category_color'=>$categoryMap[$row['category_id']]['color']??null,
                'subcategory_name'=>$subcategoryMap[$row['subcategory_id']]['name']??null,
                'account_name'=>$accountMap[$row['account_id']]['name']??null,
                'from_account_name'=>$accountMap[$row['from_account_id']]['name']??null,
                'to_account_name'=>$accountMap[$row['to_account_id']]['name']??null,
                'currency'=>$accountMap[$row['account_id']]['currency']??$accountMap[$row['from_account_id']]['currency']??null,
                // Transactions have no hosted status column; report canonical tombstone state explicitly.
                'record_state'=>'live'];
            $recent[array_key_last($recent)]['amount'] = bcadd($row['amount'],'0',2);
            $type = $row['transaction_type'];
            if (in_array($type, ['income','expense'], true)) { $summary[$type] = bcadd($summary[$type], $row['amount'], 2); $counts[$type.'_count']++; }
            if ($type === 'expense' && $row['transaction_date'] === $day->format('Y-m-d')) {
                $summary['today_expense'] = bcadd($summary['today_expense'], $row['amount'], 2);
                $counts['today_expense_count']++;
            }
        }
        Timings::mark('aggregation', $aggregationStarted);
        if ($day->format('Y-m-d') < $start || $day->format('Y-m-d') > $end) {
            foreach ($this->rows('transactions', $user, $_SESSION['auth']['access'], ['transaction_date'=>'eq.'.$day->format('Y-m-d')]) as $row) {
                if ($row['deleted_at'] !== null || $row['transaction_type'] !== 'expense') continue;
                if ($row['transaction_date'] !== $day->format('Y-m-d') || !is_string($row['amount'])
                    || !preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D', $row['amount'])) throw new Failure();
                $summary['today_expense'] = bcadd($summary['today_expense'], $row['amount'], 2); $counts['today_expense_count']++;
            }
        }
        $after = $this->rows('profiles', $user, $_SESSION['auth']['access']);
        if (count($after) !== 1 || $after[0]['data_generation'] !== $data['data_generation']) throw new Failure(409);
        $chartsStarted = microtime(true);
        usort($recent, static function($a,$b): int {
            $date=strcmp($b['transaction_date'],$a['transaction_date']);
            if ($date !== 0) return $date;
            $created=bccomp((new \DateTimeImmutable($b['created_at']))->format('U.u'),(new \DateTimeImmutable($a['created_at']))->format('U.u'),6);
            return $created !== 0 ? $created : strcmp($b['id'],$a['id']);
        });
        if ($history) return ['transactions'=>$recent,'user_id'=>$user,'data_generation'=>$data['data_generation']];
        require_once __DIR__.'/DashboardCharts.php';
        $charts=DashboardCharts::aggregate($recent,$categoryMap,$start,$end);
        Timings::mark('charts', $chartsStarted);
        return ['user_id'=>$user,'data_generation'=>$data['data_generation'],'period'=>$start.' to '.$end,
            'summary'=>$summary,'accounts'=>$active,'counts'=>$counts,'recent_transactions'=>array_slice($recent,0,10)] + $charts;
    }
}
