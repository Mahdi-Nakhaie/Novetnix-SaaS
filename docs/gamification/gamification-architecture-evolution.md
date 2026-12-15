# Gamification architecture — final implementation

Task 04-A.1. This document describes **what is implemented**, not what was
proposed. The proposal it replaces (commit `519bc87`) is summarised in §1; the
three decisions approved from it are marked as such.

Repository: branch `dev`. Staging: `http://62.60.191.247:8080`. Production is
unchanged and has no badge, tier or medal table.

Labels: **VERIFIED** (confirmed by a test or by reading the running system),
**IMPLEMENTED** (built, not fully verified), **NOT VERIFIED**, **REQUIRES
PRODUCT APPROVAL**.

---

## 1. What the audit found, and what was approved

| Finding (verified before implementation) | Outcome |
| --- | --- |
| Badges were single-tier with one Persian name | Tiers added; bilingual fields added |
| `badge_definitions.kind` mixed badges and medals | Medal moved to its own module and tables; the column is preserved for compatibility |
| No medal module existed | `src/medals.php` implemented |
| The handler registry ran a list per event type (task 04-A) | Reused as-is; XP and badges already coexist |
| MySQL is not installed on the host | Static review only, reported as NOT VERIFIED |

Approved decisions implemented:

1. **Medal separation** — dedicated module and tables, never a badge kind.
2. **Bilingual contract** — `title` = Persian, `title_en` = English, with
   `description` / `description_en`; slugs never depend on display names.
3. **Computed current tier** — highest `tier_order` in the earned-tier ledger,
   never stored a second time.

---

## 2. Four independent systems

| System | Module | Storage | Behaviour |
| --- | --- | --- | --- |
| Achievements | `src/gamification.php` | `user_achievements` | **Claim-based**: the learner asks, the server re-checks the metric. 20 catalogue entries. Unchanged. |
| Badges | `src/badges.php` | `badge_definitions`, `badge_tiers`, `user_badges`, `user_badge_tiers` | **Event-driven**: earned from verified events, with tiers. |
| Medal | `src/medals.php` | `medal_ranks`, `user_medals`, `user_medal_history` | **Assignment service only**: no event handler, no formula. |
| XP & levels | `src/xp.php`, `src/levels.php` | `xp_transactions`, `xp_level_history` | Ledger sum and a versioned curve. Unchanged. |

Boundaries that hold in the code:

* `src/medals.php` does not reference `src/badges.php`, XP or achievements.
* `src/badges.php` does not write XP and does not read the medal tables.
* Achievements and badges differ in kind: an achievement is *claimed*, a badge
  is *awarded*. They were not merged.
* The shared layer is the event engine, the audit table, the logger and the
  configuration table — nothing else.

---

## 3. Badge catalog — seven approved identities

Stored in `badge_definitions` by the seed (`database/seeds/gamification/catalog.php`),
never hardcoded in logic.

| Slug | Persian title | English title |
| --- | --- | --- |
| `python-alchemist` | افسونگر پایتون | Python Alchemist |
| `neural-architect` | معمار هوشمند | Neural Architect |
| `data-explorer` | کاوشگر داده | Data Explorer |
| `bug-hunter` | شکارچی باگ | Bug Hunter |
| `analytical-mind` | ذهن تحلیل‌گر | Analytical Mind |
| `future-builder` | سازنده آینده | Future Builder |
| `challenge-conqueror` | فاتح چالش | Challenge Conqueror |

Every seeded identity is `catalog_active = 1`, `active = 0`,
`rule_approved = 0` and has an empty condition. It is listed and cannot be
earned until a product decision approves a condition.

The pre-existing operator definition `staging-first-lesson` is **not** in the
catalog file and is never touched by the seed; it keeps its own row, its award
and its `active`/`rule_approved` values.

### 3.1 The five statuses are distinct

| Status | Column | Meaning |
| --- | --- | --- |
| created | row exists | a definition has been written |
| catalog identity approved | `catalog_active` | the identity may be listed to learners |
| earning rule approved | `rule_approved` | product has approved the condition |
| earning rule active | `active` | the operator has switched it on |
| evaluated | all three, plus an active tier | the evaluator will consider it |

