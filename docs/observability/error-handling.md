# Error handling conventions

This document is the rulebook every module follows. It exists because the audit
found the same shape in dozens of files: a `try { … } catch (Throwable $e) {
error_log(…) }` that recorded the exception class and nothing else, in a
mechanism that wrote nowhere.

## 1. The rule

> Every caught exception is either handled (the caller recovers and continues),
> or logged exactly once with enough context to act on, or re-thrown. It is never
> silently discarded.

There are three legitimate reasons to catch:

1. **Recovery.** The operation has a defined fallback and the caller can proceed.
   Log at `warning` or `info` depending on whether the fallback is expected.
2. **Boundary.** This is the outermost frame (the HTTP entry point, a CLI tool,
   a background pass) and nothing above it will handle the exception. Log at
   `error` or `critical`, then answer the user consistently.
3. **Best-effort side effect.** The user's operation has already succeeded and
   the side effect is allowed to fail (an event emission, a notification, an
   audit write). Log at `error` and continue — but log.

Catching to call `error_log()` and continuing is not one of the three. That was
the old pattern; it is what this task removed.

## 2. What each error class means

| Situation | Exception | Category | Level | User sees |
| --- | --- | --- | --- | --- |
| Invalid input | `InvalidArgumentException` | `validation` | `warning` | the field-specific message |
| Not authenticated | redirect / 401 | — | `info` | the login page |
| Not authorized | `InvalidArgumentException` at the guard | `validation` | `warning` | a refusal message |
| Database failure | `PDOException` | `database` | `error` (or `critical` if init) | generic "try again" |
| External service failure | `RuntimeException` | `runtime` | `warning` if retryable, else `error` | the feature's own fallback |
| Event processing failure | thrown from a handler | `retryable` or `runtime` | `warning` if retrying, else `error` | nothing — the learner's action already succeeded |
| XP processing failure | thrown from `xp_event_handler` | as above | as above | nothing |
| Unexpected | anything else | `unexpected` | `critical` | generic 503 |

## 3. Never expose internals

* `display_errors` is `0` in the entry point and the entry point sets it
  explicitly, so a stack trace cannot reach a browser even if the pool's default
  changes.
* The outermost catch answers with a fixed sentence:
  `سرویس موقتاً در دسترس نیست. کمی بعد دوباره تلاش کنید.` It does not echo the
  exception message, the class, a path or a query.
* A module that answers with an error message answers with a sentence it wrote,
  not with `$e->getMessage()` from a database exception.
* The log records the exception class, the category and a bounded message. It
  does not record the trace, so no absolute path is written.

## 4. Log once, at the boundary that decides

The exception is logged by the layer that *decides* what happens, not by every
layer it passes through.

* A repository function that catches a `PDOException` and re-throws it does not
  log. The caller that turns it into a user-visible outcome logs.
* A handler that throws is logged by the engine, which is the layer that decides
  whether the event retries. The handler does not also log.
* The HTTP entry point logs a request that reached it unhandled. A module that
  already answered the user has already logged.

The one deliberate exception is the failure-record write in
`gamification_event_record_failure()`: the normal path writes the failure to the
database, and only if *that* write fails does it emit a `critical` line. Two
records never describe the same failure at the same time.

## 5. Transaction behaviour is preserved

Logging never joins, starts, commits or rolls back a transaction. It writes a
file. That is why a log line can exist for a row that was later rolled back — and
why the line says so:

* `gamification_event_record()` writes `"Event recorded"` with
  `committed: true` only when it owned the transaction and committed it.
* Inside a caller's transaction it writes `"Event staged in caller transaction"`
  with `committed: false`, because the row can still disappear.

A log that claimed a commit it could not see would be worse than no log.

## 6. The consistent user-facing answers

| Kind | Response |
| --- | --- |
| Validation | the module's own message, HTTP 200 or 400 as the form expects |
| Authentication | redirect to login, or 401 for the API endpoints |
| Authorization | the module's refusal message, HTTP 403 where the endpoint is JSON |
| Database / unexpected | 503 with the fixed sentence |
| Event/XP failure | no change — the learner's action already succeeded |

A module never converts a failure into a success response. The one place a
"successful" response deliberately hides a failure is `gamification_emit_safe()`,
which is an approved policy, and it now logs the loss.

## 7. Where the code is

| Concern | File |
| --- | --- |
| Logger, redaction, correlation | `src/logger.php` |
| Entry-point catch | `public/index.php` |
| Database init and schema warnings | `database/connection.php` |
| Event engine failures | `src/gamification_engine.php` |
| Event emission | `src/gamification_events.php` |
| XP handler | `src/xp.php` |

## 8. Known limitation

A PHP fatal error (memory exhaustion, a compile error in a file loaded after the
logger, a timeout kill) cannot be caught by this layer. Those reach the operator
only through the FPM error log, which is why `catch_workers_output` is enabled —
see `operations-guide.md` §3. The logger covers every *thrown* `Throwable`; it
does not cover a process that dies without unwinding.
