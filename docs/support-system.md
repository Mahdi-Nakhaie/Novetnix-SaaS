# Support Ticketing — Backend Foundation (Task 01)

This document describes the backend that Task 02 (student support panel) and
Task 03 (admin support panel) will consume. It contains no panel UI; the only
HTML that changed is the existing legacy support section, which now reads the
new statuses instead of assuming open/closed.

## 1. Architecture

The repository already had two support tables from the early panel:

- `tickets(id, user_id, subject, priority, status, created_at)`
- `ticket_replies(id, ticket_id, user_id, body, created_at)`

They are **extended in place**; no parallel ticketing system was introduced. The
existing student page (`dashboard/support`), the legacy POST routes
(`tickets/create`, `tickets/reply`) and the account-deletion path keep working,
and every legacy row is backfilled.

Code layout:

| File | Responsibility |
| --- | --- |
| `src/support.php` | Domain: authorization, status lifecycle, tickets, messages, counts, notifications |
| `src/support_api.php` | JSON contract: parsing, dispatch, error envelope |
| `database/connection.php` | Idempotent column/index upgrade on connect |
| `database/migrations/023_support_tickets.*` | Canonical migration for a manual/fresh application |
| `tools/tests/tests-support-tickets.php` | Integration suite on a real SQLite database |

The four services named in the brief are function groups in the native style of
this codebase (it has no framework or class layer):

| Service | Functions |
| --- | --- |
| `TicketAuthorizationService` | `ticket_is_admin`, `ticket_auth_owner`, `ticket_auth_can_view`, `ticket_find_for_user`, `ticket_require_admin` |
| `TicketStatusService` | `support_status_*`, `ticket_status_transition_allowed`, `ticket_set_status`, the event transitions inside `ticket_message_add` / `ticket_message_mark_read` / `ticket_close` / `ticket_reopen` |
| `TicketService` | `ticket_create`, `ticket_list`, `ticket_get`, `ticket_counts`, `ticket_close`, `ticket_reopen` |
| `TicketMessageService` | `ticket_message_add`, `ticket_message_list`, `ticket_message_mark_read`, `ticket_unread_total` |

All times are stored in UTC as `Y-m-d H:i:s`, matching the rest of the schema.

## 2. Database schema

### tickets

| Column | Type (SQLite / MySQL) | Notes |
| --- | --- | --- |
| `id` | INTEGER / BIGINT UNSIGNED | internal key, never exposed |
| `public_id` | TEXT / VARCHAR(24) | opaque ticket number `NV-` + 12 hex; unique |
| `user_id` | INTEGER / BIGINT UNSIGNED | owner; FK `users(id)` |
| `subject` | TEXT / VARCHAR(180) | 5–180 characters, validated server-side |
| `category` | TEXT / VARCHAR(20) | `account`, `course`, `workspace`, `projects`, `billing`, `technical`, `other` |
| `priority` | TEXT / VARCHAR(20) | stored Persian label: `کم`, `متوسط`, `زیاد`, `بحرانی` |
| `status` | TEXT / VARCHAR(20) | `open`, `awaiting_support`, `awaiting_user`, `answered`, `closed` |

| Code | Label (student view) | Label (agent view) |
| --- | --- | --- |
| `open` | باز | باز |
| `awaiting_support` | در انتظار پاسخ پشتیبانی | در انتظار پاسخ پشتیبانی |
| `awaiting_user` | منتظر پاسخ شما | در انتظار پاسخ کاربر |
| `answered` | پاسخ داده شده | پاسخ داده شده |
| `closed` | بسته شده | بسته شده |

The label is part of the API answer (`status_label`); a panel never translates a status itself.
| `request_key` | TEXT / VARCHAR(64) | optional idempotency key; unique per owner |
| `created_at` | TEXT / DATETIME | UTC |
| `updated_at` | TEXT / DATETIME | UTC; set on every write |
| `last_message_at` | TEXT / DATETIME | UTC; drives list order |
| `closed_at` | TEXT / DATETIME | set on close, cleared on reopen |

Indexes: `idx_tickets_user(user_id,status)`, `idx_tickets_user_last(user_id,last_message_at)`,
`idx_tickets_queue(status,last_message_at)`, `uniq_tickets_public(public_id)`,
`uniq_tickets_request(user_id,request_key)`.

### ticket_replies (ticket messages)

| Column | Type | Notes |
| --- | --- | --- |
| `id` | INTEGER / BIGINT UNSIGNED | stable ordering key and pagination cursor |
| `ticket_id` | INTEGER / BIGINT UNSIGNED | FK `tickets(id)` |
| `user_id` | INTEGER / BIGINT UNSIGNED | author; FK `users(id)` |
| `sender_type` | TEXT / VARCHAR(16) | `student` or `admin` |
| `body` | TEXT | 1–5000 characters (opening message 10–5000) |
| `request_key` | TEXT / VARCHAR(64) | optional idempotency key; unique per author |
| `read_at` | TEXT / DATETIME | when the other side read it |
| `created_at` | TEXT / DATETIME | UTC |
| `updated_at` | TEXT / DATETIME | UTC |

