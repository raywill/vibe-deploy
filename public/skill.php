<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/core.php';
try{adminHost(db());}catch(Throwable){http_response_code(404);exit;}
$f=q('file');
$path=match($f){'client'=>'client.py','skill'=>'SKILL.md',default=>null};
if($path===null){http_response_code(404);exit;}
header('Content-Type: text/plain; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-cache');
readfile(ROOT.'/skills/vibe-deploy/'.$path);
