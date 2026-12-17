# syntax=docker/dockerfile:latest
FROM nats:2.15-scratch AS nats
FROM eturnal/eturnal:1.12-alpine AS eturnal
FROM strukturag/nextcloud-spreed-signaling:2.2 AS signaling
FROM alpine:3.25 AS janus

ARG JANUS_VERSION=v1.4.5
ARG JANUS_COMMIT=adaf80b18c8db4f122b92bec62dc4504d4b54285
WORKDIR /src
RUN set -ex; \
    apk upgrade --no-cache -a; \
    apk add --no-cache \
        git \
        autoconf \
        automake \
        build-base \
        pkgconf \
        libtool \
        glib-dev \
        zlib-dev \
        openssl-dev \
        jansson-dev \
        libnice-dev \
        libconfig-dev \
        libsrtp-dev \
        libusrsctp-dev \
        libwebsockets-dev; \
    git clone https://github.com/meetecho/janus-gateway --depth=1 --single-branch --branch "$JANUS_VERSION" /src; \
    [ "$(git -C /src rev-parse HEAD)" = "$JANUS_COMMIT" ]; \
    /src/autogen.sh; \
    CFLAGS="-O2 -fstack-clash-protection" /src/configure --disable-all-plugins --enable-plugin-videoroom --disable-all-transports --enable-websockets --disable-all-handlers --disable-all-loggers --disable-turn-rest-api; \
    make -j"$(nproc)"; \
    make install-strip; \
    make configs; \
    # Only the signaling server in this container needs the Janus API, so do not expose it to other containers
    sed -i 's|^[[:space:]]*#ws_ip = .*|\tws_ip = "127.0.0.1"|' /usr/local/etc/janus/janus.transport.websockets.jcfg; \
    grep -q '^[[:space:]]*ws_ip = "127.0.0.1"' /usr/local/etc/janus/janus.transport.websockets.jcfg; \
    sed -i '/^room-1234:/,/^}/d' /usr/local/etc/janus/janus.plugin.videoroom.jcfg

FROM alpine:3.25
ENV ETURNAL_ETC_DIR="/conf"
ENV SKIP_CERT_VERIFY=false \
    AIO_LOG_LEVEL=warn
COPY --from=janus     --chmod=777 --chown=1000:1000 /usr/local/bin/janus /usr/local/bin/janus
COPY --from=janus     --chmod=777 --chown=1000:1000 /usr/local/lib/janus/plugins/libjanus_videoroom.so* /usr/local/lib/janus/plugins/
COPY --from=janus     --chmod=777 --chown=1000:1000 /usr/local/lib/janus/transports/libjanus_websockets.so* /usr/local/lib/janus/transports/
COPY --from=janus     --chmod=777 --chown=1000:1000 /usr/local/etc/janus/janus.jcfg /usr/local/etc/janus/janus.plugin.videoroom.jcfg /usr/local/etc/janus/janus.transport.websockets.jcfg /usr/local/etc/janus/

COPY --from=eturnal   --chmod=777 --chown=1000:1000 /opt/eturnal                        /opt/eturnal
COPY --from=nats      --chmod=777 --chown=1000:1000 /nats-server                        /usr/local/bin/nats-server
COPY --from=signaling --chmod=777 --chown=1000:1000 /usr/bin/nextcloud-spreed-signaling /usr/local/bin/nextcloud-spreed-signaling

COPY --chmod=775 start.sh /start.sh
COPY --chmod=775 healthcheck.sh /healthcheck.sh
COPY dinit.d/ /etc/dinit.d/

SHELL ["/bin/ash", "-o", "pipefail", "-c"]
RUN set -ex; \
    apk upgrade --no-cache -a; \
    apk add --no-cache \
        ca-certificates \
        tzdata \
        bash \
        openssl \
        dinit \
        bind-tools \
        netcat-openbsd \
        \
        glib \
        zlib \
        libssl3 \
        libcrypto3 \
        jansson \
        libnice \
        libconfig \
        libsrtp \
        libusrsctp \
        libwebsockets \
        \
        shadow \
        grep \
        util-linux-misc; \
    # Fail the build if Janus links against a library that is not installed above
    if for lib in /usr/local/bin/janus /usr/local/lib/janus/*/*.so; do ldd "$lib" 2>&1 || true; done | grep "Error loading shared library"; then exit 1; fi; \
    useradd --system -u 1000 eturnal; \
    apk del --no-cache \
        shadow; \
    \
    touch \
        /etc/nats.conf \
        /etc/eturnal.yml; \
# write_deadline: "10s" — without a write deadline, a lagging subscriber can stall the broker indefinitely, blocking all other signaling messages.
# max_payload: 8MB — the default is 1 MB; signaling payloads in large meetings (many participants, ICE candidates) can exceed this, causing dropped messages.
    printf 'listen: 127.0.0.1:4222\nwrite_deadline: "10s"\nmax_payload: 8MB\n' | tee /etc/nats.conf; \
    mkdir -p \
        /var/tmp \
        /conf \
        /var/lib/turn \
        /usr/local/lib/janus/loggers; \
    chown eturnal:eturnal -R \
        /etc/nats.conf; \
    chmod 777 -R \
        /tmp \
        /conf; \
    chmod 777 /run; \
    ln -s /opt/eturnal/bin/stun /usr/local/bin/stun; \
    ln -s /opt/eturnal/bin/eturnalctl /usr/local/bin/eturnalctl

USER eturnal:eturnal
ENTRYPOINT ["/start.sh"]
CMD ["dinit", "--system", "--container", "nats-server", "eturnal", "janus", "signaling"]

HEALTHCHECK CMD ["/healthcheck.sh"]
LABEL com.centurylinklabs.watchtower.enable="false" \
    wud.watch="false" \
    dockhand.update="false" \
    dev.dozzle.update="check" \
    org.opencontainers.image.title="Talk for Nextcloud AIO" \
    org.opencontainers.image.description="Nextcloud Talk with NATS, Janus, eturnal, and signaling server for Nextcloud All-in-One" \
    org.opencontainers.image.url="https://github.com/nextcloud/all-in-one" \
    org.opencontainers.image.source="https://github.com/nextcloud/all-in-one" \
    org.opencontainers.image.vendor="Nextcloud" \
    org.opencontainers.image.documentation="https://github.com/nextcloud/all-in-one/blob/main/readme.md"
