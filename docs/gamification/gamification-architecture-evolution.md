# Gamification architecture evolution — audit and proposal

Task 04-A.1, phases 0–2. **Status: proposal only. Nothing in this document has
been implemented yet.** The task's execution gate requires an explicit approval
before phase 3.

Repository audited: branch `dev`, `cd4c12e`, 2026-12-14. Staging
`http://62.60.191.247:8080`; production `noventix.ir`.

Labels: **VERIFIED** (read from the repository or a running system),
**PROPOSED** (design, not implemented), **REQUIRES APPROVAL** (product decision
that is not final).

---

## 1. Audit of what exists today

### 1.1 The four systems as they stand

| System | Implementation | Status |
| --- | --- | --- |
| XP & levels | `src/xp.php` (`xp_transactions`, `reward_rules`, `xp_config_value`), `src/levels.php` (versioned curve, `xp_level_history`) | Built in task 03. Stable. |
| Achievements | `src/gamification.php`: 20 code-defined entries in `const ACHIEVEMENTS`, claim-based (`achievement_claim()`), writes `user_achievements` + one ledger row in one transaction | Built before task 01, preserved unchanged. |
| Badges | `src/badges.php` (task 04-A): `badge_definitions` with one `criteria_json`, `user_badges` with PK `(user_id, badge_key)`, evaluator `badge_event_handler()` | Built, **single-tier**. |
| Medals | **Nothing.** No table, route, constant or module. The only "medal" in the codebase is a decorative trophy icon in `src/gamification_views.php:173`. | Missing. |

Shared infrastructure, all reusable: the event engine and its additive handler
registry (`gamification_handler_register` holds a list since task 04-A), the
audit table `gamification_audit_logs`, the structured logger with correlation
ids (task 03.5), `gamification_config` for feature switches, the migration
pipeline (`db()` applies every file once, idempotently), the operator CLI
pattern, the throwaway-database test runner, and the staging environment.

### 1.2 Verified state of the running systems

| Fact | Evidence |
| --- | --- |
| Staging has `badge_definitions` and `user_badges`, one definition (`staging-first-lesson`, active) and four award rows | `sqlite3` on the staging database |
| Production has **no** badge table; the site answers 200 | `sqlite3` on `/var/www/noventix/storage/noventix.sqlite`, `curl` |
| MySQL is not installed on either host (`mysqladmin ping` fails) | CLI on the server |
| The badge API is read-only: `GET /gamification/badges` and `.../summary`, no write route | `src/router.php:298` |
| The handler registry runs a list per event type; XP and badges already share `learning.lesson_completed` | `src/gamification_engine.php` (task 04-A) |

### 1.3 Gaps against the approved specification

1. **Badge identities.** The seven approved badges exist nowhere. A badge row
   has one Persian `title`, no English name, no stable catalog entry.
2. **Tiers.** There is no tier catalog, no per-badge tier assignment, no earned
   tier record, no current tier and no tier history.
3. **Medal.** The entire module is missing: ranks, current rank, history,
   assignment service, no-rank state.
4. **Bilingual names.** Every gamification definition is Persian-only. The
   approved specification requires Persian *and* English names for badges,
   tiers and medal ranks.
5. **Separated responsibilities.** `badge_definitions.kind` accepts
   `'badge' | 'medal'`, which mixes the two systems in one table — the exact
   thing rule 4 forbids.
6. **Catalog vs earnability.** The specification distinguishes an approved
   *identity* from an approved *condition*. The current `active` flag conflates
   them.

### 1.4 Architectural problems worth naming

* **`kind` conflation.** A medal is a single global rank derived from verified
  skill; a badge is a specialized recognition with tiers. Sharing one table
  forces one lifecycle on two different concepts.
* **No place for a per-tier condition.** `criteria_json` on the badge is one
  rule for the whole badge; the specification requires an independent condition
  per tier.
* **Current tier has no representation.** With one award row per badge there is
  no answer to "which tier is this learner at?" and nowhere to keep earlier
  tiers.

