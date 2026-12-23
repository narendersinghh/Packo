# Packo: plan for a packers and movers CRM

Status, 24 December 2026: all five phases are built and tested. Still to prove: a real VPS, a real phone for the call tracker, and real accounts for WhatsApp, Razorpay, email, the lead sources and AI, which are tested with pretend answers only. See [README.md](README.md) and [docs/SERVER.md](docs/SERVER.md).

## 1. Decision

Packo runs on a VPS. Security and speed come first. One Laravel application holds all rules and permissions; the screen technology is chosen by the kind of page.

| Part of Packo | Technology | Why |
|---|---|---|
| Core, permissions, billing rules | Laravel 13 | One place enforces every rule |
| Working screens: dashboard, leads, survey, quotation, jobs, invoices, reports | React + TypeScript through Inertia | Fast page changes and rich editing without a separate API to secure |
| Login, customer quotation link, tracking link | Server-rendered Blade pages | Very small pages that open fast on a customer's phone |
| PDFs | mPDF, made on the server | No browser process on the server |
| Web server | FrankenPHP (Caddy) with OPcache | PHP and HTTPS in one program |
| Database | MySQL 8 | Reliable for billing and job data |
| Cache | Redis | Keeps repeated work out of the database |
| Sessions | MySQL | Lets people see their devices and lets admins sign staff out at once |
| Background jobs | Laravel queue in MySQL, one worker, and a timer every minute | Work is saved together with the change that caused it, so none is lost |
| WhatsApp inbox | Short checks every few seconds while the page is open | Feels live, without another server program to run and protect |
| Call tracker | Small Kotlin Android app | Only a native app can read call history |

Two screen technologies are the limit. Each extra one adds download size, upkeep and more code to keep secure.

### Security

- Two-step login, strong password rules, login rate limits, session list and sign-out
- Permissions checked on the server for every record; company data kept apart in every query
- Customer links use long random tokens, stored only as hashes, with an expiry date
- Strict browser security headers, HTTPS only, secure cookies
- Private file storage; uploads checked by type and size
- Audit log of sign-ins and of changes to money, stages, users and settings
- Server: SSH keys only, firewall, automatic security updates, blocked repeat attackers, database closed to the internet, app runs without administrator rights
- Encrypted daily backups stored away from the server, with a restore test
- Automatic checks for known vulnerable packages on every change

### Performance

- Database indexes for every list and filter; pages load only the columns they show
- Each screen's code loads only when it is opened
- Slow work, such as sending messages, runs in the background
- Target: normal pages answered by the server in under 200 ms, checked with 10,000 leads

### Hosting

Start with 2 CPU and 8 GB memory (Hostinger KVM 2: Rs 799 a month on a 24-month prepay, renewing at Rs 1,199). Someone must own updates and backup checks.

## 2. What the two reference products are

**GitHub repo (super-packers-movers-crm).** A well-made screen demo. All data sits in one browser; there is no server or login. WhatsApp, email, AI agents, voice calls and integrations are simulated. It has no licence file, so its code should not be copied. Packo will match the features with its own code.

**Autoli.** A working, general sales CRM: WhatsApp, calling, AI and billing. It is not built for movers. There is no survey, item list, volume, job, truck, crew or LR.

**The gap Packo should fill** is everything between "lead" and "invoice" in a moving company.

## 3. Include

Source: R = GitHub repo, A = Autoli, N = new for movers.

### Leads and follow-up
- Lead list and drag board, saved filters, columns, bulk actions, import and export (R, A)
- Stages, sources, lost reasons, custom fields (R, A)
- Duplicate check by phone on every entry route, including imports (R, A)
- Round-robin assignment that skips people who are away (R, A)
- Timeline, notes, calls, rating, lead score, next follow-up (R, A)
- Tasks, reminders, reschedule all, calendar, activity feed (R, A)
- Both addresses with PIN code, floor, lift, parking and truck access; move type; home size; date or date range (N)

### Survey, quotation and booking
- Survey booking: visit, video call or photos (N)
- Item list by room with quantity and volume (CFT), from an editable item library (N)
- Rate calculator: volume, distance, floors, packing, labour, vehicle, insurance (N)
- Quotation with versions, PDF, and a link where the customer accepts (R, A, N)
- Booking advance before any invoice exists (N)

