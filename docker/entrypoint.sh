#!/bin/sh
set -e

cd /var/www/html

if [ -f /etc/nginx/nginx.conf.template ]; then
    sed "s|__REVERB_UPSTREAM__|${PCNS_REVERB_UPSTREAM:-reverb:8080}|g" /etc/nginx/nginx.conf.template > /etc/nginx/nginx.conf
fi

if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
    php artisan migrate --force
    if [ "${PCNS_AUTO_PROVISION:-false}" = "true" ] \
        && [ -n "${PCNS_APP_CODE:-}" ] \
        && [ -n "${PCNS_KEY_ID:-}" ] \
        && [ -n "${PCNS_SECRET:-}" ]; then
        php artisan pcns:provision-app
    fi
else
    attempts=0
    while [ "$attempts" -lt 60 ]; do
        if php artisan migrate:status >/dev/null 2>&1; then
            break
        fi
        attempts=$((attempts + 1))
        sleep 1
    done
fi

exec "$@"
