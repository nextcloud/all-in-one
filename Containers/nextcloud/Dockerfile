# syntax=docker/dockerfile:latest
FROM php:8.4-fpm-alpine3.25

ARG IGBINARY_VERSION=3.2.16
ARG IGBINARY_SHA256=941f1cf2ccbecdc1c221dbfae9213439d334be5d490a2f3da2be31e8a00b0cdb
ARG APCU_VERSION=5.1.28
ARG APCU_SHA256=0e60ba9d0fa4021c57a70c071f3d8f71de236275d084e560d5959fec4edd8c32
ARG MEMCACHED_VERSION=3.4.0
ARG MEMCACHED_SHA256=10b98a0fdc3ce9ab823db59e8935f068de87e374728871a1efacdadd8c7807d1
ARG REDIS_VERSION=6.3.0
ARG REDIS_SHA256=cb8f81df1a275599e4f8ddcfec7e1f65ed1953e6f5673649149fd680ebff4cad
ARG IMAGICK_VERSION=3.8.1
ARG IMAGICK_SHA256=b0e9279ddf6e75a8c6b4068e16daec0475427dbca7ce2e144e30a51a88aa5ddc
ARG IMAP_VERSION=1.0.3
ARG IMAP_SHA256=529383529b799f7cdefc7fadde028f9ac420bab7b4cb40bbc915ff11fceac18c
ARG SMBCLIENT_VERSION=1.1.2
ARG SMBCLIENT_SHA256=042465bdde187eb32d4233402f88368426d76c84ab1d076701b6592d6b5fa5d8

ENV PHP_MEMORY_LIMIT=512M
ENV PHP_UPLOAD_LIMIT=1G
ENV PHP_MAX_TIME=3600
# Sync this with max db connections and MaxRequestWorkers
# We don't actually expect so many children but don't want to limit it artificially because people will report issues otherwise.
# Also children will usually be terminated again after the process is done due to the ondemand setting
ENV PHP_MAX_CHILDREN=5000
ENV SOURCE_LOCATION=/usr/src/nextcloud
ENV REDIS_DB_INDEX=0

# AIO settings start # Do not remove or change this line!
ENV NEXTCLOUD_VERSION=35.0.4
# Required to stop hadolint from complaining about potentially sensitive data in an environment variable. 
# It might be a good idea to reconsider using and env var for this at one point,
# but the actual value here is just a dummy and not relevant, so we silence the warning for now.
# hadolint ignore=DL3064
ENV AIO_TOKEN=123456
ENV AIO_URL=localhost
# AIO settings end # Do not remove or change this line!

