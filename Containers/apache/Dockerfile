# syntax=docker/dockerfile:latest
FROM caddy:2.11-alpine AS caddy

# From https://github.com/docker-library/httpd/blob/master/2.4/alpine/Dockerfile
FROM httpd:2.4-alpine3.24

COPY --from=caddy /usr/bin/caddy /usr/bin/caddy

COPY --chown=33:33 Caddyfile /Caddyfile
COPY --chmod=664 nextcloud.conf /usr/local/apache2/conf/nextcloud.conf
COPY dinit.d/ /etc/dinit.d/
COPY --chmod=775 start.sh /start.sh
COPY --chmod=775 healthcheck.sh /healthcheck.sh

VOLUME /mnt/data

SHELL ["/bin/ash", "-o", "pipefail", "-c"]
RUN set -ex; \
    apk upgrade --no-cache -a; \
    apk add --no-cache shadow; \
    groupmod -g 33 www-data; \
    usermod -u 33 -g 33 www-data; \
    apk del --no-cache shadow; \
    \
    mkdir -p /mnt/data; \
    chown -R www-data:www-data /mnt/data; \
    chown -R 777 /tmp; \
    \
    apk add --no-cache \
        bash \
        dinit \
        tzdata \
        ca-certificates \
        bind-tools \
        netcat-openbsd; \
    \
    sed -i \
            -e '/^Listen /d' \
            -e 's/^#\(LoadModule .*mod_rewrite.so\)/\1/' \
            -e 's/^#\(LoadModule .*mod_headers.so\)/\1/' \
            -e 's/^#\(LoadModule .*mod_proxy.so\)/\1/' \
            -e 's/^#\(LoadModule .*mod_proxy_fcgi.so\)/\1/' \
            -e 's/^#\(LoadModule .*mod_setenvif.so\)/\1/' \
            -e 's/^#\(LoadModule .*mod_env.so\)/\1/' \
            -e 's/^#\(LoadModule .*mod_mime.so\)/\1/' \
            -e 's/^#\(LoadModule .*mod_dir.so\)/\1/' \
            -e 's/^#\(LoadModule .*mod_authz_core.so\)/\1/' \
            -e 's/^#\(LoadModule .*mod_alias.so\)/\1/' \
            -e 's/^#\(LoadModule .*mod_mpm_event.so\)/\1/' \
            -e 's/^#\(LoadModule .*mod_reqtimeout.so\)/\1/' \
            -e 's/\(LoadModule .*mod_mpm_worker.so\)/#\1/' \
            -e 's/\(LoadModule .*mod_mpm_prefork.so\)/#\1/' \
            -e 's/\(ScriptAlias \)/#\1/' \
        /usr/local/apache2/conf/httpd.conf; \
    echo "Include conf/nextcloud.conf" | tee -a /usr/local/apache2/conf/httpd.conf; \
    echo "ServerName localhost" | tee -a /usr/local/apache2/conf/httpd.conf; \
# Sync this with max db connections and pm.max_children
# We don't actually expect so many workers but don't want to limit it artificially because people will report issues otherwise.
    sed -i '/<IfModule mpm_event_module>/,/<\/IfModule>/ s|^\([[:space:]]*\)MaxRequestWorkers[[:space:]].*|\1MaxRequestWorkers 5000|' /usr/local/apache2/conf/extra/httpd-mpm.conf; \
    sed -n '/<IfModule mpm_event_module>/,/<\/IfModule>/p' /usr/local/apache2/conf/extra/httpd-mpm.conf | grep -Eq '^[[:space:]]+MaxRequestWorkers 5000$'; \
# ServerLimit needs to be set to MaxRequestWorkers divided by ThreadsPerChild which is set to 25 by default
    sed -i '/<IfModule mpm_event_module>/a\ \ \ \ ServerLimit 200' /usr/local/apache2/conf/extra/httpd-mpm.conf; \
    grep -qx '    ServerLimit 200' /usr/local/apache2/conf/extra/httpd-mpm.conf; \
