# Packo

A CRM for packers and movers in India: leads, follow-ups, surveys, quotations, jobs, LR (bilty), GST invoices and payments.

## What works today (Phase 1)

- **Leads**: list and board, import and export, sharing out new leads in turn, saved filters, duplicate numbers, lead score, photos and files
- **Follow-up**: tasks, calendar, tap to call with the result saved, WhatsApp shortcut
- **Survey**: item list with volume (CFT), by room
- **Quotations**: price calculator, PDF, private customer link with online acceptance, versions
- **Jobs**: dates, vehicle and crew, packing list, LR
- **Billing**: GST invoices, credit notes, advances, receipts, refunds, overdue list
- **Reports**: calls and conversion by person, sources, lost reasons, money still to collect
- **Design**: each company adds its name and logo, shown below the Packo logo, on the customer's quotation page and on PDFs. Packo's own logo, colours and fonts stay the same for everyone
- **Control**: admin, manager and sales roles, two-step login
- **Logs**: who did what and when, and every error anyone meets, sorted and ready to hand to the developer

[PLAN.md](PLAN.md) has the full plan and what comes next.

## Built with

Laravel 13, MySQL 8, React 19 with Inertia 3, Tailwind 4 and FrankenPHP. Sign-in pages, the customer's quotation page and PDFs are plain server pages, so they open fast on any phone.

## Run it on your computer

Needs PHP 8.3 or newer, Composer, Node 24 and MySQL 8 with an empty database.

```bash
composer install && npm ci --ignore-scripts && cp .env.example .env && php artisan key:generate
```

Fill in the `DB_` lines in `.env`. For sample data, also add `DEMO_PASSWORD=` with a password of your choice. Then:

```bash
php artisan migrate --seed && npm run build && php artisan serve
```

Sign in as `admin@demo.example` (admin), `ravi@demo.example` (manager) or `neha@demo.example` (sales).

## Tests

```bash
tests/run.sh
```

Every push also runs these tests on GitHub, checks packages for known security problems, and sets up a complete server from zero, including a backup and a restore.

## Put it on a server

Follow [docs/SERVER.md](docs/SERVER.md).
