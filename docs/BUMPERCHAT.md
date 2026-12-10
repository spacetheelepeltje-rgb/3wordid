# Bumperchat (first version)

`bumperchat.com` redirects (Plesk, 301) to `https://www.3wordid.com/bumperchat/index.php`.
Bumperchat is a second front door to 3WordID for licence plates: **chat only**, no list or admin pages.

## Pages

| File | What it does |
|---|---|
| `bumperchat/index.php` | Banner "Bumperchat.com", the homepage search box (same `js/3wid_index_2.js` + `3wid_exists.php`, so the lock / car icon and RDW yes/no work the same), four onboarding step cards, and the plate → three words lookup (country dropdown + converter + searchable list of all 27 EU countries, US and Canada). The country dropdown is preselected with `bumperchat_default_country()` (see below). |
| `bumperchat/claim.php` | Country dropdown and a large licence-plate input on one page. Rules and an example stay visible. The plate is auto-formatted (uppercase, dashes/spaces) and validated live; Next stays off until the plate fits the country (the server checks again on submit). A logged-in user is then claimed immediately; otherwise they go to registration. Works without JavaScript. |
| `bumperchat/claim_plate.php` | Redirects to `claim.php`, keeping country, plate, region and words query parameters (old links). |
| `bumperchat/claim_register.php` | Register with email + password and an optional mobile number (E.164 + SMS consent). The confirmed plate is shown read-only, with an Edit link back to `claim.php`. No login form here. A user who is already logged in skips this step and the plate is claimed immediately. After registration the user is logged in and sent to chat (or to pay if the free month was already used). |
| `bumperchat/login.php` | Top-right login: "Continue with Google" (same Google login as 3wordid.com, see below) or email + password with an optional "Stay logged in" checkbox. After login, return to the claim flow, a waiting message or chat. |
| `bumperchat/google.php` | Starts the Google login from Bumperchat: stores a safe return path in the session, then uses the existing `login/config.php` client. `login/welcome.php` brings the visitor back to `bumperchat/login.php`. |
| `bumperchat/help.php` | Help page (logging in, leaving messages, country picker, claiming, chat view, deleting). Texts are `bch.*` in `lang/*.php`. Linked from the header (help icon), the footer and the chat page. |
| `bumperchat/google_details.php` | After a Bumperchat Google login, new sign-ups (and existing Google users who have never completed these) fill in phone, SMS consent, optional reseller code and "Stay logged in". Stays inside Bumperchat. |
| `bumperchat/account.php` | Logged-in Bumperchat account page: email and phone are shown decrypted and can be edited; saving re-encrypts them. Plate-only accounts are sent here instead of the main settings page. |
| `bumperchat/list_messages.php` | "My chats" (`bumperchat/chat.php` is only a redirect to it): the user's 3WordIDs with their message counts; "Open chat" opens the existing chat (`3wid_list_messages.php`). Shows the status of the plate they came for and a box to message another car. |
| `bumperchat/logout.php` | Log out (also deletes the remember-me cookie), back to the Bumperchat page. |
| `bumperchat/plate_formats.json` | The plate rules (see `docs/PLATE_FORMATS.md`). |

## What is reused (no copied logic)

- **Accounts**: `php/email_auth.php` holds the email + password checks and the `INSERT INTO google_users`
  used by `login/email_register.php`, `login/email_login.php`, `bumperchat/login.php` and
  `bumperchat/claim_register.php`. Email is stored encrypted at rest with a keyed lookup hash
  (legacy md5 in `google_users.email` remains as a login fallback), `password_hash()`, at least 10 characters, same error texts.
  No verification email is sent. Registration uses the same bot check (`botcheck_fields()` /
  `botcheck_failed()`) and CSRF token, and `establish_user_session()` for the login itself.
- **Exists check**: `db_3wordid_exists_status()`; the per-session limit lives in
  `exists_check_allowed()` (php/functions.php) so the search box and the claim flow share one counter.
