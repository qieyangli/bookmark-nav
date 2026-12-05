# 书签导航 · Docker 部署说明

> 适用程序版本：**1.3.2**（数据库结构版本 6）
> 与虚拟主机部署并存：**PHP 代码、路由、数据库结构、启动流程都没有改动**，只是把运行环境换成容器。

---

## 1. 这套配置做了什么

| 目标 | 做法 |
| --- | --- |
| 还原现有运行方式 | `php:8.4-apache`，DocumentRoot 仍是站点根目录，`.htaccess` 继续生效 |
| 数据不丢 | `data/` 与 `assets/icons/` 使用命名卷 |
| 安装向导可用 | 入口脚本把两个卷的属主改成 `www-data`，`data/`、`data/backup`、`assets/icons/` 自动补齐 |
| 不把线上库打进镜像 | `.dockerignore` 排除 `data/*`，只保留 `data/.htaccess` 与占位页 |
| 尽量少改 | 没有引入 nginx、php-fpm、supervisor、Redis，也没有让代码读环境变量 |

**没有做的事**（需要时再单独评估）：

- 没有把 `config.php` 改成读环境变量（`DB_FILE` 仍由 `__DIR__` 推导）；
- 没有把上传的站点图标 `assets/site-icon.*` 挪进 `data/`（见 §9.1）；
- 没有在容器里跑 cron 守护进程（见 §7）。

---

## 2. 新增文件清单

| 文件 | 作用 | 是否必须 |
| --- | --- | --- |
| `Dockerfile` | 构建镜像：PHP 8.4 + Apache + 扩展断言 + 入口脚本 | 必须 |
| `docker/php.ini` | 内存 / 上传 / 时区 / OPcache | 必须 |
| `docker/apache-app.conf` | 打开 `AllowOverride All`（否则 `data/` 可被直接下载） | 必须 |
| `docker/apache-limits.conf` | prefork 并发上限、KeepAlive、Timeout | 建议 |
| `docker/app-entrypoint.sh` | 启动前补齐目录、修正卷属主 | 必须 |
| `docker-compose.yml` | 单容器编排、端口、卷、日志轮转、内存上限 | 建议 |
| `.dockerignore` | 排除数据库/日志/文档，避免敏感数据进镜像 | 必须 |
| `.env.example` | 端口与时区示例，复制成 `.env` 使用 | 可选 |

现有文件**一个都没有改动**。`部署与升级说明.md` 只加了一行指向本文档。

---

## 3. 关键配置项

### 3.1 镜像与扩展

- 基础镜像：`php:8.4-apache`（必须是 8.4+，程序用了 `PDO::connect`、`Dom\HTMLDocument`、类型化常量）。
- 程序 1.3.2 同时兼容 **PHP 8.4 / 8.5**；本镜像固定 8.4。要跑 8.5，把 `FROM` 改成 `php:8.5-apache` 并重新构建即可（本机没有 Docker，未做实际构建验证）。
- 构建时断言：`pdo_sqlite`、`sqlite3`、`dom`、`curl` 必须存在；`mbstring` 缺失会就地补装。
- 构建需要联网（拉取基础镜像；万一要补装 mbstring 还会 `apt-get`）。

### 3.2 Apache

| 配置 | 值 | 原因 |
| --- | --- | --- |
| `DocumentRoot` | `/var/www/html` | 与镜像默认一致，入口文件就在根目录 |
| `AllowOverride` | `All`（仅 `/var/www/html`） | 项目有 9 个 `.htaccess`，关掉后 `data/`、`includes/`、`config/` 全部可下载 |
| 启用模块 | `headers`、`expires`、`deflate`、`filter` | 对应 `.htaccess` 里的缓存、压缩、安全头 |
| 目录列表 | `Options -Indexes` | 与根 `.htaccess` 双保险 |
| 并发 | `MaxRequestWorkers 16` | mod_php 是 prefork，默认 150 会打爆小内存容器 |
| 超时 | `Timeout 90` | 与 `max_execution_time=60`、`cron.php` 的 25 秒预算对齐 |

### 3.3 PHP（`docker/php.ini`）

| 项 | 值 | 说明 |
| --- | --- | --- |
| `memory_limit` | 256M | 首页整页渲染、导入解析都在这个量级内 |
| `upload_max_filesize` / `post_max_size` | 32M / 40M | 后台导入上限 32MB；post 略大以容纳 multipart 开销，超大导入可再调 |
| `max_execution_time` | 60 | `cron.php` 自己会 `set_time_limit(0)` |
| `max_input_vars` | 5000 | 批量操作提交大量 `ids[]` 时不会被截断 |
| `display_errors` | Off | 错误进日志，不回显 |
| `allow_url_fopen` | On | 没有 curl 时的抓取兜底 |
| `date.timezone` | Asia/Shanghai | 与 `BN_TIMEZONE` 一致 |
| `opcache.*` | 开启 | 代码打进镜像，OPcache 能省掉每次请求的编译 |

