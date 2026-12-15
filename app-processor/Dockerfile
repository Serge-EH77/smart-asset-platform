# ==========================================
# Stage 1: Common PHP base
# ==========================================

FROM php:8.3-apache AS base

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

# Configure Apache to listen on port 8080
RUN sed -i 's/Listen 80$/Listen 8080/' \
        /etc/apache2/ports.conf \
    && sed -i 's/<VirtualHost \*:80>/<VirtualHost *:8080>/' \
        /etc/apache2/sites-available/000-default.conf

RUN echo "ServerName localhost" \
    > /etc/apache2/conf-available/servername.conf \
    && a2enconf servername


# ==========================================
# Stage 2: Install application dependencies
# ==========================================

# GD decodes, resizes and normalizes images for multimodal inference.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libjpeg62-turbo-dev libpng-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install gd \
    && rm -rf /var/lib/apt/lists/*

# Public AWS RDS trust bundle; no credentials are baked into the image.
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl \
    && curl --fail --silent --show-error --location --retry 3 https://truststore.pki.rds.amazonaws.com/global/global-bundle.pem -o /var/www/rds-ca-bundle.pem \
    && grep -q 'BEGIN CERTIFICATE' /var/www/rds-ca-bundle.pem \
    && chmod 644 /var/www/rds-ca-bundle.pem \
    && rm -rf /var/lib/apt/lists/*
ENV PGSSLROOTCERT=/var/www/rds-ca-bundle.pem

FROM base AS dependencies

COPY --from=composer:2 \
    /usr/bin/composer /usr/local/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        unzip \
        git \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

COPY app-processor/composer.json \
     app-processor/composer.lock ./

RUN composer install \
    --no-dev \
    --prefer-dist \
    --no-interaction \
    --optimize-autoloader


# ==========================================
# Stage 3: Production runtime
# ==========================================

FROM base AS runtime

WORKDIR /var/www/html

# Copy application source code
COPY --chown=www-data:www-data \
    app-processor/public/ /var/www/html/

# Copy shared application code
COPY --chown=www-data:www-data \
    shared/ /var/www/shared/

# Copy installed Composer dependencies
COPY --from=dependencies \
    --chown=www-data:www-data \
    /app/vendor/ /var/www/vendor/

# Prepare directories and permissions
RUN mkdir -p \
        /var/www/uploads \
        /var/run/apache2 \
        /var/lock/apache2 \
    && chown -R www-data:www-data \
        /var/www/uploads \
        /var/run/apache2 \
        /var/lock/apache2 \
        /var/log/apache2

COPY app-processor/config/uploads.ini \
    /usr/local/etc/php/conf.d/uploads.ini

# Run as an unprivileged user
COPY init.sql /var/www/bootstrap/init.sql
COPY migrations/004_multi_user_auth.sql /var/www/bootstrap/004_multi_user_auth.sql
COPY infrastructure/aws/bootstrap.php /var/www/bootstrap/bootstrap.php

USER www-data

EXPOSE 8080

CMD ["apache2-foreground"]
