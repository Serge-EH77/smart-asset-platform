# ==========================================
# Stage 1: Common PHP base
# ==========================================

FROM php:8.3-cli AS base

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*


# ==========================================
# Stage 2: Install worker dependencies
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

COPY ai-worker/composer.json \
     ai-worker/composer.lock ./

RUN composer install \
    --no-dev \
    --prefer-dist \
    --no-interaction \
    --optimize-autoloader


# ==========================================
# Stage 3: Production runtime
# ==========================================

FROM base AS runtime

WORKDIR /var/www/worker

# Copy worker source code
COPY --chown=www-data:www-data \
    ai-worker/*.php /var/www/worker/

# Copy shared application code
COPY --chown=www-data:www-data \
    shared/ /var/www/shared/

# Copy Composer dependencies
COPY --from=dependencies \
    --chown=www-data:www-data \
    /app/vendor/ /var/www/vendor/

# Prepare local storage
RUN mkdir -p /var/www/uploads \
    && chown www-data:www-data /var/www/uploads

# Run as an unprivileged user
USER www-data

CMD ["php", "entrypoint.php"]
