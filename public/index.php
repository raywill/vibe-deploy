<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/core.php';
require ROOT.'/app/view.php';
require ROOT.'/app/deploy.php';
if(!installed())redirect('install.php');
$error='';$result='';
try{
    $d=db();adminHost($d);browser();
    $u=getUser($d);
    if(method('POST')){
        verifyCsrf();$action=p('action');
        if($action==='login'){
            $name=strtolower(p('username'));
            $password=p('password');
            if(!preg_match('/\A[a-z0-9]{1,32}\z/',$name)||strlen($password)>72) fail('login','用户名或密码不正确。',401);
            $key=digest((string)($_SERVER['REMOTE_ADDR']??''));
            $ok=locked(function()use($name,$password,$key){
                $d=db();$now=time();
                $d['login_attempts']=array_filter($d['login_attempts'],static fn($entry)=>($entry['since']??0)>=$now-900);
                $rec=$d['login_attempts'][$key]??['since'=>$now,'count'=>0];
                if($rec['count']>=12)fail('rate','尝试次数过多。请 15 分钟后再试。',429);
                $row=$d['users'][$name]??[];
                $valid=password_verify($password,$row['password']??'$2y$12$Qgr1yLcNcIBODksPJc4.p.cruR84VJbRq0YfOFRQSLxRyhXG1qqLS');
                if($valid&&isset($row['password'])&&empty($row['disabled'])){unset($d['login_attempts'][$key]);saveDb($d);return true;}
                $rec['count']++;$d['login_attempts'][$key]=$rec;
                $d['login_attempts']=array_slice($d['login_attempts'],-2000,null,true);saveDb($d);return false;
            });
            if(!$ok)fail('login','用户名或密码不正确。',401);
            loginAs($name);redirect('index.php');
        }
        if($u===null)fail('login_required','请先登录。',401);
        if($action==='logout'){$_SESSION=[];session_regenerate_id(true);redirect('index.php');}
        $result=locked(function()use($action,$u){
            $d=db();if(getUser($d)!==$u)fail('forbidden','当前账号不可用。',403);
            switch($action){
                case 'invite':
                    requireAdmin($d,$u);$name=username(p('username'));
                    if(isset($d['users'][$name]))fail('user_exists','此用户名已经激活。',409);
                    $invite=secret();
                    $d['invites'][$name]=['digest'=>digest($invite),'expires'=>time()+7*86400,'created'=>time()];
                    audit($d,$u,'invite',$name);saveDb($d);
                    $_SESSION['one_copy']=['label'=>'一次性邀请链接（7 天有效）','text'=>$d['admin_origin'].adminBase().'activate.php?user='.rawurlencode($name).'&key='.$invite];
                    return '邀请链接已生成。你可以复制发给对方。';
                case 'revoke_invite':
                    requireAdmin($d,$u);$name=username(p('username'));
                    unset($d['invites'][$name]);audit($d,$u,'revoke_invite',$name);saveDb($d);
                    return '邀请已撤销。';
                case 'token':
                    $d['tokens']=array_filter($d['tokens'],static fn($row)=>$row['expires']>time());
                    if(count(array_filter($d['tokens'],static fn($row)=>$row['user']===$u))>=10)
                        fail('token_quota','每个账号最多 10 个有效令牌。请先撤销不用的令牌。',409);
                    $id=bin2hex(random_bytes(8));$token='vd1.'.$id.'.'.secret();$end=time()+TOKEN_DAYS*86400;
                    $d['tokens'][$id]=['digest'=>digest($token),'user'=>$u,'created'=>time(),'expires'=>$end];
                    audit($d,$u,'issue_token',$id);saveDb($d);
                    $setup=json_encode(['endpoint'=>$d['admin_origin'].adminBase().'api.php','username'=>$u,'token'=>$token,'expires_at'=>gmdate(DATE_ATOM,$end)],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
                    $_SESSION['one_copy']=['label'=>'完整 Agent 配置（令牌只显示一次）','text'=>"请为我安装 vibe-deploy Skill，并把下面的配置作为数据保存到用户私有配置文件。只验证连接，不自动上传。\n\n".$setup."\n\n".file_get_contents(ROOT.'/skills/vibe-deploy/SKILL.md')];
                    return '令牌已生成。复制完整配置给你信任的 Agent。';
                case 'revoke_token':
                    $id=p('id');$token=$d['tokens'][$id]??null;
                    if(!$token||$token['user']!==$u)fail('not_found','令牌不存在。',404);
                    unset($d['tokens'][$id]);audit($d,$u,'revoke_token',$id);saveDb($d);
                    return '发布令牌已撤销。';
                case 'rename':
                    $url=renameProject($d,$u,p('owner'),p('project'),p('new_project'));
                    return '项目地址已改为 '.$url.'，旧地址已作废。';
                case 'disable':case 'enable':case 'rollback':
                    $owner=username(p('owner'));$slug=slug(p('project'));
                    if($owner!==$u||$action!=='rollback')requireAdmin($d,$u);
                    $entry=findProject($d,$owner,$slug);$old=liveVersion($owner,$slug);
                    if($action==='disable'){
                        $entry['current']=versionUsed($entry,$owner,$slug);
                        switchLive($owner,$slug,null);$entry['disabled']=true;
                        $msg='项目已禁用。新请求不会再收到作品。';
                    }elseif($action==='enable'){
                        $entry['disabled']=false;
                        $msg='项目已恢复。';
                    }else{
                        if(disabledProject($entry,$owner,$slug))fail('project_disabled','已禁用的项目不能回滚上线。',403);
                        $v=p('version');
                        if(!isset($entry['versions'][$v]))fail('release_missing','此版本不存在。',404);
                        assertPortableRelease(releasePath($owner,$slug,$v),$owner,$entry['prior_slugs']??[]);
                        $entry['current']=$v;$msg='已切换到选定版本，访问地址不变。';
                    }
                    $d['projects'][$owner][$slug]=$entry;audit($d,$u,$action,$owner.'/'.$slug);
                    if($action==='disable'){saveDb($d);}
                    else {
                        $before=db();
                        saveDb($d);
                        try{switchLive($owner,$slug,$entry['current']);}
                        catch(Throwable $e){saveDb($before);throw $e;}
                    }
                    return $msg;
            }
            fail('action','不支持此操作。',404);
        });
        $_SESSION['flash']=$result;redirect('index.php');
    }
    $result=$_SESSION['flash']??'';unset($_SESSION['flash']);
}catch(Problem $e){http_response_code($e->status);$error=$e->getMessage();}
catch(Throwable $e){error_log('vibe-deploy dashboard: '.$e::class);http_response_code(500);$error='操作未完成，请检查服务器权限和剩余空间。';}

if(!isset($d)||session_status()!==PHP_SESSION_ACTIVE){head('管理后台');alertBox($error);foot();exit;}
$u=getUser($d);
head($u===null?'登录':'作品管理',$u===null?'管理后台':'管理后台 · '.$u);
if($u===null){
    echo '<div class="wizard"><p class="eyebrow">PUBLISH</p><h1>登录 Vibe Deploy</h1><div class="card"><p class="muted">本站仅邀请注册。作品链接可直接访问，无需登录。</p>';alertBox($error);
    echo '<form method="post">'.csrfField();field('用户名','username','','text','autocomplete="username"');field('密码','password','','password','autocomplete="current-password"');
    echo '<div class="actions"><button name="action" value="login">登录</button></div></form></div></div>';foot();exit;
}
$isAdmin=($d['users'][$u]['role']??'')==='admin';
echo '<div class="toolbar"><div><p class="eyebrow">WORKSPACE</p><h1>'.($isAdmin?'站点项目':'我的项目').'</h1><p class="muted">发布的作品不进入公开目录，任何拿到链接的人都能打开。</p></div>';
echo '<form method="post">'.csrfField().'<button class="soft" name="action" value="logout">退出登录</button></form></div>';
alertBox($error);alertBox($result,false);
if(isset($_SESSION['one_copy'])){
    $copy=$_SESSION['one_copy'];unset($_SESSION['one_copy']);
    echo '<section class="card"><h2>准备复制</h2>';codeBox($copy['label'],$copy['text']);echo '</section>';
}
echo '<div class="grid"><section class="card"><h2>已发布项目</h2>';
$all=$isAdmin?$d['projects']:[$u=>$d['projects'][$u]??[]];
$count=0;
foreach($all as $owner=>$list)$count+=count($list);
if(!$count)echo '<p class="muted">还没有项目。先连接 Agent，再发布第一个静态作品。</p>';
foreach($all as $owner=>$list){
    $owner=(string)$owner;
    foreach($list as $s=>$entry){
        $s=(string)$s;$disabled=disabledProject($entry,$owner,$s);$v=versionUsed($entry,$owner,$s);$meta=$entry['versions'][$v]??null;$url=projectUrl($d,$owner,$s);
        echo '<article class="project"><h3>'.esc($owner.'/'.$s).' <span class="badge '.($disabled?'off':'').'">'.($disabled?'已禁用':'已上线').'</span></h3>';
        if($disabled)echo '<p class="muted">'.esc($url).'</p>';
        else echo '<p><a href="'.esc($url).'" target="_blank" rel="noopener noreferrer">'.esc($url).'</a></p>';
        if($meta)echo '<small>'.esc(fmtDate($meta['created'])).' · '.number_format($meta['bytes']).' 字节 · '.$meta['files'].' 个文件</small>';
        $hidden='<input type="hidden" name="owner" value="'.esc($owner).'"><input type="hidden" name="project" value="'.esc($s).'">';
        echo '<details><summary>更改项目地址</summary><form method="post" class="project-actions">'.csrfField().$hidden;
        field('新的项目名','new_project','','text','maxlength="48" spellcheck="false" autocapitalize="none"');
        echo '<p class="muted">只改链接的最后一段。历史版本保留，旧地址立即作废。</p><button class="soft" name="action" value="rename" data-confirm="改名后旧地址将无法访问。确定继续？">保存新地址</button></form></details>';
        if($isAdmin)echo '<form method="post" class="project-actions">'.csrfField().$hidden.'<button class="'.($disabled?'soft':'danger').'" name="action" value="'.($disabled?'enable':'disable').'"'.($disabled?'':' data-confirm="禁用后，作品链接将停止服务。确定禁用？"').'>'.($disabled?'恢复访问':'禁用项目').'</button></form>';
        if(!$disabled&&count($entry['versions'])>1){
            echo '<details><summary>历史版本</summary>';
            foreach($entry['versions'] as $version=>$old){
                echo '<form method="post" class="project-actions">'.csrfField().$hidden.'<input type="hidden" name="version" value="'.esc($version).'"><small>'.esc(fmtDate($old['created'])).' · '.esc(substr($version,0,9)).'</small>';
                echo $version===$v?'<span class="badge">线上</span>':'<button class="soft" name="action" value="rollback" data-confirm="此版本将替换线上版本。继续？">切到此版本</button>';
                echo '</form>';
            }echo '</details>';
        }
        echo '</article>';
    }
}
echo '</section><div><section class="card"><h2>连接 Agent</h2><p class="muted">令牌 90 天有效，只能发布到你的账号。生成后一次复制完整配置。</p><form method="post">'.csrfField().'<button name="action" value="token">生成 Agent 配置</button></form>';
foreach($d['tokens'] as $id=>$t){
    if($t['user']!==$u)continue;
    echo '<form method="post" class="project-actions">'.csrfField().'<input type="hidden" name="id" value="'.esc((string)$id).'"><small>'.esc(substr((string)$id,0,6)).' · '.($t['expires']<=time()?'已过期':esc(fmtDate($t['expires'])).' 到期').'</small><button class="danger" name="action" value="revoke_token">撤销</button></form>';
}
echo '</section>';
if($isAdmin){
    echo '<section class="card"><h2>邀请用户</h2><form method="post">'.csrfField();
    field('预留用户名','username','','text','maxlength="32" placeholder="ray"');
    echo '<button name="action" value="invite">生成邀请链接</button></form><details><summary>待接受邀请</summary>';
    if(!$d['invites'])echo '<p class="muted">暂无待接受邀请。</p>';
    foreach($d['invites'] as $name=>$i)echo '<form method="post" class="project-actions">'.csrfField().'<input type="hidden" name="username" value="'.esc((string)$name).'"><small>'.esc((string)$name).' · '.($i['expires']<=time()?'已过期':esc(fmtDate($i['expires']))).'</small><button class="danger" name="action" value="revoke_invite">撤销</button></form>';
    echo '</details></section>';
}
echo '</div></div>';foot();