### 3.4 端口

容器内固定 `80`，宿主机默认 `8080`，由 `.env` 的 `APP_PORT` 控制。

对外提供 HTTPS 时，把端口改成只绑本机：

```yaml
ports:
  - "127.0.0.1:8080:80"
```

### 3.5 数据卷

| 卷 | 容器路径 | 内容 |
| --- | --- | --- |
| `bookmark-data` | `/var/www/html/data` | `bookmarks.db` + `-wal` / `-shm`、`backup/`、`error.log`、`click-spool.log`、`rate/` |
| `bookmark-icons` | `/var/www/html/assets/icons` | 抓取/上传的本地图标（数据库 `icon_local` 指向这里） |

**用命名卷，不要用 Windows/macOS 的 bind mount 挂 `data/`**：WAL 需要共享内存和可靠的文件锁，9p / virtiofs 上经常启不来，程序会退回 DELETE 模式（站点仍可用，但并发写入变差）。Linux 宿主用 bind mount 可以，但要保证属主是 `33:33`（Debian 的 `www-data`）。

### 3.6 时区

`TZ` 环境变量只影响容器里的 `date` 和日志时间；**程序时区由 `config/config.php` 的 `BN_TIMEZONE` 决定**，改 `TZ` 不会改变页面上的日期。

### 3.7 日志

- Apache 的 access / error 在官方镜像里已经指向 stdout/stderr，`docker compose logs -f app` 直接看。
- 应用自己的错误日志在 `data/error.log`（超过 500KB 自动轮转），跟容器日志无关。
- compose 里已给 json-file 加了 `max-size=10m`、`max-file=3`，避免日志无限增长。

---

## 4. 从本地到容器：完整操作步骤

以下命令在 **PowerShell** 里执行（先 `cd` 到你的项目目录）。用 Git Bash 时把 `${PWD}` 换成 `"$PWD"` 即可。

### 4.1 前置检查

```powershell
cd <项目目录>
docker version
docker compose version
```

要求 Docker Engine 24+ / Docker Desktop 4.30+，Compose v2。Windows 上确认 Docker Desktop 已启动，且项目所在盘在 Docker Desktop 的文件共享范围内（默认整盘共享）。

### 4.2 本地验证（不依赖本机 PHP）

本机没有 PHP 也能用官方镜像做语法检查：

```powershell
docker run --rm -v "${PWD}:/app" -w /app php:8.4-cli `
  sh -lc "find . -name '*.php' -not -path './data/*' -print0 | xargs -0 -n1 php -l"
```

预期：每个文件输出 `No syntax errors detected`，最后没有非零退出码。

再检查 compose 文件本身：

```powershell
docker compose config
```

预期：打印展开后的 YAML，端口显示为 `8080:80`，两个卷都在。

### 4.3 构建镜像

```powershell
docker compose build
```

首次构建会拉取 `php:8.4-apache`（约 500MB），通常 1–3 分钟。构建日志里应能看到：

- `Successfully tagged bookmark-nav:1.3.2`（或 BuildKit 的 `exporting to image`）；
- 没有 `缺少扩展` 的补装步骤（官方镜像已自带）。

### 4.4 启动

```powershell
docker compose up -d
docker compose ps
```

`STATUS` 先显示 `Up (health: starting)`，约 30 秒后变成 `Up (healthy)`。

看日志：

```powershell
docker compose logs -f app
```

正常应只有 Apache 启动行，没有 `AH00558`（ServerName 已设）、没有 `Permission denied`。

### 4.5 首次安装

1. 浏览器打开 `http://localhost:8080/`。
2. 未安装时会自动跳到 `check.php?c=install`。
3. 确认自检页里：PHP 8.4.x、`pdo_sqlite` 或 `sqlite3`、mbstring、`data` / `data/backup` / `assets/icons` 均可写。
4. 设置管理员用户名与密码（至少 10 位），提交。
5. 安装完成后访问 `http://localhost:8080/`，应看到空书签首页。

> 安装完成前不要把端口暴露到公网，否则可能被别人抢注管理员。

### 4.6 验收（建议逐条打勾）

