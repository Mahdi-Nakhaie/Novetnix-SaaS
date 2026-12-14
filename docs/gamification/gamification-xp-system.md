# Gamification — XP System (implemented)

Task 03 deliverable. What was built, what was deliberately left inactive, and
why.

Labels: **VERIFIED** · **IMPLEMENTED** · **NOT IMPLEMENTED** · **NOT TESTED** ·
**BLOCKED**.

---

## 1. What this task adds

| Concern | Where |
| --- | --- |
| XP ledger, widened and self-explaining | `xp_transactions` (migration 037) |
| Reward rules, versioned and inactive by default | `reward_rules` (038) |
| Level formula version and master switch | `gamification_config` (038) |
| Level history, one row per level ever reached | `xp_level_history` (038) |
| The XP domain: award, summary, history, admin grant | `src/xp.php` |
| The level curve: thresholds, inverse, history | `src/levels.php` |
| XP handler on the task 02 engine | `xp_register_handlers()` |
| Read endpoints | `GET /gamification/summary`, `GET /gamification/history` |
| Operator tool | `tools/gamification_xp.php` |
| Emitters in the producing modules | see §6 |

Not built, by instruction: NEXA, badges, achievements changes, avatar, shop,
quests, competitions, leagues, season pass, any gamification UI, any admin UI,
and any reward value.

---

## 2. Data model

`xp_transactions` after the widening:

| Column | Meaning |
| --- | --- |
| `id` | the row |
| `user_id` | the learner |
| `source` | the module that earned it: `project`, `achievement`, `lesson`, `quiz`, `course`, `challenge`, `dataset`, `darycheh`, `community`, `admin`, `backfill` |
| `source_key` | that module's own stable key, so the same fact cannot pay twice |
| `amount` | always positive |
| `label` | a short human reason |
| `event_id` | the verified event that caused it — unique when present |
| `rule_id`, `rule_version` | the reward rule that set the amount |
| `formula_version` | the level curve in force when it was paid |
| `reversal_of` | the row this compensates (reserved; see §7) |
| `created_at` | when |

Two unique keys protect one award from ever existing twice:

1. `UNIQUE(user_id, source, source_key)` — the original ledger's guard.
2. `UNIQUE(event_id) WHERE event_id IS NOT NULL` — task 03's guard, which makes
   a second integration that also pays for the same event impossible.

### 2.1 The total is derived, not stored

`xp_total()` is `SUM(amount)`. There is no balance column, so a balance can
never disagree with the history that explains it. `xp_consistency_report()`
returns any learner whose ledger is empty or non-positive, which is the only
shape a broken write could take.

This is the simplest reliable projection on this database. If profiling ever
shows the sum is too slow, a cache table can be added later, written in the same
transaction — never instead of the ledger.

---

## 3. The XP domain

`src/xp.php` owns every write to the ledger.

```php
xp_ledger_award(int $userId, string $source, string $sourceKey, int $amount, array $meta = []): bool
xp_total(int $userId): int
xp_summary(int $userId): array
xp_history(int $userId, int $page = 1, int $perPage = 20): array
xp_consistency_report(int $limit = 50): array
xp_event_handler(array $event): array
xp_admin_grant(int $userId, int $amount, string $reason, int $adminId, string $requestKey): array
```

- No module computes an amount. The amount comes from `reward_rules`.
- No module writes the ledger directly except through `xp_ledger_award()`.
  `learner_xp_award()` — the function the project and achievement paths already
  used — now delegates to it, so there is one write path, not two.
- `xp_ledger_award()` refuses a zero or negative amount, an empty key and an
  unknown source before the database sees it.

### 3.1 What a row can explain

For any ledger row the application can answer: why (source + label), from which
verified event (`event_id`), how much (`amount`), when (`created_at`), which
rule and version paid it (`rule_id`, `rule_version`), and which formula version
was in force (`formula_version`). That is the brief's explainability
requirement, satisfied by columns rather than by a join to a mutable
configuration.

---

## 4. Read interface

| Endpoint | Auth | Returns |
| --- | --- | --- |
| `GET /gamification/summary` | session | total, level, floor, next, remaining, progress, formula version, rules switch, last 10 level transitions |
| `GET /gamification/history?page=N` | session | 20 ledger rows, row count, XP total, page count |

Both read the **session's** user id. There is no user parameter, so a crafted id
cannot read another learner's data; an anonymous request gets a JSON 401. They
are reads: no CSRF token, and no row is written.

The existing panel pages keep reading `learner_progress_summary()` and
`skill_level()`, which now delegate to the new curve. No page was redesigned.

---

## 5. Administrative correction

`xp_admin_grant()` — a **grant**, not an edit:

- requires an existing, **active** `admin_accounts` row;
- requires a reason of at least 8 characters;
- requires a request key, so a retry is a no-op;
- writes one new ledger row (`source='admin'`) and one `gamification_audit_logs`
  row with the administrator, the amount and the reason;
- never touches an earlier row.

**Negative adjustments are refused.** Reversals are open decision D-05, and
inventing a policy would be worse than refusing. Documented as a future
capability, exactly as the brief allows.

---

## 6. Event integration

The XP domain registers one handler on the task 02 engine for the event types it
understands:

