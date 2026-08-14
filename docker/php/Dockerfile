FROM php:8.2-fpm

# System dependencies
RUN apt-get update && apt-get install -y \
    git \
    curl \
    zip \
    unzip \
    libpng-dev \
    libonig-dev \
    libxml2-dev \
    libzip-dev \
    default-mysql-client \
    && rm -rf /var/lib/apt/lists/*

# PHP extensions required by Laravel
RUN docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath gd zip

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Entrypoint that installs deps, prepares Laravel and starts php-fpm
COPY docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh
# Raggiungibilità dei domini ospitati su questa stessa macchina: serve sia a
# `app` sia a `scheduler`, che condividono l'immagine.
COPY docker/php/rete-interna.sh /usr/local/bin/rete-interna.sh
RUN chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/rete-interna.sh

EXPOSE 9000
ENTRYPOINT ["entrypoint.sh"]
CMD ["php-fpm"]
