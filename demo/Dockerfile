FROM php:8.3-cli

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip ca-certificates libpq-dev \
    && docker-php-ext-install pdo_mysql pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY . /workspace/erd4dev
WORKDIR /app

# Build a real Laravel host application so package routes, Livewire requests,
# persistence and Blueprint output are exercised in their normal environment.
RUN composer create-project laravel/laravel . '^12.0' --prefer-dist --no-dev --no-interaction \
    && composer config repositories.erd4dev '{"type":"path","url":"/workspace/erd4dev","options":{"symlink":true,"versions":{"makermind/erd4dev":"dev-develop"}}}' \
    && composer config minimum-stability dev \
    && composer config prefer-stable true \
    && composer require makermind/erd4dev:dev-develop getartisanflow/wireflow:0.2.4-alpha --update-no-dev --no-interaction \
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