One flag cannot express this, so `active` was not overloaded: the migration adds
`catalog_active` and `rule_approved` and leaves `active` doing exactly what it
did before.

---

## 4. Tier catalog — six approved identities

Stored in `badge_tier_catalog`. Descriptions are empty because no official copy
has been approved.

| Order | Slug | Persian title | English title |
| --- | --- | --- | --- |
| 1 | `initiate` | نوآموز | Initiate |
| 2 | `apprentice` | جوینده | Apprentice |
| 3 | `adept` | پیشرو | Adept |
| 4 | `expert` | چیره‌دست | Expert |
| 5 | `master` | استاد | Master |
| 6 | `grandmaster` | اسطوره | Grandmaster |

The catalog is independent of any badge. The order is unique, so two tiers
cannot share a position.

---

## 5. Badge tier configuration

`badge_tiers` associates one badge with one tier and carries **that tier's**
condition:

| Column | Purpose |
| --- | --- |
| `badge_key`, `tier_key` | primary key, foreign keys to both catalogs |
| `criteria_json` | the tier's own condition (`event_type`, `metric`, `threshold`) |
| `rule_approved` | product approval of this condition |
| `active` | operator switch |
| `rules_version` | bumped whenever the condition changes |
| `sort_order` | display order |

The names are **not** copied here; they are joined from the catalog, so renaming
a tier never leaves a stale copy behind.

A badge may use any subset. Three tiers is a valid configuration; six is not
required. **No `badge_tiers` row ships**, because the assignment of tiers to
badges is not approved.

---

## 6. Progression

### 6.1 Award service

`badge_tier_award($userId, $badgeKey, $tierKey, $metric, $eventId, $correlationId)`
is the only writer of `user_badge_tiers`. It checks, in order:

| Check | Reason returned |
| --- | --- |
| learner exists | `user_not_found` |
| definition exists | `badge_not_found` |
| definition is a catalog identity | `badge_inactive` |
| rule approved | `earning_rule_unapproved` |
| rule switched on | `earning_rule_inactive` |
| tier configured for this badge | `tier_not_assigned` |
| tier active in the catalog | `tier_not_found` |
| tier rule approved | `tier_rule_unapproved` |
| tier rule switched on | `tier_inactive` |
| progression policy allows it | `progression_policy_unapproved` / `tier_not_earned` |
| condition met | `criteria_not_met` |
| not already earned | `already_earned` |

It writes the badge-level row (`user_badges`) and the tier row
(`user_badge_tiers`) in one transaction, both with a duplicate-ignoring insert,
then audits. The service is not reachable from any HTTP route.

### 6.2 Progression policy

`badge_progression_policy` ships as `unset`. Both approved shapes are
implemented and selectable:

| Value | Behaviour |
| --- | --- |
| `unset` | the badge's **entry** tier (lowest configured order) may be awarded; any higher tier is refused with `progression_policy_unapproved` |
| `sequential` | a higher tier needs the previous configured tier to be earned, else `tier_not_earned` |
| `direct` | a higher tier may be earned without the ones below it |

The entry-tier rule is the honest reading of "do not evaluate a tier that needs
a progression decision": reaching the first tier decides nothing about skipping.
Both non-default values are exercised in tests and are **not** active in any
deployed environment.

### 6.3 Current tier

Computed from the ledger:

```php
badge_current_tier($userId, $badgeKey)
// highest tier_order among the learner's user_badge_tiers rows, or null
```

`user_badge_tiers.tier_order` is a snapshot taken at award time, so changing the
catalog order later cannot rewrite what an old award meant. There is no stored
"current tier" column.

### 6.4 History and idempotency

* `user_badge_tiers` is insert-only. An upgrade adds a row; nothing updates or
  deletes one, so the table *is* the history.
* The primary key `(user_id, badge_key, tier_key)` refuses a second award.
* Concurrency: the engine's claim is exclusive, and the primary key is the final
  guard. A four-process test awards exactly one row.

