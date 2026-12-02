#!/bin/sh
# ---------------------------------------------------------------------------
# 书签导航 —— 容器入口
#
# 只做两件幂等的事：
#   1) 补齐运行期目录（data/backup、data/rate、assets/icons）；
#   2) 把 data/ 与 assets/icons/ 的属主改回 www-data。
#
# 为什么需要第 2 步：命名卷第一次创建时会继承镜像里的属主（已是 www-data），
# 但 bind mount（尤其 Windows/macOS 或 Linux 上由 root 创建的目录）通常是
# root:root，Apache 以 www-data 运行就写不进去，安装向导会直接报「目录不可写」。
#
# 不改任何启动参数，最后把控制权交回官方入口脚本。
# ---------------------------------------------------------------------------
set -eu

APP_ROOT="${APP_ROOT:-/var/www/html}"

mkdir -p \
    "$APP_ROOT/data" \
    "$APP_ROOT/data/backup" \
    "$APP_ROOT/data/rate" \
    "$APP_ROOT/assets/icons"

if [ "$(id -u)" = "0" ]; then
    # 失败不阻塞启动：只读挂载等场景下仍让容器起来，具体错误看 Apache 日志
    chown -R www-data:www-data "$APP_ROOT/data" "$APP_ROOT/assets/icons" 2>/dev/null || true
fi

# 官方入口脚本负责处理 -f / -v 等参数，并最终 exec "$@"
exec docker-php-entrypoint "$@"
