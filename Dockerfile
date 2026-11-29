FROM chialab/php:8.4-apache


RUN apt-get update && apt-get install -y libzip-dev zlib1g-dev
RUN docker-php-ext-install zip
RUN pecl channel-update pecl.php.net
RUN pecl install xlswriter
RUN docker-php-ext-enable xlswriter
RUN apt-get clean