#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-or-later
# Disposable first-install acceptance over real Nginx and PHP-FPM processes.
set -eu
script_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
project_root=$(CDPATH= cd -- "$script_dir/../.." && pwd)
test_id="towerdns-nginx-fpm-e2e-$$"
port=${TOWERDNS_NGINX_TEST_PORT:-18082}
base_url="https://localhost:$port"
temporary_dir=$(mktemp -d "${TMPDIR:-/tmp}/towerdns-nginx-fpm.XXXXXX")
container_id=
curl_bin=$(command -v curl || true)
[ -n "$curl_bin" ] || { printf '%s\n' 'curl is required.' >&2; exit 2; }

cleanup() {
    if [ "${TOWERDNS_KEEP_NGINX_TEST:-0}" = 1 ]; then
        printf 'Preserved disposable container %s, image %s, and files %s\n' "$container_id" "$test_id" "$temporary_dir" >&2
    else
        if [ -n "$container_id" ]; then podman rm -f "$container_id" >/dev/null 2>&1 || true; fi
        find "$temporary_dir" -mindepth 1 -maxdepth 1 -exec rm -rf -- {} +
        rmdir "$temporary_dir"
        podman rmi "$test_id" >/dev/null 2>&1 || true
    fi
}
trap cleanup EXIT HUP INT TERM

fail() {
    printf 'Nginx/PHP-FPM acceptance failed: %s\n' "$1" >&2
    if [ "${TOWERDNS_KEEP_NGINX_TEST:-0}" = 1 ] && [ -f "$temporary_dir/body" ]; then sed -n '1,100p' "$temporary_dir/body" >&2; fi
    [ -z "$container_id" ] || podman logs "$container_id" >&2 || true
    exit 1
}
get() {
    "$curl_bin" --silent --show-error --insecure --resolve "localhost:$port:127.0.0.1" --max-time 30 --cookie "$temporary_dir/cookies" \
        --cookie-jar "$temporary_dir/cookies" --dump-header "$temporary_dir/headers" \
        --output "$temporary_dir/body" --write-out '%{http_code}' "$base_url$1"
}
post() {
    "$curl_bin" --silent --show-error --insecure --resolve "localhost:$port:127.0.0.1" --max-time 180 --cookie "$temporary_dir/cookies" \
        --cookie-jar "$temporary_dir/cookies" --dump-header "$temporary_dir/headers" \
        --output "$temporary_dir/body" --write-out '%{http_code}' --request POST "$@"
}
token() {
    sed -n 's/.*name="csrf_token" value="\([^"]*\)".*/\1/p' "$temporary_dir/body" | head -n 1
}

podman build --pull=missing -t "$test_id" -f "$script_dir/nginx-fpm/Dockerfile" "$project_root"
container_id=$(podman run -d --name "$test_id" -p "127.0.0.1:$port:8443" \
    -e TOWERDNS_ENCRYPTION_KEY=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= "$test_id")
: > "$temporary_dir/cookies"
for attempt in $(seq 1 90); do
    if "$curl_bin" --silent --insecure --resolve "localhost:$port:127.0.0.1" --max-time 2 --output /dev/null "$base_url/"; then break; fi
    [ "$attempt" -lt 90 ] || fail 'HTTP service did not start.'
    sleep 1
done

php_version=$(podman exec "$container_id" php -r 'echo PHP_VERSION;')
fpm_version=$(podman exec "$container_id" php-fpm -v | sed -n '1s/.*PHP \([^ ]*\).*/\1/p')
podman exec "$container_id" php -r 'foreach (["intl", "mbstring", "openssl", "pdo_sqlite", "sodium"] as $extension) { if (!extension_loaded($extension)) { fwrite(STDERR, "Missing FPM extension: $extension\n"); exit(1); } }'
[ "${php_version%%.*}" = 8 ] || fail "Unexpected container PHP CLI version: $php_version"
podman exec -i "$container_id" sh -c 'cat > /var/www/html/httpdocs/__towerdns_fpm_probe.php' <<'PHP'
<?php
header('Content-Type: application/json');
echo json_encode([
    'version' => PHP_VERSION,
    'sapi' => PHP_SAPI,
    'extensions' => array_combine(['intl', 'mbstring', 'openssl', 'pdo_sqlite', 'sodium'], array_map('extension_loaded', ['intl', 'mbstring', 'openssl', 'pdo_sqlite', 'sodium'])),
], JSON_THROW_ON_ERROR);
PHP
fpm_probe_status=$("$curl_bin" --silent --show-error --insecure --resolve "localhost:$port:127.0.0.1" --max-time 15 \
    --output "$temporary_dir/fpm-probe.json" --write-out '%{http_code}' "$base_url/__towerdns_fpm_probe.php")