### 1.5 Duplicate responsibilities already handled

Achievements and badges both listen to nothing shared: achievements are
**claim-based** (the learner asks, the server re-checks), badges are
**event-driven** (the engine awards). That distinction is correct and stays.
The audit confirms no achievement logic leaks into the badge module.

### 1.6 Regression and compatibility risks

| Risk | Detail | Mitigation (proposed) |
| --- | --- | --- |
| Existing staging awards | Four `user_badges` rows would be orphaned by a table rewrite | Additive migration; existing rows keep their meaning |
| Existing API shape | Frontend may already read `title`, `kind`, `progress` | Keep every current field; add new ones alongside |
| Slug collision | The achievement catalog already has a key `data-explorer` (`src/gamification.php:47`) and the approved badge list also includes `data-explorer` | They live in different tables and never meet; documented so a shared UI key is built with a prefix. No code change needed. |
| `kind='medal'` rows | The staging definition is `kind='badge'`; no medal row exists, but the column permits one | Keep the column for compatibility, stop using it for medals, and document it as deprecated |

---

## 2. Proposal

### 2.1 Module boundaries

```
src/badges.php      badges, tiers, tier catalog, the evaluator, the read model
src/medals.php      medal ranks, current rank, rank history, the assignment service
src/gamification.php  achievements  (unchanged)
src/xp.php, src/levels.php  XP and levels  (unchanged)
shared: gamification_engine.php, gamification_events.php, logger.php,
        gamification_audit_logs, gamification_config
```

One file per domain, the project's existing convention. No interfaces, no
repositories, no service container: three modules and one shared engine is the
whole architecture. `src/medals.php` is new because the specification makes the
medal independent of badges; it imports nothing from `src/badges.php`.

### 2.2 Database schema

Migration `040_badges_tiers_medals.{sqlite,mysql}.sql`, additive only. Existing
tables and rows are untouched apart from new nullable columns.

**Evolved: `badge_definitions`**

| Column | Change | Purpose |
| --- | --- | --- |
| `badge_key` | unchanged PK | stable identity |
| `title` | unchanged | Persian name (existing contract) |
| `title_en` | **new**, `TEXT NOT NULL DEFAULT ''` | English name |
| `description` | unchanged | Persian description |
| `description_en` | **new**, default `''` | English description |
| `category` | unchanged | grouping |
| `criteria_json` | unchanged (legacy single-tier rule) | kept readable, no longer used once tiers exist |
| `rules_version`, `sort_order`, `created_at`, `updated_at` | unchanged | |
| `active` | unchanged meaning: participates in evaluation | earnability |
| `catalog_active` | **new**, default 1 | the approved identity is listed |
| `kind` | unchanged, deprecated | ignored for medals from now on |

**New: `badge_tier_catalog`** — the six approved identities.

| Column | Notes |
| --- | --- |
| `tier_key` TEXT PK | `initiate … grandmaster` |
| `tier_order` INT UNIQUE | 1…6, approved order |
| `name_fa`, `name_en` | approved bilingual names |

**New: `badge_tiers`** — which tiers a badge uses, each with its own rule.

| Column | Notes |
| --- | --- |
| `badge_key`, `tier_key` | composite PK; FK to both catalogs |
| `criteria_json` | that tier's own condition (event type, metric, threshold) |
| `rules_version` | bumped when the condition changes |
| `active` | a tier can be switched off independently |
| `sort_order` | display order |

A badge that uses three tiers has three rows. A badge that uses all six has
six. Nothing assumes the full set — requirement 9 of §3.3 is enforced by the
absence of rows, not by a flag.

**New: `user_badge_tiers`** — earned tiers, append-only.

| Column | Notes |
| --- | --- |
| `user_id`, `badge_key`, `tier_key` | PK — the duplicate and concurrency guard |
| `awarded_at`, `event_id`, `rule_version`, `awarded_by` | source and audit |

An upgrade inserts a row; it never updates or deletes one. That is why a
separate history table is **not** added: the earned table is immutable, so it
*is* the history (see §2.4).