### Jobs and operations
- Job created from an accepted quotation: packing, loading, transit, delivery (N)
- Truck, driver and crew assignment with clash warnings (N)
- Hired vehicles and vendors with amounts payable (N)
- LR / bilty, packing list, vehicle condition report, delivery proof with signature and photos (N)
- Trip expenses and profit per job (N)
- Customer tracking link (N)
- Damage claims, storage, branches (N)

### Billing
- GST invoice with SAC, place of supply, CGST/SGST or IGST (R, A, N)
- Numbering by financial year, credit notes, locked issued invoices (N)
- Payments, receipts, part payments, ageing, revenue report (R, A)
- Packing material with simple stock (R, A)
- Razorpay payment links and payment reminders (R, A)

### WhatsApp, calling and email
- Shared inbox, templates, canned replies, media, opt-out, 24-hour window rules (R, A)
- Campaigns with recipient list, failure reasons, retry and cost (R, A)
- Bot flows with real branching (R, A)
- WhatsApp AI agent that collects move details, never quotes a price, and hands over to a person (R, A)
- Tap to call, call history, call lists and next-call prompts; recording only if Exotel is added (R, A)
- AI call summary and next steps, only if Exotel recording is added (A)
- Mailbox, email templates (R, A)

### Lead capture
- Website form, Facebook/Instagram Lead Ads, Google Ads forms, IndiaMART, JustDial, Google Sheets (R, A)

### Management
- Dashboard, lead reports, ad source report, leaderboard, call and WhatsApp analytics (R, A)
- Roles enforced on the server, audit log, handover when someone leaves (R, A, N)
- Google reviews and post-move feedback (A, N)
- Automations: trigger, conditions, several steps (R, A)
- Assistant that finds records and drafts messages; changes need approval (R, A)
- Backup and restore, dark mode (R, A)

## 4. Leave out

| Feature | From | Reason |
|---|---|---|
| MagicBricks, 99acres, Housing.com | A | Property buyer enquiries, not moving enquiries |
| Shopify and abandoned carts | R, A | For online shops |
| Coupons | A | A quotation discount covers it |
| Plivo and Twilio | R, A | Own-SIM calling comes first; Exotel is the one paid option if recording is needed |
| Separate deals beside leads | A | One lead, its quotations and its job are enough |
| Prepaid AI credits | R, A | Show actual usage and cost instead |
| Renaming "lead" and "customer" | A | The words are already right for movers |
| Five invoice designs, extra line fields | A | One good layout for each document, with logo and colour |
| "View the app as" user switch | R | Demo feature; replaced by real login |

### Later, only if needed
- AI voice agent: needs an outside voice service, per-minute cost and telecom rule checks
- WhatsApp forms, birthday messages, email campaigns, incentive plans
- Exotel cloud calling and recording
- Full Android and iPhone apps (the call tracker app in section 11 is separate and small)

## 5. Problems in the references that Packo must avoid

- Roles shown on screen but not enforced
- Won date taken from the last edit, which shifts reports; Packo stores stage history
- GST always split into CGST and SGST, even between states
- Discount taken after tax
- Payments refused until an invoice exists
- Record numbers reused after a deletion
- Issued and paid invoices still editable
- Opt-outs not checked before sending

## 6. Build phases

All five are built. Each has automated tests.

1. **Core CRM and paperwork:** login, roles, leads, tasks, calendar, survey and item list, quotation with PDF and accept link, booking advance, job record, LR, packing list, GST invoice, money receipt, payments, tap to call with typed results, call and conversion report, dashboard, import.
2. **WhatsApp and lead capture:** inbox, templates, campaigns, opt-out, website form, Meta, Google Ads, IndiaMART, JustDial, basic automations, Android call tracker app.
3. **Operations:** truck, crew and vendor assignment, dispatch calendar, loading slip, vehicle condition report, insurance/FOV declaration, delivery proof, trip expenses, job profit, tracking link, claims, storage.
4. **Call lists and AI:** call lists, next-call prompts, bot flows, WhatsApp AI agent, assistant.
5. **Growth:** Razorpay, email, Google reviews, Sheets, Calendar, leaderboard, branches.

## 7. Design rules