[ "$fpm_probe_status" = 200 ] || fail "temporary PHP-FPM runtime probe returned HTTP $fpm_probe_status"
FPM_PROBE_JSON=$(cat "$temporary_dir/fpm-probe.json") php -r '
    $probe = json_decode((string) getenv("FPM_PROBE_JSON"), true, 512, JSON_THROW_ON_ERROR);
    if (($probe["sapi"] ?? null) !== "fpm-fcgi") { fwrite(STDERR, "HTTP probe did not execute through FPM.\n"); exit(1); }
    foreach (["intl", "mbstring", "openssl", "pdo_sqlite", "sodium"] as $extension) {
        if (($probe["extensions"][$extension] ?? false) !== true) { fwrite(STDERR, "FPM runtime is missing {$extension}.\n"); exit(1); }
    }
    echo $probe["version"];
' > "$temporary_dir/fpm-http-version" || fail 'FPM HTTP probe reported an unexpected SAPI or missing extension'
fpm_http_version=$(cat "$temporary_dir/fpm-http-version")
podman exec "$container_id" rm -f /var/www/html/httpdocs/__towerdns_fpm_probe.php

status=$(get '/')
[ "$status" = 302 ] || fail "fresh root returned HTTP $status, expected installer redirect"
grep -qi '^Location: /install.php' "$temporary_dir/headers" || fail 'fresh root did not redirect to installer'
status=$(get '/install.php')
[ "$status" = 200 ] || fail "installer first page returned HTTP $status"
csrf=$(token)
[ -n "$csrf" ] || fail 'installer did not render CSRF token'
grep -q towerdns_installer "$temporary_dir/cookies" || fail 'installer session cookie missing'

status=$(post --data 'action=step1' --data 'csrf_token=invalid' "$base_url/install.php")
[ "$status" = 400 ] || fail "invalid installer CSRF returned HTTP $status"
status=$(get '/install.php')
[ "$status" = 200 ] || fail "installer did not recover after CSRF rejection: $status"
csrf=$(token)
status=$(post --data 'action=step1' --data-urlencode "csrf_token=$csrf" "$base_url/install.php")
[ "$status" = 302 ] || fail "installer step 1 returned HTTP $status"
status=$(get '/install.php')
[ "$status" = 200 ] || fail "installer step 2 returned HTTP $status"
csrf=$(token)
password='Q7!mR4#xV9$kL2@tY5'
status=$(post --data 'action=step2' --data-urlencode "csrf_token=$csrf" \
    --data 'db_driver=pdo_sqlite' --data-urlencode 'db_sqlite_path=/var/www/html/data/nginx-e2e.sqlite' \
    --data 'admin_user=nginxadmin' --data 'admin_email=nginxadmin@example.test' \
    --data-urlencode "admin_pass=$password" --data-urlencode "admin_pass2=$password" \
    --data 'app_name=TowerDNS Nginx E2E' --data 'app_domain=localhost' \
    --data 'app_theme=default' --data 'app_https=1' --data 'provider_desec=1' \
    --data 'prov_desec_token=disposable-nginx-test-token' "$base_url/install.php")
[ "$status" = 302 ] || fail "installer configuration step returned HTTP $status"
status=$(get '/install.php')
[ "$status" = 200 ] || fail "installer confirmation returned HTTP $status"
csrf=$(token)
status=$(post --data 'action=install' --data-urlencode "csrf_token=$csrf" "$base_url/install.php")
[ "$status" = 200 ] || fail "installation completion returned HTTP $status"
grep -q 'Installation successful!' "$temporary_dir/body" || fail 'success page absent'

podman exec "$container_id" sh -ceu 'test -f /var/www/html/configs/.installed; test -f /var/www/html/install/.lock; test -f /var/www/html/install/.install_token; test -f /var/www/html/data/nginx-e2e.sqlite'
status=$(get '/install.php')
case "$status" in 403|404) ;; *) fail "repeated installer access returned HTTP $status" ;; esac
status=$(get '/login.php')
[ "$status" = 200 ] || fail "login page returned HTTP $status"
grep -qi '^Set-Cookie:.*Secure' "$temporary_dir/headers" || fail 'HTTPS login response did not mark the session cookie Secure'
csrf=$(sed -n 's/.*"csrfToken":"\([^"]*\)".*/\1/p' "$temporary_dir/body" | head -n 1)
[ -n "$csrf" ] || fail 'login bootstrap CSRF token absent'
status=$(post --data 'email=nginxadmin@example.test' --data-urlencode "password=$password" \
    --data-urlencode "csrf_token=$csrf" "$base_url/login.php")
