#!/bin/sh
set -eu
umask 077

root=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
lab_dir="$root/tests/Integration/dane-lab"
runtime=${TOWERDNS_DANE_LAB_RUNTIME:-podman}
command -v "$runtime" >/dev/null 2>&1 || { printf 'BLOCKED: %s is not installed; no DNS/DANE lab was run.\n' "$runtime" >&2; exit 77; }
command -v openssl >/dev/null 2>&1 || { printf '%s\n' 'OpenSSL CLI is required only by this explicit local test runner.' >&2; exit 2; }
[ -f "$root/vendor/autoload.php" ] && [ -x "$root/bin/towerdns" ] || { printf '%s\n' 'Install Composer dependencies before running the lab.' >&2; exit 2; }

tmp=$(mktemp -d "${TMPDIR:-/tmp}/towerdns-dane-lab.XXXXXXXX")
chmod 700 "$tmp"
cleanup() {
    if [ "${TOWERDNS_DANE_LAB_KEEP:-0}" = '1' ]; then
        printf 'Keeping ephemeral lab inputs at %s for local diagnosis.\n' "$tmp" >&2
    else
        rm -rf -- "$tmp"
    fi
}
trap cleanup EXIT HUP INT TERM

generate_cert() {
    name=$1
    label=$2
    port=$3
    if [ "$label" = 'new' ]; then
        openssl req -x509 -new -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 -sha256 \
            -subj "/CN=$name" -addext "subjectAltName=DNS:$name" \
            -addext 'basicConstraints=critical,CA:FALSE' -addext 'keyUsage=critical,digitalSignature,keyEncipherment' \
            -keyout "$tmp/$label.key" -out "$tmp/$label.pem" >/dev/null 2>&1
    else
        openssl req -x509 -newkey rsa:2048 -nodes -days 2 -sha256 \
            -subj "/CN=$name" -addext "subjectAltName=DNS:$name" \
            -addext 'basicConstraints=critical,CA:FALSE' -addext 'keyUsage=critical,digitalSignature,keyEncipherment' \
            -keyout "$tmp/$label.key" -out "$tmp/$label.pem" >/dev/null 2>&1
    fi
    chmod 600 "$tmp/$label.key"
    "$root/bin/towerdns" tlsa:generate "$name" "$port" "$tmp/$label.pem" --usage=3 --selector=1 --matching=1 >"$tmp/$label.tlsa"
    awk '/ IN TLSA / { print $4, $5, $6, $7 }' "$tmp/$label.tlsa" >"$tmp/$label.rdata"
    [ -s "$tmp/$label.rdata" ] || { printf 'TowerDNS CLI produced no TLSA data for %s.\n' "$name" >&2; exit 1; }
}

generate_cert dane.test old 443
generate_cert dane.test new 443
generate_cert mail.dane.test smtp 25
cp "$tmp/old.rdata" "$tmp/old.tlsa"
cp "$tmp/new.rdata" "$tmp/new.tlsa"
cp "$tmp/smtp.rdata" "$tmp/smtp.tlsa"
printf 'nameserver 127.0.0.1\noptions timeout:1 attempts:1\n' >"$tmp/resolv.conf"

image=towerdns-dane-lab:local
"$runtime" build --quiet -t "$image" -f "$lab_dir/Dockerfile" "$lab_dir"
printf 'Running a network-isolated container (no host port mappings) with ephemeral keys under %s.\n' "$tmp"
"$runtime" run --rm --network none --volume "$tmp:/lab:rw,Z" --volume "$tmp/resolv.conf:/etc/resolv.conf:ro,Z" "$image"
