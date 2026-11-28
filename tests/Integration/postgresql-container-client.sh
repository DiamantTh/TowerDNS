#!/usr/bin/env bash
set -eu

tool=$(basename -- "$0")
container='@CONTAINER@'
runtime='@RUNTIME@'
port='@PORT@'
diagnostics='@DIAGNOSTICS@'

if [ -n "$diagnostics" ]; then
    exec 2>>"$diagnostics"
fi

if [ "${1-}" = '--version' ]; then
    if [ -n "$diagnostics" ]; then
        if "$runtime" exec "$container" "$tool" "$@" 2>"$diagnostics"; then
            exit 0
        else
            status=$?
            exit "$status"
        fi
    fi
    exec "$runtime" exec "$container" "$tool" "$@"
fi

work=$(mktemp -d)
container_work="/tmp/towerdns-matrix-${$}"
cleanup() {
    "$runtime" exec "$container" sh -c 'rm -rf -- "$1"' sh "$container_work" >/dev/null 2>&1 || true
    rm -rf -- "$work"
}
trap cleanup EXIT HUP INT TERM

"$runtime" exec "$container" mkdir -p -- "$container_work"

has_passfile=0
if [ -n "${PGPASSFILE:-}" ] && [ -f "$PGPASSFILE" ]; then
    # TowerDNS writes a private passfile for the host-mapped test endpoint.
    # Rewrite only that endpoint for the in-container client.
    sed "s/^127\.0\.0\.1:${port}:/localhost:5432:/" "$PGPASSFILE" > "$work/pgpass"
    chmod 600 "$work/pgpass"
    "$runtime" exec -i "$container" sh -c 'umask 077; mkdir -p -- "$1"; cat > "$1/pgpass"' sh "$container_work" < "$work/pgpass"
    has_passfile=1
fi

rewritten=()
while (($# > 0)); do
    argument=$1
    shift
    case "$argument" in
        --host=127.0.0.1) argument=--host=localhost ;;
        --port="$port") argument=--port=5432 ;;
        --use-list=/*)
            source_file=${argument#--use-list=}
            target_file="$container_work/$(basename -- "$source_file")"
            "$runtime" cp "$source_file" "$container:$target_file"
            argument="--use-list=$target_file"
            ;;
        /*)
            if [ -f "$argument" ]; then
                target_file="$container_work/$(basename -- "$argument")"
                "$runtime" cp "$argument" "$container:$target_file"
                argument=$target_file
            fi
            ;;
    esac
    rewritten+=("$argument")
done

set +e
if [ "$has_passfile" = '1' ]; then
    "$runtime" exec -i -e "PGPASSFILE=$container_work/pgpass" "$container" "$tool" "${rewritten[@]}" 2>"$work/client-stderr"
else
    "$runtime" exec -i "$container" "$tool" "${rewritten[@]}" 2>"$work/client-stderr"
fi
status=$?
set -e
if [ "$status" -ne 0 ] && [ -n "$diagnostics" ]; then
    cat "$work/client-stderr" >> "$diagnostics"
fi
exit "$status"
