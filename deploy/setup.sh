#!/usr/bin/env bash
# Turns a fresh Ubuntu 24.04 server into a locked-down Packo server.
# Safe to run again: it keeps existing passwords and data.
#
#   DOMAIN=crm.example.com REPO=https://github.com/owner/Packo.git bash deploy/setup.sh
set -euo pipefail

: "${DOMAIN:?Set DOMAIN, for example DOMAIN=crm.example.com}"
: "${REPO:?Set REPO, the git address of the Packo code}"
BRANCH="${BRANCH:-main}"
TLS_INTERNAL="${TLS_INTERNAL:-}"   # Only for tests: a self-made certificate instead of a real one.

# A copy kept among the releases of the Packo repository. FrankenPHP itself replaces its file every night.
FRANKENPHP_VERSION=1.14.2
FRANKENPHP_SHA=241f2c595e7fb1b449e2952632ea35250073ca47e2d8a7f286dca6efd94d16b7
COMPOSER_VERSION=2.11.4
COMPOSER_SHA=564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de
NODE_VERSION=24.20.0
NODE_SHA=2f2c0da162318f0de47665410c7c8c2ed3d36c8f3105de4bbc61176c70a7cbf2

here=$(cd "$(dirname "$0")" && pwd)
say() { printf '\n== %s\n' "$*"; }
die() { printf 'Stopped: %s\n' "$*" >&2; exit 1; }
secret() { openssl rand -hex 24; }

[ "$(id -u)" = 0 ] || die 'run this as root.'
. /etc/os-release
[ "$ID-$VERSION_ID" = ubuntu-24.04 ] || die "this needs Ubuntu 24.04, this server has $PRETTY_NAME."
[ "$(uname -m)" = x86_64 ] || die 'this needs an x86_64 server.'
[[ "$DOMAIN" =~ ^[a-zA-Z0-9.-]+$ ]] || die 'DOMAIN looks wrong.'
# Passwords for SSH are switched off below. Without a key that would lock you out.
grep -qE '^(ssh-|ecdsa-|sk-)' /root/.ssh/authorized_keys 2>/dev/null || die 'add your SSH key to root first (see docs/SERVER.md, step 2).'

say 'Indian time'
# Backups, planned work and the restart after updates are set to the quiet hours of the night in India.
timedatectl set-timezone Asia/Kolkata

say 'System updates and packages'
export DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a
apt-get update -q
apt-get upgrade -yq
apt-get install -yq --no-install-recommends ca-certificates curl git openssl xz-utils ufw fail2ban python3-systemd unattended-upgrades mysql-server redis-server restic

say 'Users'
# build: downloads and builds the code. packo: runs it. Neither can log in, and packo cannot change the code.
id build >/dev/null 2>&1 || useradd --system --create-home --home-dir /var/lib/packo-build --shell /usr/sbin/nologin build
id packo >/dev/null 2>&1 || useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin packo
install -d -m 755 /srv/packo /srv/packo/releases
install -d -m 750 -o root -g packo /srv/packo/shared
install -d -m 700 /etc/packo /var/lib/packo-backup
for d in app app/private app/public framework framework/cache framework/cache/data framework/sessions framework/views logs caddy; do
  install -d -m 750 -o packo -g packo "/srv/packo/shared/storage/$d"
done
chown packo:packo /srv/packo/shared/storage

fetch() { # address, checksum, file
  if ! echo "$2  $3" | sha256sum -c --status 2>/dev/null; then
    curl -fsSL --retry 3 --connect-timeout 20 --speed-time 60 --speed-limit 1000 -o "$3.new" "$1"
    echo "$2  $3.new" | sha256sum -c --status || die "the download $1 does not match its checksum."
    mv "$3.new" "$3"
  fi
}
say 'FrankenPHP (web server and PHP), Composer and Node'
install -d -m 755 /opt/packo
fetch "https://github.com/narendersinghh/Packo/releases/download/frankenphp-$FRANKENPHP_VERSION-${FRANKENPHP_SHA:0:12}/frankenphp-linux-x86_64" "$FRANKENPHP_SHA" /opt/packo/frankenphp
fetch "https://getcomposer.org/download/$COMPOSER_VERSION/composer.phar" "$COMPOSER_SHA" /opt/packo/composer.phar
fetch "https://nodejs.org/dist/v$NODE_VERSION/node-v$NODE_VERSION-linux-x64.tar.xz" "$NODE_SHA" /opt/packo/node.tar.xz
[ "$(/opt/packo/node/bin/node -v 2>/dev/null)" = "v$NODE_VERSION" ] || { rm -rf /opt/packo/node; mkdir /opt/packo/node; tar -xJf /opt/packo/node.tar.xz -C /opt/packo/node --strip-components=1 --no-same-owner; }
chmod 755 /opt/packo/frankenphp
printf '#!/bin/sh\nexec /opt/packo/frankenphp php-cli "$@"\n' > /usr/local/bin/php
printf '#!/bin/sh\nPHP_BINARY=/usr/local/bin/php exec /usr/local/bin/php /opt/packo/composer.phar "$@"\n' > /usr/local/bin/composer
chmod 755 /usr/local/bin/php /usr/local/bin/composer

