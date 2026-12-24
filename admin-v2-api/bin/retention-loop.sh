#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
umask 077
interval=${ADMIN_V2_RETENTION_INTERVAL:-3600}
case $interval in ''|*[!0-9]*) echo 'Invalid retention interval' >&2; exit 2 ;; esac
if [ "$interval" -lt 60 ] || [ "$interval" -gt 86400 ]; then
    echo 'ADMIN_V2_RETENTION_INTERVAL must be between 60 and 86400 seconds' >&2
    exit 2
fi
trap 'exit 0' INT TERM
retry_interval=60
while :; do
    printf '%s retention starting\n' "$(date -u '+%FT%TZ')"
    if php bin/admin-v2.php archive; then
        retry_interval=60
        sleep "$interval" &
        wait $! || :
    else
        printf '%s retention failed; will retry in %s seconds\n' "$(date -u '+%FT%TZ')" "$retry_interval" >&2
        sleep "$retry_interval" &
        wait $! || :
        retry_interval=$((retry_interval * 2))
        if [ "$retry_interval" -gt 900 ]; then
            retry_interval=900
        fi
    fi
done