```powershell
# 1) 首页 200
curl.exe -I http://localhost:8080/

# 2) 敏感路径必须 403（这是 AllowOverride 是否生效的判据；任何 200 都是事故）
foreach ($p in '/.htaccess','/data/bookmarks.db','/data/bookmarks.db-wal','/data/error.log','/data/backup/','/config/config.php','/includes/functions.php','/.env','/.git/config') {
    "{0,-34} {1}" -f $p, (curl.exe -s -o NUL -w "%{http_code}" "http://localhost:8080$p")
}
curl.exe -s -o NUL -w "POST / -> %{http_code}`n" -X POST -d "x=1" http://localhost:8080/
```

浏览器 / 后台继续验证：

- [ ] `check.php` 显示「日志模式：WAL」（说明命名卷上的 WAL 正常）
- [ ] 新增一条书签，点一次 → 后台列表「点击」列 +1
- [ ] 「使用统计」今日点击与刚才次数一致
- [ ] 导出一个 JSON，再导入同一个文件，重复检测正常
- [ ] 后台「数据备份 → 立即备份」成功，下载得到 `.db` 文件
- [ ] **恢复一次**（专门验证 `-wal` / `-shm` 清理）
- [ ] `docker compose restart` 后数据还在
- [ ] `docker compose down` 再 `up -d` 后数据还在（`down` 不带 `-v` 不会删卷）

### 4.7 停止与清理

```powershell
docker compose stop        # 停止，容器保留
docker compose down        # 删除容器，卷保留（数据还在）
docker compose down -v     # 连卷一起删 —— 数据库、备份、图标全部消失，慎用
```

---

## 5. 数据备份与恢复

### 5.1 首选：后台「数据备份」

和虚拟主机部署完全一样，备份文件落在 `data/backup/`，可在后台下载。备份前会自动 `wal_checkpoint`，单文件即完整数据。

### 5.2 整卷备份（宿主机侧）

```powershell
docker compose cp app:/var/www/html/data ./data-backup-$(Get-Date -Format yyyyMMdd)
```

恢复时先停容器，再把内容拷回卷里（注意末尾的 `/.`，表示拷贝目录内容而不是目录本身）：

```powershell
docker compose stop
docker compose cp ./data-backup-20261118/. app:/var/www/html/data
docker compose start
```

> 恢复前建议先 `docker compose cp` 把当前 `data/` 留一份。整目录快照是「文件级」复制，如果备份时站点正在写入，`bookmarks.db` 与 `-wal` 可能不是同一瞬间的状态；**日常恢复优先用后台「数据备份 → 恢复」**，那条路径有文件头校验、恢复前自动备份、临时文件替换和 `-wal` / `-shm` 清理。

### 5.3 升级

```powershell
# 留一个旧镜像用于回滚
docker tag bookmark-nav:1.3.2 bookmark-nav:prev

docker compose build --pull
docker compose up -d
```

代码在镜像里，**不重建镜像就不会更新代码**；数据卷不受影响。

回滚：

```powershell
docker compose down
docker tag bookmark-nav:prev bookmark-nav:1.3.2
docker compose up -d
```

---

## 6. 反向代理与 HTTPS（可选）

推荐把容器端口只绑本机，由 Caddy / Nginx 对外提供 TLS。

Caddy 示例：

```
bookmarks.example.com {
    reverse_proxy 127.0.0.1:8080
}
```

Nginx 关键两行：

```nginx
proxy_set_header X-Forwarded-Proto $scheme;
proxy_set_header Host $host;
```

`bn_is_https()` 会读 `X-Forwarded-Proto`，决定登录 Cookie 是否带 `Secure`；不传这个头，HTTPS 访问会被当成 HTTP，Cookie 不带 `Secure`。

另外两项注意：

- **请求体上限**：Nginx 默认 `client_max_body_size 1m`，导入 32MB 文件会 413，需要调到 `40m`。
- **超时**：`proxy_read_timeout` 至少 90 秒，和 Apache 的 `Timeout` 对齐。

---

## 7. 定时任务（cron）

容器里**没有 cron 守护进程**，保持和虚拟主机一致的「外部触发」模型：

```powershell
curl.exe "http://localhost:8080/cron.php?key=你的cron密钥"
```

密钥在后台「系统设置 → 安全设置」里查看。正常输出以 `OK` 开头，后面是回收站清理、点击日志清理、链接检测、备份、耗时。

- 频率建议每 6 小时一次。
- 反代场景把地址换成对外域名；`cron.php` 只认 `?key=`，不接受 CLI 参数。
- 若一定要在容器内跑，另起一个 `alpine` + `crond` 的 sidecar，用 `curl` 打 `http://app/cron.php?key=...`，不要 `docker exec php cron.php`（CLI 下拿不到 `$_GET['key']`，会直接 403）。

