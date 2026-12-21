#!/bin/sh
set -eu
apk add --no-cache bash composer curl openssl unzip zip \
    php85-ctype php85-dom php85-exif php85-fileinfo php85-gd php85-intl \
    php85-mysqli php85-pdo_sqlite php85-pecl-pcov php85-session php85-simplexml \
    php85-sodium php85-sqlite3 php85-tokenizer php85-xml php85-xmlreader php85-xmlwriter
printf 'memory_limit=384M\npcov.enabled=0\n' > /etc/php85/conf.d/99-cloudprint.ini
