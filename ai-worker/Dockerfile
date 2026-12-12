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

# Build a pinned CPU-only whisper.cpp executable separately from the runtime.
FROM base AS whisper-build
RUN apt-get update \
    && apt-get install -y --no-install-recommends build-essential cmake git ca-certificates curl \
    && rm -rf /var/lib/apt/lists/*
RUN mkdir -p /src/whisper /opt/whisper \
    && curl --fail --silent --show-error --location --retry 3 \
       https://codeload.github.com/ggml-org/whisper.cpp/tar.gz/96ec4d9823e9d0211944172da35f9f29134af990 \
       | tar -xz --strip-components=1 -C /src/whisper \
    && cmake -S /src/whisper -B /src/whisper/build \
       -DCMAKE_BUILD_TYPE=Release -DBUILD_SHARED_LIBS=OFF \
       -DGGML_NATIVE=OFF -DGGML_AVX2=OFF -DGGML_FMA=OFF -DGGML_F16C=OFF \
       -DGGML_OPENMP=OFF -DWHISPER_BUILD_TESTS=OFF -DWHISPER_BUILD_SERVER=OFF \
       -DWHISPER_BUILD_EXAMPLES=ON \
    && cmake --build /src/whisper/build --target whisper-cli --parallel 2 \
    && install -m 755 /src/whisper/build/bin/whisper-cli /opt/whisper/whisper-cli \
    && cp /src/whisper/LICENSE /opt/whisper/LICENSE.whisper.cpp
# Model is pinned to a verified repository revision and SHA-256.
RUN curl --fail --silent --show-error --location --retry 3 \
       https://huggingface.co/ggerganov/whisper.cpp/resolve/fb5ed9369c26eaf08392504d8446da431e0fffb9/ggml-tiny.bin \
       -o /opt/whisper/ggml-tiny.bin \
    && echo 'be07e048e1e599ad46341c8d2a135645097a538221678b7acdd1b1919c6e1b21  /opt/whisper/ggml-tiny.bin' | sha256sum -c - \
    && chmod 644 /opt/whisper/ggml-tiny.bin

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
# Free Plan audio processing stays inside this Fargate worker.
RUN apt-get update \
    && apt-get install -y --no-install-recommends ffmpeg libstdc++6 libgomp1 \
    && rm -rf /var/lib/apt/lists/*
COPY --from=whisper-build /opt/whisper/ /opt/whisper/
COPY ai-worker/WhisperTranscriber.php /var/www/worker/WhisperTranscriber.php
ENV AUDIO_TRANSCRIPTION_DRIVER=whisper
RUN test -x /opt/whisper/whisper-cli && test -s /opt/whisper/ggml-tiny.bin \
    && /opt/whisper/whisper-cli --help >/dev/null 2>&1

USER www-data

CMD ["php", "entrypoint.php"]
