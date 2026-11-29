<?php
if (PHP_SAPI !== 'cli') {http_response_code(404);exit;}
require dirname(__DIR__).'/app/core.php';
if (installed()) {fwrite(STDERR,"Already installed.\n");exit(1);}
ensureDir(STATE,0700);
$key=secret();
$tmp=tempnam(STATE,'.key-');
if ($tmp===false || !chmod($tmp,0600) || file_put_contents($tmp,digest($key))!==64 || !rename($tmp,STATE.'/install.key')) exit(1);
echo "Setup key (valid for 1 hour): ".$key.PHP_EOL;
