#!/bin/sh

# SPDX-License-Identifier: AGPL-3.0-or-later
set -eu

root=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
tmp=$(mktemp -d "${TMPDIR:-/tmp}/towerdns-package-test.XXXXXX")
archive="$tmp/towerdns.tar.gz"
checksum="$archive.sha256"
manifest="$archive.manifest.json"
http_pid=
wrong_root_pid=
cleanup() {
    [ -z "$http_pid" ] || kill "$http_pid" 2>/dev/null || true
    [ -z "$wrong_root_pid" ] || kill "$wrong_root_pid" 2>/dev/null || true
    rm -rf "$tmp"
}
trap cleanup EXIT HUP INT TERM

cd "$root"
npm run package:distribution -- "$archive"
test -f "$checksum"
test -f "$manifest"
(cd "$tmp" && sha256sum --check "$(basename "$checksum")")
php -r '
$m=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);
$actual=hash_file("sha256",$argv[2]);
if (($m["schema_version"]??null)!==1 || ($m["artifact"]??null)!==basename($argv[2]) || ($m["bytes"]??null)!==filesize($argv[2]) || !hash_equals((string)($m["sha256"]??""),$actual) || !preg_match("/^([0-9a-f]{40}|[0-9a-f]{64})$/",(string)($m["commit"]??"")) || !is_bool($m["working_tree_clean"]??null) || ($m["signed"]??true)!==false || !preg_match("/^[0-9a-f]{64}$/",(string)($m["asset_release_id"]??""))) { fwrite(STDERR,"Invalid distribution build manifest.\n"); exit(1); }
' "$manifest" "$archive"
mkdir "$tmp/unpacked"
tar -xzf "$archive" -C "$tmp/unpacked"
app="$tmp/unpacked/towerdns"

test -f "$app/vendor/autoload.php"
test -f "$app/build/asset-manifest.json"
test -f "$app/build/asset-activation.json"
release_id=$(php -r '$m=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); echo $m["id"];' "$app/build/asset-activation.json")
test -f "$app/httpdocs/assets/.releases/$release_id.json"
test ! -e "$app/node_modules"
test ! -e "$app/tests"
test ! -e "$app/.git"
test -d "$app/configs" && test -d "$app/cache" && test -d "$app/data" && test -d "$app/logs"

manifest="$app/build/asset-manifest.json"
main=$(php -r '$m=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); echo $m["themes/default/src/app/main.ts"]["file"];' "$manifest")
css=$(php -r '$m=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); echo $m["themes/default/src/app/main.ts"]["css"][0];' "$manifest")
test -f "$app/httpdocs/assets/$main"
test -f "$app/httpdocs/assets/$main.br"
test -f "$app/httpdocs/assets/$main.zst"
test -f "$app/httpdocs/assets/$css"
test -f "$app/httpdocs/assets/$css.br"
test -f "$app/httpdocs/assets/$css.zst"

port=$((19000 + $$ % 1000))
cat >"$tmp/router.php" <<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$root = getenv('TOWERDNS_TEST_ROOT');
$physical = $root . '/httpdocs' . $path;
if (is_file($physical)) return false;
if (preg_match('~^/(login|admin|users|roles|accounts|zones|records|dnssec|profile|settings)\.php$~', $path, $match)) {
    $_GET['entry'] = $match[1];
}
require $root . '/httpdocs/index.php';
PHP
TOWERDNS_TEST_ROOT="$app" php -S "127.0.0.1:$port" -t "$app/httpdocs" "$tmp/router.php" >"$tmp/php-server.log" 2>&1 &
http_pid=$!
installer_code=000
cookies="$tmp/cookies.txt"
touch "$cookies"
for _ in $(seq 1 50); do
    installer_code=$(curl --silent --output "$tmp/install.html" --cookie "$cookies" --cookie-jar "$cookies" --write-out '%{http_code}' \
        "http://127.0.0.1:$port/install.php" || true)
    [ "$installer_code" = '200' ] && break
    sleep 0.1
done
if [ "$installer_code" != '200' ]; then
    printf 'Packaged installer returned HTTP %s. PHP server log:\n' "$installer_code" >&2
    cat "$tmp/php-server.log" >&2
    [ ! -f "$tmp/install.html" ] || head -c 2048 "$tmp/install.html" >&2
    exit 1
