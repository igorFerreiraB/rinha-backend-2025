FROM phpswoole/swoole:5.1-php8.3-alpine

RUN set -eux; \
    { \
      echo "opcache.enable=1"; \
      echo "opcache.validate_timestamps=0"; \
      echo "opcache.jit=0"; \
    } > /usr/local/etc/php/conf.d/opcache.ini; \
    if ! php -m | grep -Eiq '^redis$'; then \
      apk add --no-cache $PHPIZE_DEPS curl-dev; \
      pecl install -o -f redis; \
      docker-php-ext-enable redis; \
      apk del $PHPIZE_DEPS; \
    fi

WORKDIR /app
COPY . /app

EXPOSE 9501
CMD ["php", "/app/server.php"]