COPY --chmod=775 Containers/nextcloud/*.sh /
COPY --chmod=774 Containers/nextcloud/upgrade.exclude /upgrade.exclude
COPY Containers/nextcloud/config/*.php /
COPY Containers/nextcloud/dinit.d/ /etc/dinit.d/

# AIO cloning start # Do not remove or change this line!
COPY app /usr/src/nextcloud/apps/nextcloud-aio
COPY Containers/nextcloud/root.motd /root.motd
# AIO cloning end # Do not remove or change this line!

VOLUME /mnt/ncdata
VOLUME /var/www/html

# Custom: change id of www-data user as it needs to be the same like on old installations
SHELL ["/bin/ash", "-o", "pipefail", "-c"]
# hadolint ignore=SC2086,DL3003
RUN set -ex; \
# downloads a PHP extension source tarball, verifies its sha256 checksum and extracts it to /usr/src/php/ext/<name>
# usage: fetch_php_ext <name> <url> <sha256>
    fetch_php_ext() { \
        curl -fsSL --retry 5 -o "/tmp/$1.tar.gz" "$2"; \
        echo "$3  /tmp/$1.tar.gz" | sha256sum -c -; \
        mkdir -p "/usr/src/php/ext/$1"; \
        tar -xzf "/tmp/$1.tar.gz" --strip-components=1 -C "/usr/src/php/ext/$1"; \
        rm "/tmp/$1.tar.gz"; \
    }; \
    \
    apk upgrade --no-cache -a; \
    apk add --no-cache shadow; \
    deluser www-data; \
    addgroup -g 33 -S www-data; \
    adduser -u 33 -D -S -G www-data www-data; \
    \
# entrypoint.sh and cron.sh dependencies
    apk add --no-cache \
        rsync \
    ; \
# install the PHP extensions we need
# see https://docs.nextcloud.com/server/stable/admin_manual/installation/source_installation.html
    apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        autoconf \
        freetype-dev \
        gmp-dev \
        icu-dev \
        imagemagick-dev \
        imagemagick-svg \
        libevent-dev \
        libjpeg-turbo-dev \
        libmcrypt-dev \
        libmemcached-dev \
        libpng-dev \
        libwebp-dev \
        libxml2-dev \
        libzip-dev \
        lz4-dev \
        openldap-dev \
        pcre-dev \
        postgresql-dev \
        zstd-dev \
    ; \
    \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-configure ftp --with-ftp-ssl; \
    docker-php-ext-configure ldap; \
    docker-php-ext-install -j "$(nproc)" \
        bcmath \
        exif \
        gd \
        gmp \
        intl \
        ldap \
        opcache \
        pcntl \
        pdo_pgsql \
        sysvsem \
        zip \
    ; \
    \
# build PECL extensions from their GitHub release sources as pecl.php.net is not reliably reachable from CI
    fetch_php_ext igbinary "https://github.com/igbinary/igbinary/archive/refs/tags/$IGBINARY_VERSION.tar.gz" "$IGBINARY_SHA256"; \
    fetch_php_ext apcu "https://github.com/krakjoe/apcu/archive/refs/tags/v$APCU_VERSION.tar.gz" "$APCU_SHA256"; \
    fetch_php_ext memcached "https://github.com/php-memcached-dev/php-memcached/archive/refs/tags/v$MEMCACHED_VERSION.tar.gz" "$MEMCACHED_SHA256"; \
    fetch_php_ext redis "https://github.com/phpredis/phpredis/archive/refs/tags/$REDIS_VERSION.tar.gz" "$REDIS_SHA256"; \
    fetch_php_ext imagick "https://github.com/Imagick/imagick/archive/refs/tags/$IMAGICK_VERSION.tar.gz" "$IMAGICK_SHA256"; \
# the imagick version placeholder is only replaced when packaging for PECL
    grep -q '@PACKAGE_VERSION@' /usr/src/php/ext/imagick/php_imagick.h; \
    sed -i "s/@PACKAGE_VERSION@/$IMAGICK_VERSION/" /usr/src/php/ext/imagick/php_imagick.h; \
    \
# igbinary needs to be installed first as memcached and redis are built against it
    docker-php-ext-install -j "$(nproc)" \
        igbinary \
        apcu \
    ; \
    docker-php-ext-configure memcached --enable-memcached-igbinary; \
    docker-php-ext-configure redis --enable-redis-igbinary --enable-redis-zstd --enable-redis-lz4 --with-liblz4; \
    docker-php-ext-install -j "$(nproc)" \
        memcached \
        redis \
        imagick \
    ; \
    docker-php-source delete; \
    \
    runDeps="$( \
        scanelf --needed --nobanner --format '%n#p' --recursive /usr/local/lib/php/extensions \
            | tr ',' '\n' \
            | sort -u \
            | awk 'system("[ -e /usr/local/lib/" $1 " ]") == 0 { next } { print "so:" $1 }' \
    )"; \
    apk add --no-cache --virtual .nextcloud-phpext-rundeps $runDeps; \
    apk del .build-deps; \
    \
    { \
        echo 'apc.serializer=igbinary'; \
        echo 'session.serialize_handler=igbinary'; \
    } >> /usr/local/etc/php/conf.d/docker-php-ext-igbinary.ini; \
    \
# set recommended PHP.ini settings
# see https://docs.nextcloud.com/server/stable/admin_manual/installation/server_tuning.html#enable-php-opcache and below
    { \
        echo 'opcache.max_accelerated_files=20000'; \
        echo 'opcache.memory_consumption=256'; \
        echo 'opcache.interned_strings_buffer=64'; \
        echo 'opcache.save_comments=1'; \
        echo 'opcache.revalidate_freq=60'; \
# JIT temporarily disabled, see https://github.com/nextcloud/docker/issues/2576
# and https://github.com/nextcloud/all-in-one/discussions/8711
        echo 'opcache.jit=disable'; \
        echo 'opcache.jit_buffer_size=0'; \
    } > /usr/local/etc/php/conf.d/opcache-recommended.ini; \
    \
    { \
        echo 'apc.enable_cli=1'; \
        echo 'apc.shm_size=128M'; \
    } >> /usr/local/etc/php/conf.d/docker-php-ext-apcu.ini; \
    \
    { \
        echo 'memory_limit=${PHP_MEMORY_LIMIT}'; \
        echo 'upload_max_filesize=${PHP_UPLOAD_LIMIT}'; \
        echo 'post_max_size=${PHP_UPLOAD_LIMIT}'; \
        echo 'max_execution_time=${PHP_MAX_TIME}'; \
        echo 'max_input_time=-1'; \
        echo 'default_socket_timeout=${PHP_MAX_TIME}'; \
        echo 'output_buffering=0'; \
        echo 'realpath_cache_size=8M'; \
        echo 'realpath_cache_ttl=600'; \
    } > /usr/local/etc/php/conf.d/nextcloud.ini; \
    \
    { \
        echo 'session.save_handler = redis'; \
        echo 'session.save_path = "tcp://${REDIS_HOST}:${REDIS_PORT}?database=${REDIS_DB_INDEX}${REDIS_USER_AUTH}&auth[]=${REDIS_HOST_PASSWORD}&timeout=3.0&read_timeout=10.0"'; \
        echo 'redis.session.locking_enabled = 1'; \
        echo 'redis.session.lock_retries = -1'; \
        echo '; 10ms in microseconds - polling interval while waiting for a session lock'; \
        echo 'redis.session.lock_wait_time = 10000'; \
        echo '; prevents stale locks from crashed workers (seconds)'; \
        echo 'redis.session.lock_expire = 60'; \
        echo 'session.gc_maxlifetime = 86400'; \
    } > /usr/local/etc/php/conf.d/redis-session.ini; \
    \
    mkdir -p /var/www/data; \
    chown -R www-data:root /var/www; \
    chmod -R g=u /var/www; \
    \
# Download Nextcloud archive start # Do not remove or change this line!
    apk add --no-cache --virtual .fetch-deps \
        bzip2 \
        gnupg \
    ; \
    \
    curl -fsSL -o nextcloud.tar.bz2 \
        "https://github.com/nextcloud-releases/server/releases/download/v${NEXTCLOUD_VERSION}/nextcloud-${NEXTCLOUD_VERSION}.tar.bz2"; \
    curl -fsSL -o nextcloud.tar.bz2.asc \
        "https://download.nextcloud.com/server/releases/nextcloud-${NEXTCLOUD_VERSION}.tar.bz2.asc"; \
    export GNUPGHOME="$(mktemp -d)"; \
# gpg key from https://nextcloud.com/nextcloud.asc
    curl -fsSL https://nextcloud.com/nextcloud.asc | gpg --batch --import; \
    gpg --batch --status-fd 1 --verify nextcloud.tar.bz2.asc nextcloud.tar.bz2 \
        | grep -q '^\[GNUPG:\] VALIDSIG .* 28806A878AE423A28372792ED75899B9A724937A$'; \
    tar -xjf nextcloud.tar.bz2 -C /usr/src/; \
    gpgconf --kill all; \
    rm nextcloud.tar.bz2.asc nextcloud.tar.bz2; \
    mkdir -p /usr/src/nextcloud/data; \
    mkdir -p /usr/src/nextcloud/custom_apps; \
    chmod +x /usr/src/nextcloud/occ; \
    mkdir -p /usr/src/nextcloud/config; \
    apk del .fetch-deps; \
# Download Nextcloud archive end # Do not remove or change this line!
    mv /*.php /usr/src/nextcloud/config/; \
    \
# Template from https://github.com/nextcloud/docker/blob/master/.examples/dockerfiles/full/fpm-alpine/Dockerfile
    apk add --no-cache \
        ffmpeg \
        procps \
        samba-client \
        dinit \
#       libreoffice \
    ; \
    \
    apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        imap-dev \
        krb5-dev \
        openssl-dev \
        samba-dev \
        bzip2-dev \
        libpq-dev \
    ; \
    \
    docker-php-ext-install \
        bz2 \
        pgsql \
        ftp \
    ; \
# imap was removed from PHP core in 8.4, so it needs to be installed from its PECL sources from now on
    fetch_php_ext imap "https://github.com/php/pecl-mail-imap/archive/refs/tags/$IMAP_VERSION.tar.gz" "$IMAP_SHA256"; \
    fetch_php_ext smbclient "https://github.com/eduardok/libsmbclient-php/archive/refs/tags/$SMBCLIENT_VERSION.tar.gz" "$SMBCLIENT_SHA256"; \
    docker-php-ext-configure imap --with-kerberos --with-imap-ssl; \
    docker-php-ext-install -j "$(nproc)" \
        imap \
        smbclient \
    ; \
    docker-php-source delete; \
    \
    runDeps="$( \
        scanelf --needed --nobanner --format '%n#p' --recursive /usr/local/lib/php/extensions \
            | tr ',' '\n' \
            | sort -u \
            | awk 'system("[ -e /usr/local/lib/" $1 " ]") == 0 { next } { print "so:" $1 }' \
    )"; \
    apk add --no-cache --virtual .nextcloud-phpext-rundeps $runDeps; \
    apk del .build-deps; \
    \
    apk add --no-cache \
        bash \
        netcat-openbsd \
        openssl \
        gnupg \
        git \
        postgresql-client \
        tzdata \
        su-exec \
        grep \
        nodejs \
        bind-tools \
        imagemagick \
        imagemagick-svg \
        coreutils; \
    \
    grep -q '^pm = dynamic' /usr/local/etc/php-fpm.d/www.conf; \
    sed -i 's/^pm = dynamic/pm = ondemand/' /usr/local/etc/php-fpm.d/www.conf; \
    sed -i "s/^pm.max_children =.*/pm.max_children = \${PHP_MAX_CHILDREN}/" /usr/local/etc/php-fpm.d/www.conf; \
# php-fpm runs as www-data via dinit, so the user and group directives are ignored and only log notices
    grep -q '^user = www-data' /usr/local/etc/php-fpm.d/www.conf; \
    grep -q '^group = www-data' /usr/local/etc/php-fpm.d/www.conf; \
    sed -i 's/^\(user\|group\) = /;\1 = /' /usr/local/etc/php-fpm.d/www.conf; \
