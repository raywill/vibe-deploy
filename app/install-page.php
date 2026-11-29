<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/core.php';
require ROOT.'/app/view.php';
require ROOT.'/app/install-support.php';

$complete=installed();
$error='';$requestOrigin='';
try { $requestOrigin=requestOrigin();if ($complete) adminHost(db()); }
catch(Throwable $e) {
    header('Cache-Control: no-store');http_response_code($e instanceof Problem?$e->status:500);head('安装入口不可用','安装向导');
    alertBox($e instanceof Problem?$e->getMessage():'无法读取安装状态。请检查 state 目录及 data.json 的权限和是否完整。');foot();exit;
}
browser();
$steps=['环境检查','域名与存储','创建管理员','确认安装'];
$step=(int)($_SESSION['setup_step']??1);
$form=$_SESSION['setup']??[];
$public=$_SESSION['setup_public_draft']??$form['public_origin']??'';
$site=$_SESSION['setup_site_draft']??$form['public_root']??'';
$roots=null;
$admin=$form['user']??'';

if (!$complete&&method('POST')) {
    try {
        verifyCsrf();
        $action=p('action');
        if ($action==='back') { $_SESSION['setup_step']=max(1,$step-1);redirect('install.php'); }
        if ((int)p('step')!==$step||!in_array($step,[1,2,3,4],true)) fail('step','安装步骤已变化，请刷新后重试。',409);
        if ($step===1) {checkRuntime();}
        if ($step===2) {
            $public=$_SESSION['setup_public_draft']=trim(p('public_origin'));
            $site=$_SESSION['setup_site_draft']=trim(p('site_root'));
            $roots=configureContentRoots($site);
            if($action==='inspect'){redirect('install.php?check=1');}
            $public=origin($public);
            if (parse_url($public,PHP_URL_HOST)===parse_url($requestOrigin,PHP_URL_HOST)) fail('isolation','作品站必须使用和管理后台不同的主机名；只换路径或端口不够。');
            checkStorage(...$roots);
            $given=p('install_key');$expected=installKeyDigest();
            if ($expected===''||!hash_equals($expected,digest($given))) fail('setup_key','安装密钥不正确或已过期。请在服务器重新生成，再粘贴到这里。',403);
            $form=['public_origin'=>$public,'admin_origin'=>$requestOrigin,'admin_base'=>adminBase(),'public_root'=>$roots[0],'release_root'=>$roots[1],'setup_digest'=>$expected];
        }
        if ($step===3) {
            $admin=username(p('username'));
            $form['user']=$admin;
            $form['password']=passwordHash(p('password'),p('repeat'));
        }
        if ($step===4) {
            if (p('review')!=='yes') fail('review','请确认两个站点的根目录不会混用。');
            if (($form['admin_origin']??null)!==$requestOrigin) fail('host','管理域名已经变化，请返回第二步重新校验。');
            if (($form['admin_base']??null)!==adminBase()) fail('base_path','管理后台路径已变化，请返回第二步重新校验。');
            checkRuntime();
            $roots=configureContentRoots($form['public_root']??'');
            if($roots[1]!==($form['release_root']??null))fail('storage','目录已变化，请返回第二步重新校验。');
            checkStorage(...$roots);
            locked(function()use($form){
                if (installed()) fail('installed','另一安装会话已完成，请直接进入管理后台。',409);
                $key=installKeyDigest();
                if ($key===''||!hash_equals($key,$form['setup_digest']??'')) fail('setup_key','安装密钥已过期或重新生成，请返回第二步验证新密钥。',403);
                $data=['schema'=>1,'admin_origin'=>$form['admin_origin'],'public_origin'=>$form['public_origin'],'admin_base'=>$form['admin_base'],
                    'public_root'=>$form['public_root'],'release_root'=>$form['release_root'],
                    'users'=>[$form['user']=>['role'=>'admin','password'=>$form['password'],'created'=>time()]],
                    'invites'=>[],'tokens'=>[],'projects'=>[],'audit'=>[],'login_attempts'=>[]];
                audit($data,$form['user'],'install','site');saveDb($data);
                @unlink(STATE.'/install.key');
            });
            unset($_SESSION['setup'],$_SESSION['setup_step'],$_SESSION['setup_public_draft'],$_SESSION['setup_site_draft']);
            loginAs($form['user']);redirect('install.php?complete=1');
        }
        $_SESSION['setup']=$form;
        $_SESSION['setup_step']=$step+1;
        redirect('install.php');
    }catch(Problem $e){$error=$e->getMessage();http_response_code($e->status);}
    catch(Throwable $e){error_log('vibe-deploy install: '.$e::class);$error='安装写入失败。请检查状态目录权限和磁盘剩余空间后重试。';http_response_code(500);}
}
head('安装向导','安装向导');
echo '<div class="wizard"><p class="eyebrow">SETUP</p><h1>安装 Vibe Deploy</h1><p class="lead">把静态作品发布到独立域名。安装前，准备一个管理域名和一个只读作品站。</p>';
if ($complete) {
    $d=db();
    echo '<section class="card"><p class="eyebrow">完成</p><h2>系统已经安装</h2><p class="muted">安装入口已锁定，不会覆盖现有账号或项目。</p>';
    if (getUser($d)!==null){
        echo '<dl><dt>管理后台</dt><dd>'.esc($d['admin_origin'].($d['admin_base']??adminBase())).'</dd><dt>作品地址</dt><dd>'.esc($d['public_origin']).'/用户名/项目名/</dd></dl>';
        codeBox('作品站 Nginx 参考配置',nginxExample($d['public_origin'],$d['public_root']??SITES));
    }
    echo '<a class="btn primary" href="index.php">进入管理后台</a></section></div>';foot();exit;
}
echo '<ol class="steps" aria-label="安装进度">';
foreach($steps as $i=>$label)echo '<li '.($i+1===$step?'aria-current="step"':($i+1<$step?'class="done"':'')).'><b>第 '.($i+1).' 步</b>'.esc($label).'</li>';
echo '</ol><section class="card"><h2>'.esc($steps[$step-1]).'</h2>';
alertBox($error);
if($step===1){
    echo '<p class="muted">以下结果来自当前处理网页请求的 PHP，而不是终端里的 PHP。</p><ul class="checklist">';
    foreach(runtimeChecks() as [$name,$ok,$hint])echo '<li><span class="badge '.($ok?'':'off').'">'.($ok?'通过':'待修复').'</span>'.esc($name).($ok?'':'<br><small>'.esc($hint).'</small>').'</li>';
    echo '</ul><p class="muted">Nginx 请求大小无法从 PHP 读取。请只给发布接口配置 <code>client_max_body_size 10m;</code>，安装后用边界测试验证实际上传路径。</p>';
}
if($step===2){
    echo '<p class="muted">管理域名自动识别为 <strong>'.esc($requestOrigin.adminBase()).'</strong>。请另外准备一个独立主机名，只对外提供作品。</p><ul class="checklist">';
    if($roots===null&&$site!==''){try{$roots=configureContentRoots($site);}catch(Problem $e){if($error==='')alertBox($e->getMessage());}}
    if($roots===null)echo '<li>先在下方填写作品目录，再点「检查目录」。</li>';
    foreach($roots===null?[]:storageChecks(...$roots) as [$label,$ok,$path])echo '<li><span class="badge '.($ok?'':'off').'">'.($ok?'通过':'待修复').'</span>'.esc($label).'<br><code>'.esc($path).'</code></li>';
    echo '</ul><details'.(installKeyDigest()===''||q('check')==='1'?' open':'').'><summary>准备目录与生成安装密钥</summary>';
    codeBox('服务器终端命令',storageHelp($roots));
    echo '<p class="muted">若报无法进入上级目录，只给 PHP-FPM 用户必要的进入权限。Nginx 用户还需要读取作品和遍历版本目录。若使用 YOUR_PHP_FPM_USER，占位符请换成实际运行账号。不用 setfacl，也不要使用 chmod 777。</p></details>';
}
echo '<form method="post">'.csrfField().'<input type="hidden" name="step" value="'.$step.'">';
if($step===2){field('作品站点地址','public_origin',$public,'url','placeholder="https://vibe.example.com"');field('公开作品目录（绝对路径）','site_root',$site,'text','placeholder="/srv/vibe-content" spellcheck="false"');echo '<p class="muted">Nginx 的作品站根目录就是这里。历史版本放在独立的同级目录中，不出现在作品域名下。</p><button class="soft" name="action" value="inspect" formnovalidate>检查目录，显示准备命令</button>';field('一次性安装密钥','install_key','','password','autocomplete="off"');}
if($step===3){echo '<p class="muted">只允许英文字母和数字，用户名不区分大小写。密码至少 8 字节。</p>';field('管理员用户名','username',$admin,'text','maxlength="32" autocomplete="username"');field('设置密码','password','','password','autocomplete="new-password"');field('再输一次','repeat','','password','autocomplete="new-password"');}
if($step===4){echo '<p class="muted">这一步写入账号和站点配置，不修改 Nginx。安装成功后可复制作品站配置。</p><dl><dt>管理后台</dt><dd>'.esc($form['admin_origin'].$form['admin_base']).'</dd><dt>作品地址</dt><dd>'.esc($form['public_origin']).'/用户名/项目名/</dd><dt>公开作品目录</dt><dd><code>'.esc($form['public_root']).'</code></dd><dt>私有历史版本目录</dt><dd><code>'.esc($form['release_root']).'</code></dd><dt>首个管理员</dt><dd>'.esc($form['user']).'</dd></dl><label><input type="checkbox" name="review" value="yes" required> 管理站只映射应用的公开入口，作品站根目录为上述自定义路径，不执行 PHP。</label>';}
echo '<div class="actions">';
if($step>1)echo '<button class="soft" name="action" value="back" formnovalidate>上一步</button>';else echo '<span></span>';
echo '<button name="action" value="next">'.esc($step===4?'确认安装':'校验并继续').'</button></div></form></section></div>';foot();