say 'Database'
mem=$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)
cat > /etc/mysql/mysql.conf.d/zz-packo.cnf <<CNF
[mysqld]
bind-address = 127.0.0.1
mysqlx = 0
local_infile = 0
innodb_buffer_pool_size = $((mem * 35 / 100))M
innodb_redo_log_capacity = 512M
max_connections = 100
slow_query_log = 1
long_query_time = 0.5
CNF
systemctl restart mysql
[ -f /etc/packo/db.env ] || (umask 077; printf 'APP_PASSWORD=%s\nMIGRATE_PASSWORD=%s\nREDIS_PASSWORD=%s\n' "$(secret)" "$(secret)" "$(secret)" > /etc/packo/db.env)
. /etc/packo/db.env
# Two accounts: the running app cannot change tables, and cannot rewrite the audit log (see deploy.sh).
mysql <<SQL
CREATE DATABASE IF NOT EXISTS packo CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS packo_app@localhost IDENTIFIED BY '$APP_PASSWORD';
CREATE USER IF NOT EXISTS packo_migrate@localhost IDENTIFIED BY '$MIGRATE_PASSWORD';
ALTER USER packo_app@localhost IDENTIFIED BY '$APP_PASSWORD';
ALTER USER packo_migrate@localhost IDENTIFIED BY '$MIGRATE_PASSWORD';
GRANT ALL ON packo.* TO packo_migrate@localhost;
SQL

say 'Cache'
sed -i '/^# packo$/,$d' /etc/redis/redis.conf
cat >> /etc/redis/redis.conf <<CONF
# packo
bind 127.0.0.1
requirepass $REDIS_PASSWORD
maxmemory 256mb
maxmemory-policy allkeys-lru
CONF
chmod 640 /etc/redis/redis.conf
systemctl restart redis-server

say 'App settings'
env=/srv/packo/shared/.env
if [ ! -f "$env" ]; then
  (umask 077; sed -e "s|@DOMAIN@|$DOMAIN|g" -e "s|@KEY@|base64:$(openssl rand -base64 32)|" -e "s|@DB_PASSWORD@|$APP_PASSWORD|" -e "s|@REDIS_PASSWORD@|$REDIS_PASSWORD|" "$here/env.production" > "$env")
fi
chown root:packo "$env"; chmod 640 "$env"

say 'Web server'
install -m 644 "$here/php.ini" /etc/packo-php.ini
sed -e "s|@DOMAIN@|$DOMAIN|g" "$here/Caddyfile" > /etc/packo-Caddyfile
[ -z "$TLS_INTERNAL" ] || sed -i 's|# @TLS@|tls internal|' /etc/packo-Caddyfile
chmod 644 /etc/packo-Caddyfile
install -m 755 "$here/deploy.sh" /usr/local/sbin/packo-deploy
install -m 755 "$here/backup.sh" /usr/local/sbin/packo-backup
install -m 755 "$here/restore.sh" /usr/local/sbin/packo-restore
install -m 755 "$here/artisan.sh" /usr/local/sbin/packo-artisan
install -m 644 "$here"/systemd/* /etc/systemd/system/
printf 'REPO=%q\nBRANCH=%q\nDOMAIN=%q\n' "$REPO" "$BRANCH" "$DOMAIN" > /etc/packo/deploy.env
[ -f /etc/packo/backup.env ] || (umask 077; sed "s|@PASSWORD@|$(secret)|" "$here/backup.env" > /etc/packo/backup.env)
systemctl daemon-reload
systemctl enable -q packo-web packo-worker packo-schedule.timer packo-backup.timer packo-restore-test.timer
systemctl start packo-backup.timer packo-restore-test.timer

say 'Firewall and sign-in protection'
ufw default deny incoming >/dev/null
ufw default allow outgoing >/dev/null
ufw limit 22/tcp >/dev/null
ufw allow 80/tcp >/dev/null
ufw allow 443/tcp >/dev/null
ufw allow 443/udp >/dev/null
ufw --force enable
# The name starts with 00 so that it wins over the hosting company's own file, which often allows passwords.
cat > /etc/ssh/sshd_config.d/00-packo.conf <<'CONF'
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin prohibit-password
MaxAuthTries 3
LoginGraceTime 20
X11Forwarding no
AllowAgentForwarding no
CONF
install -d -m 755 /run/sshd
sshd -t
systemctl reload ssh 2>/dev/null || systemctl restart ssh
cat > /etc/fail2ban/jail.d/packo.conf <<'CONF'
[sshd]
enabled = true
backend = systemd
maxretry = 4
findtime = 10m
bantime = 1h
bantime.increment = true
CONF
systemctl enable -q fail2ban
systemctl restart fail2ban
cat > /etc/apt/apt.conf.d/52packo-updates <<'CONF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
Unattended-Upgrade::Automatic-Reboot "true";
Unattended-Upgrade::Automatic-Reboot-Time "04:30";
Unattended-Upgrade::Remove-Unused-Dependencies "true";
CONF
cat > /etc/sysctl.d/60-packo.conf <<'CONF'
net.ipv4.conf.all.accept_redirects = 0
net.ipv6.conf.all.accept_redirects = 0
net.ipv4.conf.all.send_redirects = 0
net.ipv4.tcp_syncookies = 1
kernel.dmesg_restrict = 1
kernel.kptr_restrict = 2
fs.suid_dumpable = 0
net.core.rmem_max = 7500000
net.core.wmem_max = 7500000
vm.swappiness = 10
CONF
sysctl -q --system >/dev/null
if [ -z "$(swapon --noheadings)" ]; then
  fallocate -l 2G /swapfile && chmod 600 /swapfile && mkswap -q /swapfile && swapon /swapfile
  grep -q '^/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi

# A private repository needs a read-only key of this server's own.
if [[ "$REPO" == git@* ]]; then
  key=/var/lib/packo-build/.ssh/id_ed25519
  install -d -m 700 -o build -g build /var/lib/packo-build/.ssh
  [ -f "$key" ] || runuser -u build -- ssh-keygen -q -t ed25519 -N '' -C "packo@$DOMAIN" -f "$key"
  say 'Add this as a read-only deploy key in the GitHub repository (Settings, Deploy keys)'
  cat "$key.pub"
fi
say 'Done. Next: packo-deploy'
