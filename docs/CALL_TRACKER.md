# Calls: the queue, the phone app and the report

Staff call from their own SIM. Packo decides who to call next, and an optional Android app, Packo Calls, reports what happened.

> **State of the app:** the code is written and has unit tests, but it has **not been compiled and has never run on a phone**. The computer it was written on has no Android tools. Move `docs/android-workflow.yml` to `.github/workflows/android.yml`: GitHub then runs the tests and builds the APK. Try that APK on one staff phone before anyone relies on it. The server side is tested.

## Next call (`/calls`)

The queue is worked out fresh each time, in this order:

1. missed calls from leads
2. call-backs that were promised
3. new leads that nobody called
4. follow-ups that are due, and tasks of type "Call" or "Follow up"
5. call lists from a manager
6. quotations sent more than two days ago with no answer

Rules:

- Customers marked "do not call" never come up. Packo asks once more just before the phone dials. If there is no connection at that moment, the call goes ahead.
- Wrong numbers do not come up until the number is changed.
- A lead is held for one person for 20 minutes, and for an hour after they press Call. Nobody else gets it from the queue in that time. A person can still call from the lead page.
- No answer: the lead comes back after three hours, or the next day at 11 am when that would be after 7 pm. After three tries it rests for two days. On a call list it is finished after three tries.
- "Interested" sets a follow-up for the next day at 11 am.
- A person on a call list sees what they need to call the lead, even when the lead belongs to somebody else. They cannot open the whole lead.

## Pairing

On **Next call, Phone app, Pair a phone**, Packo shows a code of 8 characters and a QR picture. The code works once, for 10 minutes, and is kept only as a hash. The app never sees a password. It gets a random token, which Packo also keeps only as a hash. People remove their own phones. An admin can remove any phone. Switching off a person's account stops their phone too.

The picture holds a link that opens the app. Not every camera app follows such links, so typing the address and code always works.

Consent comes first: the app shows the text, and pairing is refused without agreement. Packo stores the text's version and the date. The texts are in `app/Support/CallConsent.php`. To change one, add a new version, copy it to `strings.xml`, and raise `CONSENT_VERSION` in `Api.kt`. A test checks that they match.

**Before you use it with staff**, ask your lawyer whether this consent text and your staff agreements are enough under India's data protection law. This document is not legal advice.

## How the app finds leads without showing numbers

Two things must stay private: the personal numbers on the phone, and your customer list.

A plain hash does not protect a phone number. There are only about ten thousand million possible numbers, and a computer can try them all quickly. So Packo uses a **blind signature**:

1. Packo has a secret key for each company. Only that key can turn a number into its tag.
2. The phone multiplies each number by a random value and sends the result. To Packo it is noise.
3. Packo signs it and sends it back. The phone removes the random value and has the tag. It also checks that Packo used the right key.
4. The phone fetches the tags of all leads and compares them on the phone.
5. For a match, the phone sends the tag, time, length and type of call. Even then it does not send the number.

### What this does not protect against

- **Packo sees how many numbers a phone checks, and when.** It does not see which ones.
- **Somebody with a paired phone can test a number they already know** and learn whether it is a lead. A phone may check 1,000 numbers a day, so trying out all numbers is not possible. The phone also learns how many leads there are.
- **When a private contact is also a lead, those calls are sent.** Packo cannot tell the difference. Tell staff.
- **The person's own number history is on their phone anyway.** The app keeps the numbers of recent calls and their tags in its private storage, and shows the last 100 calls that it sent. Somebody who can unlock the phone can see them.
- **A changed app or a changed server could break the promise.** The method protects against curiosity and leaked data, not against a server that somebody has rebuilt to cheat, or a phone that somebody controls fully.
- **Whoever has the database and `APP_KEY` can make tags**, and can read the leads directly in any case. They still cannot recover the personal numbers that were checked.
- **The app reports what the phone's call history says.** A person can delete a call before it is sent, or pause the app. It is a tool for honest reporting, not proof.

## Typed results and phone reports together

One call often arrives twice: the person taps a result, and the app reports the call. Packo joins them, whichever comes first. The phone decides the time, length and direction. The person decides the result and notes.

Packo looks for a typed result between 5 minutes before the call and 30 minutes after it ended. It does not join a typed "spoke" with a call of zero seconds, so both stay visible. The same call sent twice is counted once.

A missed call from a lead makes one task to call back, for the lead's owner. The task ends by itself when somebody has spoken to the customer. There is no task for customers marked "do not call".

## Addresses for the app

All are under `/device/v1`, over https, with JSON. Except for `pair`, each needs `Authorization: Bearer <token>`. 401 means that the phone is no longer paired.

