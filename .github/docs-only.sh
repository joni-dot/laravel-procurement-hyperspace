#!/usr/bin/env bash
# Tells the tests workflow whether a change touches only documentation, so a pull request like that
# skips the slow test jobs. Documentation is Markdown at the top level and under .github/ and .claude/,
# and everything in docs/: no test reads these files and the production image doesn't copy them. The
# changed Markdown still gets its format check.
#
#   .github/docs-only.sh <base commit> <head commit>              prints "true" or "false"
#   .github/docs-only.sh --markdown <base commit> <head commit>   the changed Markdown files that still exist
set -euo pipefail

# The image copies LICENSE and THIRD-PARTY-NOTICES.md (.dockerignore, Dockerfile), and every folder
# the app is built from, so Markdown anywhere else is not documentation here.
documentation='^[^/]+\.md$|^docs/|^\.github/.+\.md$|^\.claude/.+\.md$'
read_by_the_build='^(LICENSE|THIRD-PARTY-NOTICES\.md)$'

markdown=false
if [ "${1:-}" = '--markdown' ]; then
    markdown=true
    shift
fi

if [ $# -ne 2 ]; then
    sed -n '2,8p' "$0" | sed 's/^# \{0,1\}//' >&2
    exit 2
fi

# Without quotePath, git would quote names with letters such as ä, and the patterns wouldn't match them.
changed_files() {
    git -c core.quotePath=false diff --name-only --no-renames "$@"
}

if [ "$markdown" = true ]; then
    changed_files --diff-filter=d "$1" "$2" | grep -E '\.md$' || true
    exit 0
fi

changed="$(changed_files "$1" "$2")"

# An empty change vouches for nothing, so everything runs for it too.
if [ -z "$changed" ] || grep -qvE "$documentation" <<<"$changed" || grep -qE "$read_by_the_build" <<<"$changed"; then
    echo false
else
    echo true
fi
