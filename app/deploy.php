<?php
declare(strict_types=1);

const EXTENSIONS=['html','htm','css','js','mjs','json','png','jpg','jpeg','webp','gif','svg','ico','avif',
    'woff','woff2','ttf','otf','mp3','wav','ogg','m4a','mp4','webm','wasm','txt','pdf','webmanifest','xml','vtt','glb','gltf','bin'];
function safeEntry(string $raw): string {
    $path=rtrim($raw,'/');
    if (strlen($path)>240||$path===''||str_contains($raw,'//')) fail('invalid_entry','压缩包内有不支持的文件路径。');
    $parts=explode('/',$path);
    if(count($parts)>12) fail('invalid_entry','压缩包目录层数过多。');
    foreach ($parts as $part){
        if(!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,99}\z/D',$part)||str_ends_with($part,'.')||str_contains($part,'..')||
          in_array(strtolower($part),['node_modules','composer.lock','package-lock.json','yarn.lock','pnpm-lock.yaml','package.json'],true))
            fail('invalid_entry','文件名只能用英文字母、数字、点、下划线和短横线，且不能包含隐藏目录或依赖文件。');
    }
    return $path;
}
function unpackBundle(string $file,string $stage): array {
    $zip=new ZipArchive();
    if ($zip->open($file,ZipArchive::RDONLY|ZipArchive::CHECKCONS)!==true) fail('invalid_zip','无法读取 ZIP，请重新打包。');
    try {
        if($zip->numFiles>FILE_LIMIT) fail('file_count','ZIP 内文件与目录条目不能超过 '.FILE_LIMIT.'。',413);
        $checked=[];$seen=[];$bytes=0;$count=0;$hasIndex=false;
        for($i=0;$i<$zip->numFiles;$i++){
            $info=$zip->statIndex($i);
            if ($info===false) fail('invalid_zip','无法读取 ZIP 条目。');
            $name=$info['name'];$directory=str_ends_with($name,'/');$path=safeEntry($name);$lower=strtolower($path);
            if(isset($seen[$lower])) fail('duplicate_entry','ZIP 中存在重复或仅大小写不同的路径。');
            $seen[$lower]=$directory;
            $opsys=0;$attr=0;
            if($zip->getExternalAttributesIndex($i,$opsys,$attr)&&$opsys===ZipArchive::OPSYS_UNIX){
                $type=($attr>>16)&0170000;
                if($type!==0&&$type!==($directory?0040000:0100000)) fail('invalid_entry','ZIP 中只能包含普通文件和目录，不能包含链接。');
            }
            if($directory) continue;
            if(!in_array(strtolower(pathinfo($path,PATHINFO_EXTENSION)),EXTENSIONS,true)) fail('unsupported_file','不支持此静态文件类型：'.$path);
            if(($info['encryption_method']??0)!==0) fail('invalid_zip','不支持加密 ZIP。');
            if($info['size']<0||($bytes+=$info['size'])>EXTRACT_LIMIT) fail('extract_limit','解压后的文件超过服务端安全上限。',413);
            $count++;$checked[]=[$name,$path,$info['size']];
            if($path==='index.html'&&$info['size']>0)$hasIndex=true;
        }
        if(!$hasIndex) fail('index_missing','ZIP 根目录需要一个非空的 index.html，不要把构建目录本身套在外层。');
        foreach($seen as $path=>$isDir){
            for($prefix=dirname($path);$prefix!=='.';$prefix=dirname($prefix))
                if(array_key_exists($prefix,$seen)&&!$seen[$prefix]) fail('invalid_entry','ZIP 中有文件与目录重名。');
        }
        foreach($checked as [$name,$path,$size]){
            $dest=$stage.'/'.$path;$dir=dirname($dest);
            ensureDir($dir,0755);
            $in=$zip->getStream($name);
            if(!is_resource($in)) fail('invalid_zip','无法解压 ZIP 条目。');
            try{
                $out=fopen($dest,'xb');
                if(!is_resource($out)) fail('invalid_entry','无法创建静态文件，请检查 ZIP 中的文件路径。');
                try{ $n=stream_copy_to_stream($in,$out,$size+1); }
                finally { fclose($out); }
                if($n!==$size||!feof($in)) fail('invalid_zip','ZIP 条目大小不符，未发布。');
                if(!chmod($dest,0644)) throw new RuntimeException('Unable to set static file permission');
            }finally{fclose($in);}
        }
        return ['bytes'=>$bytes,'files'=>$count];
    }finally{$zip->close();}
}
function releasePath(string $user,string $project,string $version): string {
    if(!preg_match('/\Av[a-f0-9]{24}\z/',$version)) throw new RuntimeException('Invalid registered version');
    return contentRoots()[1].'/'.username($user).'/'.slug($project).'/'.$version;
}
function livePath(string $user,string $project): string { return contentRoots()[0].'/'.username($user).'/'.slug($project); }
function liveVersion(string $user,string $project): ?string {
    $path=livePath($user,$project);
    if(!is_link($path))return null;
    $link=readlink($path);
    if(!is_string($link))return null;
    $v=basename($link);
    if(!preg_match('/\Av[a-f0-9]{24}\z/',$v)||$link!==releasePath($user,$project,$v)||!is_file($link.'/index.html'))return null;
    return $v;
}
function switchLive(string $user,string $project,?string $version): void {
    $path=livePath($user,$project);
    if(is_link(dirname($path))) throw new RuntimeException('Invalid live namespace');
    if((file_exists($path)||is_link($path))&&!is_link($path)) fail('path_conflict','公开目录存在非托管内容，请管理员先处理。',409);
    if($version===null){
        if(is_link($path)&&!unlink($path)) throw new RuntimeException('Unable to remove live pointer');
        return;
    }
    $target=releasePath($user,$project,$version);
    if(!is_file($target.'/index.html')) fail('release_missing','目标版本文件缺失。',409);
    ensureDir(dirname($path),0755);
    $link=dirname($path).'/.switch-'.bin2hex(random_bytes(12));
    try{
        if(!symlink($target,$link)||!rename($link,$path))throw new RuntimeException('Unable to switch live pointer');
    }finally{if(is_link($link))unlink($link);}
    clearstatcache(true,$path);
}
function disabledProject(array $p,string $u,string $s): bool {
    $live=liveVersion($u,$s);
    return !empty($p['disabled'])||$live===null||!isset($p['versions'][$live]);
}
function findProject(array $db,string $u,string $s): array {
    return $db['projects'][$u][$s]??fail('not_found','项目不存在。',404);
}
function versionUsed(array $p,string $u,string $s): string {
    $v=liveVersion($u,$s);
    return $v!==null&&isset($p['versions'][$v])?$v:$p['current'];
}
// Static assets are not rewritten on rename. Catch old mount paths in common
// browser-facing file types before making that release reachable at a new URL.
function assertPortableRelease(string $release,string $owner,array $oldNames): void {
    if(!$oldNames)return;
    $paths=array_map(static fn($name)=>'/'.$owner.'/'.$name.'/',$oldNames);
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($release,FilesystemIterator::SKIP_DOTS));
    foreach($files as $file){
        if($file->isLink()||!$file->isFile()||!in_array(strtolower($file->getExtension()),
           ['html','htm','css','js','mjs','json','webmanifest','svg','xml'],true))continue;
        $body=file_get_contents($file->getPathname());
        if($body===false)throw new RuntimeException('Unable to check static release paths');
        $body=str_replace('\/','/',$body);
        foreach($paths as $prefix){
            if(str_contains($body,$prefix)){
                $relative=substr($file->getPathname(),strlen($release)+1);
                fail('fixed_project_path','此版本的 '.$relative.' 仍引用旧地址 '.$prefix.'。请改用相对资源路径，重新构建并发布后再改名。',409);
            }
        }
    }
}
// Called with the registry lock held. Retired URLs are never assigned to another release.
function renameProject(array $d,string $actor,string $owner,string $from,string $to): string {
    $owner=username($owner);
    if($owner!==$actor)requireAdmin($d,$actor);
    $from=slug($from);$to=slug($to);
    $entry=findProject($d,$owner,$from);
    if($from===$to)fail('same_project','请输入和当前不同的项目名。');
    $oldLive=livePath($owner,$from);$newLive=livePath($owner,$to);
    $oldDir=dirname(releasePath($owner,$from,$entry['current']));
    $newDir=dirname(releasePath($owner,$to,$entry['current']));
    if(is_link(dirname($oldLive))||is_link(dirname($oldDir))||is_link($oldDir)||!is_dir($oldDir))
        fail('release_missing','源项目的版本目录不可用，请联系管理员。',409);
    if(isset($d['projects'][$owner][$to])||isset($d['retired_projects'][$owner][$to])||
       file_exists($newLive)||is_link($newLive)||file_exists($newDir)||is_link($newDir))
        fail('project_exists','这个地址已有项目、曾被作废或目录已被占用，请换一个。',409);
    $oldVersion=liveVersion($owner,$from);
    $disabled=!empty($entry['disabled']);
    if(($disabled&&(file_exists($oldLive)||is_link($oldLive)))||
       (!$disabled&&($oldVersion===null||!isset($entry['versions'][$oldVersion]))))
        fail('path_conflict','源项目的公开入口状态不一致，请联系管理员。',409);
    foreach($entry['versions'] as $id=>$_){
        $release=releasePath($owner,$from,(string)$id);
        if(is_link($release)||!is_file($release.'/index.html'))
            fail('release_missing','源项目有历史版本文件缺失，请联系管理员。',409);
    }

    if($oldVersion!==null)$entry['current']=$oldVersion;
    $entry['prior_slugs']=[...($entry['prior_slugs']??[]),$from];
    assertPortableRelease(releasePath($owner,$from,$entry['current']),$owner,$entry['prior_slugs']);
    $before=$d;
    unset($d['projects'][$owner][$from]);
    $d['projects'][$owner][$to]=$entry;
    $d['retired_projects'][$owner][$from]=true;
    audit($d,$actor,'rename',$owner.'/'.$from.' -> '.$owner.'/'.$to);

    $removed=false;$moved=false;$saved=false;
    try {
        if(!$disabled){switchLive($owner,$from,null);$removed=true;}
        if(!rename($oldDir,$newDir))throw new RuntimeException('Unable to move release history');
        $moved=true;
        saveDb($d);$saved=true;
        if(!$disabled)switchLive($owner,$to,$entry['current']);
    }catch(Throwable $e){
        try {
            if($moved&&!rename($newDir,$oldDir))throw new RuntimeException('Unable to restore release history');
            if($saved)saveDb($before);
            if($removed)switchLive($owner,$from,$oldVersion);
        }catch(Throwable $recovery){
            error_log('vibe-deploy project rename recovery failed: '.$recovery::class);
            throw new RuntimeException('Project rename recovery failed',0,$recovery);
        }
        throw $e;
    }
    return projectUrl($d,$owner,$to);
}
function commitRelease(string $user,string $project,array $content,string $staging,string $mode,string $base): array {
    $d=db();
    if(isset($d['retired_projects'][$user][$project]))
        fail('project_retired','这个项目地址已作废，请使用当前项目名。',409);
    $old=$d['projects'][$user][$project]??null;
    if($old!==null&&disabledProject($old,$user,$project)) fail('project_disabled','项目已禁用；发布无法恢复，请联系管理员。',403);
    if($mode==='create'&&($old!==null||is_link(livePath($user,$project))||file_exists(livePath($user,$project)))) fail('project_exists','同名项目已存在。请先确认后使用更新模式。',409);
    if($mode==='update'&&$old===null) fail('not_found','项目不存在，请使用首次发布模式。',404);
    if($old!==null&&$base!==versionUsed($old,$user,$project)) fail('version_changed','线上版本已变化。请重新查看项目再确认更新。',409);
    if($old===null&&count($d['projects'][$user]??[])>=PROJECT_LIMIT) fail('project_quota','此账号已达到项目数量上限。',409);
    $v='v'.bin2hex(random_bytes(12));
    $path=releasePath($user,$project,$v);
    ensureDir(dirname($path),0755);
    if(!chmod($staging,0755)||!rename($staging,$path)) throw new RuntimeException('Unable to save release');
    $entry=$old??['created'=>time(),'disabled'=>false,'versions'=>[]];
    $entry['versions']=[$v=>['created'=>time()]+$content]+$entry['versions'];
    $entry['current']=$v;
    // Register the immutable release before exposing it. If the process stops
    // before switching, existing sites still resolve to their previous release.
    $orig=$d;
    $d['projects'][$user][$project]=$entry;
    audit($d,$user,$mode,$user.'/'.$project);
    try{saveDb($d);}catch(Throwable $e){discardTree($path);throw $e;}
    try{switchLive($user,$project,$v);}catch(Throwable $e){saveDb($orig);discardTree($path);throw $e;}
    $stale=array_slice($entry['versions'],3,null,true);
    if($stale){
        $d['projects'][$user][$project]['versions']=array_slice($entry['versions'],0,3,true);
        try{saveDb($d);foreach($stale as $id=>$_) discardTree(releasePath($user,$project,(string)$id));}
        catch(Throwable $e){error_log('vibe-deploy release cleanup pending: '.$e::class);}
    }
    return ['ok'=>true,'project'=>$project,'version'=>$v,'url'=>projectUrl($d,$user,$project)]+$content;
}
