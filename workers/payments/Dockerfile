FROM phpswoole/swoole:5.1-php8.3-alpine

RUN set -eux; \
    if ! php -m | grep -Eiq '^redis$'; then \
      apk add --no-cache $PHPIZE_DEPS curl-dev; \
      pecl install -o -f redis; \
      docker-php-ext-enable redis; \
      apk del $PHPIZE_DEPS; \
    fi

WORKDIR /app
COPY . /app
CMD ["php", "/app/payments.php"]