**New: `medal_ranks`** — the seven approved ranks.

| Column | Notes |
| --- | --- |
| `rank_key` TEXT PK | `copper … titanium` |
| `rank_order` INT UNIQUE | 1…7, approved order |
| `name_fa`, `name_en` | approved bilingual names |
| `active` | a rank can be retired without erasing history |
| `artwork_ref` | **nullable, no default, no invented path**; optional metadata for the owner's artwork |

**New: `user_medals`** — the current rank, one row per learner.

| Column | Notes |
| --- | --- |
| `user_id` PK | one global medal per user |
| `rank_key` | FK to `medal_ranks` |
| `assigned_at`, `reason`, `source`, `rule_version` | why and on whose authority |
| `assigned_by` | `system` \| `admin` |

No row means "no earned rank". That is the explicit no-rank state; no
placeholder `copper` row is ever written.

**New: `user_medal_history`** — append-only.

`id`, `user_id`, `previous_rank` (nullable), `new_rank`, `reason`, `source`,
`rule_version`, `assigned_by`, `actor_id`, `created_at`. Every assignment writes
one row in the same transaction as `user_medals`.

**Config keys** in the existing `gamification_config`:

| Key | Value | Meaning |
| --- | --- | --- |
| `badge_progression_policy` | `unset` | neither "all previous tiers required" nor "direct qualification" is active |
| `medal_auto_enabled` | `0` | automatic rank calculation is off |
| `medal_rules_version` | `1` | names the rule set an assignment was made under |

### 2.3 Badge and tier relationship

```
badge_tier_catalog (6 approved identities)
        │
        └── badge_tiers (badge_key, tier_key, criteria, active)
                    │
                    └── user_badge_tiers (who earned which tier)
badge_definitions (7 approved identities)
        │
        └── user_badges (who earned the badge at all)
```

A learner earns the **badge** (`user_badges`) the first time any active tier's
condition is met. Each met tier adds a row to `user_badge_tiers`. The current
tier is the highest `tier_order` among the learner's earned tiers — computed on
read, never stored twice.

### 2.4 Progression model, and why there is no separate history table

The specification lists "Earned Tiers" and "Tier History" as separate
conceptual entities. This proposal keeps one immutable table:

* a tier row is written once and never changed or deleted;
* it already carries `awarded_at`, `event_id` and `rule_version`;
* therefore an ordered read of `user_badge_tiers` *is* the tier history.

A second history table would duplicate the same facts and could drift from
them. The specification itself permits this: "These are conceptual entities,
not mandatory table names" and "Avoid duplicating current state unnecessarily".

**Progression policy.** `badge_progression_policy` ships as `unset`. While it is
`unset`, tier evaluation refuses to run and records the skip reason
`progression_policy_unapproved`. Both policies are implemented as selectable
values, neither is activated. That is how "support configurable progression
policies" and "do not activate either without approval" coexist.

### 2.5 Medal definition and assignment model

* `medal_ranks` is the catalog; the seven approved names ship as data, not as
  constants in code.
* `medal_assign(int $userId, string $rankKey, string $reason, string $source,
  ?int $adminId): array` is the only writer. It validates the learner and the
  rank, reads the current row, returns `unchanged` when the rank is the same,
  and otherwise updates `user_medals` and inserts `user_medal_history` in one
  transaction.
* It is reachable from two places only: a trusted backend call and the operator
  CLI `tools/gamification_medals.php assign <user> <rank> --admin=<id>
  --reason=…`, which requires an active administrator exactly like
  `gamification_event_retry()`. **No HTTP route exists.**
* `medal_auto_enabled = 0`: no scoring, no threshold, no evaluation loop. XP is
  never read by this module.

### 2.6 Rank history model

`user_medal_history` is append-only and never pruned. A future downgrade policy
would write a row with a lower `new_rank`; nothing in the current design
prevents it and nothing performs it. Revocation and demotion stay **REQUIRES
APPROVAL**.

