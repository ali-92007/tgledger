FROM chialab/php:8.4-apache


RUN apt-get update && apt-get install -y libzip-dev zlib1g-dev libfreetype6-dev libjpeg62-turbo-dev libpng-dev
RUN docker-php-ext-configure gd --with-freetype --with-jpeg && docker-php-ext-install zip gd
RUN pecl channel-update pecl.php.net
RUN pecl install xlswriter
RUN docker-php-ext-enable xlswriter
RUN apt-get clean

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock /opt/tgledger/
RUN composer install --working-dir=/opt/tgledger --no-dev --no-interaction --prefer-dist --optimize-autoloader