[ "$status" = 302 ] || fail "admin login returned HTTP $status"
status=$(get '/index.php')
[ "$status" = 200 ] || fail "authenticated dashboard returned HTTP $status"
grep -q 'nginxadmin@example.test' "$temporary_dir/body" || fail 'dashboard did not retain authenticated session'
status=$(get '/health')
[ "$status" = 200 ] || fail "health endpoint returned HTTP $status"
status=$(get '/does-not-exist')
[ "$status" = 404 ] || fail "unknown route returned HTTP $status"
status=$(post --data 'probe=method' "$base_url/health")
[ "$status" = 405 ] || fail "GET-only health route accepted/rejected POST with HTTP $status instead of 405"
grep -qi '^Allow:.*GET' "$temporary_dir/headers" || fail '405 response did not include the allowed method'
install_report=$(podman exec "$container_id" php bin/towerdns towerdns:install:check --format=json) || fail 'FPM-container install:check failed'
upgrade_report=$(podman exec "$container_id" php bin/towerdns towerdns:upgrade:check --format=json) || fail 'FPM-container upgrade:check failed'
printf '%s' "$install_report" | grep -q '"ready": true' || fail 'install:check did not report this installed container ready'
printf '%s' "$upgrade_report" | grep -q '"ready": true' || fail 'upgrade:check did not report this installed container ready'
INSTALL_REPORT_JSON=$install_report php -r '
    $report = json_decode((string) getenv("INSTALL_REPORT_JSON"), true, 512, JSON_THROW_ON_ERROR);
    foreach ($report["checks"] as $check) {
        if (($check["check"] ?? null) === "runtime_fpm" && ($check["status"] ?? null) === "WARN") { exit(0); }
    }
    fwrite(STDERR, "install:check must warn that CLI inspection does not prove an external PHP-FPM runtime.\n");
    exit(1);
' || fail 'install:check did not disclose CLI versus FPM inspection limits'

for path in '/.env' '/configs/database.toml' '/data/nginx-e2e.sqlite' '/logs/app.log' \
    '/vendor/autoload.php' '/build/asset-manifest.json' '/src/Application/ContainerFactory.php' \
    '/tests/Integration/README.md' '/install/inc/bootstrap.php' '/%2e%2e/configs/database.toml'; do
    status=$("$curl_bin" --silent --show-error --insecure --resolve "localhost:$port:127.0.0.1" --max-time 15 --path-as-is --cookie "$temporary_dir/cookies" \
        --output "$temporary_dir/body" --write-out '%{http_code}' "$base_url$path")
    case "$status" in 400|403|404) ;; *) fail "private path $path returned HTTP $status" ;; esac
    if grep -Eqi 'disposable-nginx-test-token|<?php|DB_PASSWORD' "$temporary_dir/body"; then fail "private content leaked at $path"; fi
done

app_asset=$(podman exec "$container_id" php -r '$m=json_decode(file_get_contents("/var/www/html/build/asset-manifest.json"),true,512,JSON_THROW_ON_ERROR); echo $m["themes/default/src/app/main.ts"]["file"];')
status=$("$curl_bin" --silent --show-error --insecure --resolve "localhost:$port:127.0.0.1" --max-time 30 --output "$temporary_dir/body" --write-out '%{http_code}' "$base_url/assets/$app_asset")
[ "$status" = 200 ] || fail "manifest asset returned HTTP $status"
podman restart "$container_id" >/dev/null
for attempt in $(seq 1 60); do
    if "$curl_bin" --silent --insecure --resolve "localhost:$port:127.0.0.1" --max-time 2 --output /dev/null "$base_url/"; then break; fi
    [ "$attempt" -lt 60 ] || fail 'service did not recover after restart'
    sleep 1
done
status=$(get '/index.php')
[ "$status" = 200 ] || fail "authenticated session failed after service restart: HTTP $status"
printf 'PASS: Nginx %s + PHP-FPM %s (container CLI PHP %s), fresh SQLite install, installer CSRF/lock, first-admin login/session, manifest asset, private paths, and restart persistence.\n' \
    "$(podman exec "$container_id" nginx -v 2>&1 | sed 's|.*nginx/||')" "$fpm_http_version" "$php_version"
