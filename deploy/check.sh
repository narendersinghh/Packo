#!/usr/bin/env bash
# Checks a running Packo server: the site, the locks around it, and that a backup can be restored.
set -uo pipefail
. /etc/packo/deploy.env; . /etc/packo/db.env
bad=0
ok() { if eval "$2" >/dev/null 2>&1; then echo "ok   $1"; else echo "BAD  $1"; bad=1; fi; }
get() { curl -sk --max-time 20 --resolve "$DOMAIN:443:127.0.0.1" --resolve "$DOMAIN:80:127.0.0.1" "$@"; }
code() { get -o /dev/null -w '%{http_code}' "$@"; }
headers=$(get -D - -o /dev/null "https://$DOMAIN/login" | tr -d '\r')
has() { grep -qiE "$1" <<<"$headers"; }

ok 'the site answers' '[ "$(code "https://$DOMAIN/up")" = 200 ]'
ok 'the sign-in page opens' '[ "$(code "https://$DOMAIN/login")" = 200 ]'
ok 'plain http moves to https' '[[ "$(code "http://$DOMAIN/")" = 30[18] ]]'
ok 'pages need a sign-in' '[ "$(code "https://$DOMAIN/leads")" = 302 ]'
ok 'settings file is not public' '[ "$(code "https://$DOMAIN/.env")" = 404 ]'
ok 'code is not public' '[ "$(code "https://$DOMAIN/../composer.json" --path-as-is)" != 200 ]'
ok 'browsers are told to use https only' 'has "^strict-transport-security: max-age=31536000"'
ok 'unknown scripts are blocked' 'has "^content-security-policy:.*script-src .self. .nonce-" && ! has "unsafe-inline"'
ok 'the page cannot be framed' 'has "^x-frame-options: DENY"'
ok 'server software is not named' '! has "^(server|x-powered-by):"'
ok 'cookies are locked down' 'has "^set-cookie: .*session.*secure; httponly; samesite=lax"'
ok 'guessing passwords is slowed' 'for i in 1 2 3 4 5 6 7 8 9 10 11 12; do last=$(j=$(mktemp); t=$(get -c $j "https://$DOMAIN/login" | grep -oP "name=\"_token\" value=\"\K[^\"]+" | head -1); get -b $j -o /dev/null -w "%{http_code}" --data-urlencode "_token=$t" -d "email=nobody@example.com&password=wrong" "https://$DOMAIN/login"; rm -f $j); done; [ "$last" = 429 ]'

ok 'background work runs' 'systemctl is-active packo-worker'
ok 'planned work runs' 'systemctl is-active packo-schedule.timer && systemctl start packo-schedule.service'
ok 'the app does not run as root' '[ "$(ps -o user= -p "$(systemctl show -P MainPID packo-web)")" = packo ]'
ok 'the app cannot change its own code' '! runuser -u packo -- touch /srv/packo/current/public/index.php'
ok 'the app cannot read the table-changing password' '! runuser -u packo -- cat /etc/packo/db.env'
ok 'the building account cannot read secrets' '! runuser -u build -- cat /srv/packo/shared/.env'
app() { MYSQL_PWD="$APP_PASSWORD" mysql -upacko_app packo -e "$1"; }
ok 'the app can read its data' 'app "SELECT COUNT(*) FROM users"'
ok 'the app cannot remove tables' '! app "DROP TABLE cache"'
ok 'the app cannot rewrite the audit log' '! app "DELETE FROM audit_logs WHERE id = 0" && ! app "UPDATE audit_logs SET ip = NULL WHERE id = 0"'
ok 'the database is not reachable from outside' '! ss -Hltn | grep -E ":(3306|33060|6379)" | grep -vE "127\.0\.0\.1|\[::1\]"'
ok 'the cache needs a password' 'redis-cli ping | grep -q NOAUTH'

ok 'SSH refuses passwords' 'sshd -T | grep -qx "passwordauthentication no"'
ok 'the firewall is on' 'ufw status verbose | grep -q "Status: active" && ufw status verbose | grep -q "deny (incoming)"'
ok 'SSH guessing is blocked' 'fail2ban-client status sshd'
ok 'security updates install themselves' 'apt-config dump | grep -q "APT::Periodic::Unattended-Upgrade \"1\""'
ok 'the nightly backup is planned' 'systemctl is-active packo-backup.timer'

mysql -N packo -e 'SELECT COUNT(*) FROM users' | grep -qx 0 && packo-artisan packo:company 'Server Check' 'Check' "check-$(date +%s)@example.com" >/dev/null
ok 'a backup can be made' 'systemctl start packo-backup'
if out=$(packo-restore --test 2>&1); then echo "ok   $out"; else echo "BAD  $out"; bad=1; fi
systemd-analyze security packo-web --no-pager 2>/dev/null | tail -1
exit $bad
