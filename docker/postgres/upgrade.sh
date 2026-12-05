#!/usr/bin/env bash
# Moves the database to the PostgreSQL version of the database image you just built (for example from
# 18 to 19). Run it on the server, from the folder with compose.production.yaml and .env, after
# building the new release and before starting it. See "Moving to a new PostgreSQL version" in
# docs/hosting.md.
#
#   docker/postgres/upgrade.sh                 copies the data into the new version and checks the copy,
#                                              then starts the new version and takes a full backup
#   docker/postgres/upgrade.sh --start-over    first deletes a copy that is unfinished, or out of date
#                                              because the old version ran again after it was made
#
# The old version runs from the official image, pinned below; DB_UPGRADE_FROM_IMAGE overrides it. The
# site is down while it runs: run it inside tmux or screen, so a dropped connection doesn't stop it.
# The old version's files stay in the volume, untouched, so you can go back; delete them within 30 days
# (the script prints how).
set -euo pipefail

usage() {
    sed -n '2,15p' "$0" | sed 's/^# \{0,1\}//' >&2
    exit 2
}

start_over=false
while [ "$#" -gt 0 ]; do
    case "$1" in
        --start-over)
            start_over=true
            shift
            ;;
        *) usage ;;
    esac
done

say() {
    echo "$(date -u '+%H:%M:%S') $*"
}

fail() {
    echo "UPGRADE STOPPED: $*" >&2
    exit 1
}

# compose.production.yaml comes from COMPOSE_FILE in .env (see docs/hosting.md).
services="$(docker compose --profile upgrade config --services 2>/dev/null || true)"
if ! grep -qx pgsql-upgrade <<<"$services"; then
    fail 'run this from the folder with compose.production.yaml and .env (with COMPOSE_FILE=compose.production.yaml), from the new release.'
fi

# Read from the resolved setup, which only this script sees (it holds secrets): the Compose project,
# and the data volume (PGSQL_VOLUME in .env, or the default in compose.production.yaml).
resolved="$(docker compose config 2>/dev/null)"
project="$(awk '/^name:/ { print $2; exit }' <<<"$resolved")"
volume="$(awk '
    /^volumes:/ { in_volumes = 1; next }
    in_volumes && /^[^ ]/ { in_volumes = 0 }
    in_volumes && /^  pgsql-data:/ { in_data = 1; next }
    in_data && /^    name:/ { print $2; exit }
    in_data && /^  [^ ]/ { in_data = 0 }' <<<"$resolved")"
[ -n "$project" ] && [ -n "$volume" ] \
    || fail 'could not read the Compose project or the data volume from `docker compose config`.'
old_container="$project-pgsql-upgrade-from"
new_container="$project-pgsql-upgrade-to"
socket_volume="$project-pgsql-upgrade-socket"

# Runs a shell command in a throwaway container of the new image, with the data volume at /upgrade.
in_volume() {
    docker compose --profile upgrade run --rm --no-deps -T --entrypoint bash pgsql-upgrade -c "$1"
}

new="$(in_volume 'echo "$PG_MAJOR"')" || fail 'the new database image could not be started; build it first (docker compose build).'
[[ "$new" =~ ^[0-9]+$ ]] || fail "the new database image reports no PostgreSQL version ($new)."

# The versions whose data is in the volume, one folder each (/var/lib/postgresql/<version>/docker).
mapfile -t versions < <(in_volume 'for d in /upgrade/*/docker; do [ -s "$d/PG_VERSION" ] && cat "$d/PG_VERSION"; done; true')
old=''
for version in "${versions[@]}"; do
    if [ "$version" != "$new" ] && { [ -z "$old" ] || [ "$version" -gt "$old" ]; }; then
        old="$version"
    fi
done
# Written when the copy has been checked (holding the old version's fingerprint), and when all is done.
marker="/upgrade/$new/upgraded-from-$old"
finished="/upgrade/$new/upgrade-finished"
copied=false

if [ -z "$old" ]; then
    if grep -qx "$new" < <(printf '%s\n' "${versions[@]}"); then
        say "The database already runs on PostgreSQL $new; there is nothing to upgrade."
        exit 0
    fi
    fail "the volume $volume holds no database. On a new server just start everything (docs/hosting.md)."
fi
[ "$old" -lt "$new" ] || fail "the volume holds PostgreSQL $old, newer than the image's $new. Build the newer release."