# With pm = ondemand, workers are killed after pm.process_idle_timeout seconds
# of inactivity.  The upstream default is 10 s, which is aggressive: after a
# brief quiet period (e.g. desktop-sync clients polling every few seconds), all
# workers are reaped and the next request burst must wait for fresh forks.  On
# a loaded host that spawn latency can push Apache past its FastCGI timeout and
# produce a 502.  300 s (5 min) keeps a warm pool through normal sync-client
# polling cycles while still reclaiming memory during genuinely idle periods.
    sed -i 's/^;*pm.process_idle_timeout\s*=.*/pm.process_idle_timeout = 300s/' /usr/local/etc/php-fpm.d/www.conf; \
# Set request_terminate_timeout so that PHP-FPM forcibly kills workers that
# exceed the wall-clock limit.  Without this (default = 0 = disabled) a worker
# stuck on a slow DB query, a stalled Redis connection, or a hung syscall is
# never reaped.  Over time these zombies fill up pm.max_children, leaving no
# free slots for legitimate requests and causing Apache to return 502 Bad
# Gateway upstream.
    sed -i "s|^;*request_terminate_timeout = .*|request_terminate_timeout = \${PHP_MAX_TIME}|" /usr/local/etc/php-fpm.d/www.conf; \
    sed -i 's|access.log = /proc/self/fd/2|access.log = /proc/self/fd/1|' /usr/local/etc/php-fpm.d/docker.conf; \
