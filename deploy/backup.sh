#!/usr/bin/env bash
# Encrypted backup of the database, uploaded files and settings. Runs every night.
set -euo pipefail
umask 077
set -a; . /etc/packo/backup.env; set +a
dump=/var/lib/packo-backup/packo.sql
trap 'rm -f "$dump"' EXIT   # Never leave a readable copy behind, also when something fails.
restic cat config >/dev/null 2>&1 || restic init -q
restic unlock -q || true   # Only locks left by a backup that was cut off. They would block the clean-up below.
mysqldump --single-transaction --quick --routines --no-tablespaces packo > "$dump"
tail -n 1 "$dump" | grep -q 'Dump completed' || { echo 'The database copy is not complete.' >&2; exit 1; }
restic backup -q --tag packo "$dump" /srv/packo/shared/storage/app /srv/packo/shared/.env --exclude /srv/packo/shared/storage/app/mpdf
restic forget -q --tag packo --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --prune
[ -z "${PING_URL:-}" ] || curl -fsS -m 10 --retry 3 -o /dev/null "$PING_URL"
echo 'Backup finished.'