| Event type | Ledger source |
| --- | --- |
| `learning.lesson_completed` | `lesson` |
| `learning.quiz_passed` | `quiz` |
| `learning.course_completed` | `course` |
| `challenge.passed` | `challenge` |
| `dataset.imported` | `dataset` |
| `darycheh.completed` | `darycheh` |
| `community.post_published` | `community` |
| `community.reply_published` | `community` |

`project.completed` is registered too, but the handler refuses it: `lp_grant()`
already pays for a project completion, and paying again would be the duplicate
integration the ledger's unique keys exist to catch. The handler answers
`skip: legacy_source` instead.

The emitters were added at the verified transition in each module, **after** its
own write commits, through `gamification_emit_safe()`, which logs an engine
failure and never turns a successful learner action into an error page.

Details, including the transaction boundary, are in
[gamification-xp-event-integration.md](gamification-xp-event-integration.md).

---

## 7. What is inactive, and why

`gamification_config.xp_rules_enabled` is `0` and `reward_rules` is empty.

No per-event XP value has been approved (open decision D-02). The brief is
explicit: complete the infrastructure, keep unapproved rules inactive, and do
not deploy active reward rules whose values have not been approved. So:

- the pipeline is live: events are recorded, the handler runs, and it answers
  `skip: rules_disabled` or `skip: no_active_rule`;
- no XP moves from the new sources;
- the two sources that already paid before this task — projects and
  achievements — keep paying exactly as they did, through the same ledger.

Activating a value is one operator command
(`tools/gamification_xp.php rule-set … --activate` followed by `switch on`), and
it is a product decision, not a technical one.

---

## 8. Measured performance

`outputs/bench/xp_bench.php`, on the production host against a local SQLite
file:

| Operation | Average |
| --- | --- |
| level lookup, low total | 7 µs |
| level lookup, high total (10⁸) | 4 µs |
| threshold, closed form | < 1 µs |
| one ledger award (one commit) | 35 ms |
| total (`SUM`), 200 rows | 0.13 ms |
| history page of 20 | 0.26 ms |

The award cost is the database commit, not the domain: a single-row transaction
on this host costs ~35 ms because the live file uses SQLite's `delete` journal,
so every commit is an `fsync`. The level lookup is pure integer arithmetic and
is measurably *faster* at a high total than a low one, because the binary search
over the closed form does not depend on how many levels were passed.

Reads are cheap and indexed: the history query uses
`idx_xp_transactions_user (user_id, created_at)`, so a learner's history is a
range scan of their own rows, never a table scan.

This is a per-operation figure, not a throughput claim.

---

## 9. Production

Deployed 2026-12-14 08:07 UTC to `/var/www/noventix` by
`outputs/deploy/deploy_xp_domain.py`:

- backup: `/var/backups/noventix/xp-domain-20261214-080723` — a consistent
  `sqlite3 .backup` of the live database plus the previous version of every
  replaced file under `previous/`;
- dry run before install: the staged code, loaded against a copy of the live
  database, applied the schema and the migrations and called the domain
  without throwing;
- `php -l` clean; `php8.2-fpm` reloaded;
- the ledger is unchanged: 11 rows, 810 XP, and both learners keep their level
  (640 XP → level 2, 170 XP → level 1);
- the new columns exist, the three tables exist, the config is seeded and
  `xp_rules_enabled=0`;
- the curve reports level 10 at 16 000 and level 11 at 19 500;
- smoke: `/`, `/courses`, `/login`, `/projects`, `/glossary` → 200;
  `/dashboard/gamification` → 303; `/gamification/summary` → 401 (anonymous);
- no `PHP Fatal`, `Warning` or `Uncaught` in the FPM log, no 5xx in nginx;
- a residue-free probe recorded an event, processed it (`skipped`,
  `ineligible`), confirmed the total did not move, then deleted the event and
  its audit rows: zero events, zero audit rows, eleven ledger rows.

### 9.1 The first attempt took the site down

The first deployment at 08:02 UTC answered 503 on every page. The base schema
declared `CREATE UNIQUE INDEX … ON xp_transactions(event_id)` beside the table.
On an existing database `CREATE TABLE IF NOT EXISTS` is a no-op, so the index
ran against a column the old table did not have; `db()` threw and every request
failed.

The files were rolled back from `previous/`, FPM was reloaded, and the site
answered 200 before any further change. The database was never modified: the
failure happened before the migration ran, and the ledger still held its 11
rows.

The fix moved both new indexes into `db()`, after the widening check and each in
its own `try/catch`, because a missing index is a performance problem while a
failed schema is an outage. `tools/test_core_schema.py` now builds a
pre-task-03 database and applies the current schema to it — the exact shape of
the regression.

---

## 10. Limitations

- **No reward value is active.** XP from lessons, quizzes, courses, challenges,
  datasets, darycheh and community is recorded as an event and skipped. This is
  the intended state until D-02 is approved.
- **No reversal.** Blocked on D-05; the column exists, the operation does not.
- **No UI.** The read endpoints and the operator tool are the interface; the
  panel keeps its current pages.
- **MySQL runtime not tested.** Production is SQLite; the MySQL DDL is written
  to match and was reviewed, but no MySQL server was available.
- **Emitters are best-effort.** A failure to record an event is logged and
  swallowed, so a learner is never blocked by the gamification layer. The
  trade-off is that an event can be missing if the engine is broken; the
  diagnostics in `tools/gamification_events.php` are how that is noticed.
