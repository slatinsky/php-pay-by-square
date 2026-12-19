# The oldest supported version is 8.3; the tests can run on it with PHP_VERSION=8.3.38 tests/run.sh
ARG PHP_VERSION=8.5.14
FROM php:${PHP_VERSION}-apache
RUN apt-get update && apt-get install -y \
        libfreetype-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) gd
# PHP errors go to the Apache error log (the container's stderr), never into the response.
# Apache logs PHP notices and deprecations at info level, below its default LogLevel warn.
RUN printf 'display_errors = Off\nlog_errors = On\n' > "$PHP_INI_DIR/conf.d/errors.ini" \
    && echo 'LogLevel warn php:info' > /etc/apache2/conf-available/php-errors.conf \
    && a2enconf -q php-errors
COPY . /var/www/html/
RUN mkdir -p /var/log/phpqrcode && \
    chown www-data:www-data /var/log/phpqrcode && \
    chmod 755 /var/log/phpqrcode