# The old version's control file changes whenever that version runs. Its fingerprint, kept with the
# copy, shows whether the copy is still up to date; the database image checks it too before starting.
fingerprint="$(in_volume "sha256sum < '/upgrade/$old/docker/global/pg_control' | cut -d ' ' -f 1")"
recorded="$(in_volume "sed -n 's/^pg_control=//p' '$marker' 2> /dev/null; true")"

delete_copy() {
    say "Deleting the copy for PostgreSQL $new (the $old data is not touched) ..."
    in_volume "rm -rf '/upgrade/$new'"
}

if [ -n "$recorded" ] && [ "$recorded" != "$fingerprint" ]; then
    # Never true for a database in use: the image refuses to start on an out-of-date copy.
    [ "$start_over" = true ] \
        || fail "PostgreSQL $old ran again after its data was copied, so the copy for $new is out of date and would lose what was saved since. Copy it again with: $0 --start-over"
    delete_copy
elif [ -n "$recorded" ]; then
    if in_volume "[ -e '$finished' ]"; then
        say "The database already runs on PostgreSQL $new (moved from $old); there is nothing to upgrade."
        say "Delete the PostgreSQL $old files within 30 days of the move: docker compose exec pgsql rm -rf /var/lib/postgresql/$old"
        exit 0
    fi
    copied=true
# A start of the new image without this script leaves an empty folder for it; only files count.
elif in_volume "[ -n \"\$(ls -A '/upgrade/$new/docker' 2> /dev/null)\" ]"; then
    running="$(docker compose exec -T -u postgres pgsql psql -d postgres -tAXc 'SHOW server_version_num' 2> /dev/null || true)"
    if [[ "$running" =~ ^[0-9]+$ ]] && [ "$((running / 10000))" = "$new" ]; then
        say "The database already runs on PostgreSQL $new; the PostgreSQL $old files in the volume are left over from before."
        exit 0
    fi
    [ "$start_over" = true ] \
        || fail "an earlier run stopped before its copy for PostgreSQL $new was finished and checked. Start again with: $0 --start-over"
    delete_copy
fi

# The official image of the old version, pinned to what the previous release was built from.
case "$old" in
    18) old_image='postgres:18-trixie@sha256:eb63372c1e05c755f55fa30cbd07aecc443676fc6c0fa90b9002d01537841e1a' ;;
    *) old_image='' ;;
esac
old_image="${DB_UPGRADE_FROM_IMAGE:-$old_image}"
[ -n "$old_image" ] \
    || fail "this release moves databases from PostgreSQL 18 only. Move through the releases in between, or set DB_UPGRADE_FROM_IMAGE to the official postgres image of version $old."
if [ "$copied" = false ]; then
    # Before the site goes down, so a download problem stops nothing.
    docker pull --quiet "$old_image" > /dev/null
fi

