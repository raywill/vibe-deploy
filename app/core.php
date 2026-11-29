<?php
declare(strict_types=1);

define('ROOT', dirname(__DIR__));
define('STATE', ROOT.'/state');
define('SITES', ROOT.'/sites');
define('RELEASES', ROOT.'/releases');
const RAW_LIMIT=4_000_000, ARCHIVE_LIMIT=8_388_608, EXTRACT_LIMIT=16_777_216, REQUEST_LIMIT=9_437_184;
const FILE_LIMIT=1200, PROJECT_LIMIT=50, TOKEN_DAYS=90;

final class Problem extends RuntimeException {
    public function __construct(public readonly string $kind, string $message, public readonly int $status=400) { parent::__construct($message); }
}
function fail(string $kind, string $msg, int $status=400): never { throw new Problem($kind,$msg,$status); }
function installed(): bool { return is_file(STATE.'/data.json'); }
function esc(string $s): string { return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function secret(): string { return bin2hex(random_bytes(32)); }
function digest(string $s): string { return hash('sha256',$s); }
function p(string $name): string { $s=$_POST[$name]??'';return is_string($s)?$s:''; }
function q(string $name): string { $s=$_GET[$name]??'';return is_string($s)?$s:''; }
function method(string $verb): bool { return ($_SERVER['REQUEST_METHOD']??'GET')===$verb; }
function username(string $s): string {
    if (!preg_match('/\A[a-zA-Z0-9]{1,32}\z/D',$s)) fail('username','用户名只允许 1–32 个英文字母或数字。');
    return strtolower($s);
}
function slug(string $s): string {
    if (!preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,46}[a-z0-9])?\z/D',$s)) fail('slug','项目名请用 1–48 个小写英文字母、数字或短横线，首尾不能是短横线。');
    return $s;
}
function passwordHash(string $s,string $repeat): string {
    if ($s!==$repeat) fail('password','两次输入的密码不一致。');
    if (strlen($s)<8||strlen($s)>72||str_contains($s,"\0")) fail('password','密码需要 8–72 字节；无需满足字符组合规则。');
    return password_hash($s,PASSWORD_DEFAULT);
}
function origin(string $s): string {
    $dev=getenv('VIBE_DEV')==='1';
    if (!preg_match('~\A(https|http)://([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)(?::([0-9]{1,5}))?/?\z~iD',trim($s),$m))
        fail('origin','请输入完整站点地址，只填协议、域名和可选端口，不带路径。');
    if (strtolower($m[1])!=='https'&&!($dev&&in_array($m[2],['127.0.0.1','localhost'],true))) fail('origin','正式站点必须使用 HTTPS。');
    if (!filter_var($m[2],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) || (isset($m[3])&&((int)$m[3]<1||(int)$m[3]>65535))) fail('origin','域名或端口格式不正确。');
    $scheme=strtolower($m[1]);
    return $scheme.'://'.strtolower($m[2]).(isset($m[3])&&(int)$m[3]!==($scheme==='https'?443:80)?':'.(int)$m[3]:'');
}
function requestOrigin(): string {
    return origin((!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off'?'https':'http').'://'.($_SERVER['HTTP_HOST']??''));
}
function adminHost(array $db): void {
    if (requestOrigin()!==$db['admin_origin']||isset($db['admin_base'])&&adminBase()!==$db['admin_base']) fail('host','请从配置的管理域名访问。',421);
}
function projectUrl(array $db,string $user,string $project): string {
    return $db['public_origin'].'/'.$user.'/'.$project.'/';
}
function db(): array {
    if (!installed()) fail('not_installed','系统还未安装。',503);
    $body=file_get_contents(STATE.'/data.json');
    if ($body===false) throw new RuntimeException('Unable to read registry');
    $data=json_decode($body,true,64,JSON_THROW_ON_ERROR);
    if (!is_array($data)||($data['schema']??null)!==1) throw new RuntimeException('Unsupported registry');
    return $data;
}
function saveDb(array $data): void {
    $path=tempnam(STATE,'.db-');
    if ($path===false) throw new RuntimeException('Unable to allocate registry');
    try {
        $body=json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
        if (!chmod($path,0600)||file_put_contents($path,$body)!==strlen($body)||!rename($path,STATE.'/data.json')) throw new RuntimeException('Unable to replace registry');
    } finally { if (is_file($path)) @unlink($path); }
}
function locked(callable $fn): mixed {
    $h=fopen(STATE.'/registry.lock','c+b');
    if ($h===false) throw new RuntimeException('Unable to open registry lock');
    try {
        if (!flock($h,LOCK_EX)) throw new RuntimeException('Unable to lock registry');
        return $fn();
    } finally { fclose($h); }
}
function browser(): void {
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    session_name(getenv('VIBE_DEV')==='1'?'vibe_session':'__Host-vibe_session');
    ini_set('session.use_strict_mode','1');
    session_set_cookie_params(['path'=>'/','secure'=>getenv('VIBE_DEV')!=='1','httponly'=>true,'samesite'=>'Strict']);
    if (!session_start()) throw new RuntimeException('Unable to open session');
}
function csrf(): string { return $_SESSION['csrf']??=secret(); }
function csrfField(): string { return '<input type="hidden" name="csrf" value="'.esc(csrf()).'">'; }
function verifyCsrf(): void {
    if (!hash_equals(csrf(),p('csrf'))) fail('csrf','会话已变化，请刷新页面后再试。',403);
}
function loginAs(string $user): void { session_regenerate_id(true);$_SESSION=['user'=>$user,'csrf'=>secret()]; }
function redirect(string $to): never { header('Location: '.$to,true,303);exit; }
function getUser(array $db): ?string {
    $u=$_SESSION['user']??null;
    return is_string($u)&&isset($db['users'][$u]['password'])&&empty($db['users'][$u]['disabled'])?$u:null;
}
function requireAdmin(array $db,?string $u): void {
    if ($u===null||($db['users'][$u]['role']??'')!=='admin') fail('forbidden','只有站点管理员可以执行此操作。',403);
}
function authenticated(array $db): array {
    $h=$_SERVER['HTTP_AUTHORIZATION']??'';
    if (!preg_match('/\ABearer (vd1\.[a-f0-9]{16}\.[a-f0-9]{64})\z/Di',$h,$m)) fail('token_rejected','发布令牌无效或已撤销。',401);
    $id=explode('.',$m[1])[1];
    $token=$db['tokens'][$id]??null;
    if (!$token||!hash_equals($token['digest'],digest($m[1]))||!empty($db['users'][$token['user']]['disabled'])||!isset($db['users'][$token['user']]['password'])) fail('token_rejected','发布令牌无效或已撤销。',401);
    if ($token['expires']<=time()) fail('token_expired','发布令牌已过期，请在「连接 Agent」重新生成。',401);
    return $token;
}
function discardTree(string $root): void {
    if (is_link($root)||is_file($root)) { unlink($root);return; }
    if (!is_dir($root)) return;
    foreach (new FilesystemIterator($root,FilesystemIterator::SKIP_DOTS) as $f) discardTree($f->getPathname());
    rmdir($root);
}
function ensureDir(string $path,int $mode): void {
    if (is_link($path)||(!is_dir($path)&&!mkdir($path,$mode,true))||!is_dir($path)) throw new RuntimeException('Directory unavailable');
}
function audit(array &$db,string $actor,string $action,string $object): void {
    $db['audit'][]=['at'=>time(),'by'=>$actor,'action'=>$action,'object'=>$object];
    $db['audit']=array_slice($db['audit'],-300);
}
function adminBase(): string {
    $path=dirname($_SERVER['SCRIPT_NAME']??'/index.php');
    if($path==='/'||$path==='.')return '/';
    if(!preg_match('~\A(/[A-Za-z0-9_-]+)+\z~D',$path))fail('base_path','管理后台路径含有不支持的字符。',421);
    return $path.'/';
}
function contentRoots(): array {
    static $roots;
    if ($roots!==null) return $roots;
    $stored=db();
    return $roots=[$stored['public_root']??SITES,$stored['release_root']??RELEASES];
}