### 6.5 Revocation

Not implemented. Removing an earned tier would be a new, auditable record; no
destructive path exists. The policy is **REQUIRES PRODUCT APPROVAL**.

---

## 7. Medal

Full detail in `gamification-medal.md`. Summary: seven ranks, one row per
learner (`user_medals.user_id` primary key), append-only `user_medal_history`,
an internal assignment service plus an admin-gated CLI, no HTTP write route, no
automatic calculation (`medal_auto_enabled = 0`), and no Copper default.

---

## 8. Database

Migration `040_badges_tiers_medals.{sqlite,mysql}.sql`; both base schemas are
updated so a fresh install gets the full shape in one step.

### 8.1 `badge_definitions` — widened, additive

| Column | Change |
| --- | --- |
| `title_en TEXT NOT NULL DEFAULT ''` | new |
| `description_en TEXT NOT NULL DEFAULT ''` | new |
| `catalog_active INTEGER NOT NULL DEFAULT 1` | new |
| `rule_approved INTEGER NOT NULL DEFAULT 0` | new |

The migration then sets `rule_approved = 1 WHERE active = 1`: an existing
definition was switched on by an operator, which is the approved activation act,
so its behaviour does not change. Everything else (primary key, `title`,
`kind`, `criteria_json`, timestamps, foreign keys, rows) is untouched.

### 8.2 New tables

| Table | Key | Purpose |
| --- | --- | --- |
| `badge_tier_catalog` | `tier_key`, unique `tier_order` | six tier identities |
| `badge_tiers` | `(badge_key,tier_key)` | per-badge tier rules |
| `user_badge_tiers` | `(user_id,badge_key,tier_key)` | earned-tier ledger |
| `medal_ranks` | `rank_key`, unique `rank_order` | seven medal ranks |
| `user_medals` | `user_id` | the current global medal |
| `user_medal_history` | `id` | append-only rank history |

Indexes: `user_badge_tiers(badge_key,tier_key,awarded_at)`,
`user_badge_tiers(user_id,badge_key,tier_order)`,
`user_medal_history(user_id,id)`, plus the unique order keys above.

Foreign keys: users (cascade on delete), the two catalogs, `gamification_events`
for the source event, and `badge_tiers` for the composite tier reference.

### 8.3 Configuration

| Key | Initial value |
| --- | --- |
| `badge_progression_policy` | `unset` |
| `medal_auto_enabled` | `0` |

---

## 9. Migration procedure

1. Inspect the target database and record table/row counts.
2. Create a verified backup (`sqlite3 .backup`, then read it back).
3. Apply the code, then let `db()` run the widening on the first connection.
   The readiness mark is the **column** `badge_definitions.rule_approved`, not a
   table: the base schema already creates the new tables with `CREATE TABLE IF
   NOT EXISTS`, so a table-based mark would skip the widening on the one
   database that needs it. (This defect was found by the upgrade test and
   fixed.)
4. Re-open the database; the block is a no-op.
5. Verify existing rows, awards and constraints.

A rollback against real staging data is not performed. The upgrade path is
verified on an isolated copy rebuilt in the pre-040 shape (suite section L).

---

## 10. Seed procedure

```bash
php tools/gamification_catalog.php seed --dry-run   # report only
php tools/gamification_catalog.php seed             # write
php tools/gamification_catalog.php status           # what is in the database
```

Output names every row as `inserted`, `updated`, `unchanged` or `failed`. The
seed is idempotent by key, never deletes a row, never touches a definition the
catalog does not know, and never switches a rule on.

---

## 11. API contracts

All responses are `{"ok":true,"data":…}` on success and
`{"ok":false,"error":{"code":…,"message":…}}` on failure, with
`Cache-Control: private, no-store`. The learner is resolved from the session;
no endpoint accepts a user id.

### 11.1 `GET /gamification/badges`

Filters: `status=all|earned|locked`, `kind=badge|medal`, `key=<slug>`,
`page`, `per_page` (max 50). An invalid filter returns 422.