# Pin ThreadsPerChild so the value is deterministic regardless of the httpd base-image
# defaults; 25 threads per process balances concurrency against per-process memory use.
    sed -i '/<IfModule mpm_event_module>/,/<\/IfModule>/ s|^\([[:space:]]*\)ThreadsPerChild[[:space:]].*|\1ThreadsPerChild 25|' /usr/local/apache2/conf/extra/httpd-mpm.conf; \
    sed -n '/<IfModule mpm_event_module>/,/<\/IfModule>/p' /usr/local/apache2/conf/extra/httpd-mpm.conf | grep -Eq '^[[:space:]]+ThreadsPerChild 25$'; \
# Start two server processes on boot to absorb the first requests without spawning
# new processes on the critical path, while avoiding unnecessary memory overhead.
    sed -i '/<IfModule mpm_event_module>/,/<\/IfModule>/ s|^\([[:space:]]*\)StartServers[[:space:]].*|\1StartServers 2|' /usr/local/apache2/conf/extra/httpd-mpm.conf; \
    sed -n '/<IfModule mpm_event_module>/,/<\/IfModule>/p' /usr/local/apache2/conf/extra/httpd-mpm.conf | grep -Eq '^[[:space:]]+StartServers 2$'; \
# Keep at least 25 idle threads (one full process worth) so traffic bursts can be
# absorbed immediately without triggering new process creation.
    sed -i '/<IfModule mpm_event_module>/,/<\/IfModule>/ s|^\([[:space:]]*\)MinSpareThreads[[:space:]].*|\1MinSpareThreads 25|' /usr/local/apache2/conf/extra/httpd-mpm.conf; \
    sed -n '/<IfModule mpm_event_module>/,/<\/IfModule>/p' /usr/local/apache2/conf/extra/httpd-mpm.conf | grep -Eq '^[[:space:]]+MinSpareThreads 25$'; \
# Retire idle threads above 50 to reclaim memory during quiet periods. 50 is the
# minimum valid value (MinSpareThreads + ThreadsPerChild = 25 + 25) and is enough
# to absorb typical bursts without respawning a new process.
    sed -i '/<IfModule mpm_event_module>/,/<\/IfModule>/ s|^\([[:space:]]*\)MaxSpareThreads[[:space:]].*|\1MaxSpareThreads 50|' /usr/local/apache2/conf/extra/httpd-mpm.conf; \
    sed -n '/<IfModule mpm_event_module>/,/<\/IfModule>/p' /usr/local/apache2/conf/extra/httpd-mpm.conf | grep -Eq '^[[:space:]]+MaxSpareThreads 50$'; \
    \
    rm -rf /usr/local/apache2/conf/original /var/www; \
    mkdir -p /var/www; \
    chown -R www-data:www-data /var/www; \
    \
    chown -R www-data:www-data /usr/local/apache2; \
    chmod +r -R /usr/local/apache2; \
    mkdir -p /usr/local/apache2/logs; \
    chmod 777 -R /home/www-data; \
    chmod 777 -R /usr/local/apache2/logs; \
    chmod 777 /run; \
    rm -rf /usr/local/apache2/cgi-bin/

USER www-data:www-data

STOPSIGNAL SIGTERM

ENTRYPOINT ["/start.sh"]
CMD ["dinit", "--system", "--container", "apache", "caddy"]

ENV AIO_LOG_LEVEL=warn

HEALTHCHECK CMD ["/healthcheck.sh"]
LABEL com.centurylinklabs.watchtower.enable="false" \
    wud.watch="false" \
    dockhand.update="false" \
    org.opencontainers.image.title="Apache and Caddy for Nextcloud AIO" \
    org.opencontainers.image.description="Apache HTTP server with Caddy for Nextcloud All-in-One" \
    org.opencontainers.image.url="https://github.com/nextcloud/all-in-one" \
    org.opencontainers.image.source="https://github.com/nextcloud/all-in-one" \
    org.opencontainers.image.vendor="Nextcloud" \
    org.opencontainers.image.documentation="https://github.com/nextcloud/all-in-one/blob/main/readme.md"
