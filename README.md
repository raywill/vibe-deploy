# Vibe Deploy

邀请制静态发布站。用浏览器管理用户和项目，把发布交给 Agent。作品链接不需要登录。多个作品共用公开域名，管理后台使用另一个主机名。

## 安装

1. 将仓库放到服务器。管理域名建议 deploy.example.com，Nginx 根目录指向 **vibe-deploy/public/**。作品域名建议 vibe.example.com；如你的 vibe.reactshare.cn，它的根目录指向 **vibe-deploy/sites/**。两个站点都启用 HTTPS。**不能将整个仓库设为任何站点的根目录。**
2. 管理后台连接 PHP-FPM（PHP 8.2+、session、filter、ZipArchive；推荐启用 posix 供安装器识别用户）。打开管理域名的 /install.php，按「环境检查 → 域名与存储 → 创建管理员 → 确认安装」走。安装器根据处理当前请求的 PHP 实例检查上传配置，在第 2 步给出目录准备和一次性安装密钥命令；密钥 1 小时有效。只把 state/、releases/ 和 sites/ 的写权限给实际 PHP-FPM 用户，代码目录无需对它可写。
3. 确认后复制向导生成的作品站配置。作品站只提供静态文件，**不要接 PHP、开放目录列表或暴露历史版本**。仅应用生成的符号链接指向当前版本；Nginx 用户需要读作品、遍历 sites/ 和 releases/ 的父目录。运行 nginx -t 再重载。

管理站配置见 [Nginx 示例](examples/nginx-admin.conf)。PHP-FPM 设置 file_uploads = On、upload_max_filesize = 8M、post_max_size = 10M。若有前置代理，也给发布路径放行同等大小的请求。管理站示例使用域名根路径。

作品应使用项目内相对资源路径。/assets/... 等根路径不会自动改写。默认不做 SPA 回退；请生成真实子页面，或使用 hash 路由。

## 使用

- 管理员预留用户名并复制邀请；受邀人自行设置密码。用户名大小写归一，允许 1–32 位英文字母和数字。
- 登录后在「连接 Agent」生成配置，复制一次，令牌 90 天有效、可撤销。安装 Skill **不**触发上传。
- 首次发布使用 create；更新原项目需确认并带当前版本号。静态 ZIP 根必须包含 index.html。Skill 本地累计实际文件大小，**超过 4,000,000 字节**不发请求。服务端单独设 ZIP 8 MiB、解压 16 MiB、请求正文 9 MiB 上限。
- 服务端先校验和落盘完整版本，再切换作品链接。普通用户可回滚自己的项目；管理员可禁用和恢复项目。发布令牌不能恢复禁用项目。保留最近三版。
- 同源是主动取舍：不要在作品里存私密数据，浏览器存储请加项目前缀。作品站关闭 Service Worker 和其他 Web Worker，避免一个作品控制同站路径。管理域名不要放作品，也不要设置跨子域共享的认证 Cookie。站点不生成公开列表；拿到链接即能访问，不等于访问控制。
- 备份 state/ 和 releases/；sites/ 中的入口是绝对路径符号链接。迁移到不同部署路径后，通过后台恢复入口，再开启公开访问。禁用只能阻止新请求，无法远程撤回第三方已保存的内容。
- 作品站和前置 CDN 均不要缓存站点内容，使禁用能立即挡住新请求。

[Nginx 请求大小配置](https://nginx.org/en/docs/http/ngx_http_core_module.html#client_max_body_size) · [PHP 上传配置](https://www.php.net/manual/en/ini.core.php#ini.upload-max-filesize)。