```json
{"ok":true,"data":{
  "items":[{
    "key":"python-alchemist",
    "title":"افسونگر پایتون",
    "title_en":"Python Alchemist",
    "description":"",
    "description_en":"",
    "kind":"badge",
    "category":"general",
    "rules_version":1,
    "catalog_active":true,
    "earned":false,
    "awarded_at":null,
    "current_tier":null,
    "earned_tiers":[],
    "available_tiers":[],
    "progress":null
  }],
  "counts":{"total":7,"earned":0,"locked":7},
  "page":1,"pages":1,"per_page":20
}}
```

With tiers configured, `current_tier`, `earned_tiers` and `available_tiers` are
populated:

```json
{
  "key":"tier-probe","title":"نشان tier-probe","title_en":"Badge tier-probe",
  "earned":true,"awarded_at":"2026-12-14 10:00:00",
  "current_tier":{"key":"adept","order":3,"title":"پیشرو","title_en":"Adept",
                  "awarded_at":"2026-12-14 10:00:00","rule_version":1},
  "earned_tiers":[
    {"key":"initiate","order":1,"title":"نوآموز","title_en":"Initiate","awarded_at":"…","rule_version":1},
    {"key":"adept","order":3,"title":"پیشرو","title_en":"Adept","awarded_at":"…","rule_version":1}
  ],
  "available_tiers":[
    {"key":"initiate","order":1,"title":"نوآموز","title_en":"Initiate","earned":true},
    {"key":"adept","order":3,"title":"پیشرو","title_en":"Adept","earned":true},
    {"key":"expert","order":4,"title":"چیره‌دست","title_en":"Expert","earned":false}
  ],
  "progress":null
}
```

`progress` keeps its meaning for a badge with a single legacy condition
(`{current,target,percent}`) and is `null` once tiers exist: no tier threshold
is approved, so a percentage would be invented.

**Backward compatibility:** every field the task 04-A API returned (`title`,
`kind`, `progress`, `earned`, `awarded_at`, `counts`, pagination) is still
present with the same meaning. All additions are new keys.

### 11.2 `GET /gamification/badges/summary`

```json
{"ok":true,"data":{
  "total":7,"earned":1,"locked":6,
  "by_kind":{"badge":7,"medal":0},
  "by_tier":{"initiate":0,"apprentice":0,"adept":1,"expert":0,"master":0,"grandmaster":0,"none":0},
  "latest":{"key":"tier-probe","title":"نشان tier-probe","awarded_at":"2026-12-14 10:00:00"}
}}
```

`by_tier` counts earned badges by their current tier, with `none` for an earned
badge that holds no tier.

### 11.3 `GET /gamification/medal`

See `gamification-medal.md` §8 for both the no-rank and the earned response.

### 11.4 Status codes

| Code | When |
| --- | --- |
| 200 | success |
| 401 | no session (JSON error body) |
| 422 | an invalid filter value |

---

## 12. CLI

| Command | Purpose |
| --- | --- |
| `tools/gamification_catalog.php seed [--dry-run]` | write the approved catalogs |
| `tools/gamification_catalog.php status` | what is seeded and what is active |
| `tools/gamification_badges.php list` | definitions with status, awards and tier count |
| `tools/gamification_badges.php define/update/enable/disable` | definition management |
| `tools/gamification_badges.php tiers [<badge>]` | tier catalog, or one badge's configuration |
| `tools/gamification_badges.php tier-set <badge> <tier> --event= --threshold= [--approved] [--active]` | configure one tier |
| `tools/gamification_badges.php history <user>` | a learner's earned badges and tiers |
| `tools/gamification_badges.php summary [--user=]` | counts, with the progression policy |
| `tools/gamification_medals.php ranks/user/history/assign/summary` | the medal module |
| `tools/gamification_events.php diagnose` | health, including badge and medal counts |

`assign` is the only rank-changing command and requires `--admin=<active id>`.

---

## 13. Security model

