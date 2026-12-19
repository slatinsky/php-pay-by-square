FROM php:8.3.38-apache
RUN apt-get update && apt-get install -y \
        libfreetype-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        xz-utils \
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
    chmod 755 /var/log/phpqrcode && \
    mkdir -p /tmp/phpqrcode/cache && \
    chown www-data:www-data /tmp/phpqrcode/cache && \
    chmod 755 /tmp/phpqrcode/cache
