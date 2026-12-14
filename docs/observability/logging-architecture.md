# Logging architecture

One logger, one record shape, one file per day. This document describes what
`src/logger.php` is, what it deliberately is not, and how the rest of the
application is expected to use it.

## 1. Why a file and not `error_log()`

On this host `error_log()` from a web request writes nowhere: the FPM pool has no
`error_log` destination and does not capture worker output. That is measured, not
assumed — see `audit.md` §2. The logger therefore writes its own file.

It is not a framework. There is no handler stack, no channel registry, no
Composer dependency, no configuration file. A log line is one JSON object
appended to one file, and the fields are the ones operators search on.

## 2. Where the records go

```
/var/www/noventix/storage/logs/app-YYYY-MM-DD.log
```

* `storage/` is outside the document root (`public/`), so no URL can reach it.
* The directory is created on first write with mode `0750`; the file is created
  with `0640`. Neither is world-readable.
* `LOG_DIR` overrides the directory when it is an absolute path. It exists for
  the test suite and for a host that mounts its own volume; a relative or empty
  value is ignored.
* One file per UTC day. `log_path()` derives the name from `gmdate()`, so a
  record written at 23:59 UTC and one at 00:01 UTC are in different files.

## 3. The record

Every line is a JSON object with these required fields:

| Field | Meaning |
| --- | --- |
| `ts` | ISO 8601 UTC timestamp, `YYYY-MM-DDTHH:MM:SSZ` |
| `level` | `debug` \| `info` \| `notice` \| `warning` \| `error` \| `critical` |
| `env` | `APP_ENV`, default `production` |
| `module` | the subsystem: `http`, `auth`, `xp`, `gamification`, `database`, … |
| `operation` | what it was doing: `request`, `award`, `handler_failure`, … |
| `message` | the human sentence, sanitized and bounded |
| `correlation_id` | the operation's id (always present) |
| `request_id` | present for a web request |

Any additional keys are the caller's context. The fields the brief names —
`error_category`, `exception`, `event_id`, `user_id` — are context keys written
by `log_exception()` and by the call sites that have them:

```php
log_exception($e, 'gamification', 'handler_failure', [
    'event_id' => $eventId,
    'event_type' => $eventType,
    'user_id' => $userId,
    'failure_category' => $category,
]);
```

produces

```json
{"ts":"2026-12-14T09:12:44Z","level":"error","env":"production",
 "module":"gamification","operation":"handler_failure",
 "message":"provider returned 503","correlation_id":"9f2c…","request_id":"a71b…",
 "exception":"RuntimeException","error_category":"runtime","event_id":418,
 "event_type":"learning.lesson_completed","user_id":1207,
 "failure_category":"handler_terminal"}
```

There is no stack trace. A trace carries absolute paths and argument values,
which belong in a debugger; the class, the category and a bounded message are
what an operator needs to locate the defect.

## 4. Levels

| Level | Rank | Used for |
| --- | --- | --- |
| `debug` | 10 | expected, high-volume events: a duplicate, a skip, a recorded event |
| `info` | 20 | a normal outcome worth counting: XP awarded, request completed |
| `notice` | 30 | a normal but unusual outcome |
| `warning` | 40 | a recoverable problem: a scheduled retry, a refused event, a reclaimed stale lock |
| `error` | 50 | an operation failed and will not retry itself |
| `critical` | 60 | the request could not be served, or a failure record could not be written |

The minimum level written is `LOG_LEVEL` (default `info`). A test run sets
`LOG_LEVEL=debug`; production leaves it at `info`, so duplicates and skips are
not written to disk unless an operator raises it temporarily.

`LOG_LEVEL=debug` is a deliberate operational lever: it makes the full event
lifecycle visible without a code change. Raise it in the pool environment, reload
FPM, and lower it again when the investigation is done.

## 5. The interface

The whole contract is six functions plus three helpers:

```php
log_debug($module, $operation, $message, $context = []);
log_info(...); log_notice(...); log_warning(...); log_error(...); log_critical(...);
log_exception(Throwable $e, $module, $operation, $context = [], $level = 'error');
app_error_log($message, ?Throwable $e = null, ?string $module = null);
```

* `log_exception()` adds `exception` and `error_category` from the throwable and
  uses its message as the log message.
* `app_error_log()` is the drop-in replacement for the pre-existing
  `error_log('…: '.get_class($e))` calls. It keeps the original sentence, adds
  the exception detail, and names the module from the calling file so no call
  site had to be rewritten to gain a module field.

Read-side helpers, used only by the operator tool:

```php
log_recent(array $filters = [], int $limit = 100): array
log_level_counts(int $tail = 2000): array
```

## 6. Error categories

`log_error_category()` maps an exception's *type* — never its message — to a
stable string an operator can group by:

| Category | Exception |
| --- | --- |
| `database` | `PDOException` |
| `retryable` | `GamificationEventRetryable` |
| `validation` | `InvalidArgumentException` |
| `logic` | `LogicException` |
| `runtime` | `RuntimeException` |
| `unexpected` | anything else |

A message changes with the data; the category does not. That is what makes
"show me every database failure in the last hour" a query rather than a grep.

## 7. Safety rules

**Redaction.** A field whose name contains a secret word is replaced with
`[redacted]` regardless of its value: `password`, `password_hash`, `secret`,
`token`, `api_key`, `csrf`, `otp`, `authorization`, `cookie`, `session`,
`validator`, `selector`, `private_key`, `merchant_id`, `bootstrap_key`,
`runner_token`, `access_token`, `refresh_token`. Matching is on the normalised
key, so `X-CSRF-Token` and `csrf_token` are the same field.

A value is also redacted when it *looks* like a credential under an innocent
name: a `Bearer …` prefix, a hex string of 32 characters or more, or a
base64-shaped string of 40 characters or more.

**Injection.** `log_sanitize()` strips control characters (including newline and
carriage return), collapses whitespace, and bounds the length. A message cannot
create a second line, and a string that looks like a JSON record is stored as a
string inside `message`, never parsed as a record.

**Bounds.** A message is capped at 2000 characters, a context field at 512, and
context nesting at 3 levels. Anything beyond is truncated with `…` or replaced
with `[depth]`.

**Never throws.** `log_append()` is best-effort by contract. A missing
directory, a full disk or a permissions error increments
`$GLOBALS['log_write_failures']` and returns. A learner's request must never
fail because a log line could not be written.

## 8. Rotation and retention

Two layers, because they answer different questions:

1. **In-process, size-based.** When the day's file passes 5 MB
   (`LOG_MAX_BYTES`), it is renamed to `.1`, the previous `.1` to `.2`, and so
   on up to `.5`. The oldest is dropped. This bounds a single day's damage from
   an error loop.
2. **`logrotate`, daily, 14 days, compressed.** Installed from
   `noventix-logrotate.conf`. This bounds total disk use across days.

Neither deletes a file an investigation needs: 14 days of compressed daily
files plus the current day is the retention promise. If a security
investigation needs longer, the files are copied off-host before the rotation
window closes — `logrotate` never touches a copy outside `storage/logs`.

## 9. What is deliberately not here

* No central log server. The deployment is one host; shipping logs off-host
  would add a dependency without an operator asking for one.
* No log-to-database. A database failure is exactly the case the log has to
  survive.
* No per-request buffering. A fatal error must leave the lines written before it.
* No second logging abstraction. Every module uses these functions; a module
  that needs a new field adds a context key.
