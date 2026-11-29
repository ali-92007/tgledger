FROM chialab/php:8.4-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        curl \
        libcurl4-openssl-dev \
        libonig-dev \
        libsqlite3-dev \
        libzip-dev \
        zlib1g-dev \
    && docker-php-ext-install -j"$(nproc)" \
        curl mbstring pdo_mysql pdo_sqlite zip \
    && pecl channel-update pecl.php.net \
    && pecl install xlswriter \
    && docker-php-ext-enable xlswriter \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

COPY docker/apache.conf /etc/apache2/conf-enabled/tgledger.conf

RUN a2enmod rewrite headers \
    && mkdir -p storage storage/exports storage/logs \
    && chown -R www-data:www-data storage

EXPOSE 80
