#!/usr/bin/env bash
# Starts the backup drills' test S3 server and makes the backup bucket (.github/workflows/backups.yml).
#
#   .github/backup-drill/start-s3.sh [settings file]     default .env
set -euo pipefail

settings="${1:-.env}"
docker compose up --detach s3
bucket="$(sed -n 's/^BACKUP_S3_BUCKET=//p' "$settings")"
for attempt in $(seq 60); do
    if docker compose exec -T s3 sh -c "echo 's3.bucket.create -name $bucket' | weed shell" 2> /dev/null | grep 'created bucket' > /dev/null; then
        exit 0
    fi
    echo "S3 server not ready yet (attempt $attempt)"
    sleep 2
done
exit 1
