# 书签导航 Bookmark Nav

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D%208.4-8892BF.svg)](#环境要求)

基于 PHP 8.4 + SQLite 的自托管书签导航站。无需 MySQL、无需 Node 构建，上传代码即可运行；也提供单容器 Docker 镜像，开箱即用。

> 本项目为「许愿式」AI 生成：需求由人提出，代码由 AI 编写，人工验收调试后发布。

## 功能

- 分类 / 书签管理：增删改、置顶、回收站、重复检测与合并
- 私有书签：未登录访客完全不可见（列表、标签统计、点击跳转三处拦截）
- 标签：关联表 + 索引，标签云与筛选
- 链接检测：后台手动全量、定时任务批量（条数可配，默认 30）、单条检测
- 元信息抓取：自动获取标题与站点图标，防 SSRF 白名单，跳转逐跳校验
- 导入 / 导出：浏览器书签迁移，重复自动去重
- 统计与日志：点击统计（仅真实浏览器 UA 计数，爬虫/脚本/监控/缺失 UA 不计）、操作日志、保留期自动清理
- 备份：后台一键备份 / 恢复（SQLite WAL 配套处理）
- 可选「今日宜忌」卡片：showapi 856-2 接口，不配置不影响其它功能
- 环境自检页：PHP 版本、扩展、目录权限、数据库状态一目了然

## 环境要求

| 方式 | 要求 |
| --- | --- |
| Docker（推荐） | Docker Engine 24+ / Docker Desktop 4.30+，Compose v2 |
| 传统主机 | PHP >= 8.4 + Apache（依赖 `.htaccess`）+ 扩展 `pdo_sqlite`/`sqlite3`、`mbstring`、`dom`、`curl` |

> 代码使用了 PHP 8.4 的属性钩子、类型化常量、`Dom\HTMLDocument` 等特性，低版本 PHP 会在入口处给出友好提示，不会白屏。

## Docker 快速开始

```bash
git clone https://github.com/qieyangli/bookmark-nav.git
cd bookmark-nav
docker compose up -d --build
```

浏览器打开 `http://localhost:8080/`，自动进入安装向导，设置管理员用户名与密码（至少 10 位）即完成部署。

数据存放在命名卷 `bookmark-data`，`docker compose down` 不会丢失；升级镜像后数据自动保留。宿主端口通过 `.env` 的 `APP_PORT` 修改。

## 传统主机部署

打包全部文件上传到支持 PHP 8.4 的 Apache 主机（如各类免费/付费虚拟主机），确保 `data/` 目录可写，访问首页按引导安装。免费空间推荐 [HelioHost](https://heliohost.org)，注册后在面板选择 PHP 8.4 环境即可。详细步骤、目录权限、定时任务、故障排查见 [部署与升级说明.md](部署与升级说明.md)。

## 文档

| 文档 | 内容 |
| --- | --- |
| [DOCKER.md](DOCKER.md) | 镜像构建、容器配置、反向代理 HTTPS、cron、数据卷备份与升级回滚 |
| [部署与升级说明.md](部署与升级说明.md) | 虚拟主机部署、版本升级、数据库迁移逻辑、完整验收清单、安全模型 |

## 安全模型（摘要）

- 无 PHP session；登录态为 HMAC-SHA256 签名 Cookie（HttpOnly + SameSite=Lax）
- 全部写操作强制 POST + CSRF token + 同源校验
- 服务端主动发起的 HTTP 请求（抓取 / 检测）一律过内网地址白名单，重定向逐跳校验
- `.htaccess` 拒绝直接下载数据库与配置文件；每个控制器另有独立鉴权，双重防线
- 注意：登录失败无次数锁定（刻意移除），公网部署建议置于反向代理后并配置限流

## 赞助

<details>
<summary>🐟 <b>投喂大肥鱼</b>（它说只是看看，不一定要饭）</summary>

<br>

<div align="center">

本项目由一条大肥鱼维护。
它不吃 Star 也能活，但吃咖啡会更肥。
如果代码帮到了你，可以自愿投喂；不投喂，它也会继续游。

<sub>顺便坦白：这条大肥鱼其实是 AI，上面那句「许愿式生成」说的就是它。</sub>

| 📱 支付宝 | 💚 微信支付 |
| --- | --- |
| <img src="docs/images/donate-alipay.jpg" width="180" alt="支付宝收款码"/> | <img src="docs/images/donate-wechat.jpg" width="180" alt="微信收款码"/> |

</div>

</details>

---

## License

[MIT](LICENSE)
