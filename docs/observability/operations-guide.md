# Operations guide

What an operator runs, what to expect, and what to do when something is wrong.
Every command here is read-only unless it says otherwise.

## 1. The two tools

```bash
sudo -u www-data php tools/logs.php <command>
sudo -u www-data php tools/gamification_events.php <command>
```

They are shell-only on the server. There is no web page for either, and adding
one would be a new admin surface nobody asked for.

**Run them as the FPM user.** A tool run as root creates a root-owned log file,
and from that moment the web application cannot append to it — the logger counts
the failures and the lines are lost. `logs.php where` prints the file's owner and
the current user so the mismatch is visible before it costs anything.

## 2. Daily check

```bash
php tools/gamification_events.php diagnose
```

One command answers "is anything wrong right now?":

```
gamification diagnostics at 2026-12-14T09:12:44Z
  state: healthy
  counts by status:
    pending      0
    processing   0
    processed    412
    failed       0
    skipped      37
  pending due now      0
  pending scheduled    0
  stale processing     0
  types with no handler and work waiting:
    community.comment_posted      pending=3
```

What each line means:

| Line | Healthy value | What a bad value means |
| --- | --- | --- |
| `pending due now` | `0` | work is waiting and nothing is processing it — this application has no scheduler, so it will wait forever |
| `pending scheduled` | small | a retry is scheduled; check again after the time passes |
| `stale processing` | `0` | a worker died mid-handler; `recover` reclaims it |
| `failed` | `0` | a handler defect or a data problem; read `repeated failures` |
| `types with no handler and work waiting` | empty | a module emits an event no one consumes yet — expected during rollout, a defect otherwise |
| `XP-linked failures` | empty | a learner may be missing points; investigate with `logs.php trace` |

## 3. PHP-FPM configuration

The audit found `error_log()` writes nowhere. Two settings fix the class of
problem the logger cannot: a fatal error, a warning raised before the logger is
loaded, or output from a process that dies without unwinding.

In `/etc/php/8.2/fpm/pool.d/www.conf`:

```ini
catch_workers_output = yes
```

With this on, a worker's stderr reaches `/var/log/php8.2-fpm.log`, which is
already rotated weekly (12 kept, compressed). It also captures any `error_log()`
call the application still makes, so nothing is lost even if a call site is
missed.

The pool file also holds environment values. Read it with a targeted `grep` for
the one directive you need; never dump the whole file into a terminal, a ticket
or a chat.

Apply with:

```bash
php-fpm8.2 -t && systemctl reload php8.2-fpm
```

`reload`, not `restart`: a reload drains in-flight requests.

## 4. Log rotation

Two layers, both installed:

**In-process** — the day's file rolls to `.1` past 5 MB, keeping `.1`…`.5`. No
configuration; it is in `src/logger.php`.

**`logrotate`** — install `noventix-logrotate.conf`:

```bash
install -m 0644 -o root -g root \
  /var/www/noventix/docs/observability/noventix-logrotate.conf \
  /etc/logrotate.d/noventix
logrotate -d /etc/logrotate.d/noventix     # dry run, check the paths
```

It keeps 14 compressed daily files. `logrotate` renames the file the logger is
writing to; the logger opens with `'ab'` on every write, so it creates the new
day's file on the next line without losing anything.

**Disk-space protection.** `LOG_MAX_BYTES` × 6 caps one day at 30 MB.
`logrotate`'s 14 days cap the total. If `df` is a concern, the daily file size
is the first thing to check:

```bash
php tools/logs.php where
du -sh /var/www/noventix/storage/logs
```

## 5. Reading the log

```bash
php tools/logs.php counts                 # is something failing right now?
php tools/logs.php recent --level=error   # newest first
php tools/logs.php recent --module=xp --limit=20
php tools/logs.php trace <correlation-id> # the full chain for one operation
```

`counts` reads the last 2000 lines and prints a tally per level plus any write
failures. A non-zero `write failures` means the logger could not open the file —
check ownership and disk.

## 6. Investigating a learner's missing XP

1. `php tools/gamification_xp.php history <user-id>` — is there a row? What
   `event_id` does it carry?
2. `php tools/gamification_events.php inspect <event-key>` — what status, what
   failure category, what correlation id?
3. `php tools/logs.php trace <correlation-id>` — the request, the event, the
   audit trail and the XP rows in one view.

The four outcomes and what each means are in `event-tracing.md` §4.

## 7. When to build an outbox

The lost-event limitation is documented in `event-tracing.md` §5. Build the
outbox when, and only when, all three are true:

1. `logs.php recent --module=gamification --limit=200` shows `lost_event:true`
   lines that are not explained by a one-off deploy or restart;
2. the same event type recurs across learners, so the loss is systematic;
3. the business decision is that those points must not be lost.

Until then, the log is the mitigation: it makes the loss countable, and the
learner's own record makes a manual re-emit possible.

## 8. Escalation

| Symptom | First check |
| --- | --- |
| Every page returns 503 | `tail /var/log/php8.2-fpm.log`, then `logs.php recent --level=critical` |
| A single feature fails | `logs.php recent --level=error --limit=20`, find the module |
| XP not awarded | `diagnose`, then `trace` |
| Log directory empty | `logs.php where`; check `storage/logs` exists and is owned by `www-data` |
| Log file grows fast | `logs.php counts`; a single module repeating an error is the usual cause |

## 9. What not to do

* Do not delete a log file to free space. Rotate it, or copy it off-host first.
* Do not `chmod 777` the log directory. `0750` for the directory, `0640` for the
  file, owned by the FPM user.
* Do not add a second logging mechanism in a module. Add a context key.
* Do not raise `LOG_LEVEL` to `debug` and leave it there: the engine writes one
  line per event, and a busy day would fill the disk with routine records.
