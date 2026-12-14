# Badges & Medals backend

Task 04-A. Date: 2026-12-14. Branch `dev`, commits `3381466` and the one that
follows this report. Production `noventix.ir` untouched; staging
`http://62.60.191.247:8080`.

## 1. Audit (phase 0)

Full detail: `docs/gamification/gamification-badges.md` §1.

* **Reusable infrastructure:** event catalogue (19 types), recording with two
  unique keys, processing lifecycle with claim and transaction, handler
  registry, audit table, XP ledger and levels (read-only here), the task 03.5
  logger and correlation, the migration pipeline, the operator CLI pattern, the
  test runner and the staging environment.
* **What existed for badges:** nothing. `const BADGES` in `src/data.php` is
  unreferenced demo copy. `user_achievements` is a different, claim-based
  concept.
* **Missing:** definition store, award store, evaluator, idempotent writer, read
  API, operator tooling, documentation, tests.
* **Dependencies:** the engine had to run two consumers on one event.
* **Decisions needing approval:** B-01 the badge catalogue, B-02 badge vs medal
  taxonomy, B-03 rewards, B-04 revocation, B-05 admin surface.
* **Document/code gaps:** no badge design exists; `achievement_definitions` is
  not a badge design; `reward_type … 'badge'` treats a badge as a reward, which
  is a different object.

## 2. A defect this task had to fix

`gamification_handler_register()` assigned a single callable per event type.
Task 03 registered XP for nine types, so a badge consumer registering for
`learning.lesson_completed` would have **silently removed XP**. The registry now
holds a list, the engine runs the chain in order inside the existing
transaction, one consumer's skip does not stop the next, and any throw rolls the
whole event back. Lifecycle, claim, backoff and recovery are unchanged.

## 3. Architecture

```
verified event → engine → handler chain (one transaction)
                           ├─ xp_event_handler    (task 03)
                           └─ badge_event_handler (this task)
                                  ├─ active definitions for this event type
                                  ├─ metric: count of processed/skipped events
                                  └─ threshold reached → INSERT user_badges
```

A badge is earned, never claimed: there is no write endpoint. Progress is a
count of events already recorded, so there is no progress table.

## 4. Database

Migration `039_badges.{sqlite,mysql}.sql`, mirrored in both base schemas.

| Table | Purpose | Key |
| --- | --- | --- |
| `badge_definitions` | key, title, description, kind, category, criteria JSON, rules version, active, order | `badge_key` |
| `user_badges` | learner, badge, time, source event, rule version, actor | PK `(user_id, badge_key)` |

No seed rows, no reward column, no progress table. `badge_key` rather than `key`
because `key` is a reserved word in MySQL.

## 5. API

| Route | Method | Purpose |
| --- | --- | --- |
| `/gamification/badges` | GET | The learner's catalogue: earned and locked, with progress. Filters `status`, `kind`, `key`, `page`, `per_page`. |
| `/gamification/badges/summary` | GET | Totals, counts by kind, latest award. |

Both resolve the account from the session, return `{"ok":true,"data":…}` and
`401`/`422` JSON on failure. Detail of one badge is the list with `?key=`, as the
brief allows; there is no separate endpoint for it and no write endpoint at all.

## 6. Handler

`badge_event_handler()` — registered for the event types the active definitions
target. Validates nothing on the hot path (definitions are validated when
written), counts facts, awards idempotently, audits, and returns
`['badges'=>[…]]`, `['skip'=>'no_badge_rule']` or `['skip'=>'criteria_not_met']`.

## 7. Security

No client award, no user id parameter, no IDOR surface, replay blocked by the
primary key, race blocked by the engine claim plus the primary key, a failed
consumer rolls the award back, and no reward exists to manipulate.

## 8. Logging

`badges/define` (info), `badges/award` (info after commit, debug inside the
transaction), duplicate (debug), no-rule and not-met (debug). Every line carries
the event's `correlation_id` and `event_id`.

## 9. Tests

`tools/tests/tests-badges.php`, 15 sections covering the 14 required cases plus
diagnostics and migration repeatability. It runs against a real SQLite database
built from schema plus migrations and drives the real engine; the concurrency
case uses four real processes.

Result: **all badge checks passed** (86 assertions across 15 sections).

Full regression: 61 suites (every suite except the two `terminal` suites, which
hang on this host): **60 passed, 1 failed**. The failure is `editor-capabilities`
(two plans-page catalogue checks), which fails identically on the pristine
`7066a9b` tree and is unrelated to this task.

## 10. Files

New: `src/badges.php`, `database/migrations/039_badges.{sqlite,mysql}.sql`,
`tools/gamification_badges.php`, `tools/tests/tests-badges.php`,
`docs/gamification/gamification-badges.md`.

Changed: `src/app.php` (load and register), `src/gamification_engine.php`
(additive registry and chain), `src/router.php` (two read routes),
`tools/gamification_events.php` (badge section in `diagnose`),
`tools/tests/run.sh`, `tools/tests/tests-observability.php` (registry swap and
per-consumer skip reasons), both base schemas, `docs/gamification/README.md`,
`docs/gamification/gamification-event-engine.md`.

## 11. Staging

`http://62.60.191.247:8080` — the staging database was backed up before the
migration. After deploy: landing 200, `badge_definitions` and `user_badges`
created, unauthenticated API 401, authenticated API 200. A real definition
(`staging-first-lesson`, threshold 1) was created with the CLI, one lesson event
was emitted for a staging learner, and the API then returned the earned badge at
100 percent with `summary.earned = 1`. `logs.php trace` showed the badge line,
the XP line, the event and both audit rows under one correlation id.

Production was not touched.

## 12. Regression and remaining work

* Full regression: 61 suites, 60 passed, 1 pre-existing failure
  (`editor-capabilities`).
* **REQUIRES APPROVAL:** B-01 catalogue, B-02 taxonomy, B-03 rewards, B-04
  revocation, B-05 admin surface.
* **Limitation:** one metric (`count`); no notification when a badge is earned;
  definitions added mid-request are registered from the next request.
* **Not deployed to production.**
