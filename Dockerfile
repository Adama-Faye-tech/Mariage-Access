FROM php:8.5-fpm

RUN apt-get update && apt-get install -y --no-install-recommends \
    git unzip libicu-dev libpng-dev libjpeg62-turbo-dev \
    libfreetype6-dev libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) pdo_mysql intl gd zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY . .

ENV APP_ENV=prod
ENV APP_DEBUG=0
ENV COMPOSER_ALLOW_SUPERUSER=1

RUN composer install --no-dev --prefer-dist --no-interaction \
    --optimize-autoloader --no-scripts \
    && APP_SECRET=build-only-secret \
       DATABASE_URL="mysql://app:app@database:3306/app?serverVersion=9.7.1&charset=utf8mb4" \
       php bin/console importmap:install --env=prod --no-interaction \
    && mkdir -p var/qrcodes var/cache var/log \
    && chown -R www-data:www-data var

COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/entrypoint.sh \
    && chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 9000
ENTRYPOINT ["sh", "/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm"]


