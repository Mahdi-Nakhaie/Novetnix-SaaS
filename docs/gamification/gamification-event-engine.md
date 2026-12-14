# Gamification — Event Engine (implemented)

Task 02 deliverable. This document describes what was actually built. It is the
implementation record for the design in
[gamification-event-catalog.md](gamification-event-catalog.md) and
[gamification-architecture.md](gamification-architecture.md).

Labels: **VERIFIED** (exists in the code), **PROPOSED** (designed, not built),
**UNKNOWN**, **REQUIRES APPROVAL**.

---

## 1. Scope

Built: the trusted pipe that receives, validates, stores, deduplicates,
processes and audits a gamification event.

Not built, by instruction: XP, levels, NEXA, badges, achievements, avatar, shop,
quests, competitions, leagues, season pass, any gamification UI, any admin
gamification page, any reward rule. The engine records facts and hands them to
a handler; it never decides what a fact is worth.

---

## 2. Files

| File | Responsibility |
| --- | --- |
| `src/gamification_events.php` | Event contract, type catalogue, validation, persistence, idempotency, audit writer |
| `src/gamification_engine.php` | Handler registry, claim, processing, failure classification, retry, recovery, diagnostics |
| `tools/gamification_events.php` | Operator CLI (summary, list, inspect, failures, retry, process, recover) |
| `database/migrations/035_gamification_events.{sqlite,mysql}.sql` | `gamification_events` |
| `database/migrations/036_gamification_audit_logs.{sqlite,mysql}.sql` | `gamification_audit_logs` |
| `tools/tests/tests-gamification-events.php` | The suite (see §10) |
| `src/app.php` | Two `require_once` lines, after `gamification.php` |
| `database/schema.{sqlite,mysql}.sql` | The two tables and their indexes, next to the existing gamification tables |

The base schemas declare the tables because `db()` executes the schema file on
every connection: a fresh database and an existing one reach the same shape
without a loader that could only ever be a no-op. The migration files are the
change record and are what `tools/tests/run.sh` applies to build a test
database. This matches migration 029, which also lives in both places.

---

## 3. Event contract

| Column | Rule |
| --- | --- |
| `event_key` | 32 hex characters, generated once, the public id |
| `idempotency_key` | unique; defaults to `sha256(event_type\|user_id\|source_module\|source_entity_type\|source_event_id)` |
| `event_type` | one of `GAMIFICATION_EVENT_TYPES` |
| `user_id` | exists and is not blocked |
| `source_module` | must be one of the modules the type declares |
| `source_entity_type` | must equal the type's declared entity |
| `source_event_id` | 1–128 characters, `[A-Za-z0-9:_.-]` |
| `occurred_at` | `Y-m-d H:i:s` UTC, not before 2000, not more than an hour ahead |
| `payload_json` | only the declared keys, exact types, ≤ 4 KB |
| `status` | `pending`, `processing`, `processed`, `failed`, `skipped` |
| `attempts` | incremented by the claim |
| `available_at` | a scheduled retry is not claimable before this |
| `correlation_id` | per delivery, copied into every audit row |

The declared catalogue covers only event types whose producing module exists
today: `user.*`, `learning.*`, `project.*`, `challenge.*`,
`workspace.run_succeeded`, `dataset.imported`, `darycheh.*`,
`community.*`, `subscription.*` (19 types, 9 sources). Competition, quest,
season and shop types are added by the tasks that build those modules.

A learner's status is checked with `user_blocked_by_suspension()`, the same
rule the session guard uses: an indefinite block refuses the event, while a
dated moderation suspension does not — the member can still learn, and their
learning still counts.

### 3.1 Rejected events are audited, not stored

A refused event never becomes a row in `gamification_events`. Every row there
is a fact, so a count never needs a status filter, and a future module cannot
accidentally count a rejection as activity. The refusal itself is written to
`gamification_audit_logs` with `action='rejected'`, `outcome='denied'`, the
reason code and the identifiers — never the payload.

This is a deliberate refinement of the Task 01 field list: `verification_status`
exists in the contract the emitter returns (`verified` / `rejected`) and in the
audit action, rather than as a column that would be constant for every stored
row.

---

## 4. Idempotency

