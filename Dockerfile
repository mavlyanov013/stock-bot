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

# Send Laravel's logs to the container output, so they show up in the
# Railway/Render logs instead of a file inside the container.
# A LOG_CHANNEL variable set on the platform still takes precedence.
ENV LOG_CHANNEL=stderr

COPY . .

RUN composer install --no-dev --optimize-autoloader
RUN npm install
RUN npm run build

CMD ["sh", "/app/docker/start.sh"]
