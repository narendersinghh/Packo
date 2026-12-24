# Putting Packo on a VPS

About 30 minutes. You need a VPS with **Ubuntu 24.04** and at least 4 GB of memory (Hostinger KVM 2 is enough), and a domain or subdomain such as `crm.yourcompany.com`.

## 1. Point the domain at the server

At your domain company, add an **A record** for `crm` with the server's IP address. Remove any AAAA record for the same name unless it is this server's IPv6 address.

## 2. Make an SSH key and give it to the server

The setup switches off password sign-in for SSH, so a key is needed first. On your own computer:

```bash
ssh-keygen -t ed25519
```

```bash
ssh-copy-id root@YOUR_SERVER_IP
```

Check that `ssh root@YOUR_SERVER_IP` now works without the server password. Keep a copy of the key file somewhere safe: without it, the only way in is your hosting company's web console.

## 3. Run the setup

On the server:

```bash
git clone https://github.com/narendersinghh/Packo.git /root/packo && cd /root/packo
```

```bash
DOMAIN=crm.yourcompany.com REPO=https://github.com/narendersinghh/Packo.git bash deploy/setup.sh
```

If the repository is private, use `REPO=git@github.com:narendersinghh/Packo.git`. The setup then prints a key to add on GitHub under Settings, Deploy keys. Leave "Allow write access" off. To get the first copy onto the server, use `scp -r` from your computer instead of `git clone`.

## 4. Start Packo

```bash
packo-deploy
```

```bash
packo-artisan packo:company
```

The second command asks for the company and the first admin, then shows a link to choose the password. The https certificate is made automatically.

## 5. Send backups somewhere else

Until you do this, backups stay on the same server and are lost with it. Edit `/etc/packo/backup.env`: the file explains how to use Backblaze B2 or Cloudflare R2. **Copy the `RESTIC_PASSWORD` line to a safe place outside the server.** Without it, nobody can open the backups. Then:

```bash
packo-backup && packo-restore --test
```

## 6. Check everything

```bash
bash /root/packo/deploy/check.sh
```

Every line should start with `ok`.

## Day to day

| To do this | Run this on the server |
|---|---|
| Install the newest version | `packo-deploy` |
| Go back to the version before | `packo-deploy --back` |
| See errors | In Packo, open Logs, then Errors. If Packo itself does not open: `journalctl -u packo-web -n 100` |
| Bring back a backup | `packo-restore --replace` |
| See background work | `journalctl -u packo-worker -n 100` |
| Change email or other settings | edit `/srv/packo/shared/.env`, then `packo-deploy` |

Going back does not undo database changes. Before every update Packo saves a copy of the database in `/var/lib/packo-backup/before-deploy-...sql.gz` and keeps the newest three.

## How it is protected

- Only ports 22, 80 and 443 are open. The database and cache answer only on the server itself.
- SSH accepts keys only, and blocks addresses that keep guessing.
- The web app runs as its own user, without the right to change its code, start other programs or alter tables. It can add to the audit log but not edit it.
- Admins and managers must use two-step login. Repeated wrong passwords are slowed down.
- Customer links are long random codes, stored only as fingerprints, and stop working when the quotation expires.
- Backups are encrypted, made every night and test-restored every month.

## What needs you

- **Connections**: sign in as an admin and open Connections. Each service there lists what to copy from where. Try each one with your own number or a small amount first.
- **Ubuntu, MySQL and Redis** update themselves, and the server restarts at 4:30 am when an update needs it.
- **FrankenPHP (PHP and the web server) does not.** About once a month, look at its [releases](https://github.com/php/frankenphp/releases). To update, open Actions on GitHub, choose "Keep a copy of FrankenPHP", press Run workflow and type the version. It checks who built the file and keeps a copy among this repository's releases. Put the two lines it shows into `deploy/setup.sh`, let the checks on GitHub pass, then run the setup and `packo-deploy` again.
- **Laravel and other packages**: GitHub opens update suggestions every week. Merge them when the checks are green, then run `packo-deploy`.
