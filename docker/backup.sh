#!/bin/sh
# Runs inside the backup container: one checked and encrypted copy a day, old ones are removed.
set -eu
umask 077
cd /backups
[ -n "${BACKUP_KEY:-}" ] || echo "BACKUP_KEY is not set, so the copies are NOT encrypted. See README" >&2

copy() {
    name="nomeat-$(date +%F-%H%M).dump"
    pg_dump -Fc -f .unfinished || return 1
    # Reads the whole table of contents: a cut off or empty copy does not pass
    pg_restore -l .unfinished | grep -q 'TABLE DATA public messages' || return 1

    if [ -n "${BACKUP_KEY:-}" ]; then
        age -r "$BACKUP_KEY" -o "$name.age" .unfinished || { rm -f "$name.age"; return 1; }
        rm .unfinished
    else
        mv .unfinished "$name"
    fi

    # Only after a good new copy, so the last one never disappears
    find . -maxdepth 1 -type f -name 'nomeat-*.dump*' -mtime "+${BACKUP_DAYS:-30}" -delete
}

while true; do
    if copy; then
        [ "${ONCE:-}" = 1 ] && exit 0
        sleep 86400
    else
        rm -f .unfinished
        echo "backup failed, next try in 10 minutes" >&2
        [ "${ONCE:-}" = 1 ] && exit 1
        sleep 600
    fi
done
