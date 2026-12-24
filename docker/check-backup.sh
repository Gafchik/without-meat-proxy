#!/bin/sh
# Proves that a copy can be restored: puts it into a throwaway database on this computer and counts what is inside.
# Usage: docker/check-backup.sh nomeat-2026-12-25-0300.dump.age ~/nomeat-backup.key
set -eu
copy=${1:?name the copy}
key=${2:-}
image=$(sed -n 's/^ *image: \(postgres:.*\)/\1/p' "$(dirname "$0")/../compose.yaml")
name="nomeat-check-$$"
trap 'docker rm -f "$name" >/dev/null 2>&1' EXIT INT TERM

docker run -d --name "$name" --network none -e POSTGRES_PASSWORD=check "$image" >/dev/null
until docker exec "$name" pg_isready -h 127.0.0.1 -U postgres >/dev/null 2>&1; do sleep 1; done

case $copy in
    *.age) age -d -i "${key:?the copy is encrypted, name the file with the key}" "$copy" ;;
    *) cat "$copy" ;;
esac | docker exec -i "$name" pg_restore -U postgres -d postgres --no-owner --exit-on-error

docker exec "$name" psql -U postgres -c "select (select count(*) from users) as people, (select count(*) from groups) as groups, (select count(*) from messages) as messages, (select max(created_at) from messages) as latest"
echo "The copy is good."
