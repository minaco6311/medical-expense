#!/bin/sh
set -eu
umask 077

install -d -o www-data -g www-data -m 0700 \
    /app/storage/app/private /app/storage/framework/cache/data \
    /app/storage/framework/sessions /app/storage/framework/views /app/storage/logs
chown www-data:www-data /app/storage /app/storage/app /app/storage/framework /app/storage/framework/cache
chmod 0700 /app/storage /app/storage/app /app/storage/framework /app/storage/framework/cache

if [ -z "${APP_KEY:-}" ] && [ "${APP_ENV:-local}" = local ]; then
    key_path=/app/storage/local-app-key
    if [ ! -s "$key_path" ]; then
        (set -C; php -r 'echo "base64:", base64_encode(random_bytes(32));' > "$key_path") || test -s "$key_path"
    fi
    export APP_KEY="$(cat "$key_path")"
fi

if [ -f /mnt/readonly-tax-template.xlsx ]; then
    install -d -m 0755 /run/medical-expense
    install -m 0440 -o root -g www-data /mnt/readonly-tax-template.xlsx /run/medical-expense/iryouhi_form_v3.1.xlsx
fi

exec docker-php-entrypoint "$@"
