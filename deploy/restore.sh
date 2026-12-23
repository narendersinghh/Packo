#!/usr/bin/env bash
# packo-restore --test             Restores the newest backup into a spare database and checks it.
# packo-restore --replace [id]     Replaces the live database and files with a backup.
set -euo pipefail
umask 077
set -a; . /etc/packo/backup.env; set +a
work=$(mktemp -d /var/lib/packo-backup/restore.XXXXXX)
trap 'rm -rf "$work"' EXIT
sql="$work/var/lib/packo-backup/packo.sql"

case "${1:-}" in
  --test)
    restic check -q
    restic restore -q latest --tag packo --target "$work"
    trap 'rm -rf "$work"; mysql -e "DROP DATABASE IF EXISTS packo_restore_test"' EXIT
    mysql -e 'DROP DATABASE IF EXISTS packo_restore_test; CREATE DATABASE packo_restore_test'
    mysql packo_restore_test < "$sql"
    tables=$(mysql -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'packo_restore_test'")
    live=$(mysql -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'packo'")
    users=$(mysql -N packo_restore_test -e 'SELECT COUNT(*) FROM users')
    leads=$(mysql -N packo_restore_test -e 'SELECT COUNT(*) FROM leads')
    [ "$tables" = "$live" ] && [ "$users" -gt 0 ] || { echo "The backup looks wrong: $tables of $live tables, $users users." >&2; exit 1; }
    grep -q '^APP_KEY=base64:' "$work/srv/packo/shared/.env"
    [ -z "${PING_URL_RESTORE:-}" ] || curl -fsS -m 10 --retry 3 -o /dev/null "$PING_URL_RESTORE"
    echo "The newest backup works: $tables tables, $users users, $leads leads."
    ;;
  --replace)
    read -r -p 'This replaces all live data with the backup. Type REPLACE to go on: ' answer
    [ "$answer" = REPLACE ] || exit 1
    restic restore -q "${2:-latest}" --tag packo --target "$work"
    systemctl stop packo-web
    mysqldump --single-transaction --no-tablespaces packo > "/var/lib/packo-backup/before-restore-$(date +%Y%m%d-%H%M%S).sql"
    mysql packo < "$sql"
    cp -a "$work/srv/packo/shared/storage/app/." /srv/packo/shared/storage/app/
    chown -R packo:packo /srv/packo/shared/storage/app
    # Two-step login secrets can only be read with the key they were saved with.
    key=$(grep '^APP_KEY=' "$work/srv/packo/shared/.env")
    sed -i "s|^APP_KEY=.*|$key|" /srv/packo/shared/.env
    packo-deploy
    ;;
  *) sed -n '2,3s/^# //p' "$0"; exit 1 ;;
esac
