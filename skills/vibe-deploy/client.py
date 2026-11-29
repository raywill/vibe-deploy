#!/usr/bin/env python3
"""Vibe Deploy uploader. No third-party Python dependencies."""
import argparse
import io
import json
import os
import re
import secrets
import ssl
import stat
import sys
import tempfile
from datetime import datetime, timezone
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode, urlsplit
from urllib.request import (
    HTTPRedirectHandler, HTTPSHandler, Request, build_opener,
)
from zipfile import ZIP_DEFLATED, ZipFile

RAW_LIMIT = 4_000_000
MAX_ENTRIES = 1200
PART = re.compile(r"[A-Za-z0-9][A-Za-z0-9._-]{0,99}\Z")
SLUG = re.compile(r"[a-z0-9](?:[a-z0-9-]{0,46}[a-z0-9])?\Z")
TOKEN = re.compile(r"vd1\.[a-f0-9]{16}\.[a-f0-9]{64}\Z")
ALLOWED = set("html htm css js mjs json png jpg jpeg webp gif svg ico avif woff woff2 ttf otf mp3 wav ogg m4a mp4 webm wasm txt pdf webmanifest xml vtt glb gltf bin".split())
PRIVATE = {"node_modules", "composer.lock", "package-lock.json", "yarn.lock", "pnpm-lock.yaml", "package.json"}
CONFIG = Path.home() / ".vibe-deploy" / "profiles.json"


class Stop(Exception):
    pass


def bundle(root):
    if root.is_symlink() or not root.is_dir():
        raise Stop("请选择一个已构建的静态目录，不支持符号链接。")
    entries = []
    scanned = set()
    count = 0
    for folder, dirs, files in os.walk(root, followlinks=False):
        dirs.sort()
        files.sort()
        for name in dirs + files:
            path = Path(folder) / name
            rel = path.relative_to(root)
            if path.is_symlink() or len(rel.parts) > 12 or len(rel.as_posix()) > 240:
                raise Stop(f"不支持的发布路径：{rel}")
            if any(not PART.fullmatch(p) or p.endswith(".") or ".." in p or p.lower() in PRIVATE for p in rel.parts):
                raise Stop(f"不允许发布该路径：{rel}。请选构建输出，不要选源码目录。")
            normalized = rel.as_posix().lower()
            if normalized in scanned:
                raise Stop(f"路径仅大小写不同，不能同时发布：{rel}")
            scanned.add(normalized)
            count += 1
            if count > MAX_ENTRIES:
                raise Stop(f"文件与目录不能超过 {MAX_ENTRIES} 项。")
            if name not in dirs:
                info = path.lstat()
                if not stat.S_ISREG(info.st_mode) or path.suffix.lower()[1:] not in ALLOWED:
                    raise Stop(f"不支持的静态文件：{rel}")
                entries.append((path, rel.as_posix(), info.st_size))
    if not any(rel == "index.html" and size > 0 for _, rel, size in entries):
        raise Stop("构建目录根部需要非空 index.html。")
    total = sum(size for _, _, size in entries)
    if total > RAW_LIMIT:
        largest = "、".join(f"{rel}（{n:,} 字节）" for _, rel, n in sorted(entries, key=lambda row: row[2], reverse=True)[:3])
        raise Stop(f"无法上传：{total:,} 字节，超出 4 MB 上限 {total-RAW_LIMIT:,} 字节。最大的文件：{largest}。")
    out = io.BytesIO()
    remaining = RAW_LIMIT
    with ZipFile(out, "w", ZIP_DEFLATED, compresslevel=6) as z:
        for path, rel, size in entries:
            fd = os.open(path, os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0))
            with os.fdopen(fd, "rb") as file:
                if not stat.S_ISREG(os.fstat(file.fileno()).st_mode):
                    raise Stop(f"构建产物已变化：{rel}。")
                content = file.read(min(size, remaining) + 1)
            if len(content) != size or size > remaining:
                raise Stop(f"打包时文件大小变化：{rel}。请等待构建完成再试。")
            remaining -= size
            z.writestr(rel, content)
    return out.getvalue(), total, len(entries)