- Every business record carries a company ID from the first day. Packo can start with one company and serve more later without rebuilding the database.
- Webhooks save the raw data, answer at once, then process. The provider's lead ID prevents duplicates.
- Keys and tokens are encrypted and never kept in the repository.
- Money is stored in paise as whole numbers.
- Customer and tracking links use long random tokens that can expire.

## 8. Needed from the business

- A real LR, quotation, invoice and packing list to match
- How prices are worked out today
- Accountant's confirmation of the GST treatment
- Meta business verification, Google Business Profile API access, JustDial account; these approvals take time, so apply early

## 9. GST: confirm before the invoice is built

Packo will not hard-code one rate. Tax rules will be settings with start dates, chosen for each document.

What the research found (sources marked * were read in secondary form only):

- A goods transport agency (GTA) charges 5% without input credit, or 18% if it opts to pay the tax itself, since 22 September 2025. [Notification 15/2025](https://bcasonline.org/wp-content/uploads/2025/09/No.15-2025-Central-Tax-Rate.pdf)
- A GTA's service to an unregistered individual appears to be exempt, yet trade blogs tell movers to charge 5% or 18%. [Notification 32/2017](https://taxguru.in/?p=625930)
- A 2024 Telangana ruling treated packing, loading and transport under one agreement as a single GTA service. It binds only that applicant. [Ruling](https://gstcouncil.gov.in/sites/default/files/AAR/tsaar_order_no.07-2024_dt.26-04-2024_drs_dilip_roadlines_limited.pdf)
- For an unregistered customer, the place of supply is where the goods are handed over, not the destination.* [Section 12(8)](https://taxguru.in/goods-and-service-tax/gta-place-supply-service.html)
- Used household goods are exempt from the e-way bill; office or new goods may need one. [CGST Rules, 2021 text](https://cbic-gst.gov.in/pdf/24092021-CGST-Rules-2017-Part-A-Rules.pdf)
- The window to choose the GTA tax option for 2027-28 runs from 1 January to 31 March 2027.* [Summary](https://www.gadhiaassociate.com/blogs/245/gst-for-transporters-and-gta-in-2026-5-rcm-or-18-forward-charge-annexure-v-deadline-registration-and-exempt-freight)

Questions for the accountant:

1. Is a full-service household move for an individual exempt, 5% or 18%?
2. Does that change if the company opts to pay the tax itself?
3. How are local moves without an LR treated?
4. How are storage, packing-only jobs and insurance/FOV charges taxed?

## 10. LR fields

- Required by GST Rule 54(3): gross weight, consignor and consignee, vehicle number, goods details, origin, destination, GSTIN of the person liable for tax, plus the usual invoice details.
- Usual additions: LR number and date, package count, driver, freight paid or to pay, declared value, risk type, demurrage.
- Keep the carrier's own risk charge (FOV) separate from a real insurance policy.

## 11. Calling at the lowest cost

**Choice:** staff call from their own SIM, and a small Android app reports the calls. There is no monthly software fee.

1. In Packo, staff press Call. The phone's own dialler opens.
2. After the call, the app sends Packo the number, time, direction and duration. Packo links it to the lead.
3. Staff tap the outcome: interested, call back, not interested, wrong number.
4. If the lead becomes a booking, the call report counts it as converted.

Rules:

- The app sends only calls to or from numbers saved as leads. Personal calls stay on the phone.
- Staff agree to this before the app is installed, and pick the work SIM on dual-SIM phones.
- If the app is not installed, or the phone is an iPhone, staff type the result.

Report for each person: calls made, connected, missed, talk time, different leads reached, bookings, booking value, and conversion rate (leads booked divided by leads reached). A booking is credited to the last person who spoke to the customer in the 30 days before it. This rule can be changed.

Cost and risk:

- Installing outside the Play Store is free today. Google charges a one-time $25 for a verified organisation account, which also needs a D-U-N-S number. Its new rules reach more countries from 2027; no date for India was found. [Google FAQ](https://developer.android.com/developer-verification/guides/faq)
- Test call-history permission on one staff phone before building the full app. If it fails, use typed results or Exotel.

**AI calling:** no free option was found that is good enough. Use the WhatsApp bot flow and AI agent to collect move details first. Add a pay-per-minute voice service only if leads do not reply on WhatsApp.
