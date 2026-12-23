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

# The sign-in page also needs the database, so it shows more than /up does.
healthy() { for _ in $(seq 20); do curl -fsk -o /dev/null --max-time 5 --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN/login" && return 0; sleep 1; done; return 1; }
switch() { ln -sfn "$1" current.new; mv -T current.new current; systemctl restart packo-web packo-worker || true; systemctl start packo-schedule.timer || true; }
as_app() { runuser -u packo -- env HOME=/tmp PATH=/usr/local/bin:/usr/bin:/bin "$@"; }
# Lists kept by the other release may not fit this one.
settle() {
  (cd current && as_app php artisan cache:clear -q) || echo 'The cache could not be emptied. Run: packo-artisan cache:clear' >&2
  systemctl is-active -q packo-worker || echo 'The site works, but background work does not run. See: journalctl -u packo-worker' >&2
}

if [ "${1:-}" = --back ]; then
  now=$(readlink -f current)
  # Release names are dates, so the one before this in the list is the previous release.
  # A release without cached settings was never finished.
  back=$(find "$root/releases" -mindepth 1 -maxdepth 1 -type d | sort | awk -v now="$now" '$0 == now {found = 1} !found' | while read -r d; do [ ! -f "$d/bootstrap/cache/config.php" ] || echo "$d"; done | tail -n 1)
  [ -n "$back" ] || { echo 'There is no earlier release.' >&2; exit 1; }
  switch "$back"
  healthy || { echo "$(basename "$back") does not answer. See: journalctl -u packo-web" >&2; exit 1; }
  settle; echo "Back on $(basename "$back")."; exit
fi

ref="${1:-$BRANCH}"
as_build() { runuser -u build -- env HOME=/var/lib/packo-build PATH=/opt/packo/node/bin:/usr/local/bin:/usr/bin:/bin COMPOSER_NO_INTERACTION=1 GIT_SSH_COMMAND='ssh -o StrictHostKeyChecking=accept-new' "$@"; }

repo=/var/lib/packo-build/repo.git
[ -d "$repo" ] || as_build git clone -q --bare "$REPO" "$repo"
as_build git --git-dir="$repo" fetch -q --force --tags "$REPO" '+refs/heads/*:refs/heads/*'
new="$root/releases/$(date +%Y%m%d-%H%M%S)"
install -d -o build -g build "$new"
changed='The running copy was not touched.'
trap 'echo "The deploy failed. $changed" >&2; rm -rf "$new"; exit 1' ERR INT TERM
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
# Everything that can fail without the database comes before the tables are changed.
as_app php artisan route:cache -q
as_app php artisan view:cache -q
changed='The old code still runs, but some tables may have changed already. Fix the problem and deploy again.'
# A copy from just before the tables change. The newest three stay on the server, readable only for root.
if [ -n "$(mysql -N -e "SHOW TABLES FROM packo LIKE 'migrations'")" ]; then
  (umask 077; mysqldump --single-transaction --routines --no-tablespaces packo | gzip > "/var/lib/packo-backup/before-deploy-$(date +%Y%m%d-%H%M%S).sql.gz")
  find /var/lib/packo-backup -name 'before-deploy-*.sql.gz' | sort | head -n -3 | xargs -r rm -f
fi
# Tables are changed with an account the running app does not have.
DB_USERNAME=packo_migrate DB_PASSWORD="$MIGRATE_PASSWORD" runuser -u packo -- php artisan migrate --force
# The app may read and write rows, but only add to the audit log.
mysql -N packo -e "SELECT CONCAT('GRANT SELECT, INSERT', IF(table_name = 'audit_logs', '', ', UPDATE, DELETE'), ' ON packo.\`', table_name, '\` TO packo_app@localhost;') FROM information_schema.tables WHERE table_schema = 'packo'" | mysql
as_app php artisan config:cache -q
chown -R root:packo bootstrap/cache
chmod -R u=rwX,g=rX,o= bootstrap/cache
trap - ERR INT TERM

cd "$root"
old=$(readlink -f current 2>/dev/null || true)
switch "$new"
if healthy; then
  settle
  echo "Packo is running at https://$DOMAIN"
else
  echo 'The new release does not answer.' >&2
  journalctl -u packo-web -n 15 --no-pager >&2 || true
  # Removed, so that --back never returns to a release that does not work.
  [ -z "$old" ] || { switch "$old"; rm -rf "$new"; echo "Back on $(basename "$old")." >&2; }
  exit 1
fi
# Keep the last five releases.
find "$root/releases" -mindepth 1 -maxdepth 1 -type d | sort | head -n -5 | xargs -r rm -rf
