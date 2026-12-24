# Packo

A CRM for packers and movers in India: leads, follow-ups, surveys, quotations, jobs, LR (bilty), GST invoices and payments.

## What it does

- **Leads**: list and board, import and export, sharing out new leads in turn, saved filters, duplicate numbers, score, photos and files
- **Lead capture**: website form, Facebook and Instagram, Google Ads, IndiaMART, JustDial and Google Sheets
- **Follow-up**: tasks, calendar (also on a phone calendar), next-call screen, call lists, and automations with waits and conditions
- **WhatsApp**: shared inbox, templates, campaigns, reply times, through Meta's official service
- **Survey and quotations**: item list with volume, rate cards, PDF, private customer link with online acceptance and payment, versions
- **Jobs**: vehicles, crew and vendors with clash warnings, dispatch board, packing list, LR, loading slip, car and bike condition report, trip expenses, packing material, storage
- **Delivery**: tracking page for the customer, phone page with PIN for the crew, signature and photos, transit risk, damage claims, feedback
- **Billing**: GST invoices, credit notes, advances, receipts, refunds, Razorpay payment links, reminders, branches
- **Reports**: leads, calls and conversion by person, ads, money, dues and GST, profit of each job
- **AI, only when switched on**: WhatsApp agent that never gives a price, bot flows, assistant for staff, lead summary
- **Call tracker**: an Android app that counts calls with leads ([docs/CALL_TRACKER.md](docs/CALL_TRACKER.md))
- **Design**: each company adds its name and logo below the Packo logo. Packo's own logo, colours and fonts stay the same for everyone
- **Control**: admin, manager and sales roles, two-step login, a log of who did what, and a log of errors for the developer

WhatsApp, Razorpay, email, the lead sources and AI each need the company's own account. An admin adds the keys under Connections. These links are tested with pretend answers only, so try each one with a real account before relying on it.

[PLAN.md](PLAN.md) has the reasons behind these choices. [docs/EXTENDING.md](docs/EXTENDING.md) explains how to add a feature.


## Try everything on your own computer

Set `PRACTICE=true` in `.env`, start the app and the worker, sign in as admin and open **Practice accounts** in the menu. It connects pretend WhatsApp, Razorpay, email, lead sources and AI, so every feature can be tried without any account. You write as the customer, send enquiries, pay a payment link and read the emails that Packo "sent". Nothing leaves the computer. Practice mode refuses to run anywhere but on a developer's computer, and is not installed on a server.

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
