#!/bin/sh
set -eu

root_dir=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
cd "$root_dir"

for file in README.md SECURITY.md LICENSE .github/workflows/ci.yml scripts/backup.sh scripts/restore.sh php/assets/inventory-logo.svg php/assets/warehouse.svg php/assets/workstation.css php/assets/inventory-drafts.js; do
    test -s "$file" || { echo "Missing release file: $file" >&2; exit 1; }
done

for file in php/lib/migrations.php php/lib/auth.php php/lib/inventory_consistency.php php/lib/inventory_drafts.php php/lib/audit.php; do
    test -s "$file" || { echo "Missing integrity runtime file: $file" >&2; exit 1; }
done

grep -q 'COPY php/ /var/www/html/' Dockerfile || { echo 'Docker web runtime does not receive PHP libraries.' >&2; exit 1; }
grep -q 'COPY php/lib/ /opt/inventory/php/lib/' Dockerfile || { echo 'Docker migration runtime does not receive PHP libraries.' >&2; exit 1; }
grep -q "php/lib/migrations.php" scripts/migrate.php || { echo 'Migration entry point is not packaged correctly.' >&2; exit 1; }

for page in php/login.php php/register.php php/index.php; do
    grep -q 'assets/inventory-logo.svg' "$page" || {
        echo "Inventory logo is missing from: $page" >&2
        exit 1
    }
done

if grep -R -q 'M9 19c-5 1.5-5-2.5-7-3' php --include='*.php'; then
    echo 'Legacy GitHub logo is still present.' >&2
    exit 1
fi

for topic in 'Docker' '邀请码' '备份' '恢复' 'HTTPS' '更新' '回滚'; do
    grep -q "$topic" README.md || { echo "README is missing topic: $topic" >&2; exit 1; }
done

for topic in 'GHCR' 'docker compose pull' 'APP_IMAGE'; do
    grep -q "$topic" README.md || { echo "README is missing image distribution topic: $topic" >&2; exit 1; }
done


for topic in '10 秒' '版本冲突' '操作日志' '强制退出' '迁移校验'; do
    grep -q "$topic" README.md || { echo "README is missing integrity topic: $topic" >&2; exit 1; }
done

grep -q 'mariadb:11.4' .github/workflows/ci.yml
grep -q 'compose_test.sh' .github/workflows/ci.yml
grep -q 'tests/run.php' .github/workflows/ci.yml
grep -q 'packages: write' .github/workflows/ci.yml
grep -q 'docker/login-action' .github/workflows/ci.yml
grep -q 'docker/build-push-action' .github/workflows/ci.yml
grep -q 'linux/amd64,linux/arm64' .github/workflows/ci.yml
grep -q 'ghcr.io/shudaizi520/jinpai-inventory' .github/workflows/ci.yml
grep -q 'cancel-in-progress:' .github/workflows/ci.yml
grep -q 'Verify current main revision' .github/workflows/ci.yml
grep -q 'Refuse to overwrite existing source tag' .github/workflows/ci.yml
grep -q 'SOURCE_TAG: ghcr.io/shudaizi520/jinpai-inventory:sha-' .github/workflows/ci.yml
grep -q 'format=long' .github/workflows/ci.yml
grep -q "enable=.*github.ref == 'refs/heads/main'" .github/workflows/ci.yml
grep -q 'Verify anonymous multi-platform pull' .github/workflows/ci.yml
grep -q 'docker logout ghcr.io' .github/workflows/ci.yml
grep -q 'steps.build.outputs.digest' .github/workflows/ci.yml
grep -q 'docker compose -f compose.truenas.example.yaml config' .github/workflows/ci.yml
grep -q 'package-ecosystem: "github-actions"' .github/dependabot.yml
grep -q 'version="0.20.3"' php/assets/xlsx.full.min.js

if grep -Eq 'uses: (actions|docker)/[^@]+@v[0-9]+([[:space:]]|$)' .github/workflows/ci.yml; then
    echo 'Release actions must be pinned to full commit SHAs.' >&2
    exit 1
fi

for topic in 'RepoDigests' 'sha256:' 'TrueNAS'; do
    grep -q "$topic" README.md || { echo "README is missing digest rollback topic: $topic" >&2; exit 1; }
done

grep -q "rollback_image='<粘贴上面第一条命令输出的完整值>'" README.md

if git ls-files | grep -Eq '(^|/)\.env$|\.(sql|sql\.gz|sqlite|db|rar)$'; then
    echo 'Tracked secret/data/archive file detected.' >&2
    exit 1
fi

if git ls-files php | grep -Eq '(^|/)(setup|upgrade|fix_db|fix_database)\.php$'; then
    echo 'Unsupported web maintenance script detected.' >&2
    exit 1
fi

if git grep -I -n -E '(DB_PASSWORD|MYSQL_ROOT_PASSWORD|BOOTSTRAP_ADMIN_PASSWORD)=[^[:space:]]+' -- php scripts Dockerfile docker-compose.yml docker; then
    echo 'Possible tracked environment secret detected.' >&2
    exit 1
fi

echo 'Release checks passed.'
