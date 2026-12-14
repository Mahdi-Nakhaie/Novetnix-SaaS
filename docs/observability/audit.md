# Logging audit — before any change

Task 03.5, phase 0. Everything below was observed on the repository at `dev`
(`e0fcf16`) and on the production host `62.60.191.247` before the first line of
this task was written. It is the baseline the rest of the documents describe a
change from.

## 1. What existed

| Surface | Mechanism | Destination | Usable? |
| --- | --- | --- | --- |
| Application code | `error_log()` in 56 places | PHP's SAPI logger | **No** |
| Request failures | none — the router had no outer catch in the entry point | — | **No** |
| PHP-FPM | `php8.2-fpm.log` | `/var/log/php8.2-fpm.log` | Yes, but nothing was written to it |
| Nginx | `access.log`, `error.log` | `/var/log/nginx/` | Yes |
| Database | `error_log()` inside `db()` for 22 migration warnings | PHP's SAPI logger | **No** |
| Gamification | `gamification_audit_logs` table | SQLite | Yes — decisions, not failures |
| Event engine | status column on `gamification_events` | SQLite | Yes — state, not cause |
| Deployment | shell scripts under `outputs/deploy/` | operator's terminal | Not durable |

## 2. The central defect: `error_log()` writes nowhere

The pool configuration for `www` had:

* `error_log` unset — so PHP's `error_log()` has no file destination, and
* `catch_workers_output` commented out — so the worker's stderr is not captured
  by the master process.

Both together mean a web request that calls `error_log()` writes nothing
anywhere: not the FPM log, not the journal, not syslog. This was confirmed with a
temporary probe page that called `error_log()` and then checked every candidate
destination; the message appeared in none of them. The probe was removed.

The consequence is that every one of the 56 application `error_log()` calls, and
all 22 database warnings, were **dead code from an observability point of
view**. A failed support notification, a failed community detection pass, a
failed admin audit write — all silent.

## 3. Findings, by category

### 3.1 Exceptions caught and ignored

* `gamification_emit_safe()` returned without doing anything when called inside
  an open transaction. The event was dropped with no record of any kind.
* `user_is_suspended()` and `user_suspension_reason()` in `src/auth.php` return
  a safe default on a database error. Correct behaviour, but the caller could
  not distinguish "not suspended" from "the check failed".
* `nb_kernel_stop()` ignores `WsRunnerMissing` deliberately (the sandbox is
  already gone) — this one is correct and stays.
* `workspace_assets.php` returned `null` for a broken manifest after an
  `error_log()` that went nowhere.

### 3.2 Errors logged without context

* Every `error_log('X failed: '.get_class($e))` recorded the exception class and
  nothing else: no correlation id, no entity, no operation, no environment.
* `gamification_event_record_failure()` wrote the failure to the database but
  wrote nothing to the log when the *failure record itself* could not be
  written. That is the one state where the database cannot explain itself, and
  it was silent.

### 3.3 Failed dispatches invisible or unrecoverable

* A failed emission was invisible (see 2).
* A failed *handler* was visible in the row (`status`, `failure_category`,
  `last_error`) but had no correlation id in the log, so it could not be joined
  to the request that produced it.
* `no_handler` and `ineligible` skips were recorded in the row and the audit
  table, which is good, but an operator had no single command that answered
  "which event types are waiting for a handler?".
* Stale `processing` claims were recoverable (`gamification_events_recover_stale`)
  but the recovery itself left no log line, so a worker that kept dying was
  invisible.

### 3.4 Database failures hidden

* `db()` threw a generic `RuntimeException('Database initialization failed.')`
  with the original exception as `previous`, but nothing logged the cause.
* The 22 schema-migration warnings used `error_log()` and therefore vanished.

### 3.5 A successful response concealing a failed operation

* `gamification_emit_safe()` is by design best-effort: the learner's action
  succeeds and the event may be lost. That policy is approved and is not
  changed. What was missing was any record that the loss happened.
* The same shape applies to support notification, community detection and the
  admin audit write: the user's request succeeded, the side effect failed, and
  nothing recorded it.

### 3.6 Sensitive data at risk

* `src/auth.php`'s SMS failure path was the only one that built a message from
  a provider response. It contained the HTTP status and the provider status —
  safe — but the pattern of string-concatenating error text is the pattern that
  eventually puts a phone number or a token into a log.
* No redaction existed anywhere. Nothing filtered field names, nothing bounded
  message length, and nothing prevented a newline in an untrusted string from
  creating a second, forged record.

## 4. What was already good

* `gamification_audit_logs` is a well-shaped, append-only decision trail with a
  `correlation_id` column and an index on it.
* `gamification_events.correlation_id` already existed and was already written
  on every row. It was simply not joined to anything else.
* `xp_transactions.event_id` (task 03) already pointed at the source event.
* Log rotation for FPM (weekly, 12 kept) and Nginx (daily, 14 kept) was already
  configured and working. Application logs needed the same treatment, not a
  replacement for it.
* `storage/` is outside the document root and writable by `www-data`, which is
  the right place for an application log.

## 5. Scope of the change

The audit produced four concrete objectives:

1. Give the application a logger that actually writes, with structured fields
   and redaction — and route the 56 existing calls through it.
2. Carry one correlation id from the request through the event into the XP row,
   and make the existing `correlation_id` columns the join key.
3. Make every failure the event engine can produce visible and classifiable
   without changing its lifecycle.
4. Add the operator commands and documents that turn those records into an
   answer.

No business rule, XP value, level formula, reward eligibility or user-facing
workflow is touched. See `logging-architecture.md` for what was built.
