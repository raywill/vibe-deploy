<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/core.php';
require ROOT.'/app/deploy.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$staging=null;
try{
    $d=db();adminHost($d);$token=authenticated($d);$u=$token['user'];$action=q('action');
    if(method('GET')&&$action==='verify'){
        $answer=['ok'=>true,'username'=>$u,'expires_at'=>gmdate(DATE_ATOM,$token['expires']),'raw_skill_limit'=>RAW_LIMIT];
    }elseif(method('GET')&&$action==='project'){
        $s=slug(q('project'));$entry=findProject($d,$u,$s);
        $answer=['ok'=>true,'project'=>$s,'version'=>versionUsed($entry,$u,$s),'disabled'=>disabledProject($entry,$u,$s),'url'=>projectUrl($d,$u,$s)];
    }elseif(method('POST')&&$action==='publish'){
        if((int)($_SERVER['CONTENT_LENGTH']??0)>REQUEST_LIMIT)fail('body_limit','请求超过服务端上传上限。',413);
        $s=slug(p('project'));$mode=p('mode');$base=p('base_version');
        if(!in_array($mode,['create','update'],true)||($mode==='update'&&!preg_match('/\Av[a-f0-9]{24}\z/D',$base))) fail('mode','请选择首次发布，或提供当前版本号来更新。');
        $file=$_FILES['bundle']??null;
        if(is_array($file)&&in_array($file['error']??null,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true))fail('archive_limit','ZIP 超过服务器允许的上传大小。',413);
        if(!is_array($file)||($file['error']??null)!==UPLOAD_ERR_OK||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name']))fail('upload_missing','未收到 ZIP。请用 multipart 的 bundle 字段上传。');
        if(($file['size']??0)>ARCHIVE_LIMIT)fail('archive_limit','ZIP 超过服务端压缩包上限。',413);
        $answer=locked(function()use($u,$s,$mode,$base,$file,&$staging){
            if(authenticated(db())['user']!==$u)fail('forbidden','令牌权限已变化。',403);
            $staging=contentRoots()[1].'/.upload-'.bin2hex(random_bytes(16));ensureDir($staging,0700);
            $oldUmask=umask(0022);
            try { $content=unpackBundle($file['tmp_name'],$staging);return commitRelease($u,$s,$content,$staging,$mode,$base); }
            finally { umask($oldUmask); }
        });
        http_response_code($mode==='create'?201:200);
    }else{fail('route','不存在此 API 操作或请求方法。',404);}
}catch(Problem $e){
    http_response_code($e->status);$answer=['ok'=>false,'error'=>$e->kind,'message'=>$e->getMessage()];
}catch(Throwable $e){
    http_response_code(500);error_log('vibe-deploy api: '.$e::class);
    $answer=['ok'=>false,'error'=>'server','message'=>'发布未能完成。请先查线上版本，不要盲目重试。'];
}finally{if($staging!==null&&is_dir($staging)){try{discardTree($staging);}catch(Throwable){}}}
echo json_encode($answer,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