fi
grep -q 'name="action" value="step1"' "$tmp/install.html"
installer_csrf=$(sed -n 's/.*name="csrf_token" value="\([^"]*\)".*/\1/p' "$tmp/install.html" | head -n 1)
[ -n "$installer_csrf" ]
code=$(curl --silent --cookie "$cookies" --cookie-jar "$cookies" --output /dev/null --write-out '%{http_code}' \
    --request POST --data 'action=step1' --data-urlencode "csrf_token=$installer_csrf" "http://127.0.0.1:$port/install.php")
[ "$code" = '302' ]
code=$(curl --silent --cookie "$cookies" --cookie-jar "$cookies" --output "$tmp/step2.html" --write-out '%{http_code}' \
    "http://127.0.0.1:$port/install.php")
[ "$code" = '200' ]
installer_csrf=$(sed -n 's/.*name="csrf_token" value="\([^"]*\)".*/\1/p' "$tmp/step2.html" | head -n 1)
password='Q7!mR4#xV9$kL2@tY5'
code=$(curl --silent --cookie "$cookies" --cookie-jar "$cookies" --output "$tmp/step2-post.html" --write-out '%{http_code}' \
    --request POST \
    --data 'action=step2' --data-urlencode "csrf_token=$installer_csrf" \
    --data 'db_driver=pdo_sqlite' --data-urlencode "db_sqlite_path=$app/data/towerdns.sqlite" \
    --data 'admin_user=package-admin' --data 'admin_email=package-admin@example.test' \
    --data-urlencode "admin_pass=$password" --data-urlencode "admin_pass2=$password" \
    --data-urlencode 'app_name=TowerDNS Prepared Package Test' --data 'app_domain=127.0.0.1' \
    --data 'app_theme=default' --data 'provider_desec=1' --data 'prov_desec_token=synthetic-mock-token' \
    "http://127.0.0.1:$port/install.php")
[ "$code" = '302' ] || { cat "$tmp/step2-post.html" >&2; exit 1; }
code=$(curl --silent --cookie "$cookies" --cookie-jar "$cookies" --output "$tmp/step3.html" --write-out '%{http_code}' \
    "http://127.0.0.1:$port/install.php")
[ "$code" = '200' ]
installer_csrf=$(sed -n 's/.*name="csrf_token" value="\([^"]*\)".*/\1/p' "$tmp/step3.html" | head -n 1)
code=$(curl --silent --cookie "$cookies" --cookie-jar "$cookies" --output "$tmp/success.html" --write-out '%{http_code}' \
    --request POST --data 'action=install' --data-urlencode "csrf_token=$installer_csrf" "http://127.0.0.1:$port/install.php")
[ "$code" = '200' ] || { cat "$tmp/success.html" >&2; exit 1; }
grep -q 'Installation successful!' "$tmp/success.html"
test -f "$app/configs/.installed"

code=$(curl --silent --cookie "$cookies" --cookie-jar "$cookies" --output "$tmp/login.html" --write-out '%{http_code}' \
    --dump-header "$tmp/login-page.headers" \
    "http://127.0.0.1:$port/login.php")
[ "$code" = '200' ]
grep -qi '^Content-Type: text/html' "$tmp/login-page.headers"
grep -qi '^Cache-Control: no-store' "$tmp/login-page.headers"
grep -qi '^Referrer-Policy: strict-origin-when-cross-origin' "$tmp/login-page.headers"
grep -qi '^X-Frame-Options: DENY' "$tmp/login-page.headers"
grep -qi '^X-Content-Type-Options: nosniff' "$tmp/login-page.headers"
grep -qi "^Content-Security-Policy:.*script-src 'self';.*frame-ancestors 'none'" "$tmp/login-page.headers"
cp "$cookies" "$tmp/anonymous.cookies"
csrf=$(sed -n 's/.*"csrfToken":"\([^"]*\)".*/\1/p' "$tmp/login.html" | head -n 1)
[ -n "$csrf" ]
code=$(curl --silent --cookie "$cookies" --cookie-jar "$cookies" --dump-header "$tmp/login.headers" --output /dev/null --write-out '%{http_code}' \
    --request POST --data 'email=package-admin@example.test' --data-urlencode "password=$password" \
    --data-urlencode "csrf_token=$csrf" "http://127.0.0.1:$port/login.php")
