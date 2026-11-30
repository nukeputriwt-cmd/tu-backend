FROM php:8.3-cli

# Install system dependencies
RUN apt-get update && apt-get install -y \
    git \
    unzip \
    zip \
    libpng-dev \
    libjpeg62-turbo-dev \
    libfreetype6-dev \
    libzip-dev \
    libpq-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) gd pdo_pgsql pgsql zip bcmath exif \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*
# BARU: libpq-dev, pdo_pgsql, pgsql, exif (pdo_mysql dihapus)

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY . .

RUN composer install --no-dev --optimize-autoloader --no-interaction

RUN mkdir -p storage/framework/sessions \
    storage/framework/views \
    storage/framework/cache \
    bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

EXPOSE 8080

RUN printf "upload_max_filesize=10M\npost_max_size=80M\nmemory_limit=256M\n" > /usr/local/etc/php/conf.d/unggah.ini

# BARU: beberapa proses supaya server tidak melayani satu permintaan sekali waktu
ENV PHP_CLI_SERVER_WORKERS=4

# Migrasi, tautan storage, lalu jalankan server
CMD sh -c "php artisan migrate --force && php artisan storage:link --force; php artisan serve --host=0.0.0.0 --port=${PORT:-8080}"