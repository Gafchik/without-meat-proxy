#!/bin/sh
# Builds the image here and starts it on the server, so the server spends no memory on building.
# Usage: docker/deploy.sh SSH_HOST [linux/amd64]
set -eu
host=${1:?name the server from ~/.ssh/config}
platform=${2:-linux/amd64}
dir=/opt/nomeat
cd "$(dirname "$0")/.."

ssh "$host" "test -f $dir/.env" || { echo "First create $dir/.env on the server, see README" >&2; exit 1; }

# Older installations have no password for Redis
ssh "$host" "cd $dir && if ! grep -q '^REDIS_PASSWORD=.' .env; then sed -i '/^REDIS_PASSWORD=/d' .env && printf '\nREDIS_PASSWORD=%s\n' \"\$(openssl rand -hex 24)\" >> .env; fi && chmod 600 .env"
ssh "$host" "grep -q '^BACKUP_KEY=age1' $dir/.env" || echo "Copies of the database are not encrypted: set BACKUP_KEY in $dir/.env, see README" >&2

docker build --platform "$platform" -f docker/Dockerfile -t nomeat-app:server .
docker build --platform "$platform" -f docker/backup.Dockerfile -t nomeat-backup:server .
# The previous image stays on the server for a way back
ssh "$host" "if docker image inspect nomeat-app:server >/dev/null 2>&1; then docker tag nomeat-app:server nomeat-app:previous; fi"
docker save -o "${TMPDIR:-/tmp}/nomeat-image.tar" nomeat-app:server nomeat-backup:server
gzip -1 -c "${TMPDIR:-/tmp}/nomeat-image.tar" | ssh "$host" "gunzip | docker load"
scp -q compose.yaml compose.server.yaml "$host:$dir/"
ssh "$host" "cd $dir && docker compose -f compose.yaml -f compose.server.yaml up -d --no-build --wait"
