FROM php:8.4-fpm-trixie

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates libfreetype6-dev libicu-dev libjpeg62-turbo-dev \
        libonig-dev libpng-dev libzip-dev python3 python3-venv \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j2 bcmath exif gd intl mbstring opcache pdo_mysql zip \
    && rm -rf /var/lib/apt/lists/*

COPY requirements-geospatial.txt /tmp/requirements-geospatial.txt
RUN python3 -m venv /opt/geospatial \
    && /opt/geospatial/bin/pip install --no-cache-dir --only-binary=:all: -r /tmp/requirements-geospatial.txt \
    && rm /tmp/requirements-geospatial.txt

COPY docker/local/php-fpm.conf /usr/local/etc/php-fpm.d/zz-cvale-local.conf
WORKDIR /var/www/html