Indexes: `idx_ticket_replies_ticket(ticket_id,id)`,
`idx_ticket_replies_sender(user_id,created_at)`,
`idx_ticket_replies_unread(ticket_id,sender_type,read_at)`,
`uniq_ticket_replies_request(user_id,request_key)`.

### ticket_attachments

A row names the ticket, optionally the message, the uploader, a private
`storage_path`, the original name, MIME type and size. `storage_path` is never
served directly. `ticket_id` and `message_id` cascade on delete; `uploaded_by` is
set to NULL so an account deletion is not blocked.

Uploads live in `storage/support-attachments` (outside the web root, `0750`,
`www-data`). The rules: at most **3 files per ticket**, **5 MB** each, and only
`jpg`, `png`, `webp`, `gif`, `pdf`, `txt` or `zip`. The MIME type comes from
`finfo`, and images must also pass `getimagesize`; the client's declared type is
never trusted. A ticket that is closed refuses new files. Stored names are
random, so the download route is the only way to reach them:

| Method | Path | Who |
| --- | --- | --- |
| GET | `/tickets/attachment/{id}` | the ticket owner or an admin |
| GET | `/api/support/tickets/{public_id}/attachments` | the owner (list) |
| POST | `/api/support/tickets/{public_id}/attachments` | the owner (`files[]`) |
| GET | `/api/support/admin/tickets/{public_id}/attachments` | admin (list) |

The download route sends the stored MIME type with `nosniff`, opens images, PDFs
and text inline, and everything else as an attachment. The admin support list
links each file, so an admin can open or download it from the panel.

### Legacy backfill

`db_upgrade_support_tickets()` runs on every connect and is idempotent:

- adds any missing column one at a time (a partially upgraded database still
  reaches the full shape);
- creates the indexes and the attachments table;
- gives every legacy ticket a `public_id`;
- sets `last_message_at` from the newest reply (or `created_at`);
- sets `updated_at` and `closed_at`;
- marks legacy replies written by an admin account as `sender_type='admin'`
  **once** (guarded by the `support_tickets_backfilled` settings row), so a
  member promoted to admin later never relabels old student messages.

## 3. Status lifecycle

| Event | From | To |
| --- | --- | --- |
| Ticket created | — | `open` |
| Student sends a message | `open`, `answered`, `awaiting_user`, `awaiting_support` | `awaiting_support` |
| Student replies to a closed ticket inside the 7-day window | `closed` | `awaiting_support` (auto-reopen) |
| Support sends a message | any non-closed | `answered` |
| Student marks the thread read and no unread support message remains | `answered` | `awaiting_user` |
| Owner or admin closes | any non-closed | `closed` |
| Owner reopens within 7 days of `closed_at` | `closed` | `awaiting_support` |
| Admin reopens (no window) | `closed` | `awaiting_support` |
| Admin sets a status directly | any non-closed | any valid status |
| Admin sets a status directly | `closed` | `open` or `awaiting_support` only |

The client never chooses the status of a student action; the event does. The
admin status endpoint validates both the target value and the transition, and
the update is conditional on the row's current status (`WHERE id=? AND status=?`)
so two concurrent changes cannot both win.

`answered` and `awaiting_user` therefore both have real meaning: `answered` is
"support has replied and the student has not opened it"; `awaiting_user` is
"the student has read the reply, the next move is theirs".

## 4. API

Base: `/api/support`. All endpoints are authenticated; the response is JSON with
`Cache-Control: private, no-store`.

Envelope:

```json
{ "ok": true, "data": { } }
{ "ok": false, "error": { "code": "validation_error", "message": "...", "fields": { } } }
```

