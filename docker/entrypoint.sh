#!/bin/sh
set -eu

PORT="${PORT:-8080}"

# Configure Apache to listen on the platform-assigned PORT
sed -ri "s/Listen 80\b/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/:80>/:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# Ensure uploads directory exists and is writable
mkdir -p /var/www/html/uploads
chown -R www-data:www-data /var/www/html/uploads
chmod 755 /var/www/html/uploads

# Initialize schema and optional initial admin account
php /var/www/html/docker/init_db.php || echo "[entrypoint] Peringatan: init_db.php gagal, server tetap dijalankan."

# Background loop for overdue duties & email reminders (every 5 minutes)
if [ -n "${DB_HOST:-}" ] && [ "${DISABLE_INTERNAL_CRON:-0}" != "1" ]; then
    (
        while true; do
            sleep 300
            php /var/www/html/api/cron.php || true
        done
    ) &
fi

exec apache2-foreground
