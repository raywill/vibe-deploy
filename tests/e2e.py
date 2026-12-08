"""Run on Linux with PHP CLI/FPM + ZipArchive, Nginx, OpenSSL and Python 3.10+."""
import html
import http.cookiejar
import json
import os
from pathlib import Path
import re
import shutil
import socket
import ssl
import subprocess
import tempfile
import time
import urllib.parse
import urllib.request
from urllib.error import HTTPError

REPO = Path(__file__).resolve().parents[1]


def port():
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


def need(what, env):
    return os.getenv(env) or shutil.which(what) or (_ for _ in ()).throw(RuntimeError(f"Set {env}"))


def run(*cmd, **kw):
    return subprocess.check_output(cmd, text=True, **kw)


def main(tmp, mount):
    root = tmp / "application"
    for name in ("app", "public", "bin", "skills"):
        shutil.copytree(REPO / name, root / name)
    (root / "state").mkdir(mode=0o700)
    site_root = tmp / "my public works"
    release_root = Path(str(site_root) + ".vibe-releases")
    for path in (site_root, release_root): path.mkdir(mode=0o755)
    php = need("php", "PHP_BIN")
    nginx = need("nginx", "NGINX_BIN")
    fpm = need("php-fpm", "PHP_FPM")
    php_flags = ["-n", "-d", "extension=" + os.environ["PHP_ZIP"]] if os.getenv("PHP_ZIP") else []
    key = run(php, *php_flags, root / "bin/install-key.php").split()[-1]
    cert, certkey = tmp / "cert.pem", tmp / "key.pem"
    subprocess.check_call(["openssl","req","-x509","-newkey","rsa:2048","-nodes","-days","1",
        "-subj","/CN=localhost","-addext","subjectAltName=DNS:localhost,IP:127.0.0.1",
        "-keyout",str(certkey),"-out",str(cert)],stderr=subprocess.DEVNULL)
    admin_port, public_port, fpm_port = port(), port(), port()
    admin, public = f"https://localhost:{admin_port}", f"https://127.0.0.1:{public_port}"
    fpm_conf = tmp / "fpm.conf"
    fpm_conf.write_text(f"""[global]
daemonize = no
error_log = {tmp}/fpm.log
[www]
listen = 127.0.0.1:{fpm_port}
pm = static
pm.max_children = 2
catch_workers_output = yes
php_admin_flag[display_errors] = off
php_admin_value[upload_max_filesize] = 8M
php_admin_value[post_max_size] = 10M
php_admin_value[session.save_path] = {tmp}
""")
    public_conf = run(php, *php_flags, "-r", "require 'app/core.php'; require 'app/install-support.php'; echo nginxExample($argv[1],$argv[2]);", public, site_root, cwd=root)
    (tmp / "mime.types").write_text("types { text/html html; text/css css; application/javascript js mjs; }")
    public_conf = public_conf.replace("/path/to/fullchain.pem", str(cert)).replace("/path/to/privkey.pem", str(certkey)).replace("/etc/nginx/mime.types", str(tmp / "mime.types"))
    (tmp / "public.conf").write_text(public_conf)
    admin_config = "nginx-admin-vibe.conf" if mount else "nginx-admin.conf"
    if mount:
        (tmp/"host-root").mkdir()
        admin_prefix=f"root {tmp}/host-root;\n"
    else:
        admin_prefix=""
    admin_conf = admin_prefix + (REPO / f"examples/{admin_config}").read_text().replace("/srv/vibe-deploy", str(root)).replace("unix:/run/php/php8.4-fpm.sock", f"127.0.0.1:{fpm_port}").replace("/etc/nginx/mime.types", str(tmp / "mime.types"))
    (tmp / "admin.conf").write_text(admin_conf)
    (tmp / "fastcgi_params").write_text("""fastcgi_param QUERY_STRING $query_string;
fastcgi_param REQUEST_METHOD $request_method;
fastcgi_param CONTENT_TYPE $content_type;
fastcgi_param CONTENT_LENGTH $content_length;
fastcgi_param SCRIPT_NAME $fastcgi_script_name;
fastcgi_param REQUEST_URI $request_uri;
fastcgi_param DOCUMENT_URI $document_uri;
fastcgi_param SERVER_PROTOCOL $server_protocol;
fastcgi_param GATEWAY_INTERFACE CGI/1.1;
fastcgi_param REDIRECT_STATUS 200;
fastcgi_param REMOTE_ADDR $remote_addr;
fastcgi_param HTTP_HOST $http_host;
fastcgi_param DOCUMENT_ROOT $document_root;
""")
    (tmp / "nginx.conf").write_text(f"""daemon off;
error_log {tmp}/nginx.log;
pid {tmp}/nginx.pid;
events {{}}
http {{
  client_body_temp_path {tmp}/client;
  fastcgi_temp_path {tmp}/fastcgi;
  proxy_temp_path {tmp}/proxy;
  uwsgi_temp_path {tmp}/uwsgi;
  scgi_temp_path {tmp}/scgi;
  access_log off;
  server {{
    listen {admin_port} ssl;
    server_name localhost;
    ssl_certificate {cert};
    ssl_certificate_key {certkey};
    include {tmp}/admin.conf;
  }}
  include {tmp}/public.conf;
}}
""")
    admin += mount
    nginx_cmd = [nginx, "-p", str(tmp), "-c", str(tmp / "nginx.conf")]
    subprocess.run([*nginx_cmd, "-t"], check=True)
    processes = []
    try:
        processes.append(subprocess.Popen([fpm, *php_flags, "-y", str(fpm_conf), "-F"]))
        processes.append(subprocess.Popen(nginx_cmd))
        context = ssl.create_default_context(cafile=cert)
        def jar():
            return urllib.request.build_opener(urllib.request.HTTPSHandler(context=context), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        mgr, member, visitor = jar(), jar(), jar()
        def req(client, url, data=None, status=200):
            if data is not None:
                data = urllib.parse.urlencode(data).encode()
            try:
                with client.open(url, data=data, timeout=6) as r:
                    assert r.status == status, (r.status, status, url)
                    return r.read().decode("utf-8")
            except HTTPError as e:
                msg = e.read().decode("utf-8")
                assert e.code == status, (e.code, status, url, msg[:900])
                return msg
        def csrf(body):
            return re.search(r'name="csrf" value="([a-f0-9]+)"', body)[1]
        def form(client, url, data, status=200):
            data = {**data,"csrf":csrf(req(client,url))}
            return req(client,url,data,status)
        install = admin+"/install.php"
        for _ in range(60):
            try:
                with mgr.open(install, timeout=2) as response:
                    start = response.read().decode("utf-8")
                break
            except HTTPError as e:
                if e.code != 502:
                    raise
                time.sleep(.05)
            except OSError:
                time.sleep(.05)
        else:
            raise RuntimeError("test server did not start")
        assert "单文件上传上限：8M" in start and "POST 上限：10M" in start, start
        assert "待修复" not in start
        assert "会话已变化" in req(mgr,install,{"step":1,"action":"next"},403)
        assert "安装步骤已变化" in form(mgr,install,{"step":3,"action":"next"},409)
        assert "一次性安装密钥" in form(mgr,install,{"step":1,"action":"next"})
        assert "不同的主机名" in form(mgr,install,{"step":2,"public_origin":admin.removesuffix(mount) if mount else admin,"site_root":str(site_root),"install_key":key},400)
        assert "不正确或已过期" in form(mgr,install,{"step":2,"public_origin":public,"site_root":str(site_root),"install_key":"wrong"},403)
        assert "完全分开" in form(mgr,install,{"step":2,"public_origin":public,"site_root":str(root/"sites"),"install_key":key},400)
        (site_root/"existing.txt").write_text("keep this")
        assert "不是空的" in form(mgr,install,{"step":2,"public_origin":public,"site_root":str(site_root),"install_key":key},400)
        assert (site_root/"existing.txt").read_text()=="keep this"
        (site_root/"existing.txt").unlink()
        assert str(release_root) in form(mgr,install,{"step":2,"action":"inspect","public_origin":public,"site_root":str(site_root)})
        assert "设置密码" in form(mgr,install,{"step":2,"public_origin":public,"site_root":str(site_root),"install_key":key})
        assert "只允许" in form(mgr,install,{"step":3,"username":"a-b","password":"pass1234","repeat":"pass1234"},400)
        assert "首个管理员" in form(mgr,install,{"step":3,"username":"Admin","password":"pass1234","repeat":"pass1234"})
        assert "不会覆盖" in form(mgr,install,{"step":4,"review":"yes"})
        assert "站点项目" in req(mgr,admin+"/index.php")
        assert "--accent" in req(mgr,admin+"/assets/style.css")
        assert "无法" not in req(mgr,admin+"/install.php")
        assert str(site_root) in req(mgr,admin+"/install.php")
        req(visitor,admin+"/state/data.json",status=404)
        req(visitor,admin+"/.git/config",status=404)
        manager = admin+"/index.php"
        invitation = form(mgr,manager,{"action":"invite","username":"Ray"})
        link = html.unescape(re.search(r"https://[^<]+/activate.php\?user=ray[^<]+", invitation)[0])
        assert "设置密码" in req(member,link)
        form(member,admin+"/activate.php",{"password":"pass1234","repeat":"pass1234"})
        assert "已使用" in req(visitor,link,status=410)
        assert "我的项目" in req(member,manager)
        form(member,manager,{"action":"invite","username":"Other"},403)
        token_page = form(member,manager,{"action":"token"})
        encoded = re.search(r'<textarea[^>]+>(.*?)</textarea>',token_page,re.S)[1]
        profile = json.loads(html.unescape(encoded).splitlines()[2])
        assert profile["username"]=="ray" and "vd1." not in req(member,manager)
        live = public+"/ray/first/"
        assert req(visitor,live,status=404)
        assert "def bundle" in req(visitor,admin+"/skill.php?file=client")
        assert req(visitor, public+"/install.php",status=404)
        env={**os.environ,"HOME":str(tmp),"SSL_CERT_FILE":str(cert)}
        client=["python3",str(root/"skills/vibe-deploy/client.py")]
        result=json.loads(run(*client,"connect",input=json.dumps(profile),env=env))
        assert result["username"]=="ray"
        assert (tmp/".vibe-deploy/profiles.json").stat().st_mode&0o777 ==0o600
        fixture=tmp/"fixture";fixture.mkdir()
        index=b"<!doctype html><p>version one</p>"
        (fixture/"index.html").write_bytes(index)
        # Random bytes are deliberately not compressible, so this exercises the transport.
        (fixture/"data.bin").write_bytes(os.urandom(4_000_000-len(index)))
        accepted=json.loads(run(*client,"publish","first",fixture,env=env))
        assert accepted["bytes"]==4_000_000 and accepted["url"]==live,accepted
        assert "version one" in req(visitor,live)
        assert (site_root / "ray/first").is_symlink()
        assert (site_root / "ray/first").resolve().is_relative_to(release_root)
        assert not (root / "sites").exists()
        assert len(visitor.open(live+"data.bin").read())==4_000_000-len(index)
        with (fixture/"data.bin").open("ab") as f:f.write(b"x")
        rejected=subprocess.run([*client,"publish","oversized",str(fixture)],capture_output=True,text=True,env={**env,"HOME":str(tmp/"no-profile")})
        assert rejected.returncode==1 and "超出 4 MB 上限 1 字节" in rejected.stderr,rejected.stderr
        req(visitor,public+"/ray/oversized/",status=404)
        (fixture/"data.bin").unlink()
        (fixture/"index.html").write_text("<p>version two</p>")
        updated=json.loads(run(*client,"publish","first",fixture,"--base-version",accepted["version"],env=env))
        assert updated["url"]==live and "version two" in req(visitor,live)
        replay=subprocess.run([*client,"publish","first",str(fixture),"--base-version",accepted["version"]],capture_output=True,text=True,env=env)
        assert replay.returncode==1 and "HTTP 409" in replay.stderr
        op={"owner":"ray","project":"first"}
        form(member,manager,{**op,"action":"disable"},403)
        form(member,manager,{**op,"action":"rollback","version":accepted["version"]})
        assert "version one" in req(visitor,live)
        assert "ray/first" in req(mgr,manager)
        form(mgr,manager,{**op,"action":"disable"})
        req(visitor,live,status=404)
        try:
            visitor.open(live+"data.bin")
            raise AssertionError("disabled asset still readable")
        except HTTPError as e:
            assert e.code==404
        disabled=subprocess.run([*client,"publish","first",str(fixture),"--base-version",accepted["version"]],capture_output=True,text=True,env=env)
        assert disabled.returncode==1 and "HTTP 403" in disabled.stderr
        # Rename an archived public entry without re-enabling it, preserving the rolled-back release.
        rename = {**op,"action":"rename","new_project":"nuclear"}
        assert "更改项目地址" in req(member,manager)
        req(member,manager,rename,403)
        form(member,manager,{**rename,"owner":"admin"},403)
        form(member,manager,{**rename,"new_project":"first"},400)
        form(member,manager,{**rename,"new_project":"Nuclear"},400)
        (site_root/"ray/nuclear").mkdir()
        form(member,manager,rename,409)
        (site_root/"ray/nuclear").rmdir()
        assert (release_root/"ray/first"/accepted["version"]/"index.html").is_file()
        form(member,manager,rename)
        nuclear = public+"/ray/nuclear/"
        req(visitor,live,status=404)
        req(visitor,nuclear,status=404)
        assert (release_root/"ray/nuclear"/accepted["version"]/"index.html").is_file()
        assert not (release_root/"ray/first").exists()
        renamed=json.loads(run(*client,"project","nuclear",env=env))
        assert renamed["disabled"] and renamed["version"]==accepted["version"]
        op["project"]="nuclear"
        form(mgr,manager,{**op,"action":"enable"})
        assert "version one" in req(visitor,nuclear)
        assert len(visitor.open(nuclear+"data.bin").read())==4_000_000-len(index)
        req(visitor,live+"data.bin",status=404)
        retired=subprocess.run([*client,"publish","first",str(fixture)],capture_output=True,text=True,env=env)
        assert retired.returncode==1 and "HTTP 409" in retired.stderr
        form(member,manager,{**op,"action":"rename","new_project":"first"},409)
        form(member,manager,{**op,"action":"rollback","version":updated["version"]})
        assert "version two" in req(visitor,nuclear)
        form(mgr,manager,{**op,"action":"rename","new_project":"nuclear-final"})
        req(visitor,nuclear,status=404)
        assert "version two" in req(visitor,public+"/ray/nuclear-final/")
        # A fixed old path must not break an existing publish or become live via rollback.
        (fixture/"index.html").write_text('<link rel="stylesheet" href="/ray/fixed/assets/app.css"><p>fixed</p>')
        assets=fixture/"assets"
        assets.mkdir()
        (assets/"app.css").write_text("p { color: navy; }")
        fixed=json.loads(run(*client,"publish","fixed",fixture,env=env))
        fixed_rename={"owner":"ray","project":"fixed","action":"rename","new_project":"portable"}
        assert "仍引用旧地址" in form(member,manager,fixed_rename,409)
        assert "navy" in req(visitor,public+"/ray/fixed/assets/app.css")
        req(visitor,public+"/ray/portable/",status=404)
        (fixture/"index.html").write_text('<link rel="stylesheet" href="./assets/app.css"><p>portable</p>')
        run(*client,"publish","fixed",fixture,"--base-version",fixed["version"],env=env)
        form(member,manager,fixed_rename)
        req(visitor,public+"/ray/fixed/assets/app.css",status=404)
        assert "navy" in req(visitor,public+"/ray/portable/assets/app.css")
        assert "仍引用旧地址" in form(member,manager,{"owner":"ray","project":"portable","action":"rollback","version":fixed["version"]},409)
        assert "<p>portable</p>" in req(visitor,public+"/ray/portable/")
        form(member,manager,{"action":"revoke_token","id":profile["token"].split(".")[1]})
        revoked=subprocess.run([*client,"verify"],capture_output=True,text=True,env=env)
        assert revoked.returncode==1 and "令牌被拒绝" in revoked.stderr
        print("PASS " + (mount or "/") + " Nginx/HTTPS + PHP-FPM: installer gates, invite, client auth, exact 4 MB, local refusal at +1 byte, static reads, update conflict, rollback, disable/restore, rename and revoke")
    finally:
        for proc in reversed(processes):
            if proc.poll() is None:
                proc.terminate()
            proc.wait(timeout=5)
        for log in [tmp / "nginx.log", tmp / "fpm.log"]:
            if log.exists():
                for line in log.read_text().splitlines():
                    if "emerg" in line or "Fatal error" in line:
                        print(line)


if __name__ == "__main__":
    for mount in ("", "/vibe"):
        with tempfile.TemporaryDirectory(prefix="vibe-test-") as work:
            main(Path(work), mount)
