# Task 04-C — Gamification UI, backend integration and final completion

Date: 2026-12-15. Branch `dev`. Staging: `http://62.60.191.247:8080`.
Production `noventix.ir` untouched.

Labels: **VERIFIED** (test or running-system evidence), **IMPLEMENTED**
(built, not fully verified), **NOT VERIFIED**, **BLOCKED**,
**REQUIRES PRODUCT APPROVAL**.

## 1. What was built

| System | Backend | UI |
| --- | --- | --- |
| XP & levels | `src/xp.php`, `src/levels.php` (unchanged) | overview card + existing progress page |
| Achievements | `src/gamification.php` (unchanged) | existing claim page at `dashboard/gamification/achievements` |
| Specialist badges | `src/badges.php` (unchanged; tiers preserved, not exposed) | earned-only section on the overview, no tier fields |
| Global medal | `src/medals.php` (unchanged) | current rank, seven-rank ladder, history, empty state |
| NEXA | new ledger `src/nexa.php`, migration 041, `GET /gamification/nexa`, `tools/gamification_nexa.php` | wallet card on the overview |

New route layout:

* `dashboard/gamification` — central overview (`gamification_overview_page()`)
* `dashboard/gamification/achievements` — achievement catalogue (the previous
  `gamification_page()`, markup/claim hooks unchanged)
* `dashboard/gamification/progress` — progress report (unchanged)

## 2. Files

New:

* `database/migrations/041_nexa_wallet.sqlite.sql`, `041_nexa_wallet.mysql.sql`
* `src/nexa.php`
* `tools/gamification_nexa.php`
* `public/assets/gamification.css`, `public/assets/gamification.js`
* `public/assets/gamification/{badges,medals,currency}/*.webp` (15 files)
* `tools/tests/tests-nexa.php`, `tools/tests/tests-gamification-ui.php`
* `docs/gamification/gamification-nexa.md`, `docs/gamification/gamification-ui.md`
* `docs/tasks/task-04-c.md` (this file)

Modified:

* `database/schema.{sqlite,mysql}.sql` (additive `nexa_transactions`)
* `src/app.php` (load `src/nexa.php`)
* `src/router.php` (`GET /gamification/nexa`, allow `gamification/achievements`)
* `src/views.php` (overview route, nav labels/icons, gamification assets, SPA
  list excludes the gamification pages)
* `src/gamification_views.php` (overview, badge/medal/NEXA view helpers,
  three-tab switch)
* `src/notifications.php` (achievement notification links to the claim page)
* `tools/tests/run.sh` (register `nexa` and `gamification-ui`)
* `docs/gamification/README.md`, `gamification-architecture-evolution.md`

## 3. Assets

Uploaded WebP files were copied byte-for-byte from `uploads/` into
`public/assets/gamification/` (no re-encode, no generated substitutes):

* `badges/{python_alchemist,neural_architect,data_explorer,bug_hunter,analytical_mind,future_builder,challenge_conqueror}.webp`
* `medals/{copper,bronze,silver,gold,platinum,diamond,titanium}_medal.webp`
  (the upload `paltinum_medal.webp` is stored under the correct
  `platinum_medal.webp` name)
* `currency/nexa_coin.webp`

## 4. Tests

`tools/tests/run.sh` on the server (throwaway SQLite built from schema + every
migration):

* `nexa` — all checks passed (schema constraints, validation, derived balance,
  no negative balance, idempotency, admin authorization + audit, isolation,
  pagination, no-write-route, diagnostics, concurrent writes).
* `gamification-ui` — 121 checks passed (overview empty and populated states,
  earned-only badge artwork, no tier fields or wording, medal artwork/empty
  state, NEXA wallet, preserved achievement/progress pages, route/nav/assets
  wiring, stylesheet contracts).
* `badges`, `tiers-medals`, `xp`, `gamification-events`, `observability` — all
  passed.
* Full regression: 88 suites, **82 passed, 6 failed**. The 6 are the known
  pre-existing environment failures proven on the `519bc87` baseline
  (`editor-capabilities`, `terminal`, `terminal-ui`, `terminal-security`,
  `help`, `concurrency`).

MySQL: migration and queries are written in MySQL syntax and reviewed
statically; no MySQL server exists on the host — **NOT VERIFIED**.

## 5. Staging

Backup before deployment:
`/var/backups/noventix-staging-pre-04c-20261215131457.sqlite`
(`PRAGMA integrity_check` → ok; 6 users, 9 XP rows, 5 badge awards, 1 medal).

After deployment (files copied from the committed tree, migration 041 applied
by the first FPM request, `nexa_transactions` created with 0 rows):

* landing 200; unauth `/gamification/nexa`, `/medal`, `/badges`, `/summary` → 401;
* assets 200 (`gamification.css`, `gamification.js`, badge/medal/coin WebP);
* `tools/gamification_nexa.php adjust 9 50 --admin=2 --source=smoke --key=smoke-04c`
  → entry #1, balance 50; the repeat reported duplicate and left the balance at
  50; both audited in `gamification_audit_logs` (`subject_type='nexa'`), no
  error lines in the app log;
* authenticated learner (user 9):
  * `GET /gamification/nexa` → 200, balance 50, one transaction;
  * `GET /gamification/medal` → 200, silver rank;
  * `GET /dashboard/gamification` → 200, hero + `data-three-scene`, silver
    artwork, NEXA coin and balance, badge empty state (user 9 earns none of the
    seven approved badges), no badge artwork, no Copper fallback;
  * `GET /dashboard/gamification/achievements` → 200, 20 achievement cards and
    the claim endpoint hook;
  * `GET /dashboard/gamification/progress` → 200;
  * partial-header request to `dashboard/gamification` → 409 (full-page load).

## 6. Commits

| Commit | Contents |
| --- | --- |
| `3f28343` | NEXA ledger, migration 041, schema, read route, CLI, `nexa` suite |
| `c19a9cd` | gamification overview UI, earned-only badge/medal/NEXA views, assets, motion/stylesheet, `gamification-ui` suite |
| (this commit) | documentation, NEXA/UI docs, task report |

Pushed to `github` (`dev`).

## 7. Open items

* NEXA earning/spending rules, prices and reward values — **REQUIRES PRODUCT
  APPROVAL**; no rule, event handler, endpoint or button is active.
* Approved badge earning conditions remain inactive (`rule_approved = 0`);
  tier tables and tier API fields stay for backward compatibility but are not
  displayed in the new UI.
* MySQL execution — **NOT VERIFIED** (no MySQL server on the host).
* Production has no gamification tables or assets from this task — untouched.
