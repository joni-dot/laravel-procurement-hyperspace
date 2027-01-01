#!/usr/bin/env bash
# Runs one QA tester's own copy of the app (started by bin/agents/qa-app). Like the browser tests' copy
# (tests/Browser/serve.sh), it fills its database with the browser test data, but the database is
# qa_<name> and emails go to Mailpit, so the tester can follow invitation and password links.
set -euo pipefail

cd "$(dirname "$0")/../.."

if ! [[ "${QA_NAME:-}" =~ ^[a-z0-9]{1,20}$ ]]; then
    echo 'QA_NAME must be 1-20 lowercase letters and digits.' >&2
    exit 2
fi

# bin/agents/qa-app's app_env repeats these for artisan commands; keep the two lists equal.
export APP_ENV=testing
export APP_DEBUG=false
export APP_URL=http://localhost:8001
export BCRYPT_ROUNDS=4
export CACHE_STORE=array
export DB_DATABASE="qa_${QA_NAME}"
export DB_URL=
export LARAVEL_STORAGE_PATH=/tmp/hyperspace-qa/storage
export MAIL_MAILER=smtp
# Mailpit has no TLS; outside local the app insists on it (config/mail.php).
export MAIL_REQUIRE_TLS=false
export PHP_CLI_SERVER_WORKERS=4
export QUEUE_CONNECTION=sync
export SESSION_DRIVER=file

rm -rf "$LARAVEL_STORAGE_PATH"
mkdir -p "$LARAVEL_STORAGE_PATH"/{app/private,framework/cache,framework/sessions,framework/views,logs}

php artisan app:prepare-browser-tests

# variables_order makes LARAVEL_STORAGE_PATH visible to Laravel during web requests.
cd public
exec php -d variables_order=EGPCS -S 0.0.0.0:8001 \
    ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