[ "$code" = '302' ]
grep -qi '^Location: /index.php' "$tmp/login.headers"
code=$(curl --silent --cookie "$cookies" --cookie-jar "$cookies" --output "$tmp/dashboard.html" --write-out '%{http_code}' \
    "http://127.0.0.1:$port/index.php")
[ "$code" = '200' ]
grep -q '"page":"dashboard"' "$tmp/dashboard.html"
anonymous_id=$(awk '$6 == "towerdns_session" { print $7 }' "$tmp/anonymous.cookies")
authenticated_id=$(awk '$6 == "towerdns_session" { print $7 }' "$cookies")
[ -n "$anonymous_id" ]
[ -n "$authenticated_id" ]
[ "$anonymous_id" != "$authenticated_id" ]
code=$(curl --silent --cookie "$tmp/anonymous.cookies" --output /dev/null --write-out '%{http_code}' \
    "http://127.0.0.1:$port/index.php")
[ "$code" = '302' ]
code=$(curl --silent --cookie "$cookies" --cookie-jar "$cookies" --output "$tmp/locked.html" --write-out '%{http_code}' \
    "http://127.0.0.1:$port/install.php")
[ "$code" = '403' ]
grep -q 'Installer locked' "$tmp/locked.html"

for asset in "$main" "$css"; do
    for encoding in identity br zstd; do
        headers="$tmp/$encoding.headers"
        body="$tmp/$encoding.body"
        if [ "$encoding" = identity ]; then
            curl --silent --show-error --dump-header "$headers" --output "$body" \
                "http://127.0.0.1:$port/asset.php?asset=$asset"
            cmp "$body" "$app/httpdocs/assets/$asset"
        else
            suffix=$([ "$encoding" = br ] && printf br || printf zst)
            curl --silent --show-error --header "Accept-Encoding: $encoding" --dump-header "$headers" --output "$body" \
                "http://127.0.0.1:$port/asset.php?asset=$asset"
            grep -qi "^Content-Encoding: $encoding" "$headers"
            cmp "$body" "$app/httpdocs/assets/$asset.$suffix"
        fi
        grep -qi '^Vary: Accept-Encoding' "$headers"
        grep -qi 'Cache-Control: public, max-age=31536000, immutable' "$headers"
    done
done

code=$(curl --silent --cookie "$cookies" --output /dev/null --write-out '%{http_code}' \
    --header 'Content-Type: application/json' --data '{}' "http://127.0.0.1:$port/logout")
[ "$code" = '400' ]
code=$(curl --silent --cookie "$cookies" --cookie-jar "$cookies" --output "$tmp/dashboard.html" --write-out '%{http_code}' \
    "http://127.0.0.1:$port/index.php")
[ "$code" = '200' ]
csrf=$(sed -n 's/.*"csrfToken":"\([^"]*\)".*/\1/p' "$tmp/dashboard.html" | head -n 1)
[ -n "$csrf" ]
code=$(curl --silent --cookie "$cookies" --output /dev/null --write-out '%{http_code}' \
    --data-urlencode "csrf_token=$csrf" "http://127.0.0.1:$port/logout")
[ "$code" = '302' ]
code=$(curl --silent --cookie "$cookies" --output /dev/null --write-out '%{http_code}' \
    "http://127.0.0.1:$port/index.php")
[ "$code" = '302' ]

