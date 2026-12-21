FROM alpine:3.25
COPY dev/install-tools.sh /opt/install-tools.sh
RUN sh /opt/install-tools.sh
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/workspace/.local/composer-cache
WORKDIR /workspace
