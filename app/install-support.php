<?php
declare(strict_types=1);
function iniBytes(string $value): int {
    $value=trim($value);
    if ($value==='-1') return PHP_INT_MAX;
    if (!preg_match('/\A([0-9]+)\s*([kmg]?)\z/i',$value,$m)) return 0;
    return (int)min(PHP_INT_MAX,(float)$m[1]*match(strtolower($m[2])){'k'=>1024,'m'=>1048576,'g'=>1073741824,default=>1});
}
function runtimeChecks(): array {
    $upload=(string)ini_get('upload_max_filesize');$post=(string)ini_get('post_max_size');
    $validPost=$post==='0'||iniBytes($post)>=REQUEST_LIMIT;
    return [
      ['PHP '.PHP_VERSION,PHP_VERSION_ID>=80200,'请为管理站点启用 PHP 8.2 或更高版本。'],
      ['ZIP 扩展',class_exists('ZipArchive'),'请启用和 PHP-FPM 版本匹配的 php-zip 扩展，然后重启对应的 PHP-FPM 服务。'],
      ['文件上传',filter_var(ini_get('file_uploads'),FILTER_VALIDATE_BOOL),'请在 PHP-FPM 配置中设置 file_uploads = On。'],
      ['单文件上传上限：'.$upload,iniBytes($upload)>=ARCHIVE_LIMIT,'请在 PHP-FPM 的 php.ini 设置 upload_max_filesize = 8M 或更大，然后重载 PHP-FPM。'],
      ['POST 上限：'.$post,$validPost,'请在 PHP-FPM 的 php.ini 设置 post_max_size = 10M 或更大，为 ZIP 和表单开销留余量。']
    ];
}
function storageChecks(): array {
    $rows=[];
    foreach ([STATE=>'私有状态目录',RELEASES=>'历史版本目录',SITES=>'公开作品目录'] as $path=>$label) {
        $ok=is_dir($path)&&!is_link($path)&&is_writable($path)&&is_executable($path);
        if ($ok&&$path===STATE) $ok=(fileperms($path)&0077)===0;
        $rows[]=[$label,$ok,$path];
    }
    return $rows;
}
function storageHelp(): string {
    $uid=function_exists('posix_geteuid')?(string)posix_geteuid():'';
    $owner=$uid!==''?$uid:'YOUR_PHP_FPM_USER';
    $run=$uid!==''?"'#$uid'":$owner;
    $root=escapeshellarg(ROOT);
    return "在服务器终端执行（只修改本项目的专用目录，不改上级目录）：\ncd $root\nsudo install -d -m 0700 -o $owner state\nsudo install -d -m 0755 -o $owner sites releases\nsudo -u $run php bin/install-key.php";
}
function installKeyDigest(): string {
    $f=STATE.'/install.key';
    if (!is_file($f)||is_link($f)||filemtime($f)<time()-3600) return '';
    $x=file_get_contents($f);
    return is_string($x)&&preg_match('/\A[a-f0-9]{64}\z/',$x)?$x:'';
}
function checkRuntime(): void {
    foreach (runtimeChecks() as [$name,$ok,$hint]) if (!$ok) fail('environment',$name.'：'.$hint);
}
function checkStorage(): void {
    foreach (storageChecks() as [$label,$ok,$path]) if (!$ok) fail('storage',$label.'未通过：'.$path.'。请按页面命令准备目录。');
    $suffix=bin2hex(random_bytes(10));$p=SITES.'/.setup-'.$suffix;
    $target=RELEASES.'/.setup-'.$suffix;
    if (!@mkdir($target,0755)) fail('storage','无法写入历史版本目录，请检查该目录的属主和权限。');
    try {
        if (!@symlink($target,$p)||!is_dir($p)||!@rename($p,$p.'-check')) fail('storage','无法建立并切换公开目录入口。请检查站点进程的 symlink/rename 权限。');
    } finally { if (is_link($p)) unlink($p);if (is_link($p.'-check')) unlink($p.'-check');rmdir($target); }
}
function nginxExample(string $public): string {
    $host=(string)parse_url($public,PHP_URL_HOST);
    $sites=strtr(SITES,["\\"=>"\\\\",'"'=>'\\"','$'=>'\\$']);
    $port=(string)(parse_url($public,PHP_URL_PORT)??443);
    return str_replace(['__HOST__','__ROOT__','__PORT__'],[$host,$sites,$port],<<<'NGINX'
# 独立作品站：填写实际证书路径后，用 nginx -t 验证。
server {
    listen __PORT__ ssl;
    server_name __HOST__;
    ssl_certificate /path/to/fullchain.pem;
    ssl_certificate_key /path/to/privkey.pem;

    root "__ROOT__";
    types {
        text/html html htm;
        text/css css;
        application/javascript js mjs;
        application/json json;
        application/manifest+json webmanifest;
        application/wasm wasm;
        application/pdf pdf;
        application/xml xml;
        text/plain txt;
        text/vtt vtt;
        image/png png;
        image/jpeg jpg jpeg;
        image/webp webp;
        image/gif gif;
        image/svg+xml svg;
        image/x-icon ico;
        image/avif avif;
        font/woff woff;
        font/woff2 woff2;
        font/ttf ttf;
        font/otf otf;
        audio/mpeg mp3;
        audio/wav wav;
        audio/ogg ogg;
        audio/mp4 m4a;
        video/mp4 mp4;
        video/webm webm;
        model/gltf+json gltf;
        model/gltf-binary glb;
    }
    default_type application/octet-stream;
    index index.html;
    autoindex off;
    open_file_cache off;
    disable_symlinks off;  # 只跟随应用生成的项目入口；上传包不允许链接。
    add_header X-Content-Type-Options nosniff always;
    add_header Cache-Control "no-store" always;
    add_header X-Robots-Tag "noindex, nofollow" always;
    add_header Content-Security-Policy "worker-src 'none'; object-src 'none'" always;

    # 不要 include PHP/FastCGI 处理规则；隐藏部署临时入口和敏感文件。
    location ~ "(^|/)\." { return 404; }
    location ~* "\.(?:php[0-9]*|phtml|phar|cgi|pl|sh|asp|aspx)(?:/|$)" { return 404; }
    location ~ "^/[a-z0-9]{1,32}/[a-z0-9][a-z0-9-]{0,47}(?:/|$)" {
        limit_except GET { deny all; }
        try_files $uri $uri/ =404;
    }
    location / { return 404; }
}
NGINX);
}
