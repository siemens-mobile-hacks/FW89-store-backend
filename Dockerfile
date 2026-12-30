FROM dunglas/frankenphp:1-php8.5 AS runtime
WORKDIR /app
RUN install-php-extensions zip mbstring \
    && echo 'memory_limit=512M' > "$PHP_INI_DIR/conf.d/store.ini"
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-autoloader
COPY src/ src/
COPY licenses/ licenses/
COPY config/ config/
COPY bin/ bin/
COPY http/ http/
COPY Caddyfile /etc/frankenphp/Caddyfile
RUN composer dump-autoload --no-dev --classmap-authoritative
ENV HOME=/tmp XDG_CONFIG_HOME=/tmp/config XDG_DATA_HOME=/tmp/data
USER 65534:65534
ENTRYPOINT ["frankenphp"]
CMD ["run", "--config", "/etc/frankenphp/Caddyfile"]

FROM runtime AS cli
USER root
COPY website/ website/
COPY sources.json ./
USER 1000:1000
ENTRYPOINT ["php", "bin/console"]
CMD ["store:publish"]

FROM cli AS test
USER root
RUN apt-get update && apt-get install -y --no-install-recommends git && rm -r /var/lib/apt/lists/*
RUN composer install --prefer-dist --no-interaction
COPY tests/ tests/
COPY Caddyfile ./
USER 1000:1000
ENTRYPOINT ["composer"]
CMD ["test"]

FROM runtime AS web