Two unique keys, both enforced by the database:

1. `UNIQUE(idempotency_key)`
2. `UNIQUE(source_module, source_entity_type, source_event_id)`

The insert is `INSERT OR IGNORE` (SQLite) / `INSERT IGNORE` (MySQL), so a
collision is a zero-row write, not an exception. When it happens the engine
looks the original row up and answers `duplicate=true` with the original id,
status and correlation id. A caller cannot tell whether it won or lost a race
except by that flag, and either answer is correct.

A producer that supplies its own `idempotency_key` still cannot re-record a
fact, because the natural source identity is the second guard.

The source identity is scoped to `(module, entity type, source_event_id)` —
not to the user — so a producer must include the learner in the id
(`lesson:88:user:412`). The test suite asserts this: reusing another learner's
source id is a duplicate, not a second event.

Verified by: repeated delivery, custom key, direct SQL insert, and four
processes registering the same event at the same instant (one winner, three
duplicates, one row).

---

## 5. Processing

Registration and processing are separate calls:

```php
$recorded = gamification_event_record($spec);   // inside or outside a transaction
$result   = gamification_event_process($id);    // owns its transaction
```

`gamification_event_dispatch($spec)` does both for a caller that is not inside
a transaction. A caller that is inside one records the event in that
transaction and processes it after committing — `dispatch()` refuses to run
inside a caller transaction rather than silently nesting.

### 5.1 Claim

```sql
UPDATE gamification_events
SET status='processing', attempts=attempts+1, locked_at=?, locked_by=?
WHERE id=? AND status='pending' AND attempts<? AND available_at<=?
```

`rowCount()===1` means this caller owns the event. A second caller finds no row
to update and is told why (`not_processable`, `not_due`,
`attempts_exhausted`). This is the concurrency guard; there is no in-process
lock to go stale.

### 5.2 Lifecycle

```
insert ──▶ pending ──claim──▶ processing ──handler ok──▶ processed
                 ▲                 │
                 │                 ├── no handler ──▶ skipped (no_handler)
                 │                 ├── handler says skip ──▶ skipped (ineligible)
                 │                 └── handler throws ──▶ failed / back to pending
                 └── admin retry ────────── failed
```

`processed_at` is set for every terminal state and is null while pending or
processing; the table's `CHECK` enforces the pairing.

### 5.3 Handler contract

```php
gamification_handler_register('learning.lesson_completed', function (array $event): array {
    // $event['payload'] is the validated array
    return [];                       // handled
    // or: return ['skip' => 'not_eligible'];
});
```

- Registration is refused for an undeclared type.
- Nothing is loaded from a string supplied by a request.
- A handler runs inside the processing transaction, so its writes commit or
  roll back with the status change.
- Throwing `GamificationEventRetryable` marks the failure retryable; any other
  throwable is terminal.

**Task 02 registers no business handler.** A known event with no handler is
`skipped` with the reason `no_handler` — an honest terminal state, not a
pretend success and not a placeholder reward.

### 5.4 Multiple consumers (added in task 04-A)

A type holds a **list** of handlers, in registration order, not a single
callable. Task 03 registered XP for nine types; a second consumer that assigned
the slot would have silently removed XP, which is why the registry was widened
before badges attached.

- `gamification_handlers_for($type)` returns the list;
  `gamification_handler_for($type)` still returns the first, for callers that
  only ask whether a type is consumed.
- Registering the same **named function** twice is a no-op, so a bootstrap that
  runs twice cannot double-pay. A closure is always appended; tests that swap a
  handler call `gamification_handler_clear($type)` first.
- Every handler runs in the same processing transaction, in order.
- One consumer skipping does not stop the next: XP may be ineligible while the
  badge condition is met, or the reverse.
- The event ends `processed` if at least one consumer acted, and `skipped`
  (`ineligible`) only when every consumer skipped. The audit detail records
  `handler_outcomes`, one short reason per consumer.
- A throw from any consumer fails the whole event and rolls back every write,
  including the ones an earlier consumer made. A partial effect is never
  committed.
- Effects a handler returns (`xp`, `badges`) are logged by the engine **after**
  the commit, so a rolled-back effect is never announced as an award.

---

## 6. Retry and failure

