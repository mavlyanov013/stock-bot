#!/bin/sh
# Container entrypoint: migrate, sync the stock list, then watch prices forever.
#
# Railway's private network (postgres.railway.internal) may not resolve for the
# first seconds after the container starts, so migrate is retried before giving up.

DB_RETRIES="${DB_RETRIES:-20}"
DB_RETRY_DELAY="${DB_RETRY_DELAY:-3}"

echo START

# Show which database host is used and which variables set it (no passwords).
php artisan db:where || true

attempt=1
until php artisan migrate --force; do
    if [ "$attempt" -ge "$DB_RETRIES" ]; then
        echo "Database still not reachable after $attempt attempts, giving up."
        exit 1
    fi

    echo "Database not ready (attempt $attempt/$DB_RETRIES), retrying in ${DB_RETRY_DELAY}s..."
    attempt=$((attempt + 1))
    sleep "$DB_RETRY_DELAY"
done

echo MIGRATED

# If uzse.uz is down right now, keep going with the stocks already in the database.
if php artisan stocks:sync; then
    echo SYNCED
else
    echo "stocks:sync failed, continuing with the stocks already in the database."
fi

exec php artisan stocks:check --loop