### 2.7 Event processing flow

```
verified event
  └─ engine (one transaction)
      ├─ xp_event_handler        (unchanged)
      ├─ badge_event_handler     badges: earn the badge, then each met tier
      └─ (no medal handler)      medals are not event-driven until approved
```

Medal evaluation is deliberately **not** attached to the engine. With
`medal_auto_enabled = 0` and no scoring rule, attaching it would create a
consumer that can only skip — a misleading surface. The module exposes an
assignment service instead, which is what the specification asks for.

Skip reasons the badge evaluator adds: `tier_not_met`, `tier_inactive`,
`progression_policy_unapproved`. They join the existing `no_badge_rule` and
`criteria_not_met` and are recorded per consumer in the audit detail
(`handler_outcomes`).

### 2.8 API contracts (additive only)

**`GET /gamification/badges`** — every current field stays; new fields are
added:

```json
{
  "ok": true,
  "data": {
    "items": [{
      "key": "python-alchemist",
      "title": "افسونگر پایتون",
      "title_en": "Python Alchemist",
      "description": "…",
      "description_en": "…",
      "category": "engineering",
      "earned": true,
      "awarded_at": "2026-12-14 09:12:44",
      "current_tier": {"key": "adept", "order": 3, "name_fa": "پیشرو", "name_en": "Adept"},
      "earned_tiers": [
        {"key": "initiate", "order": 1, "name_fa": "نوآموز", "name_en": "Initiate", "awarded_at": "…"},
        {"key": "adept", "order": 3, "name_fa": "پیشرو", "name_en": "Adept", "awarded_at": "…"}
      ],
      "available_tiers": [
        {"key": "initiate", "order": 1, "name_fa": "نوآموز", "name_en": "Initiate", "earned": true},
        {"key": "apprentice", "order": 2, "name_fa": "جوینده", "name_en": "Apprentice", "earned": false}
      ],
      "progress": null
    }],
    "counts": {"total": 7, "earned": 1, "locked": 6},
    "page": 1, "pages": 1, "per_page": 20
  }
}
```

`progress` is `null` while no approved measurable rule exists for the next tier.
The specification forbids inventing a percentage; `null` states that honestly
and is different from `0`.

**`GET /gamification/medal`** — new, read-only:

```json
{"ok":true,"data":{
  "earned": false,
  "rank": null,
  "history": [],
  "ranks": [
    {"key":"copper","order":1,"name_fa":"کارآموز","name_en":"Copper","earned":false},
    {"key":"titanium","order":7,"name_fa":"استثنایی","name_en":"Titanium","earned":false}
  ]
}}
```

When a rank is earned, `earned:true`, `rank` carries
`{key, order, name_fa, name_en, assigned_at, reason, source, rule_version}` and
`history` is the ordered list of changes. `reason` and `source` are included
because the specification requires them to be retained; they are operator text,
never secrets.

**`GET /gamification/badges/summary`** gains `by_tier` counts; every existing
field stays.

### 2.9 Security boundaries

| Threat | Control |
| --- | --- |
| Client awards a badge or a tier | No write route exists; the only writer is the event handler |
| Client changes a medal rank | No HTTP route; the service requires an active administrator |
| IDOR | Every read is scoped to the session user; no user parameter |
| Duplicate or concurrent tier | PK `(user_id, badge_key, tier_key)` plus the engine claim |
| Rewrite of history | `user_badge_tiers` and `user_medal_history` are insert-only in code |
| Invalid definition | Validated on write: order, slug, bilingual names, known event type |
| Reward manipulation | No XP/NEXA column anywhere in badges or medals |

### 2.10 Migration strategy

1. Verified backup of the staging SQLite file first (the task requires it).
2. `040_badges_tiers_medals.{sqlite,mysql}.sql`: `CREATE TABLE IF NOT EXISTS`
   plus `ALTER TABLE … ADD COLUMN` guarded by a column-exists check in `db()`,
   the same pattern the XP widening already uses.
