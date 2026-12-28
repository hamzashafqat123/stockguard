FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --no-autoloader --prefer-dist --ignore-platform-req=ext-pdo_pgsql
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-scripts

FROM php:8.3-apache
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_pgsql opcache \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

# Serve public/, and keep the number of database connections below PostgreSQL's limit of 100.
RUN sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/public>\n    AllowOverride All\n</Directory>\n<IfModule mpm_prefork_module>\n    MaxRequestWorkers 40\n</IfModule>\n' > /etc/apache2/conf-available/stockguard.conf \
    && a2enconf stockguard

WORKDIR /var/www/html
COPY --from=vendor /app .
RUN php artisan package:discover --ansi && chown -R www-data:www-data storage bootstrap/cache

EXPOSE 80
