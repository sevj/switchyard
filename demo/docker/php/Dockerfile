FROM php:8.4-cli-alpine

RUN apk add --no-cache git unzip openssh-client icu-dev libpq-dev linux-headers $PHPIZE_DEPS \
    && docker-php-ext-install intl opcache pdo_pgsql pcntl \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del $PHPIZE_DEPS linux-headers

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY php.ini /usr/local/etc/php/conf.d/zz-demo.ini
COPY install.sh /usr/local/bin/demo-install

RUN chmod +x /usr/local/bin/demo-install && mkdir -p /cache/tmp /cache/opcache && chmod -R 777 /cache

ENV COMPOSER_HOME=/tmp/composer
WORKDIR /app
