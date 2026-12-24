#!/bin/sh
# Lives on the server as /opt/nomeat/receive.sh and is the only thing the key of GitHub can run:
# it takes a new nomeat image and starts it. Anybody who can push may send an image, so nothing else
# is accepted from there: no other image names, and no compose files, which could open the whole server.
set -eu
dir=${1:-/opt/nomeat}
request=${SSH_ORIGINAL_COMMAND:-}
fail() { echo "nomeat: $1" >&2; exit 1; }

[ "$request" = check ] && { echo "nomeat: ready"; exit 0; }
sum=${request#deploy }
case "$request" in "deploy "*) ;; *) fail "this key can only deploy nomeat" ;; esac
case "$sum" in *[!0-9a-f]* | '') fail "this key can only deploy nomeat" ;; esac

cd "$dir"
umask 077
exec 9> .deploy.lock
flock -w 900 9 || fail "another deploy is still running"

[ "$(cat compose.yaml compose.server.yaml | sha256sum | cut -d' ' -f1)" = "$sum" ] \
    || fail "compose files have changed. They decide what a container may touch, so the owner deploys them by hand: docker/deploy.sh"
[ "$(df -Pk . | awk 'NR==2 {print $4}')" -gt 4000000 ] || fail "less than 4 GB of free disk space"

tmp=$(mktemp -d "$dir/.incoming.XXXXXX")
trap 'rm -rf "$tmp"' EXIT
head -c 1500000000 > "$tmp/image.tar.gz"

# docker load would also replace images of other projects if the archive named them
python3 -I - "$tmp/image.tar.gz" <<'PY' || fail "the archive is not a single nomeat image"
import json, sys, tarfile
found = {}
with tarfile.open(sys.argv[1], 'r:gz') as tar:
    for member in tar:
        name = member.name.removeprefix('./')
        if name in ('manifest.json', 'index.json', 'repositories'):
            assert name not in found and member.isfile() and member.size < 1_000_000
            found[name] = json.load(tar.extractfile(member))
manifest = found['manifest.json']
assert len(manifest) == 1 and manifest[0]['RepoTags'] == ['nomeat-app:ci']
assert found.get('repositories', {}).keys() <= {'nomeat-app'}
for entry in found.get('index.json', {}).get('manifests', []):
    notes = entry.get('annotations', {})
    assert notes.get('io.containerd.image.name', 'docker.io/library/nomeat-app:ci') == 'docker.io/library/nomeat-app:ci'
    assert notes.get('org.opencontainers.image.ref.name', 'ci') in ('ci', 'nomeat-app:ci', 'docker.io/library/nomeat-app:ci')
PY

docker load -q -i "$tmp/image.tar.gz" >/dev/null
# The others start only after app is healthy, so this fails when the new version does not work
start() { docker compose -f compose.yaml -f compose.server.yaml up -d --no-build </dev/null; }

# The previous image stays for a way back, the one before it is not needed any more
docker image rm nomeat-app:previous >/dev/null 2>&1 || true
docker tag nomeat-app:server nomeat-app:previous
docker tag nomeat-app:ci nomeat-app:server
docker image rm nomeat-app:ci >/dev/null

if start; then
    echo "nomeat: the new version is running"
else
    docker compose -f compose.yaml -f compose.server.yaml logs --tail 30 app >&2 || true
    docker tag nomeat-app:previous nomeat-app:server
    start || fail "the new version did not start, and neither did the previous one"
    fail "the new version did not start, the previous one is running again. Changes to the database, if there were any, stayed"
fi
