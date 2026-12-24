#!/bin/sh
# Builds the image here and starts it on the server, so the server spends no memory on building.
# Usage: docker/deploy.sh SSH_HOST [linux/amd64]
set -eu
host=${1:?name the server from ~/.ssh/config}
platform=${2:-linux/amd64}
dir=/opt/nomeat
cd "$(dirname "$0")/.."

ssh "$host" "test -f $dir/.env" || { echo "First create $dir/.env on the server, see README" >&2; exit 1; }

docker build --platform "$platform" -f docker/Dockerfile -t nomeat-app:server .
# The previous image stays on the server for a way back
ssh "$host" "if docker image inspect nomeat-app:server >/dev/null 2>&1; then docker tag nomeat-app:server nomeat-app:previous; fi"
docker save -o "${TMPDIR:-/tmp}/nomeat-image.tar" nomeat-app:server
gzip -1 -c "${TMPDIR:-/tmp}/nomeat-image.tar" | ssh "$host" "gunzip | docker load"
scp -q compose.yaml compose.server.yaml "$host:$dir/"
ssh "$host" "cd $dir && docker compose -f compose.yaml -f compose.server.yaml up -d --no-build --wait"