- **Plate validation and formatting**: `bumperchat_plate_to_words()` / `bumperchat_format_plate()` in
  `php/bumperchat.php` match `plateToWords()` / `formatPlate()` in `js/bumperchat.js`. Tests in `tools/`
  check them against `plate_formats.json`.
- **RDW**: `car_plate_pattern()` / `car_plate_known()`: yes/no only, never make or colour.
- **Rules for the 3WordID itself**: `wid_threeword_error()` / `user_is_paying()` (digits = paid account).
- **Privacy consent**: `chat.php` sends users without consent to `3wid_privacy_consent.php` (same as `3wid_list.php`).

## Chat only, session flag (schema was added later for billing)

A Bumperchat login is marked **in the session only**: `$_SESSION['bumperchat'] = ['words' => ..., 'at' => ...]`
(set by `bumperchat/login.php` and `claim_register.php` right after `establish_user_session()`). For a
**Bumperchat account** (see "Where an account lands" below) `3wid_list.php` redirects to `bumperchat/list_messages.php`,
so every existing "My 3WordIDs" / back link and every redirect to the list (chat top bar, delete, toggle,
consent) lands on the Bumperchat chats page instead. A **3wordID account** is never redirected: it keeps the
3wordID list, also after a Bumperchat login, and opening the list clears the flag and the Bumperchat context.
Any normal login (Google, `/login/email_login.php`, register) clears the flag. A remember-me cookie issued from
`bumperchat/login.php` restores this flag when the session is gone (its `context` column is `bumperchat`).

If a permanent "Bumperchat account" is wanted later (for example to always hide the list), add a column such as
`google_users.signup_source` **and the same column to `google_users_deleted`**.

## Google login

`bumperchat/login.php` and `bumperchat/claim_register.php` have a "Continue with Google" button that goes to
`bumperchat/google.php`. That script sets `$_SESSION['oauth_return'] = ['bumperchat' => 1, 'next' => <safe path>]`
and starts the same Google login as 3wordid.com (`login/config.php`, callback `login/welcome.php`, `google_users` table;
nothing changes in the Google console). `login/welcome.php` sees the return context and, instead of `3wid_list.php`,
marks the session as Bumperchat (`bumperchat_mark_session`). New Google sign-ups, and existing Google
users who have never completed the extras, go first to `bumperchat/google_details.php` (phone, SMS
consent, optional reseller code, Stay logged in) and then continue inside Bumperchat. Everyone else
goes to `bumperchat/login.php?next=...`, which routes like the email login (claim chain, waiting
message `pending_send.php`, chat). Errors (cancelled, expired, failed, blocked email) return to
`bumperchat/login.php?err=<welcome.* key>`. A normal login on `login/options.php` clears the context,
so a main-site Google login behaves as before.

## Plate accounts and chat-only routing

A **Bumperchat plate** is a 3WordID with `claim_source = 'bumperchat'` or a `billing_product` (`bumperchat_is_plate_row()`).
A **plate account** owns at least one plate and no normal 3WordID (`bumperchat_plate_only_account()`).

### Where an account lands (`bumperchat_account_origin()`)

No column records where an account was first registered, so it is read from what the account owns:

| Account | Origin | After login (3wordid.com or Bumperchat, Google or password) |
|---|---|---|
| owns at least one normal 3WordID (with or without plates) | 3wordID | `3wid_list.php` |
| owns only Bumperchat plates | Bumperchat | `bumperchat/list_messages.php` |
| owns nothing, has a Bumperchat free month in `billing_trials` | Bumperchat | `bumperchat/list_messages.php` (plate registration when no plate) |
| owns nothing, no Bumperchat markers | 3wordID | `3wid_list.php` |
| owns nothing, created on Bumperchat (`google_users.signup_source = 'bumperchat'`) | Bumperchat | `bumperchat/list_messages.php` (its empty chats, not plate registration) |

