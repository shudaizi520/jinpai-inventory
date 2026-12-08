#!/bin/sh
set -eu

root_dir=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
test_dir=$(mktemp -d "${TMPDIR:-/tmp}/inventory-maintenance-test-XXXXXX")
cleanup() {
    rm -rf "$test_dir"
}
trap cleanup EXIT HUP INT TERM

mkdir -p "$test_dir/bin" "$test_dir/backups"
cat > "$test_dir/bin/docker" <<'SCRIPT'
#!/bin/sh
case "$*" in
    *mariadb-dump*)
        if [ "${FAKE_DOCKER_FAIL_DUMP:-}" = 1 ]; then
            exit 9
        fi
        printf '%s\n' "${FAKE_DOCKER_SQL:-CREATE TABLE inventory_test (id INT);}"
        ;;
    *'exec mariadb -uroot'*)
        cat > "$FAKE_DOCKER_CAPTURE"
        ;;
    *)
        echo "Unexpected docker call: $*" >&2
        exit 10
        ;;
esac
SCRIPT
cat > "$test_dir/bin/date" <<'SCRIPT'
#!/bin/sh
echo '20261208-010203'
SCRIPT
chmod +x "$test_dir/bin/docker" "$test_dir/bin/date"
export PATH="$test_dir/bin:$PATH"

BACKUP_DIR="$test_dir/backups" "$root_dir/scripts/backup.sh" >/dev/null
backup_file="$test_dir/backups/inventory-20261208-010203.sql.gz"
gzip -t "$backup_file"
test "$(stat -c '%a' "$backup_file")" = 600

export FAKE_DOCKER_CAPTURE="$test_dir/restored.sql"
printf '%s\n' RESTORE | "$root_dir/scripts/restore.sh" "$backup_file" >/dev/null
grep -q 'CREATE TABLE inventory_test' "$FAKE_DOCKER_CAPTURE"

mkdir -p "$test_dir/failed"
if BACKUP_DIR="$test_dir/failed" FAKE_DOCKER_FAIL_DUMP=1 "$root_dir/scripts/backup.sh" >/dev/null 2>&1; then
    echo 'Backup script accepted a failed database export.' >&2
    exit 1
fi
test -z "$(find "$test_dir/failed" -mindepth 1 -print -quit)"

cp "$backup_file" "$test_dir/original.sql.gz"
if BACKUP_DIR="$test_dir/backups" "$root_dir/scripts/backup.sh" >/dev/null 2>&1; then
    echo 'Backup script accepted an existing archive path.' >&2
    exit 1
fi
cmp "$test_dir/original.sql.gz" "$backup_file"

# Start a second backup while the first is still compressing its dump.
cat > "$test_dir/bin/gzip" <<'SCRIPT'
#!/bin/sh
if [ -n "${FAKE_GZIP_RACE_BACKUP:-}" ]; then
    if [ -e "$BACKUP_DIR/inventory-20261208-010203.sql.gz" ]; then
        touch "$FAKE_GZIP_EARLY_TARGET"
    fi
    FAKE_GZIP_RACE_BACKUP= FAKE_DOCKER_SQL='CREATE TABLE inventory_winner (id INT);' \
        "$FAKE_GZIP_RACE_BACKUP" >/dev/null
fi
command -p gzip "$@"
SCRIPT
chmod +x "$test_dir/bin/gzip"
mkdir "$test_dir/concurrent"
if BACKUP_DIR="$test_dir/concurrent" FAKE_GZIP_RACE_BACKUP="$root_dir/scripts/backup.sh" \
    FAKE_GZIP_EARLY_TARGET="$test_dir/published-during-compression" "$root_dir/scripts/backup.sh" >/dev/null 2>&1; then
    echo 'Both backup contenders published to the same path.' >&2
    exit 1
fi
if [ -e "$test_dir/published-during-compression" ]; then
    echo 'Backup was visible before compression finished.' >&2
    exit 1
fi
concurrent_file="$test_dir/concurrent/inventory-20261208-010203.sql.gz"
gzip -t "$concurrent_file"
test "$(gzip -dc "$concurrent_file")" = 'CREATE TABLE inventory_winner (id INT);'
test -z "$(find "$test_dir/concurrent" -mindepth 1 ! -path "$concurrent_file" -print -quit)"

echo 'Maintenance script checks passed.'
