FROM php:8.4-cli

RUN apt-get update && apt-get install -y \
    git \
    unzip \
    curl \
    libzip-dev \
    zip \
    npm \
    libpq-dev \
    && docker-php-ext-install zip pdo_pgsql pgsql

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY . .

RUN composer install --no-dev --optimize-autoloader
RUN npm install
RUN npm run build

CMD ["sh","-c","echo START && php artisan migrate --force && echo MIGRATED && php artisan stocks:sync && echo SYNCED && php artisan stocks:check --loop"]
