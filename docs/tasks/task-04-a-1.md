# Gamification architecture evolution — task 04-A.1

Date: 2026-12-14. Branch `dev`. Production `noventix.ir` untouched. Staging
`http://62.60.191.247:8080`.

## 1. What was approved and what this task built

Three architectural decisions were approved from commit `519bc87`: separate the
medal into its own module, adopt `title`/`title_en` bilingual naming, and compute
the current badge tier from the earned-tier ledger. All three are implemented.

The task also added the six-row tier catalog, per-badge tier configuration, the
seven rank definitions, the catalog seed, the read APIs, the operator tools,
tests and documentation.

## 2. Files

**New**

* `database/migrations/040_badges_tiers_medals.{sqlite,mysql}.sql`
* `database/seeds/gamification/catalog.php`
* `src/gamification_catalog.php`
* `src/medals.php`
* `tools/gamification_catalog.php`
* `tools/gamification_medals.php`
* `tools/tests/tests-tiers-medals.php`
* `docs/gamification/gamification-medal.md`
* `docs/tasks/task-04-a-1.md` (this file)

**Changed**

* `database/connection.php` — applies migration 040, gated on the new column
* `database/schema.{sqlite,mysql}.sql` — new columns and tables for a fresh install
* `src/badges.php` — tiers, bilingual fields, award service, read model
* `src/app.php` — loads the medal module and the catalog module
* `src/router.php` — `GET /gamification/medal`
* `src/gamification_engine.php` — logs tier promotions after the commit
* `tools/gamification_badges.php` — tier commands and history
* `tools/gamification_events.php` — badge and medal lines in `diagnose`
* `tools/tests/run.sh` — registers the new suite
* `docs/gamification/gamification-architecture-evolution.md` — rewritten as the
  final implementation
* `docs/gamification/README.md`, `gamification-badges.md` — index and pointer

## 3. Database

| Table | Change |
| --- | --- |
| `badge_definitions` | + `title_en`, `description_en`, `catalog_active`, `rule_approved` |
| `badge_tier_catalog` | new — six tiers, unique order |
| `badge_tiers` | new — per-badge tier rule, rule version, switches |
| `user_badge_tiers` | new — append-only earned tiers, order snapshot |
| `medal_ranks` | new — seven ranks, unique order, optional artwork ref |
| `user_medals` | new — one row per learner (primary key) |
| `user_medal_history` | new — append-only rank history |

Config: `badge_progression_policy = unset`, `medal_auto_enabled = 0`.

The migration is additive. `rule_approved` is set to 1 for definitions that were
already `active = 1`, so an operator-activated definition keeps working.

## 4. A defect found and fixed during the build

The widening was first gated on the `medal_ranks` table. Because the base schema
creates that table on every connection with `CREATE TABLE IF NOT EXISTS`, the
mark was already satisfied on the database that needed the `ALTER TABLE`
statements — so an upgraded database would never gain the new columns. The
upgrade test rebuilt a pre-040 database and failed on exactly this. The mark is
now the column `badge_definitions.rule_approved`.

Two smaller corrections came from the same pass: a later tier upgrade no longer
logs "Badge awarded" when the learner already held the badge, and a catalog
identity with no approved condition reports `progress: null` instead of 0-of-0.

## 5. Tests

Executed with `tools/tests/run.sh` (throwaway SQLite per suite, schema plus every
migration).

| Suite | Result |
| --- | --- |
| `tiers-medals` (new) | all checks passed |
| `badges` | all checks passed |
| `observability` | all checks passed |
| `gamification-events` | all checks passed |
| `xp` | all checks passed |
| Full regression (`tools/tests/run.sh`, all 86 suites) | **80 passed, 6 failed — every failure pre-existing (verified on `519bc87`)** |

The new suite covers: catalog seeding and idempotence, an operator definition
surviving a seed, a badge using a subset of tiers, unapproved/inactive tier
refusal, all three progression policies, immutable history and computed current
tier, a four-process concurrent award, evaluator-driven tier award, medal no-rank
state, assignment, promotion, history, validation, authorization, the
one-medal-per-learner primary key, a transaction that rolls the history back with
the current row, migration upgrade on a pre-040 database, the bilingual read
model, and the absence of any write route.

### 5.1 The six regression failures, and why they are not this task's

Every one reproduces identically on the pre-task tree `519bc87`:

| Suite | Failure | Cause |
| --- | --- | --- |
| `editor-capabilities` | 2 plans-page checks | pre-existing (also fails on `e0fcf16`) |
| `terminal`, `terminal-ui`, `help` | `login pro failed (last login 303)` | the runtime endpoint / SMS verification is not configured on this host |
| `terminal-security` | fatal inside the suite's own `eval` | same environment |
| `concurrency` | `UNIQUE constraint failed: settings.skey` while the suite seeds | pre-existing fixture state |

Verification: the five suites other than `editor-capabilities` were run on a
fresh checkout of `519bc87` and failed with the same messages.

**MySQL: NOT VERIFIED.** No server is available. Static review confirms:
reserved words avoided (`badge_key` rather than `key`, `rank_key` rather than
`rank`), `JSON` columns, composite foreign keys backed by primary keys, named
`CHECK` constraints, and `INSERT IGNORE`. `ON DUPLICATE KEY UPDATE … VALUES(col)`
is valid on MySQL 8 (deprecated since 8.0.20 but accepted).

## 6. Staging

Backup taken before deployment:
`/var/backups/noventix-staging-pre-04a1-20261214164007.sqlite`, verified with
`PRAGMA integrity_check` (ok) and a row count read-back (4 awards).

Before: 6 users, 1 badge definition (`staging-first-lesson`), 4 awards, 7 events,
8 XP rows.

After the migration and the seed: the same 4 awards and the same definition,
plus 8 definitions (7 catalog identities, all inactive and unapproved, and the
existing smoke definition), 6 tiers, 7 ranks, and both config keys at their safe
values.

Smoke tests:

* landing 200; unauthenticated badge, summary and medal endpoints 401 JSON;
* authenticated read lists 8 badges with English titles and `progress: null`
  for the catalog identities;
* an event awarded the `initiate` tier to the smoke definition, the API returned
  the current tier with its Persian and English names, and the summary counted
  it in the `by_tier` bucket;
* an administrator assigned `silver`; the medal endpoint returned the rank, its
  bilingual names and the history row;
* XP and the achievements page still work;
* `logs.php trace` shows the tier promotion, the badge award, the XP award and
  the audit rows under one correlation id;
* the staging password does not appear anywhere in the log file.

## 7. Git

| Commit | Contents |
| --- | --- |
| `3c1ef6d` | schema and migration |
| `e8800e6` | badge tiers and medal module |
| `b8db918` | catalog seed tool and medal tool |
| `4392dc4` | tests |
| `8a073df` | documentation |
| `00956b0` | reporting and seed-order corrections |
| `f5759d5` | progress null for a conditionless identity |
| `ebe28ae` | medal slug pattern name; task report |
| `ee4d3a3` | failed badge list split into its loading steps |

Pushed to `github` (`dev`).

## 8. Open items

* Every pending product decision stays inactive (see the register in
  `gamification-architecture-evolution.md` §16).
* MySQL execution is not verified.
* No admin UI for badges or medals; both are CLI-only by design (B-05).
* Production has no badge, tier or medal table and must not be deployed without
  explicit approval.
