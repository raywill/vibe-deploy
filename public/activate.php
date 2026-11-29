<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/core.php';
require ROOT.'/app/view.php';
$error='';$ready=false;$user='';
try{
    $d=db();adminHost($d);browser();
    if(method('GET')&&q('key')!==''){
        $user=username(q('user'));$key=q('key');
        $row=$d['invites'][$user]??null;
        if(!$row||!preg_match('/\A[a-f0-9]{64}\z/D',$key)||$row['expires']<=time()||!hash_equals($row['digest'],digest($key))||isset($d['users'][$user]))
            fail('invite_invalid','此邀请无效、已使用或已过期。请联系管理员重新邀请。',410);
        $_SESSION['activation']=['user'=>$user,'digest'=>digest($key)];
        redirect('activate.php');
    }
    $pre=$_SESSION['activation']??null;
    $user=$pre['user']??'';
    $row=$d['invites'][$user]??null;
    if(!$pre||!$row||$row['expires']<=time()||!hash_equals($row['digest'],$pre['digest'])||isset($d['users'][$user]))
        fail('invite_invalid','此邀请无效、已使用或已过期。请联系管理员重新邀请。',410);
    $ready=true;
    if(method('POST')){
        verifyCsrf();
        $hash=passwordHash(p('password'),p('repeat'));
        locked(function()use($user,$hash,$pre){
            $d=db();$i=$d['invites'][$user]??null;
            if(!$i||$i['expires']<=time()||!hash_equals($i['digest'],$pre['digest'])||isset($d['users'][$user]))fail('invite_invalid','此邀请已经失效。',410);
            $d['users'][$user]=['role'=>'member','password'=>$hash,'created'=>time()];unset($d['invites'][$user]);
            audit($d,$user,'activate',$user);saveDb($d);
        });
        loginAs($user);redirect('index.php');
    }
}catch(Problem $e){http_response_code($e->status);$error=$e->getMessage();}
catch(Throwable $e){http_response_code(500);error_log('vibe-deploy activate: '.$e::class);$error='暂时无法激活账号，请稍候再试。';}
head('接受邀请','接受邀请');
echo '<div class="wizard"><h1>加入 Vibe Deploy</h1><section class="card">';
alertBox($error);
if($ready){
    echo '<p>为 <strong>'.esc($user).'</strong> 设置密码，激活后直接进入「我的项目」。</p><form method="post">'.csrfField();
    field('设置密码','password','','password','autocomplete="new-password"');field('再输一次','repeat','','password','autocomplete="new-password"');
    echo '<div class="actions"><button>激活账号</button></div></form>';
}else echo '<a class="btn soft" href="index.php">返回登录</a>';
echo '</section></div>';foot();
