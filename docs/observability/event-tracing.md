# Event and XP tracing

How one operation is followed from the HTTP request that started it to the XP row
it produced, and what to do when the chain breaks.

## 1. The chain

```
HTTP request
  └─ public/index.php          log_request_begin()      → request_id
     log_correlation_begin()                            → correlation_id
        └─ module commits its own write
           └─ gamification_emit_safe()
              └─ gamification_event_record()
                 │  the row's correlation_id is the request's
                 └─ gamification_events          (event_id)
                    └─ gamification_event_process()
                       │  log_correlation_adopt(event.correlation_id)
                       ├─ gamification_audit_logs (accepted → processed)
                       └─ xp_event_handler()
                          └─ xp_transactions      (event_id → event)
                             └─ xp_level_history  (event_id → event)
```

Every arrow is a stored column, not a convention:

| From | To | Column |
| --- | --- | --- |
| log line | request | `correlation_id`, `request_id` |
| event row | request | `gamification_events.correlation_id` |
| audit row | event | `gamification_audit_logs.correlation_id` |
| XP row | event | `xp_transactions.event_id` |
| level row | event | `xp_level_history.event_id` |

So a correlation id is enough to answer "what did this operation do?", and an
`event_id` is enough to answer "where did this award come from?".

The XP award line is written **after** the engine commits, from the value the
handler returned. A handler runs inside the engine's transaction, so a line
written there would survive a rollback and claim an award that does not exist.

## 2. Correlation id lifecycle

1. `public/index.php` calls `log_request_begin()` and
   `log_correlation_begin($_SERVER['HTTP_X_REQUEST_ID'] ?? null)` before anything
   can fail.
2. A client-supplied `X-Request-ID` is accepted only when it matches
   `^[A-Za-z0-9._-]{8,64}$`. Anything else is replaced with a fresh
   `bin2hex(random_bytes(12))` (24 hex characters). An arbitrary header is
   untrusted input; it may be adopted, never obeyed.
3. `gamification_event_correlation_id()` returns the request's id when one
   exists, so the event row and the request log lines carry the same value.
4. `gamification_event_process()` calls `log_correlation_adopt()` with the
   event's own id. Every line written while the handler runs — the XP award, the
   failure record — carries it. This matters most for the CLI, where a batch of
   events is processed in one process: each event's lines carry that event's id,
   not the CLI's.
5. `log_correlation_adopt()` refuses anything that does not match the pattern, so
   a corrupted database value cannot become an injection point.

There is no correlation id on a log line that predates the first request (a CLI
tool that never calls `log_correlation_begin()`): `log_correlation_id()` creates
one on first use, so the field is always present.

## 3. What each event outcome looks like

| Outcome | DB | Log | Level |
| --- | --- | --- | --- |
| recorded | row `pending` | `event_record` / `Event recorded` | `debug` |
| staged in caller tx | row `pending`, caller commits | `event_record` / `Event staged in caller transaction`, `committed:false` | `debug` |
| duplicate | no new row; audit `duplicate` | `event_record` / `Duplicate event ignored`, `duplicate:true` | `debug` |
| refused | no row; audit `rejected` | `event_reject` / `Event refused by validation`, `reason` | `warning` |
| processed | `processed` | `event_process` / `Event processed` | `debug` |
| skipped, no handler | `skipped`, `no_handler` | `event_process` / `Event skipped: no handler` | `debug` |
| skipped, ineligible | `skipped`, `ineligible` | `event_process` / `Event skipped: ineligible`, `skip_reason` | `debug` |
| retryable failure | `pending`, later `available_at` | `handler_failure`, `retryable:true`, `retry_scheduled:true` | `warning` |
| terminal failure | `failed` | `handler_failure`, `retryable:false` | `error` |
| attempts exhausted | `failed`, `max_attempts` | `handler_failure`, `retryable:true`, `retry_scheduled:false` | `error` |
| lost at emission | nothing | `event_emit` / `Event emission skipped inside an open transaction` | `warning` |
| lost at emission (throw) | nothing | `event_emit`, `lost_event:true` | `error` |
| stale claim recovered | back to `pending` | `event_recover` / `Stale processing lock reclaimed` | `warning` |

The distinctions the brief asks for are therefore in the data, not in prose:

* **duplicate vs error** — `duplicate:true` at `debug`, never `error`.
* **handler vs validation failure** — a validation refusal is
  `event_reject` at `warning` with a `reason`; a handler failure is
  `handler_failure` with a `failure_category` of `handler_terminal`,
  `handler_retryable` or `max_attempts`.
* **retryable vs terminal** — the `retryable` and `retry_scheduled` booleans and
  the level: `warning` when the engine will try again, `error` when a person must.

## 4. Investigating a failed XP award

The question is always the same: *the learner says they got no points — why?*

```bash
php tools/logs.php trace <correlation-id>
```

That command prints, in order:

1. the log lines for that correlation id,
2. the event rows with their status, attempts and failure category,
3. the audit trail (`accepted`, `duplicate`, `rejected`, `processed`, `skipped`,
   `failed`, `retried`, `recovered`),
4. the XP rows whose `event_id` is in that trace.

If you do not have the correlation id, work backwards from the learner:

```bash
php tools/gamification_xp.php history <user-id>     # the ledger, with event ids
php tools/gamification_events.php inspect <event-key>
```

`history` shows `event_id` on each row; `inspect` shows the event's own
correlation id; `logs.php trace` on that id shows the request that produced it.

If there is no XP row at all, the event's `status` and `failure_category` say
why: `skipped/ineligible` (a rule did not apply), `skipped/no_handler` (no
handler registered — should not happen for an XP type), `failed/handler_terminal`
(a defect), or no event row at all (the emission was lost — look for an
`event_emit` line with `lost_event:true`).

## 5. The lost-event limitation

`gamification_emit_safe()` is best-effort by approved policy: the learner's
lesson completion, project save or post is already committed, and an engine
problem must not turn it into an error page. When the emission fails, the event
is **lost**. It is not queued, and nothing retries it.

What this task added is visibility, not durability:

* every failure produces a structured line with the event type, the source
  module, the source entity and the correlation id;
* the line carries `lost_event: true`, so it can be counted;
* the learner's own record still exists, which is what makes a manual re-emit
  possible once the cause is fixed.

An outbox would close the gap. It was evaluated and **not** built: this
application has no scheduler, the emitter runs in the same request as the domain
write, and the approved architecture says not to add a second delivery mechanism
without a demonstrated need. If emissions are observed to fail in practice, the
right change is an outbox table written in the caller's transaction and drained
by the operator tool — a task of its own, not a side effect of this one. See
`operations-guide.md` §7 for the trigger condition.

## 6. What is not changed

The event lifecycle — `pending → processing → processed|skipped|failed`,
the claim, the transaction boundaries, the backoff, the stale-lock recovery —
is exactly as task 02 shipped it. No handler was added or removed. No XP value,
rule, level formula or eligibility check was touched. The only code changes are
log calls and the read-only diagnostics function.
