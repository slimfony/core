FROM dunglas/frankenphp:1.14.2-php8.6-trixie
# APCu 5.2.0 is the first release for PHP 8.6; the image has no PECL, so it is built from the release archive (checksum pinned)
RUN set -eux; \
    apt-get update; apt-get install -y --no-install-recommends $PHPIZE_DEPS; \
    curl -fsSL https://github.com/krakjoe/apcu/archive/refs/tags/v5.2.0.tar.gz -o /tmp/apcu.tgz; \
    echo "e01d1d9398dfd3e156b8bde36da054711734ab8ee04e1bac9bdb84bf153c3a5c  /tmp/apcu.tgz" | sha256sum -c -; \
    tar -xzf /tmp/apcu.tgz -C /tmp; cd /tmp/apcu-5.2.0; phpize && ./configure --enable-apcu && make -j"$(nproc)" && make install; \
    docker-php-ext-enable apcu; \
    apt-get purge -y --auto-remove $PHPIZE_DEPS; rm -rf /tmp/apcu* /var/lib/apt/lists/*