# Lets running requests finish on shutdown. Keep in sync with stop_grace_period in php/containers.json and stop-timeout in dinit.d/php-fpm
    if grep -rq '^process_control_timeout' /usr/local/etc/php-fpm.conf /usr/local/etc/php-fpm.d; then exit 1; fi; \
    sed -i '/^\[global\]/a process_control_timeout = 600s' /usr/local/etc/php-fpm.d/docker.conf; \
    grep -qx 'process_control_timeout = 600s' /usr/local/etc/php-fpm.d/docker.conf; \
    \
    echo "[ -n \"\$TERM\" ] && [ -f /root.motd ] && cat /root.motd" >> /root/.bashrc; \
    \
    chown www-data:root -R /usr/src && \
    chown -R root:root /usr/local/etc/php/conf.d /usr/local/etc/php-fpm.d && \
    find /usr/local/etc/php/conf.d /usr/local/etc/php-fpm.d -type d -exec chmod 755 {} + && \
    find /usr/local/etc/php/conf.d /usr/local/etc/php-fpm.d -type f -exec chmod 644 {} + && \
    chmod -R 777 /tmp; \
    chmod -R 777 /etc/openldap; \
    \
    mkdir -p /nc-updater; \
    chmod -R 777 /nc-updater

# hadolint ignore=DL3002
USER root:root
# The php-fpm base image sets STOPSIGNAL SIGQUIT, which dinit ignores, so the container would never stop gracefully
STOPSIGNAL SIGTERM
ENTRYPOINT ["/start.sh"]
CMD ["dinit", "--system", "--container", "php-fpm", "cron", "taskprocessing-worker", "run-exec-commands", "is-nextcloud-online"]

HEALTHCHECK CMD ["/healthcheck.sh"]
LABEL com.centurylinklabs.watchtower.enable="false" \
    wud.watch="false" \
    dockhand.update="false" \
    dev.dozzle.update="check" \
    org.opencontainers.image.title="Nextcloud for Nextcloud AIO" \
    org.opencontainers.image.description="Nextcloud server with all required PHP extensions for Nextcloud All-in-One" \
    org.opencontainers.image.url="https://github.com/nextcloud/all-in-one" \
    org.opencontainers.image.source="https://github.com/nextcloud/all-in-one" \
    org.opencontainers.image.vendor="Nextcloud" \
    org.opencontainers.image.documentation="https://github.com/nextcloud/all-in-one/blob/main/readme.md"
