FROM php:8.3-apache

ENV TZ=Asia/Jakarta \
    APACHE_DOCUMENT_ROOT=/var/www/html \
    COMPOSER_ALLOW_SUPERUSER=1 \
    PORT=8080

RUN apt-get update && apt-get install -y --no-install-recommends \
        unzip \
        tzdata \
    && ln -snf /usr/share/zoneinfo/$TZ /etc/localtime && echo $TZ > /etc/timezone \
    && docker-php-ext-install pdo_mysql \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Install PHP dependencies first for better layer caching
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress

# Copy application files
COPY . .

# Configure PHP limits and timezone
RUN { \
        echo "date.timezone = Asia/Jakarta"; \
        echo "upload_max_filesize = 5M"; \
        echo "post_max_size = 6M"; \
        echo "memory_limit = 128M"; \
        echo "expose_php = Off"; \
        echo "display_errors = Off"; \
        echo "log_errors = On"; \
    } > /usr/local/etc/php/conf.d/app.ini

# Configure Apache: serve Frontend.html as default & protect internal files
RUN { \
        echo "ServerName localhost"; \
        echo "DirectoryIndex Frontend.html index.php"; \
        echo "<Directory /var/www/html>"; \
        echo "    Options -Indexes +FollowSymLinks"; \
        echo "    AllowOverride All"; \
        echo "    Require all granted"; \
        echo "</Directory>"; \
        echo "<FilesMatch \"^(composer\.(json|lock)|setup\.php|Dockerfile|railway\.json|\.env|\.gitignore|\.dockerignore)$\">"; \
        echo "    Require all denied"; \
        echo "</FilesMatch>"; \
        echo "<DirectoryMatch \"^/var/www/html/(database|docker|vendor)(/|$)\">"; \
        echo "    Require all denied"; \
        echo "</DirectoryMatch>"; \
        echo "<Directory /var/www/html/uploads>"; \
        echo "    php_flag engine off"; \
        echo "</Directory>"; \
    } > /etc/apache2/conf-available/si-piket.conf \
    && a2enconf si-piket

RUN mkdir -p /var/www/html/uploads \
    && chown -R www-data:www-data /var/www/html/uploads \
    && chmod 755 /var/www/html/uploads \
    && chmod +x /var/www/html/docker/entrypoint.sh

EXPOSE 8080

CMD ["/var/www/html/docker/entrypoint.sh"]
