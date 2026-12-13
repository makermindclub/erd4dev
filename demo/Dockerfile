FROM php:8.3-cli-trixie

# Both architectures use ODBC 18 and a PHP 8.3-compatible PDO extension.
RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip curl ca-certificates libpq-dev unixodbc-dev libgssapi-krb5-2 \
    && curl -fsSL https://packages.microsoft.com/config/debian/13/packages-microsoft-prod.deb -o /tmp/microsoft-prod.deb \
    && dpkg -i /tmp/microsoft-prod.deb \
    && apt-get update \
    && ACCEPT_EULA=Y apt-get install -y --no-install-recommends msodbcsql18=18.7.1.1-1 \
    && docker-php-ext-install pdo_mysql pdo_pgsql \
    && pecl install pdo_sqlsrv-5.13.3 \
    && docker-php-ext-enable pdo_sqlsrv \
    && mkdir -p /usr/local/share/erd4dev \
    && curl -fsSL https://truststore.pki.rds.amazonaws.com/global/global-bundle.pem -o /usr/local/share/erd4dev/rds-global-bundle.pem \
    && openssl crl2pkcs7 -nocrl -certfile /usr/local/share/erd4dev/rds-global-bundle.pem -out /dev/null \
    && rm -rf /var/lib/apt/lists/* /tmp/pear /tmp/microsoft-prod.deb

ARG TARGETARCH
COPY demo/install-oracle-client.sh /tmp/install-oracle-client.sh
RUN sh /tmp/install-oracle-client.sh "${TARGETARCH}"

RUN printf 'upload_max_filesize=50M\npost_max_size=56M\n' > /usr/local/etc/php/conf.d/erd-uploads.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY . /workspace/erd4dev
WORKDIR /app

# Build a real Laravel host application so package routes, Livewire requests,
# persistence and Blueprint output are exercised in their normal environment.
RUN composer create-project laravel/laravel . '^12.0' --prefer-dist --no-dev --no-interaction \
    && composer config repositories.erd4dev '{"type":"path","url":"/workspace/erd4dev","options":{"symlink":true,"versions":{"makermind/erd4dev":"dev-develop"}}}' \
    && composer config minimum-stability dev \
    && composer config prefer-stable true \
    && composer require makermind/erd4dev:dev-develop getartisanflow/wireflow:0.2.4-alpha 'yajra/laravel-oci8:^12.11.3' --update-no-dev --no-interaction \
    && php artisan vendor:publish --tag=erd-migrations --force \
    && rm -f .env

# Keep demo-only navigation in the demo Laravel host. The Composer package
# itself reserves only /erd and must not change a consuming application's root.
COPY demo/routes/web.php /app/routes/web.php

ENV ERD_AD_HOC_IMPORT=true APP_ENV=local APP_DEBUG=false DB_CONNECTION=sqlite \
    DB_DATABASE=/var/lib/erd4dev/database.sqlite SESSION_DRIVER=file \
    CACHE_STORE=file QUEUE_CONNECTION=sync LOG_CHANNEL=stderr

COPY demo/entrypoint.sh /usr/local/bin/erd4dev-demo
RUN chmod +x /usr/local/bin/erd4dev-demo

EXPOSE 8000
VOLUME ["/var/lib/erd4dev", "/app/blueprints"]
ENTRYPOINT ["erd4dev-demo"]
