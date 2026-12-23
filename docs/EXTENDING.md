# Adding a feature to Packo

Each feature lives in its own files and plugs into the app. This keeps people who build at the same time out of each other's way.

| To add | Put a file here |
|---|---|
| Staff pages | `routes/staff/<feature>.php`, already behind sign-in. Add `can:manage` or `can:admin` where needed |
| Pages for customers | `routes/open/<feature>.php`. Use long random tokens, stored as hashes, and `throttle:public` |
| Addresses for machines | `routes/hooks/<feature>.php`. No session, so check a token or signature |
| Menu entries | `resources/js/nav/<feature>.ts` |
| A panel on the lead or job page | `app/Slots/Lead/Name.php` or `app/Slots/Job/Name.php` with `public static function data(Lead $lead): ?array`, and `resources/js/slots/lead/Name.tsx` or `slots/job/Name.tsx`. See `resources/js/slots/index.tsx` |
| An outside service | `app/Connections/Name.php`, which extends `Provider`. It then appears on the Connections page. Incoming calls are saved, answered, and handled in the background |
| Background work | A class in `app/Jobs` that extends `CompanyJob` |
| Planned work | `routes/schedule/<feature>.php`, with `EveryCompany::run()` |
| Tables | A new migration. Every business table has `company_id`, and its model extends `Record` |

## Shared services

- `WhatsApp::text($chat, $body)` and `WhatsApp::template($lead, 'name', [...])` send WhatsApp messages
- `Mailer::send($lead, $subject, $body)` sends email
- `Automations::fire('trigger', $lead, [...])` tells the automations that something happened
- `Leads::create([...])` is the only way to make a lead; `Leads::moveTo()` the only way to change its stage
- `App\Events\WhatsAppReceived` fires for every message from a customer

## Rules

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
