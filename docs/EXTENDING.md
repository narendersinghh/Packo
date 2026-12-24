# Adding a feature to Packo

Each feature lives in its own files and plugs into the app. This keeps people who build at the same time out of each other's way.

| To add | Put a file here |
|---|---|
| Staff pages | `routes/staff/<feature>.php`, already behind sign-in. Add `can:manage` or `can:admin` where needed |
| Pages for customers | `routes/open/<feature>.php`. Use long random tokens, stored as hashes, and `throttle:public` |
| Addresses for machines | `routes/hooks/<feature>.php`. No session, so check a token or signature |
| Menu entries | `resources/js/nav.ts`, in one of the groups of the strip |
| A panel on the lead or job page | `app/Slots/Lead/Name.php` or `app/Slots/Job/Name.php` with `public static function data(Lead $lead): ?array`, and `resources/js/slots/lead/Name.tsx` or `slots/job/Name.tsx`. See `resources/js/slots/index.tsx` |
| An outside service | `app/Connections/Name.php`, which extends `Provider`. It then appears on the Connections page. Incoming calls are saved, answered, and handled in the background |
| Background work | A class in `app/Jobs` that extends `CompanyJob` |
| Planned work | `routes/schedule/<feature>.php`, with `EveryCompany::run()` |
| Tables | A new migration. Every business table has `company_id`, and its model extends `Record` |

## Shared services

- `WhatsApp::text($chat, $body, 'bot', ['id' => 'Button'])` and `WhatsApp::template($lead, 'name', ['link' => ..., 'amount' => ...])` send WhatsApp messages; `WhatsApp::media()` sends a private file. `text` and `media` throw a `ValidationException` when the chat is closed or the customer sent STOP. `template` returns null. A tapped button comes back as a message of type `button` with its id in `meta.button`
- `Mailer::send($lead, $subject, $body)` sends email
- `Automations::fire('trigger', $lead, [...])` tells the automations that something happened
- `Leads::create([...])` is the only way to make a lead; `Leads::moveTo()` the only way to change its stage
- `Moving::setStatus($move, 'loaded')` is the only way to change the status of a job; it announces a delivery once
- `JobClaims::settledPaise($move)` gives what damage claims cost on a job
- `Ai::ask('feature', $instructions, $messages, [...])` asks Claude. It keeps to the monthly limit and logs the cost; `Ai::problem()` says why AI cannot be used. Text from customers goes into the messages, never into the instructions
- `Handover::to($chat, 'reason')` gives a WhatsApp chat from a bot flow or the AI agent to a person
- `App\Events\WhatsAppReceived` fires for every message from a customer

## Rules

- A page never sends data named `user`, `company`, `lookups`, `dueTasks`, `flash` or `errors`: the menu around it needs those.
- Check permission for every record: `$this->allow($lead)` for anything that belongs to a lead, `$this->visible($query)` for lists, and `$this->own('table')` for ids in forms.
- Money is whole paise. Times are shown in Indian time.
- Pass only validated data to `create` and `update`.
- No inline scripts or `style=""` in HTML; the browser blocks them. React's `style={}` works.
- Text on screen is plain, short English. Buttons say what they do.
- Every table, form and page works on a phone 375 pixels wide, in light and dark, and with a keyboard.
- Lists load in pages, only with the columns they show, and have an index for each filter.
- Dates in forms use `'date|'.self::DAY`, and moments `'date|'.self::MOMENT`: a year typed with two digits is otherwise a server error.
- Planned work uses `Schedule::call()`, never `Schedule::command()`: the server does not let PHP start programs.
- Before changing money or a status, lock the lead first (`Lead::lockForUpdate()`), then read the record again.
- Links to one record are not loaded ahead (`prefetch`), or the activity log misses that it was opened.
- Each feature has tests, including who may not use it and that companies stay apart.
