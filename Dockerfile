FROM php:8.5-apache

ENV DEBIAN_FRONTEND=noninteractive
ENV TZ=Asia/Jakarta

# Configure container OS timezone to WIB (Asia/Jakarta)
RUN ln -snf /usr/share/zoneinfo/Asia/Jakarta /etc/localtime && echo "Asia/Jakarta" > /etc/timezone

# Install system dependencies
RUN apt-get update && apt-get install -y --no-install-recommends \
    cron \
    curl \
    libsqlite3-dev \
    sqlite3 \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libzip-dev \
    zip \
    unzip \
    chromium \
    fonts-dejavu-core \
    && rm -rf /var/lib/apt/lists/*

# Configure & install PHP extensions (GD with FreeType & JPEG, PDO SQLite, PDO MySQL, EXIF, ZIP)
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) gd pdo pdo_mysql pdo_sqlite exif zip

# Install Redis extension (resilient download from GitHub source with PECL fallback to avoid pecl.php.net 504 Gateway Timeout)
RUN curl -fsSL -o /tmp/redis.tar.gz https://github.com/phpredis/phpredis/archive/refs/tags/6.1.0.tar.gz \
    && mkdir -p /tmp/redis \
    && tar -xzf /tmp/redis.tar.gz -C /tmp/redis --strip-components=1 \
    && (cd /tmp/redis && phpize && ./configure && make -j$(nproc) && make install) \
    && docker-php-ext-enable redis \
    && rm -rf /tmp/redis /tmp/redis.tar.gz \
    || (pecl install redis && docker-php-ext-enable redis)

# Enable Apache mod_rewrite, headers & deflate (gzip compression), and configure AllowOverride All for .htaccess
RUN a2enmod rewrite headers deflate \
    && sed -i '/<Directory \/var\/www\/>/,/<\/Directory>/ s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf

# Configure PHP settings for high upload limits, OPcache & large forms
RUN { \
    echo 'upload_max_filesize = 64M'; \
    echo 'post_max_size = 128M'; \
    echo 'max_file_uploads = 100'; \
    echo 'memory_limit = 512M'; \
    echo 'max_execution_time = 300'; \
    echo 'max_input_time = 300'; \
    echo 'max_input_vars = 5000'; \
    echo 'date.timezone = Asia/Jakarta'; \
    echo 'opcache.enable = 1'; \
    echo 'opcache.memory_consumption = 128'; \
    echo 'opcache.interned_strings_buffer = 16'; \
    echo 'opcache.max_accelerated_files = 10000'; \
    echo 'opcache.validate_timestamps = 1'; \
    echo 'opcache.revalidate_freq = 2'; \
    } > /usr/local/etc/php/conf.d/apsd-limits.ini

# Set working directory
WORKDIR /var/www/html

# Copy entrypoint script and ensure Unix line endings
COPY entrypoint.sh /usr/local/bin/entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/entrypoint.sh \
    && chmod +x /usr/local/bin/entrypoint.sh

# Copy application files
COPY . /var/www/html/

# Set initial permissions for database, uploads, and backups directories
RUN mkdir -p /var/www/html/database /var/www/html/uploads/reports /var/www/html/uploads/daily /var/www/html/uploads/operators /var/www/html/uploads/branding /var/www/html/uploads/documents /var/www/html/uploads/temp /var/www/html/backups \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R 777 /var/www/html/database /var/www/html/uploads /var/www/html/backups

# Configure auto-optimize cron job (every Sunday at 02:00)
RUN echo "0 2 * * 0 root /usr/local/bin/php /var/www/html/cron_optimize.php > /proc/1/fd/1 2>&1" > /etc/cron.d/apsd-cron \
    && chmod 0644 /etc/cron.d/apsd-cron \
    && crontab /etc/cron.d/apsd-cron

# Expose internal Apache port
EXPOSE 80

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["apache2-foreground"]
