#!/bin/sh
set -eu

if [ "$#" -ne 1 ] || [ ! -f "$1" ]; then
    echo "Usage: $0 /path/to/backup.sql[.gz]" >&2
    exit 2
fi

backup_file=$(CDPATH= cd -- "$(dirname -- "$1")" && pwd)/$(basename -- "$1")
case "$backup_file" in
    *.sql.gz) compressed=true ;;
    *.sql) compressed=false ;;
    *) echo 'Backup must end in .sql or .sql.gz' >&2; exit 2 ;;
esac

printf 'This will overwrite the current inventory database. Type RESTORE to continue: '
read -r confirmation
test "$confirmation" = 'RESTORE' || { echo 'Restore cancelled.'; exit 1; }

root_dir=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
cd "$root_dir"

umask 077
temporary_dir=$(mktemp -d "${TMPDIR:-/tmp}/inventory-restore-XXXXXX")
temporary_sql="$temporary_dir/restore.sql"
normalized_sql="$temporary_dir/normalized.sql"
cleanup() {
    rm -f "$temporary_sql" "$normalized_sql"
    rmdir -- "$temporary_dir"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

if [ "$compressed" = true ]; then
    gzip -t "$backup_file"
    gzip -dc "$backup_file" > "$temporary_sql"
else
    cp "$backup_file" "$temporary_sql"
fi

test -s "$temporary_sql" || { echo 'Backup contains no SQL data.' >&2; exit 1; }
# Restore application triggers as the destination database user. A dump may
# name a different user as DEFINER, which would require a global privilege.
sed -E '/^\/\*!50003 CREATE/ s|/\*!50017 DEFINER=`[^`]+`@`[^`]+`\*/[[:space:]]*||; /^CREATE DEFINER=/ s/^CREATE DEFINER=`[^`]+`@`[^`]+`[[:space:]]+(TRIGGER[[:space:]])/CREATE \1/' "$temporary_sql" > "$normalized_sql"
services=$(docker compose --profile maintenance config --services)
if printf '%s\n' "$services" | grep -qx db; then
    docker compose exec -T db sh -c '
        export MYSQL_PWD="$MARIADB_PASSWORD"
        exec mariadb --user="$MARIADB_USER" "$MARIADB_DATABASE"
    ' < "$normalized_sql"
elif printf '%s\n' "$services" | grep -qx db-tools; then
    docker compose run -T --rm --no-deps --entrypoint sh db-tools -c '
        export MYSQL_PWD="$DB_PASSWORD"
        exec mariadb --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" "$DB_NAME"
    ' < "$normalized_sql"
else
    echo 'No supported inventory database service was found in the selected Compose file.' >&2
    exit 1
fi
echo 'Restore completed. Restart the app service before use.'