### Student

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/api/support/bootstrap` | current user, CSRF token, status/category/priority lists, counts, limits |
| GET | `/api/support/counts` | ticket counts and unread message total |
| GET | `/api/support/tickets?status=&page=&per_page=` | the caller's tickets |
| POST | `/api/support/tickets` | create a ticket and its opening message |
| GET | `/api/support/tickets/{public_id}` | ticket detail |
| GET | `/api/support/tickets/{public_id}/messages?before_id=&limit=` | message page, oldest→newest |
| POST | `/api/support/tickets/{public_id}/messages` | send a message |
| POST | `/api/support/tickets/{public_id}/read` | mark the other side's messages read |
| POST | `/api/support/tickets/{public_id}/close` | close |
| POST | `/api/support/tickets/{public_id}/reopen` | reopen inside the policy window |

Create body:

```json
{ "subject": "...", "message": "...", "category": "account", "priority": "high", "request_key": "optional-8-to-64-chars" }
```

Message body:

```json
{ "message": "...", "request_key": "optional-8-to-64-chars" }
```

`request_key` makes a retried submit idempotent: the second call returns the
first result with `"deduplicated": true` instead of writing a second row.

### Admin integration

Every admin route calls `support_api_require_admin()`, which resolves the
session through `user()` — the admin role is only present after the existing
admin password verification (`admin_verified_uid` + `admin_password_version`).
No admin account, login flow or admin UI is created by this task.

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/api/support/admin/tickets?status=&category=&priority=&unread=1&page=&per_page=` | every ticket, filterable |
| GET | `/api/support/admin/tickets/{public_id}` | detail with owner contact |
| GET | `/api/support/admin/tickets/{public_id}/messages?before_id=&limit=` | thread |
| POST | `/api/support/admin/tickets/{public_id}/messages` | support reply |
| POST | `/api/support/admin/tickets/{public_id}/read` | mark student messages read |
| POST | `/api/support/admin/tickets/{public_id}/status` | validated status change |

Status body: `{ "status": "awaiting_user" }`.

### CSRF

A form posts `csrf` in the body. A JSON client sends the same session token in
`X-CSRF-Token`. `handle_post()` validates it before the support dispatcher runs.
`GET /api/support/bootstrap` returns the token for the panel to keep in memory.

### Errors

| HTTP | `code` | Meaning |
| --- | --- | --- |
| 400 | `invalid_json` | body is not a JSON object |
| 401 | `auth_required` | no signed-in account |
| 403 | `forbidden` | not an admin |
| 404 | `not_found` | unknown ticket/path (also used when a ticket belongs to somebody else) |
| 405 | `method_not_allowed` | wrong verb |
| 409 | `closed`, `not_closed`, `reopen_expired`, `invalid_transition`, `duplicate_request` | state conflict |
| 413 | `payload_too_large` | JSON body over 64 KB |
| 419 | `csrf_invalid` | missing or wrong session token (JSON shape for `/api/` paths) |
| 422 | `validation_error` | `fields` names the invalid inputs |
| 429 | `rate_limited` | `retry_after` seconds; also sent as `Retry-After` |
| 500 | `server_error` | logged internally; the response carries no trace, SQL or path |

## 5. Authorization rules

- A student read/write always includes `user_id = session user` in the lookup.
  A ticket that belongs to another account is reported as **404**, not 403, so
  the endpoint cannot confirm that a public id exists.
- `public_id` is an opaque label, never an access token.
- Admin reads/writes bypass the owner filter only after `role === 'admin'`,
  which `user()` grants only to a verified admin session.
- Direct status changes are admin-only; students change status only through the
  events in §3.
- The legacy `tickets/reply` route resolves the ticket with the owner in the
  same query, so an id from another account does not resolve.

## 6. Security and integrity

- **Authentication**: every support route requires a session user.
- **IDOR**: owner in the WHERE clause; 404 for foreign tickets.
- **CSRF**: session token in body or `X-CSRF-Token`; global validation before
  dispatch.
- **Validation**: subject 5–180, opening message 10–5000, message 1–5000,
  category and priority against closed lists, `request_key` 8–64 safe characters,
  JSON body ≤ 64 KB.
- **XSS/HTML injection**: messages are stored as text and JSON-encoded with
  `JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT`, so `</script>` cannot
  break out; the server-rendered page escapes with `h()`. A client must still
  render message text as text, not HTML.
- **SQL injection**: every value goes through `q()` prepared statements; limit
  and offset are cast integers.
- **Rate limiting**: 5 ticket creations per hour and 20 messages per 10 minutes
  per account, counted from the protected rows themselves. A duplicate request
  is recognised before the guard.
- **Duplicate submits**: unique `(user_id, request_key)` on tickets and
  `(user_id, request_key)` on replies; a lost race returns the winner. The API
  accepts an optional `request_key`; the legacy forms embed a fresh one in each
  rendered form, so a double submit of the same form collides with the first
  write instead of storing twice.
- **Transactions**: ticket + opening message, message + status + last activity,
  close and reopen all run in one transaction; the status update is conditional
  on the current status. MySQL locks the ticket row with `FOR UPDATE`.
- **Data exposure**: admin detail includes the owner's name and phone; student
  payloads do not. The public ticket number does not include the row id.

## 7. Notification foundation

The platform has no per-user notification table. Its event stream is
`activities`, and its badge surface is the unread count. Support records:

| Event | Recipient | When |
| --- | --- | --- |
| `ticket_created` | owner | ticket created |
| `ticket_answered` | owner | support sends a message |
| `ticket_closed` | owner | ticket closed by either side |
| `ticket_reopened` | owner | reopened by either side |
| `ticket_status_changed` | owner | admin changes the status directly |

