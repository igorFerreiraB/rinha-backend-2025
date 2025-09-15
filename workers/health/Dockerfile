FROM phpswoole/swoole:5.1-php8.3-alpine

# Garantir extensões necessárias (instala só se faltar)
RUN set -eux; \
    if ! php -m | grep -Eiq '^curl$'; then \
      apk add --no-cache curl-dev; \
      docker-php-ext-install -j"$(nproc)" curl; \
    fi; \
    if ! php -m | grep -Eiq '^redis$'; then \
      apk add --no-cache $PHPIZE_DEPS; \
      pecl install -o -f redis; \
      docker-php-ext-enable redis; \
      apk del $PHPIZE_DEPS; \
    fi

WORKDIR /app
COPY . /app
CMD ["php", "/app/health.php"]
