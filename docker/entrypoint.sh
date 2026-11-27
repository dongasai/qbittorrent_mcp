#!/usr/bin/env bash
# 生产镜像启动引导：补齐运行期必需文件，然后交给 CMD（默认 artisan serve）。
#
# 只做幂等操作，可在容器重启时反复执行：
#   1) APP_KEY 缺失时生成并持久化到 storage/app/.app_key（容器重建即失效，生产建议用 -e 显式传入）
#   2) SQLite 库文件不存在时创建并跑迁移
#   3) 清掉可能残留的配置缓存（本仓库不能 config:cache，见 Dockerfile.prod 顶部说明）
set -euo pipefail

cd /var/www/html

KEY_FILE="storage/app/.app_key"

mkdir -p storage/app storage/logs storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache database

# 1) APP_KEY：优先用外部传入；否则复用已生成的；再否则现生成一份落盘
if [[ -z "${APP_KEY:-}" ]]; then
    if [[ -s "$KEY_FILE" ]]; then
        APP_KEY="$(cat "$KEY_FILE")"
    else
        APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
        printf '%s' "$APP_KEY" > "$KEY_FILE"
        chmod 600 "$KEY_FILE"
        echo "[entrypoint] 已生成新的 APP_KEY 并写入 $KEY_FILE（容器重建后会话将失效）" >&2
    fi
    export APP_KEY
fi

# 2) SQLite：库文件必须先存在，migrate 不会自己建
if [[ "${DB_CONNECTION:-sqlite}" == "sqlite" ]]; then
    DB_PATH="${DB_DATABASE:-/var/www/html/database/database.sqlite}"
    if [[ ! -f "$DB_PATH" ]]; then
        touch "$DB_PATH"
        echo "[entrypoint] 已创建 SQLite 库文件 $DB_PATH" >&2
    fi
    php artisan migrate --force --no-interaction >&2
fi

# 3) 配置缓存一旦存在就会盖掉 env()，本仓库依赖 env() 兜底，必须清掉
rm -f bootstrap/cache/config.php

exec "$@"
