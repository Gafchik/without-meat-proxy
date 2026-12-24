#!/bin/sh
# Runs on the server: takes new commits from GitHub, builds the image and starts it. No tests, no GitHub Actions.
# Once, as root:  git clone https://github.com/Gafchik/without-meat-proxy /opt/nomeat/src && /opt/nomeat/src/docker/autodeploy.sh install
# Then a systemd timer calls it every minute. Log: journalctl -u nomeat-deploy
# The server is shared with other projects: touch only nomeat, never run a general docker prune here.
set -eu

dir=${NOMEAT_DIR:-/opt/nomeat}
src=$dir/src
branch=${NOMEAT_BRANCH:-main}
builder=nomeat
label=nomeat.autodeploy=1
deployed=$dir/.deployed-commit
failed=$dir/.failed-commit

compose() {
    (cd "$dir" && timeout 600 docker compose -f compose.yaml -f compose.server.yaml "$@")
}

install() {
    test -f "$dir/.env" || { echo "First create $dir/.env, see README" >&2; exit 1; }
    docker buildx version >/dev/null || { echo "Install docker-buildx-plugin first" >&2; exit 1; }
    free=$(awk '/^(MemAvailable|SwapFree):/ { kb += $2 } END { print int(kb / 1024) }' /proc/meminfo)
    test "$free" -ge 2048 || { echo "Only $free MB of memory and swap are free, a build needs 2048. Add swap first" >&2; exit 1; }
    disk=$(df -Pm "$(docker info -f '{{.DockerRootDir}}')" | awk 'NR == 2 { print $4 }')
    test "$disk" -ge 5120 || { echo "Only $disk MB of disk are free, builds and their cache need 5120" >&2; exit 1; }

    cat > /etc/systemd/system/nomeat-deploy.service <<UNIT
[Unit]
Description=Deploy new commits of nomeat
After=docker.service network-online.target
Wants=network-online.target

[Service]
Type=oneshot
# docker keeps the list of builders in the home folder
Environment=HOME=/root
ExecStart=$src/docker/autodeploy.sh
TimeoutStartSec=45min
UNIT
    cat > /etc/systemd/system/nomeat-deploy.timer <<UNIT
[Unit]
Description=Look for new commits of nomeat every minute

[Timer]
OnActiveSec=1s
OnUnitInactiveSec=1min
AccuracySec=5s

[Install]
WantedBy=timers.target
UNIT
    systemctl daemon-reload
    systemctl enable --now nomeat-deploy.timer
    echo "Done. The first build has started, watch it: journalctl -fu nomeat-deploy"
}

build() {
    # Its own builder with a memory limit and a low share of the processor, so a build does not slow the neighbours
    docker buildx inspect "$builder" >/dev/null 2>&1 || docker buildx create --name "$builder" --driver docker-container \
        --driver-opt memory=1g --driver-opt memory-swap=3g --driver-opt cpu-shares=256 >/dev/null
    docker buildx build --builder "$builder" --load --progress plain --label "$label" -f "$src/docker/Dockerfile" -t nomeat-app:next "$src"
}

# The others start only after app is healthy, so this fails when the new version does not work.
# --wait is not used: some versions of compose fail on containers without a healthcheck
start() {
    cp "$src/compose.yaml" "$src/compose.server.yaml" "$dir/" &&
        compose up -d --no-build
}

# Only images with our label that lost their name, and only the cache of our own builder
clean() {
    docker image prune --force --filter "label=$label" >/dev/null 2>&1 || true
    docker buildx prune --builder "$builder" --force --filter until=168h >/dev/null 2>&1 || true
}

deploy() {
    # The same lock as in receive.sh, so two deploys never overlap
    exec 9> "$dir/.deploy.lock"
    flock -n 9 || return 0
    git -C "$src" fetch --quiet origin "$branch"
    commit=$(git -C "$src" rev-parse FETCH_HEAD)
    test "$commit" != "$(cat "$deployed" 2>/dev/null)" || return 0
    # A commit that did not start waits for the next one. A failed build is tried again in 15 minutes, it may be the network
    if grep -q "^start $commit" "$failed" 2>/dev/null; then return 0; fi
    if grep -q "^build $commit" "$failed" 2>/dev/null && test -n "$(find "$failed" -mmin -15)"; then return 0; fi

    echo "Deploying $commit"
    before=$(cat "$deployed" 2>/dev/null || git -C "$src" rev-parse HEAD)
    git -C "$src" reset --quiet --hard "$commit"
    if ! build; then
        echo "build $commit" > "$failed"
        echo "Build of $commit failed, the old version keeps running" >&2
        exit 1
    fi

    if docker image inspect nomeat-app:server >/dev/null 2>&1; then docker tag nomeat-app:server nomeat-app:previous; fi
    docker tag nomeat-app:next nomeat-app:server
    docker rmi nomeat-app:next >/dev/null

    if ! start; then
        echo "start $commit" > "$failed"
        compose logs --tail 50 app >&2 || true
        echo "$commit did not start, going back to the previous version" >&2
        docker image inspect nomeat-app:previous >/dev/null 2>&1 || exit 1
        docker tag nomeat-app:previous nomeat-app:server
        git -C "$src" reset --quiet --hard "$before"
        start
        clean
        exit 1
    fi

    echo "$commit" > "$deployed"
    rm -f "$failed"
    echo "Deployed $commit"
    clean
}

case "${1:-}" in
    install) install ;;
    "") deploy ;;
    *) echo "Usage: $0 [install]" >&2; exit 1 ;;
esac