| Situation | Result |
| --- | --- |
| Retryable, attempts left | `pending`, `failure_category='handler_retryable'`, `available_at = now + backoff` |
| Retryable, budget spent | `failed`, `max_attempts` |
| Any other throwable | `failed`, `handler_terminal` |
| No handler | `skipped`, `no_handler` |
| Handler returned `['skip'=>…]` | `skipped`, `ineligible` |

- Backoff: 60 s × 2^(attempt−1), capped at one hour.
- Budget: `GAMIFICATION_MAX_ATTEMPTS = 5`.
- Nothing retries automatically. There is no scheduler in this application, so
  the operator CLI is the retry path, and the design does not pretend
  otherwise.
- A failed event keeps its message (≤ 500 characters) and its category, so it
  is diagnosable without reading a log file.
- Manual retry requires an existing, **active** `admin_accounts` row; the reset
  restores the attempt budget and is audited with the administrator's id.
- A lock left by a dead process is recovered only after
  `GAMIFICATION_STALE_LOCK_SECONDS` (300 s), so a slow handler is not stolen
  from.

---

## 7. Transaction safety

- Processing owns its transaction. The claim, the handler and the terminal
  status commit together; a failed handler rolls back every write it made.
- The failure record is written in a **second** transaction after that rollback.
  That is what keeps two promises at once: no partial side effect survives, and
  the failure itself is still visible.
- The event row is never deleted by a handler failure: the fact happened, only
  its processing did not.
- `gamification_event_record()` joins the caller's transaction when there is
  one, so a producing module can commit its domain write and its event
  atomically.
- No distributed messaging, no queue, no external system inside a transaction.

---

## 8. Audit

One append-only row per decision, in `gamification_audit_logs`:

| action | outcome | when |
| --- | --- | --- |
| `accepted` | success | a new event row was written |
| `duplicate` | duplicate | a repeat was detected |
| `rejected` | denied | the contract refused the event |
| `processed` | success | the handler completed |
| `skipped` | success | no handler, or the handler declined |
| `failed` | failure | the handler threw |
| `retried` | success | an administrator reset a failed event |
| `recovered` | success | a stale lock was reclaimed |

The row carries the subject, the event key, the actor (`system`, `admin`,
`user`), the correlation id, the failure category and a detail map of
identifiers. It never carries a payload body, a password, a token or a phone
number.

Operational logs stay where they are (`error_log`); the audit table is the
authoritative trail.

---

## 9. Operator interface

No HTTP route exists for the engine — verified by the suite, which asserts that
neither `router.php` nor `app.php` names an event route. The only interface is:

```
php tools/gamification_events.php summary
php tools/gamification_events.php list [--status=] [--type=] [--user=] [--limit=]
php tools/gamification_events.php inspect <event-key>
php tools/gamification_events.php failures [--limit=]
php tools/gamification_events.php retry <event-id> --admin=<account-id>
php tools/gamification_events.php process [--limit=]
php tools/gamification_events.php recover [--seconds=]
```

Read-only except `retry`, `process` and `recover`, each of which is idempotent.

---

## 10. Testing

`tools/tests/tests-gamification-events.php`, run by `tools/tests/run.sh
gamification-events` against a database built from the deployed schema and
every migration. 125 checks in nine sections:

| Section | Covers |
| --- | --- |
| A. validation | valid event; missing field; unknown type; wrong source; wrong entity; unknown user; blocked user; wrong payload type; unknown key; missing key; future timestamp; malformed timestamp; malformed source id; rejection auditing; oversized payload |
| B. idempotency | first delivery; repeat; custom key; direct SQL constraint; source identity scoping |
| C. processing | success; repeat refusal; no handler; terminal failure; retryable backoff; budget exhaustion; admin retry; not-due refusal |
| D. transaction safety | no partial side effect after a handler throw; the failure is still recorded; the event survives |
| E. security | retry without/with unknown/with disabled admin; retry of a non-failed event; bad filter; undeclared handler; no HTTP route |
| F. concurrency | four processes, same event: one winner, three duplicates, one row |
| G. audit | trail contents; status counts; filtered diagnostics; no payload in the list |
| H. integration | `dispatch()`; duplicate never processed; dispatch refuses a caller transaction; stale-lock recovery; pending scan |
| I. concurrent processing | four processes claim one event: one runs the handler, three are refused, the handler ran once, the event ends processed |

