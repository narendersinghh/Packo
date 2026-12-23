#!/usr/bin/env bash
# packo-deploy [branch or tag]   Builds the newest code beside the running copy, then switches over.
# packo-deploy --back            Returns to the previous release. Database changes stay.
set -euo pipefail
umask 022
[ "$(id -u)" = 0 ] || { echo 'Run this as root.' >&2; exit 1; }
exec 9>/run/packo-deploy.lock
flock -n 9 || { echo 'Another deploy is running.' >&2; exit 1; }
. /etc/packo/deploy.env
. /etc/packo/db.env
root=/srv/packo
cd "$root"

healthy() { for _ in $(seq 20); do curl -fsk -o /dev/null --max-time 5 --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN/up" && return 0; sleep 1; done; return 1; }
switch() { ln -sfn "$1" current.new; mv -T current.new current; systemctl restart packo-web packo-worker || true; }

if [ "${1:-}" = --back ]; then
  now=$(readlink -f current)
  # Release names are dates, so the one before this in the list is the previous release.
  back=$(find "$root/releases" -mindepth 1 -maxdepth 1 -type d | sort | awk -v now="$now" '$0 == now {print last; exit} {last = $0}')
  [ -n "$back" ] || { echo 'There is no earlier release.' >&2; exit 1; }
  switch "$back"; healthy && echo "Back on $(basename "$back")."; exit
fi

ref="${1:-$BRANCH}"
as_build() { runuser -u build -- env HOME=/var/lib/packo-build PATH=/opt/packo/node/bin:/usr/local/bin:/usr/bin:/bin COMPOSER_NO_INTERACTION=1 GIT_SSH_COMMAND='ssh -o StrictHostKeyChecking=accept-new' "$@"; }
as_app() { runuser -u packo -- env HOME=/tmp PATH=/usr/local/bin:/usr/bin:/bin "$@"; }

repo=/var/lib/packo-build/repo.git
[ -d "$repo" ] || as_build git clone -q --bare "$REPO" "$repo"
as_build git --git-dir="$repo" fetch -q --force --tags "$REPO" '+refs/heads/*:refs/heads/*'
new="$root/releases/$(date +%Y%m%d-%H%M%S)"
install -d -o build -g build "$new"
trap 'echo "The deploy failed. The running copy was not touched." >&2; rm -rf "$new"' ERR
as_build git --git-dir="$repo" --work-tree="$new" checkout -q -f "$ref" -- .
cd "$new"
echo "Building $(as_build git --git-dir="$repo" rev-parse --short "$ref")"
# Packages may not run their own install scripts, and the build user cannot read the app's secrets.
as_build composer install -q --no-dev --no-scripts --prefer-dist --classmap-authoritative
as_build npm ci --ignore-scripts --no-audit --no-fund --silent
as_build npm run build --silent
rm -rf node_modules tests storage
ln -s "$root/shared/storage" storage
ln -s "$root/shared/.env" .env
chown -R root:root .
chown packo:packo bootstrap/cache
as_app php artisan package:discover -q
# Tables are changed with an account the running app does not have.
DB_USERNAME=packo_migrate DB_PASSWORD="$MIGRATE_PASSWORD" runuser -u packo -- php artisan migrate --force
# The app may read and write rows, but only add to the audit log.
mysql -N packo -e "SELECT CONCAT('GRANT SELECT, INSERT', IF(table_name = 'audit_logs', '', ', UPDATE, DELETE'), ' ON packo.\`', table_name, '\` TO packo_app@localhost;') FROM information_schema.tables WHERE table_schema = 'packo'" | mysql
as_app php artisan config:cache -q
as_app php artisan route:cache -q
as_app php artisan view:cache -q
chown -R root:packo bootstrap/cache
chmod -R u=rwX,g=rX,o= bootstrap/cache
trap - ERR

cd "$root"
old=$(readlink -f current 2>/dev/null || true)
switch "$new"
if healthy; then
  echo "Packo is running at https://$DOMAIN"
else
  echo 'The new release does not answer.' >&2
  journalctl -u packo-web -n 15 --no-pager >&2 || true
  [ -z "$old" ] || { switch "$old"; echo "Back on $(basename "$old")." >&2; }
  exit 1
fi
# Keep the last five releases.
find "$root/releases" -mindepth 1 -maxdepth 1 -type d | sort | head -n -5 | xargs -r rm -rf
