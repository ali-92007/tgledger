FROM php:8.4-apache

RUN . /etc/os-release; \
    if [ "${VERSION_ID%%.*}" -lt 12 ]; then \
        sed -i -e 's/deb.debian.org/archive.debian.org/g' \
               -e 's/security.debian.org/archive.debian.org/g' \
               -e '/stretch-updates/d' \
               -e '/buster-updates/d' \
               -e '/bullseye-updates/d' /etc/apt/sources.list; \
        apt-get update && apt-get install -y --allow-unauthenticated debian-archive-keyring; \
    fi

ADD https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/install-php-extensions
RUN chmod +x /usr/local/bin/install-php-extensions

# PEAR < 1.10.18 can't read PECL responses anymore.
RUN retry() { for i in 1 2 3; do "$@" && return 0; sleep 10; done; return 1; }; \
    retry pear upgrade --force https://pear.php.net/get/PEAR-1.10.18.tgz

RUN retry() { for i in 1 2 3; do "$@" && return 0; sleep 10; done; return 1; }; \
    apt-get update -q \
    && DEBIAN_FRONTEND=noninteractive apt-get install -qq -y --no-install-recommends \
      curl \
      git \
      zip unzip \
      libzip-dev zlib1g-dev \
    && PHP_EXTENSIONS=" \
      amqp \
      bcmath \
      bz2 \
      calendar \
      curl \
      event \
      exif \
      gd \
      gettext \
      imagick \
      intl \
      ldap \
      mbstring \
      memcached \
      mysqli \
      opcache \
      pdo_mysql \
      pdo_pgsql \
      pdo_sqlite \
      pgsql \
      redis \
      soap \
      sockets \
      xsl \
      zip \
      xlswriter \
    " \
    && retry install-php-extensions $PHP_EXTENSIONS \
    && a2enmod rewrite \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock /opt/tgledger/
RUN composer install --working-dir=/opt/tgledger --no-dev --no-interaction --prefer-dist --optimize-autoloader

COPY . /var/www/html/
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && printf '<Directory /var/www/html/public>\n    AllowOverride All\n    Require all granted\n</Directory>\n' \
       > /etc/apache2/conf-available/tgledger.conf \
    && a2enconf tgledger \
    && install -d -o www-data -g www-data /var/www/html/storage \
    && chown -R www-data:www-data /var/www/html/storage

WORKDIR /var/www/html
