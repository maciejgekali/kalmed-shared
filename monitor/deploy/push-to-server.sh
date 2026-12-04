#!/usr/bin/env bash
# Sends the committed state of monitor/ from this repository to the machine the monitor runs on.
# Run on the owner's laptop (Git Bash):
#
#   monitor/deploy/push-to-server.sh kalmedmon@<host> [<ssh key>]
#
# The machine needs no access to GitHub and holds no key to this repository: the files travel over
# the SSH connection. Only what is committed is sent (HEAD), never the working copy.
# On the machine: ~/kalmed-monitor/app is replaced as a whole, ~/kalmed-monitor/var (state,
# screenshots) and the secrets file are not touched. node_modules is kept while package-lock.json
# is unchanged; otherwise the script says that `npm ci` is needed.
#
# A target "test:<directory>" runs the machine's part locally with that directory as the home
# (no SSH): for checking this script.

set -euo pipefail

target="${1:?usage: push-to-server.sh <user@host> [<ssh key>]}"
key="${2:-$HOME/.ssh/kalmed_monitor_vps}"
repo="$(git -C "$(dirname "$0")" rev-parse --show-toplevel)"

if [ -n "$(git -C "$repo" status --porcelain -- monitor)" ]; then
  echo "push-to-server: monitor/ has uncommitted changes; commit first, only HEAD is sent" >&2
  exit 1
fi
commit="$(git -C "$repo" rev-parse --short HEAD)"

remote=$(cat <<'REMOTE'
set -eu
umask 027
root="$HOME/kalmed-monitor"
export XDG_RUNTIME_DIR="${XDG_RUNTIME_DIR:-/run/user/$(id -u)}"
state="$(systemctl --user is-active kalmed-monitor.service </dev/null 2>/dev/null || true)"
if [ "$state" = "active" ] || [ "$state" = "activating" ]; then
  echo "push-to-server: a pass is running right now; try again in a few minutes" >&2
  exit 1
fi
rm -rf "$root/app.new" "$root/app.old"
mkdir -p "$root/app.new" "$root/var" "$HOME/tmp"
tar -x -C "$root/app.new"
echo "$commit" > "$root/app.new/COMMIT"
if [ -d "$root/app/monitor/node_modules" ] && cmp -s "$root/app/monitor/package-lock.json" "$root/app.new/monitor/package-lock.json"; then
  mv "$root/app/monitor/node_modules" "$root/app.new/monitor/node_modules"
  modules="kept (package-lock.json unchanged)"
else
  modules="MISSING: run npm ci and the browser install, see deploy/README.md"
fi
if [ -d "$root/app" ]; then mv "$root/app" "$root/app.old"; fi
mv "$root/app.new" "$root/app"
rm -rf "$root/app.old"
echo "on the machine: $root/app is at commit $commit; node_modules: $modules"
REMOTE
)
remote="commit=$commit
$remote"

case "$target" in
  test:*) git -C "$repo" archive --format=tar HEAD monitor | HOME="${target#test:}" bash -c "$remote" ;;
  *) git -C "$repo" archive --format=tar HEAD monitor | ssh -i "$key" -o BatchMode=yes -o IdentitiesOnly=yes "$target" "$remote" ;;
esac
