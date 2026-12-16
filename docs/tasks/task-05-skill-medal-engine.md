# Task 05 — Automatic Skill Medal engine

Date: 2026-12-16. Branch `dev`.

Labels: **IMPLEMENTED**, **VERIFIED**, **NOT VERIFIED**, **BLOCKED**,
**REQUIRES PRODUCT APPROVAL**.

## 1. Scope delivered

* `src/medal_engine.php`: policy read/save/validation, verified-evidence
  ledger, canonical per-competence aggregation, diminishing-return scoring,
  Skill Score persistence, progress calculation, Copper initialization,
  recalculation and one-step gated promotion, plus the three domain adapters
  (`project.completed`, `learning.quiz_passed`, `darycheh.completed`) and
  handler registration.
* `database/migrations/043_skill_medal_engine.{sqlite,mysql}.sql` and both
  schemas: `medal_evaluation_policies`, `medal_evidence`,
  `medal_skill_scores`, `medal_score_changes`, `medal_promotion_reads`, the
  additive `user_medal_history` score/policy/evidence columns, the seeded
  (inactive) policy version 1, the forced-off gate, and the idempotent Copper
  backfill.
* `database/connection.php`: applies migration 043 on connect when the policy
  tables/policy row are missing.
* `src/auth.php`: initial Copper written in the registration transaction.
* `src/medals.php`: `medal_assign()` accepts score/policy/evidence details,
  locks the learner, never overwrites an existing rank during initialization,
  and the read model exposes score, progress and extended history.
* `src/notifications.php`: `medal` feed source for genuine promotions and
  `medal_promotion_reads` read marks.
* `src/gamification_views.php` and `public/assets/gamification.css`: Skill
  Score, next-rank progress, prerequisites, top-rank and empty states, and
  score shown on promotion history.
* Tests: `tools/tests/tests-medal-engine.php` (new `medal-engine` suite),
  updates to `tests-tiers-medals.php`, `tests-medal-proposal.php`,
  `tests-gamification-ui.php`, `tools/tests/run.sh`, `tools/test_core_schema.py`.
* Documentation:
  `docs/gamification/gamification-skill-medal-engine.md`,
  `docs/gamification/README.md`,
  `docs/gamification/gamification-implementation-roadmap.md`.

## 2. Decisions and gates

| Item | Status |
| --- | --- |
| Automatic promotion (`medal_auto_enabled`) | **REQUIRES PRODUCT APPROVAL** — ships `0`, stays off |
| Proposed scoring policy version 1 (weights, thresholds, minimum evidence) | **REQUIRES PRODUCT APPROVAL** — seeded with `active=0`; no code fallback |
| Reading a rank, history, evidence and progress | IMPLEMENTED |
| Verified evidence from project completion, quiz pass and independent Darycheh evaluation | IMPLEMENTED |
| Copper initialization for new and existing accounts | IMPLEMENTED |

The engine cannot promote without both an active policy row and the gate
turned on. Activating either is a product decision and was not done.

## 3. Database

* SQLite migration 043 and both schema files are applied and exercised by the
  server test suite.
* MySQL migration 043 is written in MySQL syntax and mirrored in
  `database/schema.mysql.sql` and `database/connection.php`; execution against a
  live MySQL server is **NOT VERIFIED** (no MySQL server in this environment).
* No destructive migration: tables/columns are additive, seeds are guarded,
  and existing ranks/history are preserved.

## 4. Verification

| Check | Result |
| --- | --- |
| PHP lint of changed PHP files (server PHP 8.2) | VERIFIED |
| `medal-engine` suite | VERIFIED — all checks pass |
| Gamification/regression suites: `gamification-events`, `xp`, `observability`, `badges`, `tiers-medals`, `nexa`, `gamification-ui` (270 checks), `badge-selection`, `medal-proposal`, `medal-engine` | VERIFIED — 10/10 suites pass on server SQLite |
| `tools/test_core_schema.py` | 16/17 pass; one pre-existing failure in the legacy `activities` migration test (fails on baseline HEAD too, unrelated to task 05) |
| MySQL migration execution | NOT VERIFIED — no MySQL server |
| Browser visual/responsive inspection | NOT VERIFIED — browser automation not permitted; HTML/CSS contracts covered by `gamification-ui` |
| Production/staging deploy | Not part of this task; production untouched |

## 5. Rollback

Migration 043 is additive. Rolling back code restores the previous read paths;
the added tables and nullable history columns can remain without changing the
previous behavior. No existing rank, history row or config value is modified
except forcing `medal_auto_enabled` to `0` (the shipped-off value).
