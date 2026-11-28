#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-or-later
# Builds authentic historical SQLite installations from their own source and lockfiles,
# then applies the current migration manager and checks preservation of synthetic data.
set -eu

project_root=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
seed_script="$project_root/tests/Integration/fixtures/historical-upgrade.php"
temporary_dir=$(mktemp -d "${TMPDIR:-/tmp}/towerdns-historical-upgrade.XXXXXX")
phase10_sha=f823a9ec5d06076e5a8c9ad6006c412b8894b13f
phase11_sha=e0556d3e59c20dec0dd63604dbe0ee96880b29b1
dependency_sha=2a0dda0b1ee267f6e7e55f4c56b35fdd8a878f82

cleanup() { find "$temporary_dir" -depth -delete; }
trap cleanup EXIT HUP INT TERM

for sha in "$phase10_sha" "$phase11_sha" "$dependency_sha"; do
    if ! git -C "$project_root" cat-file -e "$sha^{commit}" 2>/dev/null; then
        printf 'SKIP: required historical commit %s is not present locally. Fetch that commit before running this test.\n' "$sha" >&2
        exit 77
    fi
done
command -v composer >/dev/null || { printf '%s\n' 'SKIP: Composer is required.' >&2; exit 77; }
php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);' || { printf '%s\n' 'SKIP: PDO SQLite is required.' >&2; exit 77; }

run_stand() {
    label=$1
    sha=$2
    has_alerts=$3
    backend=$4
    connection=$5
    checkout="$temporary_dir/$label"
    database=
    if [ "$backend" = sqlite ]; then
        database=${connection#sqlite:}
    fi
    mkdir "$checkout"
    git -C "$project_root" archive "$sha" | tar -x -C "$checkout"
    printf '\n== %s source %s ==\n' "$label" "$sha"
    (cd "$checkout" && composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --quiet)
    php "$seed_script" seed "$checkout" "$connection"

    if [ "$backend" = sqlite ]; then
        # Run the preflight shipped by the actual historical release, against its
        # own config, lockfile, assets and already-seeded database, before upgrading.
        (cd "$checkout" && npm ci --ignore-scripts --no-audit --no-fund --silent && npm run build --silent && php scripts/activate-frontend.php)
        preflight=$(cd "$checkout" && php bin/towerdns towerdns:upgrade:check --format=json)
        printf '%s' "$preflight" | php -r '
            $report = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
            if (($report["ready"] ?? false) !== true) {
                fwrite(STDERR, "Historical release preflight did not pass:\n" . json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
                exit(1);
            }
            echo "Historical release read-only preflight passed; pending migrations: ";
            foreach ($report["checks"] ?? [] as $check) {
                if (($check["check"] ?? null) === "pending_migrations") { echo ($check["status"] ?? "unknown") . "\n"; break; }
            }
        '
    fi

    if [ "$has_alerts" = 1 ] && [ "$backend" = sqlite ]; then
        php "$seed_script" backup "$checkout" "$database" "$temporary_dir/$label-backup" "$temporary_dir/$label-restored.sqlite"
    elif [ "$has_alerts" = 0 ] && [ "$backend" = sqlite ]; then
        printf 'NOTE: Phase 10 predates TowerDNS backup bundles; using an offline, closed SQLite file snapshot for rollback evidence.\n'
    else
        printf 'NOTE: Historical backup bundle probe is covered by SQLite only; %s exercises the real old-code migration against the isolated server database.\n' "$backend"
    fi

    if [ "$backend" = sqlite ]; then
        # SQLite is closed between processes: this is an external, consistent file snapshot,
        # not a claim that the old Phase 10 release shipped the later backup bundle feature.
        cp -p "$database" "$database.pre-upgrade"
        chmod 600 "$database.pre-upgrade"
        original_hash=$(sha256sum "$database.pre-upgrade" | cut -d ' ' -f 1)
        printf 'Pre-upgrade SQLite snapshot SHA-256: %s\n' "$original_hash"
    fi

    php "$seed_script" upgrade "$project_root" "$connection" "$has_alerts"
    if [ "$backend" = sqlite ]; then
        test "$(sha256sum "$database.pre-upgrade" | cut -d ' ' -f 1)" = "$original_hash"
    fi
    printf 'PASS: current schema migrated twice, synthetic legacy records preserved (%s).\n' "$backend"
}

run_stand phase10_sqlite "$phase10_sha" 0 sqlite "sqlite:$temporary_dir/phase10.sqlite"
run_stand phase11_sqlite "$phase11_sha" 1 sqlite "sqlite:$temporary_dir/phase11.sqlite"
run_stand dependency_sqlite "$dependency_sha" 1 sqlite "sqlite:$temporary_dir/dependency.sqlite"

if [ "${TOWERDNS_HISTORICAL_SERVER_DATABASES:-0}" = '1' ]; then
    for backend in mariadb postgresql; do
        variable_prefix=$(printf '%s' "$backend" | tr '[:lower:]' '[:upper:]')
        for stand in phase10 phase11 dependency; do
            case "$stand" in
                phase10) sha=$phase10_sha; has_alerts=0 ;;
                phase11) sha=$phase11_sha; has_alerts=1 ;;
                dependency) sha=$dependency_sha; has_alerts=1 ;;
            esac
            variable="TOWERDNS_HISTORICAL_${variable_prefix}_$(printf '%s' "$stand" | tr '[:lower:]' '[:upper:]')_DSN"
            eval "connection=\${$variable:-}"
            if [ -z "$connection" ]; then
                printf 'SKIP: %s is unavailable for historical %s upgrade.\n' "$variable" "$stand"
                continue
            fi
            run_stand "${stand}_${backend}" "$sha" "$has_alerts" "$backend" "$connection"
        done
    done
fi

printf '\nHistorical upgrade matrix passed for Phase 10, Phase 11, and dependency snapshot.\n'
