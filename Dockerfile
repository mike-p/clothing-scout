FROM php:8.3-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libsqlite3-dev \
    && docker-php-ext-install pdo_sqlite \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY . /app
COPY docker/entrypoint.sh /usr/local/bin/scout-entrypoint
RUN chmod +x /usr/local/bin/scout-entrypoint

EXPOSE 8080
ENTRYPOINT ["scout-entrypoint"]
CMD ["php", "-S", "0.0.0.0:8080", "router.php"]
