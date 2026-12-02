# syntax=docker/dockerfile:1
# ---------------------------------------------------------------------------
# 书签导航 —— 运行镜像
#
# 为什么是 php:8.4-apache：
#   1) 程序硬性要求 PHP >= 8.4（PDO::connect、Dom\HTMLDocument、类型化常量等）；
#   2) 现有部署完全依赖 .htaccess（data/ 拒访、静态缓存、deflate、DirectoryIndex），
#      Apache + mod_php 是最接近原环境的组合，不需要重写一套 nginx 规则；
#   3) 官方镜像自带 pdo_sqlite、sqlite3、dom、curl、mbstring。
#
# 不改任何 PHP 代码与启动流程：入口仍是 index.php / admin.php / api.php /
# check.php / cron.php，DocumentRoot 仍是站点根目录。
# ---------------------------------------------------------------------------
FROM php:8.4-apache

# ---------------------------------------------------------------------------
# 1) PHP 扩展
#    官方镜像若缺少 mbstring 就地补装；其余扩展只做断言，缺了直接构建失败，
#    免得运行起来才在 check.php 里看到「扩展未开启」。
#    补装分支刻意不 purge libonig-dev / $PHPIZE_DEPS：mbstring.so 动态链接
#    libonig5，apt 并不知道这层依赖，--auto-remove 会把它一起删掉，导致扩展加载失败。
# ---------------------------------------------------------------------------
RUN set -eux; \
    if ! php -m | grep -qix 'mbstring'; then \
        apt-get update; \
        apt-get install -y --no-install-recommends $PHPIZE_DEPS libonig-dev; \
        docker-php-ext-install -j"$(nproc)" mbstring; \
        rm -rf /var/lib/apt/lists/*; \
    fi; \
    php -m | grep -qix 'pdo_sqlite'; \
    php -m | grep -qix 'sqlite3'; \
    php -m | grep -qix 'dom'; \
    php -m | grep -qix 'curl'; \
    php -r 'exit(class_exists("Dom\\HTMLDocument") ? 0 : 1);'

# ---------------------------------------------------------------------------
# 2) php.ini 覆盖（内存、上传、时区、OPcache）
# ---------------------------------------------------------------------------
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini

# 官方镜像通常自带 opcache.so 但没有启用；有就启用，没有也不影响构建
RUN if ! php -m | grep -qix 'Zend OPcache' \
        && [ -f "$(php -r 'echo ini_get("extension_dir");')/opcache.so" ]; then \
        docker-php-ext-enable opcache || true; \
    fi

# ---------------------------------------------------------------------------
# 3) Apache
#    headers / expires / deflate / filter 是项目 .htaccess 里用到的模块；
#    AllowOverride All 见 docker/apache-app.conf，缺了它 data/ 会变成可下载。
# ---------------------------------------------------------------------------
COPY docker/apache-app.conf /etc/apache2/conf-available/app-overrides.conf
COPY docker/apache-limits.conf /etc/apache2/conf-available/app-limits.conf

RUN set -eux; \
    a2enmod headers expires deflate filter; \
    a2enconf app-overrides app-limits; \
    echo 'ServerName localhost' > /etc/apache2/conf-available/servername.conf; \
    a2enconf servername; \
    { \
        echo 'ServerTokens Prod'; \
        echo 'ServerSignature Off'; \
        echo 'TraceEnable Off'; \
    } > /etc/apache2/conf-available/zz-app-hardening.conf; \
    a2enconf zz-app-hardening

# ---------------------------------------------------------------------------
# 4) 入口脚本：补齐运行期目录、修正属主（幂等），然后交回官方入口
# ---------------------------------------------------------------------------
COPY docker/app-entrypoint.sh /usr/local/bin/app-entrypoint.sh
RUN chmod 0755 /usr/local/bin/app-entrypoint.sh

WORKDIR /var/www/html

# ---------------------------------------------------------------------------
# 5) 应用代码
#    data/ 里的数据库由 .dockerignore 排除，只会带入 .htaccess 和占位页；
#    assets/icons/ 的内容会随镜像走，并在命名卷首次创建时作为初始内容。
# ---------------------------------------------------------------------------
COPY . /var/www/html/

RUN set -eux; \
    rm -rf /var/www/html/docker /var/www/html/Dockerfile /var/www/html/docker-compose.yml; \
    mkdir -p /var/www/html/data/backup /var/www/html/data/rate /var/www/html/assets/icons; \
    chown -R www-data:www-data /var/www/html/data /var/www/html/assets/icons; \
    chown www-data:www-data /var/www/html/assets; \
    chmod 0775 /var/www/html/assets

EXPOSE 80

# 只验证 Apache 能提供静态文件（不触发 PHP、不连库，开销可忽略）。
# PHP 版本、扩展、目录权限、WAL 状态请打开 check.php 查看。
HEALTHCHECK --interval=60s --timeout=5s --start-period=30s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1/assets/style.css") === false ? 1 : 0);'

ENTRYPOINT ["/usr/local/bin/app-entrypoint.sh"]
CMD ["apache2-foreground"]