---

## 8. 常见问题

| 现象 | 原因 | 处理 |
| --- | --- | --- |
| `/data/bookmarks.db` 返回 200 | `AllowOverride` 没生效 | 确认 `docker/apache-app.conf` 被 `a2enconf`；`docker compose exec app apache2ctl -M` 里应有 `headers_module` |
| 安装页报「data 目录不可写」 | 卷属主不是 `www-data` | `docker compose exec -u root app chown -R www-data:www-data /var/www/html/data` |
| `check.php` 显示日志模式 `delete` | 卷所在文件系统不支持 WAL（多见于 bind mount） | 改用命名卷；Linux bind mount 确认是 ext4/xfs 且属主 33:33 |
| 启动即退出，日志 `AH00558` | 没有 ServerName | 镜像已写入 `ServerName localhost`，若自行改配置需保留 |
| 502 / 页面空白 | PHP 致命错误 | `docker compose logs app`，再看 `data/error.log` |
| 导入大文件 413 | 反代或 PHP 上限 | 调 `client_max_body_size` 与 `post_max_size` |
| 容器被 OOM kill | 16 个 prefork 进程 + 256M 上限 | 提高 `mem_limit` 或降低 `MaxRequestWorkers` |
| `docker compose down -v` 后数据没了 | 卷被删 | 只能从备份恢复；生产环境别加 `-v` |

---

## 9. 已知限制与注意事项

### 9.1 自定义站点图标不随卷持久化

后台上传的站点图标写在 `assets/site-icon.*`，不在 `data/` 也不在 `assets/icons/` 卷里。**重建镜像或 `docker compose down` 后需要重新上传**（该文件只影响浏览器标签页图标，不影响书签数据）。

如果确实要持久化，按实际扩展名加一条 bind mount：

```yaml
volumes:
  - ./docker/site-icon.png:/var/www/html/assets/site-icon.png
```

### 9.2 SQLite 只能单副本

不要 `docker compose up --scale app=2`，也不要把同一个 `data` 卷挂给两个容器。SQLite 的写锁是进程内的文件锁，跨容器并发写会导致 `database is locked`，极端情况损坏库。

### 9.3 mod_php 没有 `fastcgi_finish_request`

首页收尾只剩「黄历补拉 + 每小时一次的本地清理」，**不再发任何外链请求**（已移除首页懒惰检测，避免 mod_php / fcgid 没有 `fastcgi_finish_request()` 时把连接拖到 45 秒超时）。`MaxRequestWorkers=16` 对个人/小团队足够；如果以后并发上来了，正确方向是换 `php:8.4-fpm` + nginx，而不是继续加进程。

### 9.4 `data/` 就是全部状态

数据库、WAL、备份、日志、点击缓冲、限速状态都在这个卷里。迁移到另一台机器时，`docker compose cp` 整个目录即可；只拷 `bookmarks.db` 会漏掉尚未 checkpoint 的 `-wal`。

### 9.5 镜像里的代码是只读的

改了 PHP 文件必须 `docker compose build` 才生效。开发调试可以临时 bind mount 单个文件：

```yaml
volumes:
  - ./controllers/home.php:/var/www/html/controllers/home.php:ro
```

但正式部署不要整目录挂载，否则会盖掉镜像里的 `data/.htaccess` 初始内容，也让 OPcache 的 `validate_timestamps` 失去意义。

### 9.6 没有做的东西

- 没有 HTTPS 终结（交给 Caddy/Nginx）；
- 没有多阶段构建（纯 PHP 无需编译产物）；
- 没有健康检查探到数据库（探 `/assets/style.css` 只验证 Apache；PHP 与库状态看 `check.php`）；
- 没有把 `config.php` 参数化（换路径/SQLite 驱动仍要改文件后重建）。

---

## 10. 最小命令速查

```powershell
cd <项目目录>

# 语法检查
docker run --rm -v "${PWD}:/app" -w /app php:8.4-cli `
  sh -lc "find . -name '*.php' -not -path './data/*' -print0 | xargs -0 -n1 php -l"

# 构建 + 启动
docker compose build
docker compose up -d

# 状态 / 日志
docker compose ps
docker compose logs -f app

# 验收
curl.exe -I http://localhost:8080/
curl.exe -I http://localhost:8080/data/bookmarks.db   # 必须 403

# 备份 / 停止
docker compose cp app:/var/www/html/data .\data-backup
docker compose down
```
