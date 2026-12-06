FROM php:8.6-apache

RUN apt-get update && apt-get install -y unzip

# Install PHP extensions
RUN docker-php-ext-install pdo pdo_mysql

# Production PHP settings (errors logged, not shown to visitors), plus the
# app's own overrides
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php-giftreg.ini "$PHP_INI_DIR/conf.d/zz-giftreg.ini"

# Install Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Copy composer files first for better Docker layer caching
COPY composer.json composer.lock* /var/www/html/

# Set working directory
WORKDIR /var/www/html

# Install PHP dependencies (this layer will be cached if composer files don't change)
RUN composer install --no-dev --optimize-autoloader --no-scripts

# Copy the rest of the application files
COPY . /var/www/html/

# Block web access to internal files/directories and PHP execution in uploads
COPY docker/apache-giftreg.conf /etc/apache2/conf-available/giftreg.conf
RUN a2enconf giftreg

# Entrypoint: optionally trusts a reverse proxy's client-IP header
# (TRUSTED_PROXIES / REMOTE_IP_HEADER), then runs apache2-foreground.
# sed strips CRLF in case the file was checked out on Windows.
COPY docker/start.sh /usr/local/bin/giftreg-start
RUN sed -i 's/\r$//' /usr/local/bin/giftreg-start && chmod 755 /usr/local/bin/giftreg-start
CMD ["giftreg-start"]

# Create the directories the app writes to, owned by the Apache user
# (instead of world-writable)
RUN mkdir -p item_images templates_c cache configs \
    && chown www-data:www-data item_images templates_c cache configs \
    && chmod 755 item_images templates_c cache configs