Metadata carries the public ticket number and status, never the message body.
A notification failure is logged and never rolls back a committed ticket. Email
and SMS are not configured for support in this deployment and are not faked.
Admin awareness comes from the unread counts and the `unread=1` filter.

## 8. Testing

Four suites cover the feature:

| Suite | Command | What it proves |
| --- | --- | --- |
| `support` | `tools/tests/run.sh support` | the service layer and the legacy upgrade on a throwaway SQLite database |
| `support-ui` | `tools/tests/run.sh support-ui` | the rendered pages and the stylesheet's cascade at the named widths |
| `support-http` | `tools/tests/run.sh support-http` | the real application over HTTP: pages, API, CSRF, ownership, pagination, fallback forms |
| `support-script` | `node tools/tests/tests-support-ui.js` | the shipped script against the server-rendered markup with a fetch double |

The service suite covers:

- schema columns and indexes;
- the legacy upgrade and backfill, including idempotence and the unique index;
- authenticated create, anonymous refusal, validation and no partial writes;
- owner isolation and 404 for a stranger;
- the full status lifecycle, including auto-reopen and the reopen window;
- message ordering, cursor pagination, idempotent retries and validation;
- ticket pagination and stable sorting;
- admin filters and the unread filter;
- creation and message rate limits;
- CSRF token/header validation;
- SQL-injection-shaped input and XSS-safe JSON/HTML output;
- foreign keys and attachment cascade;
- the JSON envelope, auth failures and admin-only routes.

## 9. Student Support Center (Task 02)

| Route | Page |
| --- | --- |
| `/dashboard/support` | the ticket list, with `?status=` and `?sort=activity\|created\|status` and `?page=` |
| `/dashboard/support/new` | the new-ticket form |
| `/dashboard/support/t/{public_id}` | the conversation |

Files: `src/support_views.php`, `public/assets/support.css`, `public/assets/support.js`.
The three pages are **not** in `PANEL_SPA_SECTIONS`: each carries its own
stylesheet and script, which is the documented rule for sections that do.

**Rendering and enhancement.** Every page is server-rendered from the same
services the API exposes, so the list, the conversation, the status badge, the
counts and the empty state are real on first paint and need no script. The
script only removes reloads, and every request names the endpoint from the site
root (`/api/support/...`): the conversation lives at `/dashboard/support/t/{id}`,
so a relative path would resolve under that page instead of reaching the API.
The script:

- the new-ticket form posts to `/api/support/tickets` with `X-CSRF-Token`,
  shows backend field errors inline, disables the button while in flight, and
  navigates only to the `public_id` the server returned;
- the composer posts to `/api/support/tickets/{id}/messages`, clears the text
  only after the server confirms, and keeps the text plus the same
  `request_key` on failure so the retry is deduped;
- marking read posts to `/read` on load; the header also carries a real form
  button for the scriptless path;
- polling runs every 20 s while the tab is visible, pauses when hidden, stops
  after three consecutive failures and offers a manual retry instead of
  looping. It is the only "real-time" mechanism: the stack has no WebSocket
  server and none was added for this task;
- `بارگذاری پیام‌های قبلی` fetches `?before_id=` and prepends the older page.

Without the script every action still works through `tickets/create`,
`tickets/reply`, `tickets/read` and `tickets/reopen`, which call the same
services and redirect back.

**Layout.** The conversation is one framed chat box (`.sup-chat`): the thread
scrolls inside it and the composer sits along its bottom edge, with the input
and its «ارسال» button on one row. The composer textarea grows with the text up
to a third of the viewport. The new-ticket form is centred in the pane and its
two columns become one at ≤640 px.

**Type scale.** The section sets its own scale instead of inheriting the panel's
smaller one: body text is 19 px, field labels 18 px, captions 17 px and message
metadata 16 px, and no declared size in `support.css` is below 16 px.
`tests-support-ui.php` asserts the scale and the absence of smaller literals.

**Responsive.** A real table at ≥901 px; below 900 px the same rows are cards.
The composer keeps its input and button side by side on a phone; only the hint
and counter wrap beneath them. `tests-support-ui.php` resolves the shipped
cascade at 1920/1440/1366/1024/768/430/390/360 and asserts which rules win at
each width.

**Accessibility.** Every input has a visible `<label>`; errors are placed next
to their field and linked by `aria-describedby`; a status badge pairs a dot
with the backend's text so colour is never the only signal; the thread is an
`aria-live` region; focus states use the design system's focus ring.

## 10. Not in this task

- The admin support panel (Task 03); the admin JSON surface is ready and the
  console keeps the section it already had.
- File upload (the table and cascade rules are ready; no endpoint exists).
- Email/SMS delivery (not configured; nothing is simulated).
- A new admin account or login flow (the existing verified admin session is
  reused).