| Address | Sends | Gets |
|---|---|---|
| `POST pair` | `code`, `name`, `app_version`, `consent: true`, `consent_version` | `token`, and the same as `me` |
| `GET me` | | `person`, `company`, `paused`, `counts_from` (ms), `consent_version`, `key` (`n`, `e` in hex) |
| `POST check` | `values`: up to 50 hidden numbers, base64, 256 bytes each | `values`, signed, in the same order |
| `GET leads` | `If-None-Match` | `tags` (base64, 16 bytes each), `complete`; or 304 |
| `POST calls` | `calls`: up to 50 of `id` (32 hex), `tag`, `type` (`outgoing`, `incoming`, `missed`), `started_at` (ms), `duration_sec` | `results`: for each id `saved`, `merged`, `repeat` or `ignored` |
| `POST pause` | `paused` | the same as `me` |
| `DELETE pair` | | 204 |

Limits: 10 pairings a minute for each internet address, 60 requests a minute and 1,000 checked numbers a day for each phone. Calls from before the pairing, or before the end of a pause, are refused. Clocks may differ by five minutes.

## The app

Needs Android 8 or newer. It asks for one permission: call history. It uses one library, AndroidX WorkManager, to send calls later when there is no connection. There is no tracking and no advertising.

- It looks at calls about a minute after they end, and once an hour.
- It looks back one week. So a person who calls you first and becomes a lead later is still counted. A phone that is offline for longer than a week loses the older calls.
- The work SIM is chosen from the SIMs in the call history, for example "SIM 1: 40 calls". Android gives the SIM's real name only with another permission, and the app does not ask for it. If the SIM is changed, choose again.
- Calls made with other apps, such as WhatsApp, are not counted unless that app is chosen as the "SIM".
- Pausing and unpairing work at once, also without a connection.
- Some phone makers stop background apps to save battery. Then calls arrive when the app is opened. Allow background use in the phone's settings. Android may also take the permission back from an app that is not opened for months.

There is no version for iPhone, because Apple does not let apps read the call history.

## Getting the app onto phones

**Play Store.** Google restricts the call history permission. Its policy allows some uses with a declaration and a review, and lists customer management for companies with a company sign-in among them. Approval is Google's decision. Do not plan on it. ([Google's policy](https://support.google.com/googleplay/android-developer/answer/10208820))

**Installing the file directly.** This works today, with limits:

- Staff must allow installing apps from the browser or file app they use.
- Google Play Protect may warn about an app it does not know. Google's list of permissions that lead to an automatic block names SMS, notification and accessibility access, not call history. That list can change. ([Google](https://developers.google.com/android/play-protect/warning-dev-guidance))
- There are no automatic updates. Every new version must be installed by hand.
- **From 2027, Google plans to require verified developers in more countries, on Android 8 and newer.** After that, an app from an unverified developer needs a long one-time setup on each phone, with a one-day wait. A company account costs $25 once and needs a free D-U-N-S number, which can take up to 28 days. A free account without ID covers up to 50 phones. No date for India was found. ([Google's questions and answers](https://developer.android.com/developer-verification/guides/faq))
- Phones that the company manages with a device management service do not need this.

**Signing.** The APK from GitHub is a debug build, signed with a key that is different on each run. It is good for a trial, but a newer one does not install over it. For daily use, make your own signing key, keep it safe with a copy elsewhere, and build a release. Without that key you can never update the app. Choose the final `applicationId` in `android/app/build.gradle.kts` before the first release.

## First test on a phone

1. Install the APK, pair, allow the call history, and choose the SIM.
2. Call a number that is a lead, talk for a few seconds, and hang up. Within a few minutes the call must be on the lead's page with the right length.
3. Call a number that is not a lead. It must not appear in Packo or under "What was sent".
4. Let a lead's number ring without answering. A task to call back must appear.
5. Switch off the connection, make a call to a lead, and switch it on again. The call must arrive.
6. Pause, call a lead, and resume. That call must not arrive.

## The report (`/reports/calls`)

- A booking is credited to the last person who spoke to the customer in the 30 days before it. Change `CREDIT_DAYS` in `app/Services/CallReport.php` to change the rule.
- Bookings and value are for bookings made in the period. Conversion takes the leads a person reached in the period and asks how many were booked to that person's credit, even later. So the two can differ.
- Sales staff see their own figures, and everybody on the leaderboard without the money. An admin can hide the leaderboard from them.

## Versions, checked on 24 December 2026

Android plugin 9.5.3 with its own Kotlin 2.2.10, Gradle 9.6.1, WorkManager 2.12.0, target Android 16 (API 36), which Google Play has required since 31 August 2026. The Gradle wrapper is left out, because its program file could not be made and checked here. The workflow downloads Gradle and compares its checksum.