A Google account created by a Bumperchat login itself counts as Bumperchat for that first login.

### Create account in a visitor plate chat (`plate_chat.php`)

In the plate chat, a visitor who is not logged in presses send: above the composer a **Create account** button appears
with the text "Click send again to send anonymously" next to it. Pressing send again sends the message anonymously
(hidden field `asked=1`; without JavaScript the first POST shows the choice, the second sends). Editing the text hides
the choice again. Create account is the claim flow, with the draft carried along in the session (`bc_outbox`, `create = true`):

1. `claim.php`: the visitor's OWN plate, empty (the plate being messaged is the recipient, and an earlier claim state is cleared).
2. `claim_register.php`: one card with a heading "Create your account", the **Continue with Google** button (Google
   light-theme look), an "or" divider, then ONE form: "Enter your password", "Repeat password" (must match) and
   "Enter your email (optional)". Empty email = plate + password account (the `email` column holds a `noemail:`
   placeholder). The same page serves "This is my license plate!".
3. After the plate is claimed (any way, also when returning from Google), `bumperchat_try_claim_and_redirect()`
   sends the draft from the new account with `bumperchat_plate_chat_send()` (same rate limits as other registered
   senders), empties the outbox first (so it goes out once), and lands on My chats (`list_messages.php`). A failed send puts the
   draft and the error back in the plate chat. A draft addressed to the account's own plate is dropped.

`bumperchat_after_login_redirect()` does not deliver a create draft early; an existing account that logs in during the
flow (its own plate) gets it delivered in the own-plate branch. `reply_register.php` is now only a redirect into this flow.
`tools/test_bumperchat_create_account.php` covers it.

### Create account on the Bumperchat login (`bumperchat/register.php`)

The Bumperchat login has a "Create account" choice under the form. It opens `bumperchat/register.php`:
email + password (one password field, bot check, no verification email, so no SMTP needed), plus the same
"Continue with Google" button as the login page. The new account is switched on (privacy consent) and recorded
as created on Bumperchat, and the visitor lands on the Bumperchat chats. No plate is claimed: claiming stays on
the claim path, and chatting to a plate stays on the plate chat.

The origin is stored in `google_users.signup_source` (optional SQL:
`sql/2026-12-09_bumperchat_signup_source.sql`, same column on `google_users_deleted`). It is set by
`bumperchat/register.php`, `bumperchat/reply_register.php` and a new Google account through Bumperchat
(`login/welcome.php`). Until the SQL has run, only the session that created the account remembers it, so that
first visit lands in Bumperchat, but a later login of an account without a plate is read as a 3wordID account.
An account that owns a normal 3WordID stays a 3wordID account.
A page the visitor asked for on the Bumperchat login (`next`: claim a plate, a plate chat, leave a message) is
still honoured for a 3wordID account; a `next` made up from leftover claim state is not.
`bumperchat_route_chat_only()` applies the same rule on `3wid_list.php`, `3wid_add.php`, `3wid_3wid.php` and
`3wid_settings.php`. `tools/test_account_origin.php` covers it.

## No redirects from Bumperchat to the main site

Every Bumperchat page marks a Bumperchat context (session `bc_ctx` plus a browser-session cookie `bc_ctx`, so it survives
an expired PHP session). `bumperchat_active()` is true for that context and for a Bumperchat login. Shared pages
(chat view, message form, message view, print, delete, privacy consent, `3wid_forward.php`, `terms.php?from=bumperchat`,
visitor message form, inactive / notification pages) use it for their back / home / login / list links
(`bumperchat_or()`, `chat_list_button()`, `chat_back_home()`). The main homepage and `login/options.php` clear the context.
`tools/test_bumperchat_context.php` fails when a file in `bumperchat/` links or redirects to `../index.php`,
`../3wid_list.php` or `login/options.php`. The only link in the other direction is the car icon on the main homepage
search box (`https://bumperchat.com`).

