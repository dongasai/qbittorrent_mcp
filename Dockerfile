# 开发用：代码/配置/sqlite 全部来自宿主目录挂载，镜像只提供 PHP 运行时
# 不装 Apache：artisan serve 底层是 php -S
FROM php:8.3-cli

# 1) max_execution_time：Laravel 侧 QBITTORRENT_TIMEOUT=30，cli-server 默认也是 30，不调会互相撞死
# 2) memory_limit：torrents/info 全量约 46MB JSON，解析峰值实测 ~290MB，默认 128M 会 OOM 直接 500
RUN printf 'max_execution_time=120\nmemory_limit=512M\n' > /usr/local/etc/php/conf.d/mcp.ini

WORKDIR /var/www/html

EXPOSE 34009

CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=34009", "--no-reload"]
