# Centralized logging and observability

Date: 2026-12-14. Branch: `dev` (`e6c0f38`). Hosts: production `noventix.ir`
(`/var/www/noventix`, untouched by this task) and staging
`http://62.60.191.247:8080` (`/var/www/noventix-staging`).

## What existed before

The audit is `docs/observability/audit.md`. The one finding that shaped
everything else:

> `error_log()` from a web request wrote nowhere on this host. The FPM pool had
> no `error_log` destination and did not capture worker output, so all 54
> application calls and all 22 database warnings were silent.

Alongside it: no request-level catch in the entry point, no correlation between
the request, the event and the XP row, a failed emission that left no trace, a
failure record that could not be written without a word, and no redaction,
length bound or injection defence anywhere.

## What was built

### 1. One logger — `src/logger.php`

A file-backed JSON logger, loaded first in `src/app.php`, with no framework and
no dependency. Six levels (`debug`…`critical`), one record shape (`ts`, `level`,
`env`, `module`, `operation`, `message`, `correlation_id`, `request_id`, plus
caller context), stable `error_category` values derived from exception *types*,
redaction by field name and by value shape, control-character stripping and
length bounds, size rotation (5 MB × 6 files) and a write path that never throws.
`LOG_DIR`, `LOG_LEVEL` and `APP_ENV` are the only knobs.

The 52 module `error_log()` calls now go through `app_error_log()`, which keeps
each call site's original sentence and adds the class, category, bounded message
and a module name derived from the calling file. `db()` logs the cause of an
initialization failure and routes its schema warnings through the same logger.

### 2. Correlation

`public/index.php` starts a request id and a correlation id before any work can
fail. A client `X-Request-ID` is adopted only when it matches
`^[A-Za-z0-9._-]{8,64}$`, otherwise replaced. An event recorded during a request
reuses the request's id, so `gamification_events.correlation_id` is the same
value; processing adopts the event's id, so the handler, the ledger and the
failure record all write under it. The join keys are stored columns:
`xp_transactions.event_id → gamification_events.id →
gamification_events.correlation_id → gamification_audit_logs.correlation_id`.

### 3. Event reliability, without touching the lifecycle

Every outcome now has its own operation name and level:

| Outcome | Operation | Level |
| --- | --- | --- |
| recorded / staged in caller tx | `event_record` (`committed` flag) | debug |
| duplicate | `event_record` (`duplicate:true`) | debug |
| refused by validation | `event_reject` | warning |
| processed / skipped | `event_process` | debug |
| retryable failure | `handler_failure` (`retry_scheduled:true`) | warning |
| terminal or exhausted | `handler_failure` (`retry_scheduled:false`) | error |
| stale claim reclaimed | `event_recover` | warning |
| failure record unwritable | `failure_record` | critical |
| emission lost | `event_emit` (`lost_event:true`) | warning/error |

Two behaviours changed and both are improvements in truthfulness, not lifecycle:

* `gamification_emit_safe()` now logs the case it used to swallow silently — a
  caller invoking it inside its own transaction. The event is still dropped;
  that policy is unchanged.
* The XP award line moved out of the handler to after the engine's commit. A
  line written inside the transaction survived a rollback and claimed points
  that did not exist.

No handler, XP value, rule, formula, eligibility check or transaction boundary
was altered.

### 4. Diagnostics and tools

* `gamification_event_diagnostics()` — read-only: counts by status, due and
  scheduled work, oldest pending age, stale claims, types with no handler,
  repeated failures, XP-linked failures, a health flag.
* `php tools/gamification_events.php diagnose` prints it.
* `php tools/logs.php counts | recent | errors | trace | where` is the read side;
  `trace` prints the log lines, event rows, audit trail and XP rows for one
  correlation id.
* Both must be run as `www-data`; `where` prints the file owner and the current
  user so a root-owned file cannot silently stop the web app from appending.

### 5. Retention

In-process size rotation plus `docs/observability/noventix-logrotate.conf`
(daily, 14 compressed, `create 0640 www-data`), installed at
`/etc/logrotate.d/noventix` and dry-run verified. It covers production and
staging log directories. The file mode is `0640`, the directory `0750`, and
`storage/` is outside the document root.

## Verification

| Check | Result |
| --- | --- |
| `php -l` on every changed file | pass |
| `tools/tests/tests-observability.php` | **127 checks, 0 failures** |
| Full regression from a clean git tree | **59 of 60 suites pass** (see below) |
| Staging landing / courses / admin | 200 / 200 / 200 |
| Staging admin login (CSRF, POST, session) | 303 → dashboard 200, login form gone |
| Staging `logs.php trace` on a real event | log line, event, audit and XP row under one correlation id |
| Redaction on a live write | raw values absent from the file, `[redacted]` present |
| Forced DB failure under FPM | 503 with the fixed sentence and two `critical` lines carrying the same correlation id |
| Log not web-reachable | `/storage/...` 404, `../` 400, `.env` 403 |
| Production vhost, pool and database | unchanged; `/`, `/courses`, `/community`, `/admin` all 200 |

The regression run covers every suite in `tools/tests/run.sh` except the two
`terminal` suites, which hang on this host (no working runner endpoint from the
test context) and are unrelated to logging; each suite builds its own throwaway
SQLite database. Result: 59 suites passed, 1 failed.

The one failure is `editor-capabilities` (two plans-page catalogue checks), which
fails identically on the pristine `e0fcf16` tree and is unrelated to this task.

Two defects in the new code were found by that run and fixed:

* `workspace-assets` caught a real regression: modules loaded standalone by
  their tests now require the logger themselves, and the asset loader — which
  its test copies into a throwaway root — guards the call with
  `function_exists()`.
* The suite's own rollback case proved the award line had to move after the
  commit, which it did.

## Not done, and why

* **Production deploy.** Phase 11 of the brief stops after staging and waits for
  explicit approval. Production still runs `e0fcf16`.
* **FPM `catch_workers_output` on production.** The staging pool sets it; the
  production pool does not. It is a one-line change to
  `/etc/php/8.2/fpm/pool.d/www.conf` plus a reload, documented in
  `operations-guide.md` §3, and it belongs to the production step.
* **An outbox.** Evaluated and rejected for now: there is no scheduler, the
  emitter runs in the request that owns the domain write, and the approved
  architecture forbids a second delivery mechanism without demonstrated need.
  The trigger condition is written down in `operations-guide.md` §7.
* **A web diagnostics page.** Not built: the brief asks for visibility, not a
  new admin surface, and the CLI answers the same questions without widening
  the attack surface.

## Files

New: `src/logger.php`, `tools/logs.php`, `tools/tests/tests-observability.php`,
`docs/observability/{audit,logging-architecture,error-handling,event-tracing,operations-guide,staging}.md`,
`docs/observability/noventix-logrotate.conf`.

Changed: `public/index.php`, `src/app.php`, `database/connection.php`,
`src/gamification_events.php`, `src/gamification_engine.php`, `src/xp.php`,
`src/auth.php`, `src/workspace_assets.php`, 22 module files for the
`app_error_log()` migration, `tools/gamification_events.php`,
`tools/tests/run.sh`.
