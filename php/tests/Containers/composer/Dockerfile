FROM docker.io/library/composer:2@sha256:d301f89c4b4af25be5c735b80cac42e3caaa06c638006b10fa81ab39c4d92646

ARG APCU_VERSION=5.2.0
ARG APCU_SHA256=e01d1d9398dfd3e156b8bde36da054711734ab8ee04e1bac9bdb84bf153c3a5c

SHELL ["/bin/ash", "-o", "pipefail", "-c"]
RUN curl -fsSL --retry 5 -o /tmp/apcu.tar.gz "https://github.com/krakjoe/apcu/archive/refs/tags/v$APCU_VERSION.tar.gz" \
 && echo "$APCU_SHA256  /tmp/apcu.tar.gz" | sha256sum -c - \
 && mkdir -p /usr/src/php/ext/apcu \
 && tar -xzf /tmp/apcu.tar.gz --strip-components=1 -C /usr/src/php/ext/apcu \
 && rm /tmp/apcu.tar.gz \
 && docker-php-ext-install apcu
