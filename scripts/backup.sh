#!/bin/sh
set -eu

root_dir=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
cd "$root_dir"

backup_dir=${BACKUP_DIR:-"$root_dir/backups"}
mkdir -p "$backup_dir"
timestamp=$(date -u '+%Y%m%d-%H%M%S')
target="$backup_dir/inventory-$timestamp.sql.gz"
test ! -e "$target" || { echo "Backup already exists: $target" >&2; exit 1; }

umask 077
temporary_dir=$(mktemp -d "$backup_dir/.inventory-backup-XXXXXX")
temporary_sql="$temporary_dir/export.sql"
temporary_gzip="$temporary_dir/export.sql.gz"

cleanup() {
    rm -f -- "$temporary_sql" "$temporary_gzip"
    rmdir -- "$temporary_dir"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

services=$(docker compose --profile maintenance config --services)
if printf '%s\n' "$services" | grep -qx db; then
    docker compose exec -T db sh -c 'exec mariadb-dump --single-transaction --routines --triggers -uroot -p"$MARIADB_ROOT_PASSWORD" "$MARIADB_DATABASE"' > "$temporary_sql"
elif printf '%s\n' "$services" | grep -qx db-tools; then
    docker compose run -T --rm --no-deps --entrypoint sh db-tools -c '
        export MYSQL_PWD="$DB_PASSWORD"
        exec mariadb-dump --single-transaction --skip-lock-tables --skip-add-locks --triggers --hex-blob --default-character-set=utf8mb4 --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" "$DB_NAME"
    ' > "$temporary_sql"
else
    echo 'No supported inventory database service was found in the selected Compose file.' >&2
    exit 1
fi
test -s "$temporary_sql" || { echo 'Database export was empty.' >&2; exit 1; }
gzip -9 -c "$temporary_sql" > "$temporary_gzip"
test -s "$temporary_gzip" || { echo 'Backup was empty.' >&2; exit 1; }

# Publish atomically without replacing a backup created by another run.
ln -T -- "$temporary_gzip" "$target"
echo "Backup created: $target"
