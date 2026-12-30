#!/bin/sh
set -e

if [ ! -f /app/config.php ]; then
    php /app/scripts/init-config.php
fi

exec "$@"