## My chats, new message and plate help (`list_messages.php`, `compose.php`, `plate_help.php`)

`bumperchat/list_messages.php` is the Bumperchat copy of the list view of `3wid_list_messages.php` (chat top bar, conversation
rows, compose icon), kept as its own page so Bumperchat and 3wordID never get mixed up. `bumperchat/chat.php` only redirects to it
(query string kept), so old links, emails and the shared 3wordID pages that still send a Bumperchat session to `chat.php` keep
working. Bumperchat extras: the per-plate trial / paid / payment-due pills and the "Pay with iDEAL" button (the rows of an expired
plate lead to `pay.php`). There is no "My chats" icon on My chats, nor on the compose and help screens. A conversation still opens
in the shared `3wid_list_messages.php` view (it is not duplicated); 3wordID accounts keep landing on `3wid_list.php`.

The compose icon opens `compose.php`: the plate face + country icon button (same formatter and validator as the claim flow) and a
live indicator under it: nothing while typing, "not a valid plate" once typing pauses or the field loses focus, "Registered plate"
(green) or "Valid plate, not registered yet" for a valid plate (`3wid_exists.php`, rate limited per session; when the check fails
the plate is still accepted). Continue opens `plate_chat.php`. A valid plate nobody registered can still be messaged
(`pending_messages`); the indicator and `plate_chat.php` then say `bc.pending_notice`: "This message can be read once the license
plate owner registers." The "?" next to the plate opens `plate_help.php`: the country rules (rule, format, examples, notes) of the
chosen country plus all countries, with a way back to compose. The chosen country is remembered (session + `localStorage`
`bcCountry`) and is the default on the home converter, claim, leave-a-message and compose pages. On the compose page of 3wordID
(`3wid_messageform.php`) a recipient typed as a plate is converted to its three parts (`bumperchat_plate_input_to_words()` on
the server, `plateToWords` in the browser). `tools/test_bumperchat_list_messages.php` covers the wiring.

## Why plate accounts could not message (chat_open)

`3wordid.chat_open` defaults to 0 (closed) and `db_3wordid_insert()` does not set it. A closed chat 3WordID may only
talk to 3WordIDs of the same account (`chat_access_error()` in `php/car_chat.php`: `chat.err_closed_out` when it sends,
`chat.err_closed_in` when it receives). New plates were therefore closed. Not caused by the organization / reseller
code (that only shows a name badge). `bumperchat_claim_plate()` now opens the plate; existing plates need
`sql/2026-11-23_bumperchat_plates_chat_open.sql`. Real closed 3WordIDs keep the separation (`tools/test_chat_access.php`).

## Decisions for the owner (v1)

1. **Bumperchat plates now get one month free, then EUR 7.95 per year** (one-off iDEAL). See the section below.
   The old “digits need a paid 3WordID account first” rule is no longer a blocker on this path.
2. **claim.php now creates the plate 3WordID** (with the trial). Car chat is still turned on from the edit page
   with the existing RDW + Dutch IP check; one-click Car chat is still later work.
3. **Who owns a plate**: only Dutch plates are checked (RDW: exists yes/no). Nobody checks the claimer is the owner.
4. **Login**: email + password or Google on the Bumperchat pages (top-right corner, `bumperchat/login.php`,
   and the register step). Google started from Bumperchat comes back into Bumperchat (see "Google login").
   Optional "Stay logged in" (email login) is a 30-day remember-me cookie,
   also on `/login/email_login.php`. The PHP session cookie stays a browser session; the remember-me
   cookie starts a new session when the visitor comes back.