def validate_profile(row):
    if not isinstance(row, dict):
        raise Stop("连接配置格式有误。")
    endpoint = row.get("endpoint", "")
    parts = urlsplit(endpoint)
    dev = os.getenv("VIBE_DEV") == "1" and parts.scheme == "http" and parts.hostname in {"127.0.0.1", "localhost"}
    if (parts.scheme != "https" and not dev) or not parts.hostname or parts.username is not None or parts.password is not None or parts.query or parts.fragment or not re.fullmatch(r"(?:/[A-Za-z0-9_-]+)*/api\.php", parts.path):
        raise Stop("连接地址必须是管理站点的 HTTPS API 地址。")
    if not re.fullmatch(r"[a-z0-9]{1,32}", row.get("username", "")) or not TOKEN.fullmatch(row.get("token", "")):
        raise Stop("用户名或令牌格式不正确。")
    if datetime.fromisoformat(row["expires_at"]) <= datetime.now(timezone.utc):
        raise Stop("令牌已过期。请在 Vibe Deploy 管理后台打开「连接 Agent」，重新生成配置。")
    return row


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def call(row, action, query=None, fields=None, archive=None):
    params = {"action": action, **(query or {})}
    headers = {"Authorization": "Bearer " + row["token"], "Accept": "application/json"}
    data = None
    if fields is not None:
        boundary = secrets.token_hex(24)
        parts = [f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode() for k, v in fields.items()]
        parts.extend([f'--{boundary}\r\nContent-Disposition: form-data; name="bundle"; filename="site.zip"\r\nContent-Type: application/zip\r\n\r\n'.encode(), archive, f'\r\n--{boundary}--\r\n'.encode()])
        data = b"".join(parts)
        headers["Content-Type"] = f"multipart/form-data; boundary={boundary}"
    opener = build_opener(NoRedirect(), HTTPSHandler(context=ssl.create_default_context()))
    req = Request(row["endpoint"] + "?" + urlencode(params), data=data, headers=headers)
    try:
        with opener.open(req, timeout=35) as response:
            payload = json.loads(response.read(65536))
            if not payload.get("ok"):
                raise Stop("服务端未确认操作成功。")
            return payload
    except HTTPError as exc:
        try:
            error = json.loads(exc.read(65536))
        except (ValueError, OSError):
            error = {}
        if 300 <= exc.code < 400:
            raise Stop("管理接口返回了重定向。已停止，不会把令牌发送到新地址。") from None
        if exc.code == 401:
            note = "令牌已过期" if error.get("error") == "token_expired" else "令牌被拒绝，可能已撤销"
            raise Stop(note + "。请打开管理后台「连接 Agent」重新生成配置。") from None
        if exc.code == 413 and not error.get("message"):
            raise Stop("上传大小被服务器或反向代理拦截，请让站点管理员检查 Nginx 与 PHP-FPM 限制。") from None
        raise Stop(f"HTTP {exc.code}: {error.get('message', '请求未成功。')}") from None
    except (URLError, TimeoutError, ValueError):
        raise Stop("未收到有效结果。若刚才正在发布，请先查线上版本，不要盲目重试。") from None


def read_profiles():
    if not CONFIG.exists():
        return []
    if CONFIG.is_symlink() or CONFIG.parent.is_symlink():
        raise Stop("配置路径不能是符号链接。")
    if os.name == "posix" and (CONFIG.stat().st_mode & 0o077 or CONFIG.parent.stat().st_mode & 0o077):
        raise Stop("请把配置目录权限改为 0700、配置文件改为 0600。")
    rows = json.loads(CONFIG.read_text())
    if not isinstance(rows, list):
        raise Stop("配置文件格式不正确。")
    return rows


def verify(row):
    response = call(row, "verify")
    if response.get("username") != row["username"] or response.get("raw_skill_limit") != RAW_LIMIT:
        raise Stop("站点确认的账号或预检上限与配置不符。")
    return response


def connect():
    row = validate_profile(json.load(sys.stdin))
    verify(row)
    CONFIG.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
    if CONFIG.parent.is_symlink():
        raise Stop("配置目录不能是符号链接。")
    if os.name == "posix":
        CONFIG.parent.chmod(0o700)
    rows = [v for v in read_profiles() if (v.get("endpoint"), v.get("username")) != (row["endpoint"], row["username"])]
    fd, name = tempfile.mkstemp(prefix=".profiles-", dir=CONFIG.parent)
    try:
        with os.fdopen(fd, "w") as f:
            json.dump(rows + [row], f, ensure_ascii=False, indent=2)
        os.replace(name, CONFIG)
    finally:
        if os.path.exists(name):
            os.unlink(name)
    saved = next(v for v in read_profiles() if (v.get("endpoint"), v.get("username")) == (row["endpoint"], row["username"]))
    return verify(validate_profile(saved))


def select(endpoint, username):
    matches = [v for v in read_profiles() if (not endpoint or v.get("endpoint") == endpoint) and (not username or v.get("username") == username)]
    if len(matches) != 1:
        raise Stop("请选择一个已配置的站点和用户名。")
    return validate_profile(matches[0])


def cli():
    parser = argparse.ArgumentParser()
    parser.add_argument("--endpoint")
    parser.add_argument("--username")
    commands = parser.add_subparsers(dest="command", required=True)
    commands.add_parser("connect")
    commands.add_parser("verify")
    inspect = commands.add_parser("project")
    inspect.add_argument("name")
    preflight = commands.add_parser("preflight")
    preflight.add_argument("directory", type=Path)
    upload = commands.add_parser("publish")
    upload.add_argument("name")
    upload.add_argument("directory", type=Path)
    upload.add_argument("--base-version")
    args = parser.parse_args()
    if args.command == "connect":
        return connect()
    if args.command in ("preflight", "publish"):
        archive, total, n = bundle(args.directory)
        if args.command == "preflight":
            return {"ok": True, "files": n, "bytes": total}
    row = select(args.endpoint, args.username)
    if args.command == "verify":
        return verify(row)
    if not SLUG.fullmatch(args.name):
        raise Stop("项目名只能使用小写字母、数字和短横线，首尾不能是短横线。")
    if args.command == "project":
        return call(row, "project", {"project": args.name})
    mode = "update" if args.base_version else "create"
    if args.base_version and not re.fullmatch(r"v[a-f0-9]{24}", args.base_version):
        raise Stop("更新项目时，需要提供核实过的当前版本号。")
    return call(row, "publish", fields={"project": args.name, "mode": mode, "base_version": args.base_version or ""}, archive=archive)


if __name__ == "__main__":
    try:
        print(json.dumps(cli(), ensure_ascii=False))
    except (Stop, OSError, ValueError, KeyError, TypeError) as exc:
        print(str(exc) if isinstance(exc, Stop) else "配置或文件无法读取，请检查输入。", file=sys.stderr)
        sys.exit(1)