3. Catalog seeding is **not** in the migration. A separate
   `database/seeds/gamification_catalog.sql` (idempotent `INSERT OR IGNORE`)
   is applied by `tools/gamification_catalog.php install`, so a migration never
   writes product data and a production analyst can see exactly what was seeded.
4. Existing `badge_definitions` rows get `title_en=''`, `description_en=''`,
   `catalog_active=1`; existing `user_badges` rows keep their meaning.
5. The migration is applied to staging only.

### 2.11 Backward compatibility

* Every existing JSON field is preserved with its current meaning.
* `kind` keeps its column and its values; the badges module stops offering
  `medal` as a new value. The legacy value is documented, not deleted.
* `criteria_json` on the badge stays readable for definitions that have no
  tiers yet; the evaluator prefers tiers when they exist.
* Achievements, XP, levels and the event engine are untouched.

### 2.12 Test strategy

New sections in `tools/tests/tests-badges.php` and a new
`tools/tests/tests-medals.php`:

* tier catalog order and bilingual names; a badge with fewer than six tiers;
* tier activation and deactivation;
* badge award, tier upgrade, earlier tiers preserved;
* duplicate and concurrent tier award (real processes, as the existing suite
  does);
* invalid tier, inactive tier, unapproved progression policy;
* medal: definitions and order, no-rank state, assignment, redundant
  assignment, history, invalid rank, unauthorised assignment, rollback;
* migration on a populated database built before migration 040;
* API: session scoping, error shapes, filter validation;
* regression: achievements, XP, levels, engine, existing badge behaviour.

MySQL: **static review only** — no server is available, so the MySQL file is
reviewed for reserved words, types and constraint syntax but not executed. The
report states this rather than claiming a pass.

---

## 3. What changes, and what does not

| Item | Change |
| --- | --- |
| `src/badges.php` | Extended with tiers and bilingual fields; evaluator gains a tier step |
| `src/medals.php` | **New** |
| `src/router.php` | One new read route; the badge routes gain fields, not paths |
| `src/gamification_engine.php` | Unchanged |
| `src/gamification.php`, `src/xp.php`, `src/levels.php` | Unchanged |
| Database | One additive migration; one separate catalog seed |
| `tools/gamification_badges.php` | Gains tier commands |
| `tools/gamification_medals.php` | **New** |
| Docs | Badge doc extended; medal doc and catalogs added |

## 4. Decisions still requiring approval

| # | Decision | Status |
| --- | --- | --- |
| B-01 | Badge earning conditions | **REQUIRES APPROVAL** — catalog exists, every badge stays non-earnable |
| B-02 | Per-badge tier assignment (which tiers each badge uses) | **REQUIRES APPROVAL** — no `badge_tiers` row ships |
| B-03 | Tier thresholds | **REQUIRES APPROVAL** |
| B-04 | Whether tiers may be skipped | **REQUIRES APPROVAL** — `badge_progression_policy = unset` |
| B-05 | Automatic vs manual verification | **REQUIRES APPROVAL** |
| M-01 | Medal scoring formula and thresholds | **REQUIRES APPROVAL** — `medal_auto_enabled = 0` |
| M-02 | Promotion, demotion and re-evaluation | **REQUIRES APPROVAL** |
| R-01 | Badge revocation | **REQUIRES APPROVAL** — nothing revokes |
| R-02 | XP/NEXA rewards | **REQUIRES APPROVAL** — no reward column exists |

## 5. Execution gate — what this proposal needs

Approval of this proposal is needed before phase 3 begins. The three points
that are genuinely irreversible once implemented are:

1. **Splitting medals out of `badge_definitions`.** It changes where a medal
   lives. Reverting later would mean moving data back.
2. **`title` as the Persian name and `title_en` as the English one.** It fixes
   a naming contract the frontend will build against.
3. **The tier model: `badge_tiers` per badge, current tier computed rather than
   stored.** It decides whether "current tier" is a column or a query.

The rest — an additive migration, a read-only route, a CLI, tests and docs —
is reversible without data loss.
