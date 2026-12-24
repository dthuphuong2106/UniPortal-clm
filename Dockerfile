FROM php:8.3-apache

RUN apt-get update && apt-get install -y \
    libonig-dev \
    libzip-dev \
    ca-certificates \
    && docker-php-ext-install pdo_mysql mbstring zip \
    && rm -rf /var/lib/apt/lists/*

RUN a2enmod rewrite

WORKDIR /var/www/html

COPY public/ /var/www/html/public/
COPY src/ /var/www/html/src/

RUN sed -i 's|DocumentRoot /var/www/html|DocumentRoot /var/www/html/public|' \
    /etc/apache2/sites-available/000-default.conf

RUN printf '%s\n' \
    'Alias /UniPortal/public/ /var/www/html/public/' \
    '<Directory /var/www/html/public>' \
    'Options -Indexes +FollowSymLinks' \
    'AllowOverride All' \
    'Require all granted' \
    '</Directory>' \
    > /etc/apache2/conf-available/uniportal.conf \
    && a2enconf uniportal

RUN mkdir -p storage/uploads/assignments \
    storage/uploads/payments \
    storage/uploads/submissions \
    && chown -R www-data:www-data storage \
    && chmod -R 755 storage

RUN printf '%s\n' \
    'date.timezone=Asia/Ho_Chi_Minh' \
    'upload_max_filesize=20M' \
    'post_max_size=25M' \
    'memory_limit=256M' \
    'display_errors=Off' \
    'log_errors=On' \
    > /usr/local/etc/php/conf.d/uniportal.ini

EXPOSE 80

CMD ["apache2-foreground"]