account_id=$(php -r '
    require $argv[1] . "/vendor/autoload.php";
    $db = \Doctrine\DBAL\DriverManager::getConnection(["driver" => "pdo_sqlite", "path" => $argv[1] . "/data/towerdns.sqlite"]);
    $clock = new \TowerDNS\Infrastructure\Clock\SystemClock();
    $account = (int) $db->fetchOne("SELECT MIN(id) FROM accounts");
    if ($account < 1) { exit(1); }
    new \TowerDNS\Infrastructure\Persistence\DbalUserRepository($db, $clock)
        ->create("limited-fixture", "limited@example.test", password_hash($argv[2], PASSWORD_DEFAULT));
    $now = gmdate("Y-m-d H:i:s");
    $db->insert("provider_accounts", ["id" => 712, "account_id" => $account, "provider_type" => "desec", "name" => "Fixture", "credentials_encrypted" => "unused-fixture", "created_at" => $now]);
    $db->insert("managed_zones", ["id" => 713, "account_id" => $account, "provider_account_id" => 712, "provider_zone_id" => "fixture", "canonical_name" => "private-zone.example.test", "created_at" => $now]);
    echo $account;
' "$app" "$password")
code=$(curl --silent --cookie "$cookies" --cookie-jar "$cookies" --output "$tmp/limited-login.html" --write-out '%{http_code}' \
    "http://127.0.0.1:$port/login.php")
[ "$code" = '200' ]
csrf=$(sed -n 's/.*"csrfToken":"\([^"]*\)".*/\1/p' "$tmp/limited-login.html" | head -n 1)
[ -n "$csrf" ]
code=$(curl --silent --cookie "$cookies" --cookie-jar "$cookies" --output /dev/null --write-out '%{http_code}' \
    --data 'email=limited@example.test' --data-urlencode "password=$password" \
    --data-urlencode "csrf_token=$csrf" "http://127.0.0.1:$port/login.php")
[ "$code" = '302' ]
code=$(curl --silent --cookie "$cookies" --cookie-jar "$cookies" --output "$tmp/limited-profile.html" --write-out '%{http_code}' \
    "http://127.0.0.1:$port/profile.php")
[ "$code" = '200' ]
grep -q 'limited@example.test' "$tmp/limited-profile.html"
csrf=$(sed -n 's/.*"csrfToken":"\([^"]*\)".*/\1/p' "$tmp/limited-profile.html" | head -n 1)
[ -n "$csrf" ]

for path in '/roles' '/admin/monitoring?zone=713' "/accounts/$account_id/zones/713/monitoring"; do
    code=$(curl --silent --cookie "$cookies" --output "$tmp/denied.html" --write-out '%{http_code}' "http://127.0.0.1:$port$path")
    [ "$code" = '403' ] || { printf 'Expected denied access to %s, got %s\n' "$path" "$code" >&2; exit 1; }
    if grep -Fq 'private-zone.example.test' "$tmp/denied.html"; then exit 1; fi
done
for operation in configure alerts; do
    code=$(curl --silent --cookie "$cookies" --output /dev/null --write-out '%{http_code}' \
        --data-urlencode "csrf_token=$csrf" --data "operation=$operation" --data 'managed_zone_id=713' \
        --data 'interval_minutes=60&enabled=1&acknowledge=1&locale=en-GB&minimum=warning&confirmation_runs=2&mute_hours=0' \
        "http://127.0.0.1:$port/admin/monitoring")
    [ "$code" = '403' ] || { printf 'Expected denied monitoring %s, got %s\n' "$operation" "$code" >&2; exit 1; }
done
code=$(curl --silent --cookie "$cookies" --output /dev/null --write-out '%{http_code}' \
    --data-urlencode "csrf_token=$csrf" --data 'interval_minutes=60&enabled=1' \
    "http://127.0.0.1:$port/accounts/$account_id/zones/713/monitoring")
[ "$code" = '403' ]
php -r '
    $db = new PDO("sqlite:" . $argv[1]);
    foreach (["dns_monitoring_config", "dns_monitoring_alerts"] as $table) {
        if ((int) $db->query("SELECT COUNT(*) FROM " . $table)->fetchColumn() !== 0) { exit(1); }
    }
' "$app/data/towerdns.sqlite"

kill "$http_pid" 2>/dev/null || true
wait "$http_pid" 2>/dev/null || true
http_pid=

# The same front controller must reject the package root as a webroot.
php -S "127.0.0.1:$((port + 1))" -t "$app" >"$tmp/wrong-root.log" 2>&1 &
wrong_root_pid=$!
for _ in $(seq 1 50); do
    code=$(curl --silent --show-error --output "$tmp/wrong-root.body" --write-out '%{http_code}' \
        "http://127.0.0.1:$((port + 1))/httpdocs/install.php" || true)
    [ "$code" = '503' ] && break
    sleep 0.1
done
[ "$code" = '503' ]
grep -q 'DocumentRoot' "$tmp/wrong-root.body"

printf '%s\n' 'Prepared package verified: SQLite installation, session rotation and logout, JSON CSRF rejection, security headers, role and monitoring authorization, installer lock, immutable assets, and wrong-DocumentRoot rejection.'