site_down=false
heartbeat=''
clean_up() {
    local status=$?
    [ -z "$heartbeat" ] || kill "$heartbeat" 2> /dev/null || true
    # A clean stop first, so the old version's files are left as a normal shutdown leaves them.
    docker stop --timeout 120 "$old_container" "$new_container" > /dev/null 2>&1 || true
    docker rm --force "$old_container" "$new_container" > /dev/null 2>&1 || true
    docker volume rm --force "$socket_volume" > /dev/null 2>&1 || true
    if [ "$status" -ne 0 ] && [ "$site_down" = true ]; then
        cat >&2 <<HINT
The PostgreSQL $old data is untouched. Either fix the cause and run this script again, or go back to
the release you came from: give its backups a new BACKUP_S3_PATH in .env, then git checkout <previous
release>, docker compose build, docker compose up -d, and take a full backup ("Going back after the
switch" in docs/hosting.md).
HINT
    fi
    return "$status"
}
trap clean_up EXIT

# Waits until a temporary server answers on its socket; fails when its container stops.
wait_for() {
    local container="$1" socket="$2" waited=0
    until docker exec -u postgres "$container" pg_isready -q -h "$socket" 2> /dev/null; do
        [ "$(docker inspect --format '{{.State.Running}}' "$container" 2> /dev/null)" = true ] \
            || { docker logs --tail 30 "$container" >&2 || true; fail "the temporary server $container stopped; its last log lines are above."; }
        [ "$waited" -lt 600 ] || fail "the temporary server $container did not start within 10 minutes."
        sleep 2
        waited=$((waited + 2))
    done
}

# Runs a statement in the app's database on the old (socket /run/old-postgresql) or new server.
sql() {
    docker exec -u postgres "$new_container" bash -c \
        "psql -h '$1' -d \"\$POSTGRES_APP_DATABASE\" -v ON_ERROR_STOP=1 -tAX -c \"\$0\"" "$2"
}

started="$(date +%s)"

say "Stopping the app, its background jobs and the database (the site is down from now on) ..."
site_down=true
docker compose stop web worker scheduler pgsql-backup pgsql

if [ "$copied" = false ]; then
    free="$(in_volume "df -Pk /upgrade | awk 'NR == 2 { print \$4 }'")"
    used="$(in_volume "du -sk '/upgrade/$old' | cut -f1")"
    # The copy, plus room for sorting while indexes are built and for the new version's change log.
    needed=$((used * 3 / 2 + 2 * 1024 * 1024))
    [ "$free" -gt "$needed" ] \
        || fail "the disk has $((free / 1024)) MB free; copying the database needs about $((needed / 1024)) MB."

    clean_up
    docker volume create "$socket_volume" > /dev/null

    say "Starting PostgreSQL $old on its data, without a network address ..."
    # Its change log is kept for the old version's backups (archiving paused, not off), in case you go
    # back; autovacuum is off so it changes as little as possible while it is read.
    docker run --detach --name "$old_container" --network none --shm-size 256m \
        --cap-drop ALL --cap-add CHOWN --cap-add DAC_OVERRIDE --cap-add FOWNER --cap-add KILL \
        --cap-add SETGID --cap-add SETUID --security-opt no-new-privileges:true \
        --volume "$volume:/var/lib/postgresql" --volume "$socket_volume:/var/run/postgresql" \
        "$old_image" postgres -c listen_addresses= -c archive_mode=on -c archive_command= -c autovacuum=off > /dev/null
    wait_for "$old_container" /var/run/postgresql

    say "Creating an empty PostgreSQL $new database next to it, with the same users ..."
    docker compose --profile upgrade run --detach --no-deps --name "$new_container" \
        --env "PGDATA=/upgrade/$new/docker" --volume "$socket_volume:/run/old-postgresql" pgsql-upgrade > /dev/null
    # The first start creates the database with a temporary server; wait for the real one.
    waited=0
    until grep -q 'PostgreSQL init process complete' <<<"$(docker logs "$new_container" 2>&1)"; do
        [ "$(docker inspect --format '{{.State.Running}}' "$new_container" 2> /dev/null)" = true ] \
            || { docker logs --tail 30 "$new_container" >&2 || true; fail 'creating the new database failed; its last log lines are above.'; }
        [ "$waited" -lt 600 ] || fail 'creating the new database took more than 10 minutes.'
        sleep 2
        waited=$((waited + 2))
    done
    wait_for "$new_container" /var/run/postgresql

    size="$(sql /run/old-postgresql 'SELECT pg_size_pretty(pg_database_size(current_database()))')"
    say "Copying the data ($size; the new version's own pg_dump reads the old server) ..."
    # A dump can't say who owns an extension, so each is created first as its owner, as on a fresh
    # install (the migrations create pg_trgm as the database owner).
    extensions="SELECT format('SET ROLE %I; CREATE EXTENSION %I SCHEMA %I; RESET ROLE;', pg_get_userbyid(e.extowner), e.extname, n.nspname) FROM pg_extension e JOIN pg_namespace n ON n.oid = e.extnamespace WHERE e.extname <> 'plpgsql'"
    while IFS= read -r statement; do
        [ -z "$statement" ] || sql /var/run/postgresql "$statement" > /dev/null
    done <<<"$(sql /run/old-postgresql "$extensions")"
    ( while sleep 60; do say "  still copying, $(( ($(date +%s) - started) / 60 )) minutes since the site went down ..."; done ) &
    heartbeat=$!
    # One transaction: a copy that fails halfway leaves nothing behind.
    docker exec -u postgres "$new_container" bash -c '
        set -euo pipefail
        pg_dump -h /run/old-postgresql -d "$POSTGRES_APP_DATABASE" --format=custom \
            | pg_restore -h /var/run/postgresql -d "$POSTGRES_APP_DATABASE" --exit-on-error --single-transaction'
    kill "$heartbeat" 2> /dev/null || true
    heartbeat=''

    say 'Checking the copy: the same tables, indexes, rules and rights, row for row ...'
    # What the database is made of, read from its catalogs. Not the dump's text: a new version may
    # write the same rule differently (19 spells out CHECK (status IN (...)) another way). Functions
    # of extensions are left out, as a new version may bring a newer extension.
    inventory="
        WITH relations AS (
            SELECT c.oid, c.relname, c.relkind, c.relrowsecurity, c.relforcerowsecurity, c.relowner, c.relacl
            FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname NOT IN ('pg_catalog', 'information_schema', 'pg_toast')
        )
        SELECT line FROM (
            SELECT format('relation %s %s rls=%s/%s owner=%s rights=%s', relname, relkind, relrowsecurity,
                relforcerowsecurity, pg_get_userbyid(relowner), coalesce(relacl::text, '-')) FROM relations
            UNION ALL
            SELECT format('column %s.%s %s not-null=%s', r.relname, a.attname, format_type(a.atttypid, a.atttypmod), a.attnotnull)
            FROM pg_attribute a JOIN relations r ON r.oid = a.attrelid WHERE a.attnum > 0 AND NOT a.attisdropped
            UNION ALL
            SELECT format('constraint %s.%s %s', r.relname, co.conname, co.contype)
            FROM pg_constraint co JOIN relations r ON r.oid = co.conrelid
            UNION ALL
            SELECT format('policy %s.%s %s %s %s', tablename, policyname, permissive, cmd, roles) FROM pg_policies
            UNION ALL
            SELECT format('trigger %s.%s', r.relname, t.tgname)
            FROM pg_trigger t JOIN relations r ON r.oid = t.tgrelid WHERE NOT t.tgisinternal
            UNION ALL
            SELECT format('function %s owner=%s rights=%s', p.oid::regprocedure, pg_get_userbyid(p.proowner), coalesce(p.proacl::text, '-'))
            FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
            WHERE n.nspname NOT IN ('pg_catalog', 'information_schema')
                AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
            UNION ALL
            SELECT format('extension %s owner=%s', extname, pg_get_userbyid(extowner)) FROM pg_extension
            UNION ALL
            SELECT format('default rights %s %s %s', pg_get_userbyid(defaclrole), defaclobjtype, defaclacl) FROM pg_default_acl
        ) inventory(line)
        ORDER BY line"
    [ "$(sql /run/old-postgresql "$inventory")" = "$(sql /var/run/postgresql "$inventory")" ] \
        || fail 'the copy differs from the original in its tables, indexes, rules or rights. Nothing was switched; the old data is untouched.'
    # Every table counted exactly (as the superuser, which row-level security doesn't limit).
    count_rows="SELECT string_agg(format('SELECT %L, count(*) FROM %I.%I', schemaname || '.' || tablename, schemaname, tablename), ' UNION ALL ' ORDER BY schemaname, tablename) FROM pg_tables WHERE schemaname NOT IN ('pg_catalog', 'information_schema')"
    rows_of() {
        sql "$1" "$(sql "$1" "$count_rows")" | sort
        sql "$1" 'SELECT schemaname, sequencename, last_value FROM pg_sequences ORDER BY 1, 2'
    }
    old_rows="$(rows_of /run/old-postgresql)"
    [ "$old_rows" = "$(rows_of /var/run/postgresql)" ] \
        || fail 'the copy holds different numbers of rows than the original. Nothing was switched; the old data is untouched.'
    tables="$(grep -c . <<<"$old_rows")"

    say 'Gathering the statistics the new version plans its queries with ...'
    docker exec -u postgres "$new_container" bash -c 'vacuumdb -h /var/run/postgresql -d "$POSTGRES_APP_DATABASE" --analyze-only --quiet'

    docker stop --timeout 120 "$old_container" "$new_container" > /dev/null
    # The fingerprint after the old version's clean stop: it changes only if that version runs again.
    in_volume "printf 'pg_control=%s\\n' \"\$(sha256sum < '/upgrade/$old/docker/global/pg_control' | cut -d ' ' -f 1)\" > '$marker'"
    say "The copy is complete and matches the original ($tables tables and sequences)."
else
    say "The data was already copied to PostgreSQL $new and checked by an earlier run; continuing."
fi

say "Starting the database on PostgreSQL $new ..."
docker compose up --detach --wait --wait-timeout 600 pgsql

say 'Pointing the backups at the new version and taking a full backup ...'
docker compose run --rm --no-deps -T pgsql-backup db-backup upgrade
in_volume "touch '$finished'"

say "Done in $(($(date +%s) - started)) seconds: the database runs on PostgreSQL $new, and its backups work."
cat <<STEPS

Next steps:
  1. Start the new release as usual (migrations first):
       docker compose run --rm migrate && docker compose up -d
  2. The PostgreSQL $old files are still in the volume, in case you need to go back ("Going back after
     the switch" in docs/hosting.md). They hold personal data, so delete them within 30 days, by
     $(date -u -d '+30 days' +%F), once the new version has run well ("Privacy" in docs/backups.md):
       docker compose exec pgsql rm -rf /var/lib/postgresql/$old
STEPS
