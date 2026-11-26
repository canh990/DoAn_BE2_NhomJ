#!/bin/bash
set -e

# Render binds to a dynamic PORT (e.g. 10000), default to 80 if not set
PORT="${PORT:-80}"
sed -i "s/Listen 80/Listen $PORT/g" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:80>/<VirtualHost \*:$PORT>/g" /etc/apache2/sites-available/000-default.conf

# Storage link if not exists
php artisan storage:link || true

# Ensure SSL CA is available for TiDB / cloud databases
export MYSQL_ATTR_SSL_CA="${MYSQL_ATTR_SSL_CA:-/etc/ssl/certs/ca-certificates.crt}"

# Run database migrations if DB is configured
if [ -n "$DB_HOST" ]; then
    echo "Checking database connection and running migrations..."
    php artisan migrate --force || echo "Migrations failed or already completed."
fi

# Cache routes and views
php artisan config:cache || true
php artisan route:cache || true
php artisan view:cache || true

echo "Starting Apache on port $PORT..."
exec apache2-foreground