The concurrency test uses real processes against the real database, not a
mock.

### 10.1 Measured latency

`outputs/bench/gm_bench.php`, 300 rounds each, on the production host against a
local SQLite file:

| Operation | Average |
| --- | --- |
| register a new event | ~55 ms |
| register the same event again (duplicate) | ~54 ms |
| process one event | ~48 ms |

The floor is the database, not the engine: one single-row transaction on this
host costs ~38 ms because the live file uses SQLite's `delete` journal, so every
commit is an `fsync`. The engine adds roughly 10–17 ms on top (validation, two
lookups by unique index, one audit insert). Both duplicate lookups are index
searches (`sqlite_autoindex_gamification_events_2/3`), not scans.

This is a per-event figure, not a throughput claim. A request that records one
event pays one commit; that is the same cost the platform already pays for any
write.

---

## 11. Limitations

- **No automatic retry.** Without a scheduler, a retryable failure waits for the
  next `process` run. This is a product/infra decision, not a bug.
- **No business handler exists**, so in production every event would be
  `skipped/no_handler`. That is the correct state for an engine whose consumers
  are built in Task 03.
- **No HTTP ingestion endpoint.** Producers call the function directly, in the
  same PHP process, as the brief requires for trusted internal sources.
- **MySQL path is schema-verified, not runtime-verified.** Production is SQLite;
  the MySQL DDL is written to match, but no MySQL server was available to run
  the suite against.
- **No payload encryption.** Payloads contain identifiers and numbers only;
  nothing sensitive is stored by contract.
- **`reward_rules`, `gamification_config` and feature flags are not built.** They
  are reward policy; Task 02 forbids reward implementation, and the task that
  first needs them (T04) adds them.
- **Two pre-existing test failures remain in the suite**, both reproducible on
  the untouched `dev` commit and unrelated to this task:
  `tools/test_core_schema.py::test_activities_migration_preserves_legacy_events_and_is_repeatable`
  (the base schema declares an index on `activities.event_name` before the
  legacy-column rename, so the test's hand-built legacy table cannot be
  replayed against it) and two `editor-capabilities` CSS checks plus an
  `analytics` fixture error. They are documented, not fixed: fixing them is
  outside Task 02's scope and touches unrelated modules.

---

## 12. Production

Deployed 2026-12-14 06:49 UTC to `/var/www/noventix` by
`outputs/deploy/deploy_gamification_engine.py`:

- backup: `/var/backups/noventix/gamification-engine-20261214-064933`
  (a consistent `sqlite3 .backup` of the live database plus a copy of every
  replaced file under `previous/`);
- the two tables were created by the first request after the reload, which runs
  the schema file; the deployed files are byte-identical to the commit
  (`md5sum` compared);
- `php -l` clean on every deployed PHP file; `php8.2-fpm` reloaded;
- smoke: `/`, `/courses`, `/projects`, `/glossary`, `/articles`, `/about`,
  `/login`, `/assets/panel.css` → 200; `/dashboard`, `/dashboard/gamification`,
  `/admin-login` → 303 (login redirect, expected for an anonymous request);
- no `PHP Fatal`, `Warning` or `Uncaught` in the FPM log after the reload;
- a residue-free probe on the live database recorded an event, saw the repeat
  refused as a duplicate with the same id, rolled back, then recorded and
  processed a second event (skipped, `no_handler`), and deleted its own rows:
  zero event rows and zero audit rows remained.

Rollback is a copy back from `previous/` plus a database restore from the
staged `.backup`, then another FPM reload.

---

## 13. Readiness for Task 03

A producing module needs three lines:

```php
$recorded = gamification_event_record([...]);           // inside its transaction
// ... commit ...
if ($recorded['ok'] && !$recorded['duplicate']) gamification_event_process((int)$recorded['event_id']);
```

or one call to `gamification_event_dispatch()` after its commit. Task 03 adds
the emitter calls to the learning, project, workspace, dataset, darycheh and
community services, plus the backfill that imports historical rows with
`reward_status='none'`. No engine change is required for that work.
