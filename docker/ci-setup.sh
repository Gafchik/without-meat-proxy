#!/bin/sh
# Lets GitHub deploy nomeat after a push to main. The owner runs it once: docker/ci-setup.sh SSH_HOST
# Makes a separate key that can only hand over a new nomeat image, and stores it in the secrets of the repository.
# Running it again replaces the key.
set -eu
host=${1:?name the server from ~/.ssh/config}
cd "$(dirname "$0")/.."
gh auth status >/dev/null 2>&1 || { echo "Sign in first: gh auth login" >&2; exit 1; }
repo=$(gh repo view --json nameWithOwner -q .nameWithOwner)

value() { ssh -G "$host" 2>/dev/null | awk -v k="$1" '$1 == k {print $2; exit}'; }
name=$(value hostname) port=$(value port) user=$(value user)
[ "$port" = 22 ] && lookup=$name || lookup="[$name]:$port"

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
ssh-keygen -F "$lookup" | grep -v '^#' > "$tmp/known_hosts" || { echo "Connect to $host once by hand first, so that its key is known" >&2; exit 1; }
ssh-keygen -q -t ed25519 -N '' -C nomeat-ci -f "$tmp/key"

echo "1/3 the server accepts the key, for deploys only"
ssh "$host" 'umask 077; cat > /opt/nomeat/receive.sh.new && chmod 700 /opt/nomeat/receive.sh.new && mv /opt/nomeat/receive.sh.new /opt/nomeat/receive.sh' < docker/receive.sh
printf 'restrict,command="/opt/nomeat/receive.sh" %s\n' "$(cat "$tmp/key.pub")" | ssh "$host" 'set -eu; umask 077; f=$HOME/.ssh/authorized_keys
    cp -p "$f" "$f.new"; { grep -v " nomeat-ci$" "$f" || true; } > "$f.new"
    [ -z "$(tail -c1 "$f.new")" ] || echo >> "$f.new"
    cat >> "$f.new"; mv "$f.new" "$f"'

echo "2/3 checking the key"
try() { ssh -F none -i "$tmp/key" -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile="$tmp/known_hosts" "ssh://$user@$name:$port" "$1" </dev/null 2>&1 || true; }
[ "$(try check)" = "nomeat: ready" ] || { echo "The server did not accept the key" >&2; exit 1; }
try "cat /etc/hostname" | grep -q "can only deploy" || { echo "The key can do more than it should, nothing was sent to GitHub" >&2; exit 1; }

echo "3/3 storing it on GitHub, for the main branch only"
printf '{"deployment_branch_policy":{"protected_branches":false,"custom_branch_policies":true}}' | gh api -X PUT "repos/$repo/environments/production" --input - >/dev/null
gh api "repos/$repo/environments/production/deployment-branch-policies" -q '.branch_policies[].name' | grep -qx main \
    || gh api -X POST "repos/$repo/environments/production/deployment-branch-policies" -f name=main >/dev/null
gh secret set DEPLOY_KEY --env production < "$tmp/key"
gh secret set DEPLOY_KNOWN_HOSTS --env production < "$tmp/known_hosts"
printf 'ssh://%s@%s:%s' "$user" "$name" "$port" | gh secret set DEPLOY_TARGET --env production
gh variable set NOMEAT_DEPLOY --body on

echo "Done. From now on a push to main goes to the server by itself if the tests pass."
echo "To switch it off: gh variable set NOMEAT_DEPLOY --body off"