5. **Canada prefix is `cdn`**, not `ca` (California's code). Cross-country plate collisions are possible, see PLATE_FORMATS.md.

## Upload

Upload every file in the list below. A missing include is enough for a blank HTTP 500
(that is what happened on `claim.php` after the trial/payment work if
`php/plate_billing.php`, `php/notify.php` or `php/payments/` did not go up).

**New (this change):**
- `bumperchat/claim_plate.php`
- `bumperchat/claim_register.php`
- `bumperchat/login.php`
- `php/remember.php`
- `sql/2026-11-18_auth_remember_tokens.sql` (run once; see below)

**Changed (this change):**
- `bumperchat/index.php`
- `bumperchat/claim.php` (country + plate on one page)
- `bumperchat/chat.php`
- `bumperchat/pay.php`
- `bumperchat/pay_return.php`
- `php/bumperchat.php`
- `php/session_boot.php`
- `login/email_login.php`
- `3wid_user_edit.php`
- `3wid_list.php`
- `js/bumperchat.js`
- `css/bumperchat.css`
- `lang/en.php`, `lang/nl.php`, `lang/fr.php`, `lang/es.php`

**Also required on the server if they are not there yet** (trial, Mollie, phone; from PR #64):
- `bumperchat/logout.php`, `bumperchat/plate_formats.json`
- `php/functions.php`, `php/email_auth.php`, `php/plate_billing.php`, `php/notify.php`
- `php/payments/config.php`, `php/payments/mollie.php`, `php/payments/orders.php`
- `payments/webhook.php` (and the other files in `payments/` if you use live payments)
- `login/payments.config.example.php` (copy to `login/payments.config.php` on the server; do not put secrets in the repo)
- `sql/2026-11-18_bumperchat_trial_payments.sql` (run once if you have not already)

Not needed on the web server: `docs/*`, `tools/*`.

SQL to run once, in this order if neither has been run:
1. `sql/2026-11-18_bumperchat_trial_payments.sql` (trial + payments + phone; skip if already run)
2. `sql/2026-11-18_auth_remember_tokens.sql` (stay logged in; until this runs, the checkbox is shown but login stays a browser session)

## Trial, payment and SMS consent (added 18 November 2026)

Licence plates claimed through the Bumperchat homepage (`claim.php`) are now
created there (no detour via `3wid_add.php`).

- **One month free**, from the claim date. Shown as remaining days on
  `bumperchat/chat.php`.
- After that, **EUR 7.95 per year**, one-off iDEAL via Mollie (`bumperchat/pay.php`).
  No automatic renewal. Setup: `docs/MOLLIE.md`. Terms: `terms.php#bumperchat`.
- One free trial per plate and per email (table `billing_trials`). A second
  claim is reserved but already expired, so the user is sent to the pay page.
- Existing 3WordIDs are not put on this trial (the migration leaves them
  unchanged). Already-paying 3WordID accounts (`user_type > 0`) can claim a
  Bumperchat plate without this trial or the EUR 7.95 paywall.
- When the trial or a paid year ends, the owner is sent to the pay page.
  Messages are kept; chat access for that plate is paused until payment.
- Optional mobile number (E.164, e.g. `+31612345678`) and an explicit SMS
  consent checkbox are stored on the plate. Sending is not built yet; the hook
  is `notify_on_new_message()` in `php/notify.php`.

SQL to run once: `sql/2026-11-18_bumperchat_trial_payments.sql`.
Config (gitignored): copy `login/payments.config.example.php` to
`login/payments.config.php` on the server.

## Onboarding cards on the homepage

The four step cards are in `bumperchat/index.php`, in the section
`#how-it-works`, inside the clearly marked `<!-- EDIT THE ONBOARDING CARDS HERE -->`
block (around the `<div class="steps bc-steps">`). Their wording comes from
`lang/*.php` keys `bc.step1_title` / `_text` / `_link` through `bc.step4_title`
/ `_text`.

Two strings on the landing page were changed on request:
- `bc.step3_title` (onboarding card 3 title): "Add your email and a password" /
  "Voeg je e-mail en een wachtwoord toe" is now "Register" / "Registreer"
  (FR "S’inscrire", ES "Registrarse"). The card body (`bc.step3_text`) was left as it is.
- `bc.claim_link` (hero button under the search box, not a card): "Claim this plate" /
  "Claim dit kenteken" is now "This is my license plate!" / "Dit is mijn kenteken!"
  (FR "Voici ma plaque !", ES "¡Esta es mi matrícula!").
  The similar heading `bc.claim_h1` / `bc.claim_title` ("Claim your plate" /
  "Claim je kenteken") is the old claim-page title and was left as it is; the new
  flow pages have their own titles ("Choose country", and so on).

The "Log in" link on card 3 (`bc.step3_link`) now goes to `login.php` (top-right
login), not into a login form on the claim page. Edit the other card texts yourself
if you want the trial or the price mentioned on the homepage.


## Encrypted email and phone (added 23 November 2026)

Email addresses and mobile numbers are stored encrypted at rest (`php/pii_store.php`,
libsodium `secretbox`, a fresh nonce per value). Login looks up email with a separate
keyed hash in `google_users.email_lookup`; the legacy md5 in `google_users.email` remains
as a fallback. Phone is not used for login, so it has no lookup column. The user edit
page, the admin user list, account settings and `bumperchat/account.php` show the
decrypted values; saving re-encrypts and updates the email lookup hash.

Keys live only in the gitignored `login/config.php` (never commit a key):

    define('EMAIL_ENC_KEY',  '...'); // base64 of 32 random bytes
    define('EMAIL_HASH_KEY', '...'); // base64 of 32 random bytes, different from ENC

Generate each key once on the server (run twice, store each result separately):

    php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"

`login/email_keys.example.php` is a placeholder only. If a key is missing, existing
logins still work with the md5 value; explicit saves return an error and never write
plaintext. Existing md5 emails cannot be recovered; they are backfilled on the next
login when the plaintext is known. Leftover readable emails or phones can also be
encrypted with `php tools/encrypt_stored_pii.php --apply` (dry-run is the default).

SQL to run once: `sql/2026-11-23_encrypted_email_phone.sql`. Also still run
`sql/2026-11-23_bumperchat_plates_chat_open.sql` if that has not been applied yet.

**Upload (this change):**
- New: `php/pii_store.php`, `bumperchat/google_details.php`, `bumperchat/account.php`, `login/email_keys.example.php`, `sql/2026-11-23_encrypted_email_phone.sql`
- Changed: `php/session_boot.php`, `php/email_auth.php`, `php/notify.php`, `php/plate_billing.php`, `php/bumperchat.php`, `php/functions.php`, `login/welcome.php`, `3wid_user_edit.php`, `3wid_user_list.php`, `3wid_settings.php`, `lang/en.php`, `lang/nl.php`, `lang/fr.php`, `lang/es.php`
- Also required if not on the server yet from the previous Bumperchat upload: the files in the Upload list above, plus `sql/2026-11-23_bumperchat_plates_chat_open.sql` if that is still pending
- Not needed on the web server: `docs/*`, `tools/*` (including `tools/encrypt_stored_pii.php` and the tests). Run the SQL on the server. Add the two key constants to `login/config.php` there (do not upload a file that contains real keys).

## Stay logged in (added 18 November 2026)

`login/email_login.php` and `bumperchat/login.php` have an optional "Stay logged in"
/ "Ingelogd blijven" checkbox. It uses a separate cookie `3WIDREM` (HttpOnly,
Secure on HTTPS, SameSite=Lax, 30 days) with a random selector + validator. Only
the SHA-256 hash of the validator is stored in `auth_remember_tokens`. The token
is rotated on each use, deleted on logout, and all of a user's tokens are deleted
when their password is changed in `3wid_user_edit.php`.

The PHP session cookie (`3WIDSESS`) stays a browser session (`lifetime` 0). When
that session is gone, `current_user_from_session()` calls `remember_resume_session()`
in `php/remember.php` (loaded from `php/session_boot.php`) and
`establish_user_session()` starts a fresh session. Until
`sql/2026-11-18_auth_remember_tokens.sql` has been run, the checkbox does nothing
harmful: login still works as a normal session.

A Bumperchat Google login can set this cookie when the visitor ticks "Stay logged in" on `google_details.php`. A main-site Google login still does not set it.
PHP 8 is required (`str_starts_with` is already used in `php/notify.php`; the new
code uses typed arguments and `hash_equals`).

## Default country (IP, headers, language)

Plate entry pages (`bumperchat/index.php` converter, `claim.php`, `bumperchat/pending_send.php`) show, top to bottom:
the plate field, the explanation (format / country rules), then the country list. On phones the plate no longer
stretches to a tall block (the 240px flex-basis of `.bc-plate-shell` became its height in the stacked column).
There is no "Three parts" preview box under the plate any more (removed from `claim.php`, `pending_send.php`,
the start-page converter and the "message a car" form on `chat.php`). A plate that does not fit gets a red border on
the plate itself; after Next the server shows the error in the flash at the top. The live "already in use" check still
shows its action buttons (`#bcTakenActions`).

The homepage converter and `claim.php` preselect a country with
`bumperchat_default_country()`. The visitor can always change it. A code is
used only when it exists in `plate_formats.json`. The lookup is **server-side
only**: the IP is never sent to a third-party API from the browser, and it is
not stored or logged.

Order:

1. **Server headers that already contain a country** (no extra lookup):
   `CF-IPCountry` (`HTTP_CF_IPCOUNTRY`), `GEOIP_COUNTRY_CODE`,
   `MM_COUNTRY_CODE` (and the `HTTP_*` / `GEOIP2_*` aliases). Cloudflare’s
   `XX` (unknown) and `T1` (Tor) are ignored.
2. **Local IP-to-country database**, if configured: the existing
   `GEOIP_COUNTRY_DB` path in `login/config.php` (pure-PHP MaxMind/DB-IP
   `.mmdb` reader in `php/geoip.php`, same as car chat) or the legacy PHP
   `geoip` extension. See `docs/CAR_CHAT.md` for how to install a monthly
   DB-IP or GeoLite2 Country file. That file is not in the repo.
3. **Accept-Language**: a region subtag first (`nl-NL` → NL, `nl-BE` → BE,
   `en-US` → US), otherwise a language code that is also a country in the
   plate list (`de` → DE).
4. **NL**.

### What works on a Plesk / Apache host

- **If the site is behind Cloudflare** (common with Plesk): `CF-IPCountry` is
  set automatically. This is the easiest option and needs no server setup.
- **If there is no Cloudflare**: the most reliable option on a normal Plesk
  box is the **local `.mmdb` file** already documented for car chat. In
  `login/config.php` (not in the repo) add:
  `define('GEOIP_COUNTRY_DB', '/home/USER/geoip/country.mmdb');`
  and place a DB-IP “IP to Country Lite” or MaxMind GeoLite2 Country file
  there. No Apache module and no Composer package are required.
- **Optional Apache modules** on Plesk: `mod_maxminddb` or `mod_geoip` can
  set `MM_COUNTRY_CODE` / `GEOIP_COUNTRY_CODE` for every request. That needs
  the module installed by the host and a country database on disk. Only do
  this if you already use those modules.
- **Without any of the above**, the dropdown falls back to the browser
  language region, then to the Netherlands. That still works; it is just
  less precise for visitors abroad who use an English browser.

Incoming `?words=` (or `?country=` / `?plate=`) from the homepage converter
or an old link still prefill the form. When the three words start with a
country or US/CA region prefix (`e 1234 bcd`, `tx abc 1234`), that country
is preselected and the rest is shown as the plate. A three-word plate
without a prefix (`ab 123 c`) is filled into the plate field of the default
country, not treated as a Canadian province.