| Threat | Control | Verified by |
| --- | --- | --- |
| Client awards a badge or tier | no write route; only `badges.php` writes awards | suite §N + task 04-A §M |
| Client assigns a medal | no write route; admin-gated service | suite §N, §J |
| Forged user id on a read | identity comes from the session; no user parameter | router review, task 04-A §L |
| Replayed event | event idempotency key + award primary keys | suite §G, task 04-A §G |
| Concurrent award | engine claim + primary keys, four-process test | suite §G |
| Unapproved rule awarding | `rule_approved` gate on definition and tier | suite §D |
| Lost history | insert-only tables, same-transaction history | suite §F, §K |
| Sensitive data in logs | ids, keys and versions only; the logger's redaction applies | observability suite |

---

## 14. Event integration

No engine change was needed: task 04-A already widened the registry to a list
per event type. Badges register through `badge_register_event_type()` for every
event type an eligible definition targets — through its legacy condition or
through a configured tier — and the evaluator runs inside the processing
transaction.

The evaluator returns `['badges'=>…]` and, when it awarded tiers,
`['tiers'=>[{badge_key,tier_key,tier_order}, …]]`. The engine logs badge awards
and tier promotions after the commit, never inside it.

Medal registers **no** handler. Attaching one would create a consumer that can
only skip, because no evaluation rule exists.

---

## 15. Testing results

Executed with `tools/tests/run.sh` against a throwaway SQLite database built
from the schema and every migration.

| Suite | Result |
| --- | --- |
| `tiers-medals` (new) | all checks passed — catalog, tiers, progression policies, concurrency, medal assignment/history/rollback, migration upgrade, read model, no-write-route, diagnostics |
| `badges` | all checks passed (backward compatibility of the task 04-A suite) |
| `observability` | all checks passed |
| `gamification-events` | all checks passed |
| `xp` | all checks passed |
| Full regression | recorded in the task report |

**MySQL: NOT VERIFIED.** No MySQL server exists on the host; the SQL is reviewed
statically (reserved words, types, constraint syntax) and not executed.

---

## 16. Product decision register

### APPROVED

* Four independent systems; achievements separate from badges.
* Seven badge identities and their bilingual names.
* Six tier identities and their bilingual names.
* Each badge configures its own tier set.
* One overall medal per learner; seven ranks and their bilingual names.
* Medal independent of XP and of badge count.
* Current tier computed from earned-tier history.
* `title` Persian, `title_en` English.
* Medal in a dedicated module and tables.
* Backend-only; staging-only deployment.

### PENDING — must remain inactive

| Decision | Current state |
| --- | --- |
| Badge earning conditions | no definition is earnable |
| Badge-to-tier assignments | `badge_tiers` is empty |
| Tier-specific thresholds | none seeded |
| Sequential vs direct progression | `badge_progression_policy = unset` |
| Automatic vs manual verification | manual only |
| Medal scoring formula and thresholds | `medal_auto_enabled = 0`, no formula |
| Medal promotion / demotion / frequency | only manual assignment |
| Badge revocation | nothing revokes |
| XP or NEXA reward values | no reward column exists |

---

## 17. Task 04-C — UI integration and NEXA

Task 04-C added the learner-facing surface without changing the four systems'
boundaries:

* **Overview** — `dashboard/gamification` is now the central overview; the
  achievement catalogue moved to `dashboard/gamification/achievements` with its
  markup, claim hook and claim endpoint unchanged; `dashboard/gamification/progress`
  is unchanged.
* **Badges in the UI** — single identity, no tiers. The view filters
  `badge_list()` to the seven approved slugs, exposes no tier field and renders
  artwork only for earned badges. Tier tables, tier APIs and historical rows are
  untouched; the UI simply stops reading them (backward compatible).
* **Medal in the UI** — `medal_read()` drives the current rank, the seven-rank
  ladder and history; no default rank is shown.
* **NEXA** — a minimal append-only ledger (`nexa_transactions`, migration 041,
  `src/nexa.php`, `GET /gamification/nexa`, `tools/gamification_nexa.php`). No
  earning or spending rule is active and there is no HTTP write route.

See [gamification-ui.md](gamification-ui.md) and
[gamification-nexa.md](gamification-nexa.md).
