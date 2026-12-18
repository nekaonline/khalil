FROM php:8.4-apache
RUN apt-get update && apt-get install -y --no-install-recommends libonig-dev libxml2-dev libzip-dev libcurl4-openssl-dev \
 && docker-php-ext-install -j$(nproc) pdo_mysql zip mbstring dom curl \
 && a2enmod rewrite headers \
 && rm -rf /var/lib/apt/lists/*
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/*.conf \
 && printf '<Directory /var/www/html/public>\nAllowOverride All\nRequire all granted\n</Directory>\n' > /etc/apache2/conf-available/aram.conf \
 && a2enconf aram \
 && printf 'upload_max_filesize=50M\npost_max_size=55M\nexpose_php=Off\ndisplay_errors=Off\n' > /usr/local/etc/php/conf.d/aram.ini
WORKDIR /var/www/html
COPY . .
RUN mkdir -p var/uploads var/backups var/clinical var/sessions && chown -R www-data:www-data var && chmod -R 750 var
EXPOSE 80
