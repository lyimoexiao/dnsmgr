# syntax=docker/dockerfile:1
ARG ALPINE_VERSION=3.24
FROM alpine:${ALPINE_VERSION}
LABEL org.opencontainers.image.source="https://github.com/lyimoexiao/dnsmgr"
# Setup document root
WORKDIR /app/www

# Install packages and remove default server definition
ARG SWOOLE_VERSION=6.2.6
# 应用源码归档地址；workflow 会传入当前提交 SHA 的归档，确保镜像包含当前分支/提交的代码
ARG APP_ARCHIVE_URL=https://github.com/lyimoexiao/dnsmgr/archive/refs/heads/main.zip
RUN set -eux; \
    apk add --no-cache \
      bash \
      curl \
      nginx \
      ca-certificates \
      php83 \
      php83-ctype \
      php83-curl \
      php83-dom \
      php83-fileinfo \
      php83-fpm \
      php83-ftp \
      php83-gd \
      php83-gettext \
      php83-intl \
      php83-iconv \
      php83-mbstring \
      php83-mysqli \
      php83-opcache \
      php83-openssl \
      php83-phar \
      php83-sodium \
      php83-session \
      php83-simplexml \
      php83-tokenizer \
      php83-xml \
      php83-xmlreader \
      php83-xmlwriter \
      php83-zip \
      php83-pdo \
      php83-pdo_mysql \
      php83-pdo_sqlite \
      php83-pecl-swoole \
      php83-pecl-ssh2 \
      supervisor \
      && ln -sf /usr/bin/php83 /usr/bin/php; \
    \
    apk add --no-cache --virtual .swoole-build-deps \
      php83-dev \
      php83-pear \
      autoconf \
      automake \
      make \
      gcc \
      g++ \
      libc-dev \
      linux-headers \
      pkgconf \
      re2c \
      binutils \
      openssl-dev \
      curl-dev \
      pcre2-dev; \
    \
    curl -fsSL \
        "https://pecl.php.net/get/swoole-${SWOOLE_VERSION}.tgz" \
        -o /tmp/swoole.tgz; \
    mkdir -p /usr/src/swoole; \
    tar -xzf /tmp/swoole.tgz \
        -C /usr/src/swoole \
        --strip-components=1; \
    \
    cd /usr/src/swoole; \
    phpize83; \
    ./configure \
        --with-php-config=/usr/bin/php-config83 \
        --enable-sockets \
        --enable-swoole-curl \
        --enable-cares \
        --enable-brotli \
        --enable-zstd; \
    make -j"$(getconf _NPROCESSORS_ONLN)"; \
    make install; \
    strip --strip-unneeded /usr/lib/php83/modules/swoole.so; \
    \
    cd /; \
    rm -rf /usr/src/swoole /tmp/swoole.tgz; \
    apk del .swoole-build-deps; \
    rm -rf /var/cache/apk/* /tmp/*

# Configure nginx - http
COPY config/nginx.conf /etc/nginx/nginx.conf

# Configure PHP-FPM
ENV PHP_INI_DIR /etc/php83
COPY config/fpm-pool.conf ${PHP_INI_DIR}/php-fpm.d/www.conf
COPY config/php.ini ${PHP_INI_DIR}/conf.d/custom.ini

# Configure supervisord
COPY config/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

# Add application
# APP_ARCHIVE_URL 包含提交 SHA，源码变化时会自然失效；无需再强制 CACHE_BUST
RUN mkdir -p /usr/src \
    && wget --no-cache "$APP_ARCHIVE_URL" -O /usr/src/www.zip \
    && unzip /usr/src/www.zip -d /usr/src/ \
    && mv /usr/src/dnsmgr-* /usr/src/www \
    && rm -f /usr/src/www.zip

# Install composer
RUN wget https://getcomposer.org/download/latest-stable/composer.phar -O /usr/local/bin/composer && chmod +x /usr/local/bin/composer

# Composer 下载缓存跨构建复用；源码/composer.lock 变化时仍会重新安装
RUN --mount=type=cache,target=/tmp/composer-cache \
    COMPOSER_CACHE_DIR=/tmp/composer-cache composer install -d /usr/src/www --no-interaction --no-dev --optimize-autoloader

RUN adduser -D -s /sbin/nologin -g www www && chown -R www:www /usr/src/www /var/lib/nginx /var/log/nginx

# crontab
RUN echo "* * * * * cd /app/www && /usr/bin/php83 think certtask" | crontab -u www -

COPY config/run_tasks.sh /app/run_tasks.sh
RUN chmod +x /app/run_tasks.sh

# copy entrypoint script
COPY entrypoint.sh /entrypoint.sh
ENTRYPOINT ["sh", "/entrypoint.sh"]

# Expose the port nginx is reachable on
EXPOSE 80

# Let supervisord start nginx & php-fpm
CMD /usr/sbin/crond && /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf

# Configure a healthcheck to validate that everything is up&running
HEALTHCHECK --timeout=10s CMD curl --silent --fail http://127.0.0.1/fpm-ping || exit 1
