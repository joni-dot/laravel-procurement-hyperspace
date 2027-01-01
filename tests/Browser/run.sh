#!/usr/bin/env bash
# Runs the browser tests from the host. Extra arguments go to Playwright,
# for example: tests/Browser/run.sh viewer-access
#
# Several test files run at once, each worker on a copy of the app with a database of its own
# (tests/Browser/serve.sh). BROWSER_APP_COPIES sets how many: 1 runs the tests one at a time.
set -euo pipefail

export BROWSER_APP_COPIES="${BROWSER_APP_COPIES:-3}"

cd "$(dirname "$0")/../.."

if [ -f public/hot ]; then
    echo 'Stop the Vite dev server first: the tests need the built frontend.' >&2
    exit 1
fi

compose() {
    docker compose --profile browser-tests "$@"
}

./vendor/bin/sail up -d
# One build at a time in this folder, also with bin/agents/qa-app and bin/agents/workspace, which build too. Each
# workspace (bin/agents/workspace) has a git folder and a build of its own, so the lock is per checkout.
exec 8>"$(git rev-parse --git-dir)/frontend-build.lock"
flock 8
# Old files stay, so a QA copy (bin/agents/qa-app) serving the previous build keeps working.
./vendor/bin/sail pnpm run build --emptyOutDir=false
flock --unlock 8

trap 'compose rm --force --stop browser-app' EXIT
compose up --detach --wait --force-recreate browser-app
# With PAGE_MAP_FILE set (bin/browser-test does for a full run), each test writes down the pages it opens.
compose run --rm --no-deps ${PAGE_MAP_FILE:+--env PAGE_MAP_FILE} playwright node_modules/.bin/playwright test "$@" || {
    status=$?
    echo 'Screenshots and page contents of failed tests: tests/Browser/.output. For a step-by-step recording too, run the' >&2
    echo 'failed file again: bin/browser-test <file> --trace retain-on-failure' >&2
    exit "$status"
}
