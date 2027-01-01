#!/usr/bin/env bash
# Runs separate copies of the app for the browser tests, away from the development app's database, files,
# sessions and emails. One copy for each Playwright worker (BROWSER_APP_COPIES, 1 without it), so tests
# that run at the same time never see each other's changes:
#
#   copy 1: port 8001, database "testing", which this empties and fills
#   copy 2: port 8002, database "testing_browser_2", a copy of the filled one, and so on
#
# playwright.config.ts sends each worker to its copy; keep the ports equal there.
set -euo pipefail

cd "$(dirname "$0")/../.."

copies="${BROWSER_APP_COPIES:-1}"
if ! [[ "$copies" =~ ^[1-9]$ ]]; then
    echo "BROWSER_APP_COPIES must be 1 to 9: $copies" >&2
    exit 2
fi

export APP_ENV=testing
export APP_DEBUG=false
export BCRYPT_ROUNDS=4
export CACHE_STORE=array
export DB_URL=
export MAIL_MAILER=array
export PHP_CLI_SERVER_WORKERS=4
export QUEUE_CONNECTION=sync
export SESSION_DRIVER=file

storage=/tmp/hyperspace-browser-tests
rm -rf "$storage"

# The settings that differ between the copies.
use_copy() {
    export APP_URL="http://localhost:$((8000 + $1))"
    export DB_DATABASE=testing
    [ "$1" -eq 1 ] || DB_DATABASE="testing_browser_$1"
    export LARAVEL_STORAGE_PATH="$storage/$1/storage"
    mkdir -p "$LARAVEL_STORAGE_PATH"/{app/private,framework/cache,framework/sessions,framework/views,logs}
}

use_copy 1
php artisan app:prepare-browser-tests --copies="$copies"

# Without this, stopping the container waits ten seconds for a shell that ignores the signal.
trap 'kill $(jobs -p) 2>/dev/null; exit 0' TERM INT

cd public
# Copy 1 comes last: whoever waits for the app asks port 8001.
for copy in $(seq "$copies" -1 1); do
    use_copy "$copy"
    # variables_order makes LARAVEL_STORAGE_PATH visible to Laravel during web requests.
    php -d variables_order=EGPCS -S "0.0.0.0:$((8000 + copy))" \
        ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php &
done

# A copy that stops would fail its worker's tests one by one; stopping everything says what happened.
wait -n || true
echo 'A copy of the app for the browser tests stopped.' >&2
kill $(jobs -p) 2>/dev/null
exit 1
