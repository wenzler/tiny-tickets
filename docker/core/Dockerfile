# syntax=docker/dockerfile:1.7
#
# Tiny Tickets optional core image. The default install remains dependency-free
# PHP/JSON/SQLite without Docker; this image packages the same application for
# container deployments. Pin/refresh the base image digest in CI/production:
#   docker buildx build --build-arg PHP_IMAGE=php:8.3-apache-bookworm@sha256:<digest> ...
ARG PHP_IMAGE=php:8.3-apache-bookworm@sha256:3ffa42fa962c85f68e8d2f9f9cef71cd17f899ccd19262b54ac034141f9ecb74

FROM ${PHP_IMAGE} AS base

LABEL org.opencontainers.image.title="Tiny Tickets core" \
      org.opencontainers.image.description="Dependency-free ITSM platform (PHP 8.3, Apache, JSON/SQLite/PostgreSQL tenant volumes)" \
      org.opencontainers.image.source="https://github.com/wenzler/tiny-tickets" \
      org.opencontainers.image.licenses="GPL-3.0-only" \
      org.opencontainers.image.version="local"

ENV TINY_TICKETS_DATA_DIR=/var/lib/tiny-tickets \
    TINY_TICKETS_COLD_ARCHIVE_DIR=/var/lib/tiny-tickets/cold-archive \
    APACHE_DOCUMENT_ROOT=/var/www/html/public

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libsqlite3-dev libpq5 libsqlite3-0 \
    && docker-php-ext-install pdo_pgsql pdo_sqlite \
    && apt-get purge -y libpq-dev libsqlite3-dev \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite headers \
    && printf 'ServerName localhost\n' > /etc/apache2/conf-available/tiny-tickets.conf \
    && a2enconf tiny-tickets \
    && sed -ri -e 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!/var/www/html/public!g' /etc/apache2/apache2.conf \
    && sed -ri -e 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf \
    && mkdir -p /var/lib/tiny-tickets/cold-archive \
    && chown -R www-data:www-data /var/lib/tiny-tickets

WORKDIR /var/www/html
COPY --chown=root:root . /var/www/html
RUN chmod -R u=rwX,go=rX /var/www/html && chmod -R a-w /var/www/html

VOLUME ["/var/lib/tiny-tickets"]

# Web target: Apache serves public/ with .htaccess rewrite/headers support and
# drops worker processes to www-data. Healthcheck uses the PHP CLI so no extra
# curl/wget binary is required in the runtime image.
FROM base AS web
EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD php -r "exit(@file_get_contents('http://127.0.0.1/api/health') === false ? 1 : 0);"
CMD ["apache2-foreground"]

# Worker target: long-running durable job/outbox worker as non-root www-data.
FROM base AS worker
USER www-data
ENTRYPOINT ["php"]
CMD ["bin/job-worker"]

# CLI target: install, migrations and maintenance commands as non-root www-data.
# Example: docker run --rm -v tt-data:/var/lib/tiny-tickets tiny-tickets-core:cli bin/install --help
FROM base AS cli
USER www-data
ENTRYPOINT ["php"]
CMD ["bin/install", "--help"]
