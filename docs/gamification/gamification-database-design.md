# Gamification — Database Design

Task 01 deliverable. **Nothing in this document has been executed.** No table
was created and no migration was written or run.

Labels: **VERIFIED** (exists today) · **PROPOSED** (recommended) ·
**UNKNOWN** · **REQUIRES APPROVAL**.

Engine target: the repository supports **SQLite and MySQL** from one pair of
files per change. Production is SQLite; the path comes from `DB_DSN`. The code
default is `sqlite:storage/noventix.sqlite` (`database/connection.php:340`) and
the deployment tooling references `/var/lib/noventix/noventix.sqlite`, so the
operator-supplied value is authoritative (VERIFIED code default; the live value
is **UNKNOWN** from the repository alone). Every new table therefore ships as
`database/migrations/NNN_name.sqlite.sql` **and** `NNN_name.mysql.sql`, and the
same logical definition is added to both base schema files.

Conventions copied from the existing schema:

- `INTEGER PRIMARY KEY AUTOINCREMENT` / `BIGINT UNSIGNED AUTO_INCREMENT`.
- `user_id` for the owner, never `owner` (except `workspace_usage.owner_id`,
  which predates this rule).
- Timestamps are `TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP` in UTC.
- Money-like integers are never floats; `amount > 0` with an explicit
  `direction` or a signed reason.
- `CHECK` constraints for enums, `FOREIGN KEY` for ownership, `UNIQUE` for
  idempotency.
- No column is dropped and no table is renamed without a rebuild migration.

---

## 1. Changes to existing tables

### 1.1 `xp_transactions` — VERIFIED, needs a widening migration

Current definition:

```sql
CREATE TABLE xp_transactions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  source TEXT NOT NULL CHECK(source IN ('project','achievement')),
  source_key TEXT NOT NULL CHECK(length(trim(source_key))>0),
  amount INTEGER NOT NULL CHECK(amount>0),
  label TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE(user_id,source,source_key),
  FOREIGN KEY(user_id) REFERENCES users(id)
);
```

The `CHECK(source IN ('project','achievement'))` blocks every new source
(lesson, course, challenge, quest, competition, league, season, admin). SQLite
cannot widen a `CHECK` in place, so this is a **table rebuild**, the same
pattern already used by migrations 014 and 030–034.

**PROPOSED migration `039_xp_ledger_widen`:**

```sql
CREATE TABLE xp_transactions_new (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  source TEXT NOT NULL CHECK(source IN (
    'project','achievement','lesson','course','quiz','challenge','darycheh',
    'dataset','community','quest','competition','league','season','admin','backfill'
  )),
  source_key TEXT NOT NULL CHECK(length(trim(source_key))>0),
  amount INTEGER NOT NULL CHECK(amount>0),
  label TEXT NOT NULL DEFAULT '',
  event_id INTEGER,
  reversal_of INTEGER,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE(user_id,source,source_key),
  FOREIGN KEY(user_id) REFERENCES users(id),
  FOREIGN KEY(event_id) REFERENCES gamification_events(id),
  FOREIGN KEY(reversal_of) REFERENCES xp_transactions(id)
);
INSERT INTO xp_transactions_new(id,user_id,source,source_key,amount,label,created_at)
  SELECT id,user_id,source,source_key,amount,label,created_at FROM xp_transactions;
DROP TABLE xp_transactions;
ALTER TABLE xp_transactions_new RENAME TO xp_transactions;
CREATE INDEX idx_xp_transactions_user ON xp_transactions(user_id,created_at);
CREATE INDEX idx_xp_transactions_created ON xp_transactions(created_at);
CREATE INDEX idx_xp_transactions_event ON xp_transactions(event_id);
```

- **Purpose:** the single XP ledger. Total XP is `SUM(amount)`; nothing caches
  it.
- **PK:** `id`.
- **FK:** `user_id → users.id`, `event_id → gamification_events.id` (nullable
  for legacy rows), `reversal_of → xp_transactions.id` (self, nullable).
- **Unique:** `(user_id, source, source_key)` — the idempotency guarantee that
  already exists and must be preserved.
- **Indexes:** `(user_id, created_at)`, `(created_at)`, `(event_id)`.
- **Important fields:** `source` is the emitting module; `source_key` is that
  module's stable natural key (`project key`, `achievement key`, `lesson id`,
  `event id`). `amount` is always positive; a reversal is a new negative-effect
  row represented by `reversal_of` plus an admin-only compensating entry.
- **Relationships:** one event may produce at most one XP row per
  `(user, source, source_key)`; the event table keeps the audit trail.
- **Retention:** **permanent**. This is a financial-style ledger. Never delete.
- **Risk:** the rebuild copies every row and drops the old table. It must run
  in one transaction, after a verified backup, with `foreign_keys=OFF` around
  the swap on SQLite (the existing rebuild migrations do this). A failed copy
  must roll back, never leave two tables.

**MySQL variant:** `ALTER TABLE xp_transactions DROP CHECK ...` then
`ADD CONSTRAINT ... CHECK(...)`; MySQL 8 enforces checks. If the production
engine is MySQL 5.7, the `CHECK` is parsed and ignored, so the application
must still validate `source` — it already does through typed constants.

### 1.2 `user_achievements` — VERIFIED, small additive change

Current: `(user_id, achievement_key, xp_awarded, claimed_at)`, PK
`(user_id, achievement_key)`.

PROPOSED additive columns:

- `nexa_awarded INTEGER NOT NULL DEFAULT 0` — achievements may later pay NEXA;
  default 0 keeps existing rows valid.
- `claim_event_id INTEGER NULL` — the event that recorded the claim.

No rebuild is required; both engines can add columns.

### 1.3 `notification_reads` — VERIFIED, unchanged

`kind` is constrained to `'comment'`. New notification kinds must **not**
widen this table. The notification feed is a read model over source tables; a
new kind either has its own read column in its source table (messages,
support) or does not need per-row read state (a level-up is informational).
See `gamification-architecture.md` §1.3.

---

## 2. New tables

All tables below are **PROPOSED** and ship in migrations `035`–`048`. Exact
numbering is assigned at implementation time; the order in this document is
the dependency order.

### 2.1 `gamification_config`

- **Purpose:** one central key/value store for every tunable number the reward
  engine reads (curve coefficients, daily caps, feature flags, league sizes).
- **PK:** `skey TEXT PRIMARY KEY`.
- **FK:** none.
- **Unique:** PK only.
- **Indexes:** none beyond PK.
- **Fields:** `skey`, `svalue TEXT NOT NULL`, `updated_at`.
- **Relationships:** read by `rewards`, `levels`, `leagues`, `seasons`.
- **Retention:** permanent; every change is also written to
  `gamification_audit_logs`.
- **Note:** values are validated on read by typed accessors
  (`gamification_config_int($key,$default,$min,$max)`), never trusted as SQL.

### 2.2 `reward_rules`

- **Purpose:** maps an event type (and optional variant) to its XP and NEXA
  reward, so no amount is hardcoded in a module.
- **PK:** `id`.
- **FK:** none.
- **Unique:** `(event_type, variant_key)`.
- **Indexes:** `(event_type, active)`.
- **Fields:** `id`, `event_type`, `variant_key TEXT NOT NULL DEFAULT ''`,
  `xp_amount INTEGER NOT NULL DEFAULT 0 CHECK(xp_amount>=0)`,
  `nexa_amount INTEGER NOT NULL DEFAULT 0 CHECK(nexa_amount>=0)`,
  `daily_cap INTEGER NULL`, `conditions_json TEXT NULL`,
  `active INTEGER NOT NULL DEFAULT 1 CHECK(active IN (0,1))`,
  `created_at`, `updated_at`.
- **Relationships:** read by the reward engine for every event.
- **Retention:** permanent; rules are versioned by editing `updated_at` and
  writing an audit row. Historical ledger rows keep their amount, so a later
  rule change never rewrites history.
- **Constraint:** at most one active rule per `(event_type, variant_key)`.

### 2.3 `gamification_events`

- **Purpose:** the immutable record that a verified fact happened, and the
  idempotency boundary for rewards.
- **PK:** `id`.
- **FK:** `user_id → users.id`.
- **Unique:** `idempotency_key TEXT NOT NULL UNIQUE`;
  `(source_module, source_entity_type, source_event_id)`.
- **Indexes:** `(user_id, occurred_at)`, `(event_type, occurred_at)`,
  `(processed_at)`.
- **Fields:** `id`, `event_key TEXT NOT NULL UNIQUE` (public opaque id),
  `event_type`, `user_id`, `source_module`, `source_entity_type`,
  `source_entity_id INTEGER`, `source_event_id TEXT NOT NULL`,
  `occurred_at TEXT NOT NULL`, `payload_json TEXT NOT NULL CHECK(json_valid(payload_json))`,
  `verification_status TEXT NOT NULL CHECK(verification_status IN ('pending','verified','rejected'))`,
  `idempotency_key`, `processed_at TEXT NULL`,
  `reward_status TEXT NOT NULL DEFAULT 'none' CHECK(reward_status IN ('none','granted','duplicate','ineligible','failed'))`,
  `created_at`.
- **Relationships:** 1 event → 0..1 XP row, 0..1 NEXA row, 1 audit row.
- **Retention:** 24 months **REQUIRES APPROVAL**; after that, aggregate and
  archive. Ledger rows are never deleted, so an archived event still leaves a
  trace.
- **Why both `source_event_id` and `idempotency_key`:** the first is the
  natural identity of the domain fact (`lesson_progress:<user>:<lesson>:
  completed_at`), the second lets a producer supply a request key when no
  natural identity exists. Both are unique; either collision means "already
  processed".

### 2.4 `gamification_audit_logs`

- **Purpose:** append-only record of every reward, reversal, configuration
  change and administrative adjustment.
- **PK:** `id`.
- **FK:** `actor_id` is polymorphic and therefore **not** a foreign key; the
  `actor_type` column says whether it is a user, an admin account or the
  system.
- **Unique:** none.
- **Indexes:** `(subject_type, subject_id)`, `(actor_type, actor_id)`,
  `(created_at)`.
- **Fields:** `id`, `actor_type CHECK('user','admin','system')`, `actor_id`,
  `action`, `subject_type`, `subject_id`, `detail_json`, `created_at`.
- **Relationships:** one row per engine decision, including refusals.
- **Retention:** 24 months **REQUIRES APPROVAL**; financial reversals must be
  retained with the ledger regardless.

### 2.5 `nexa_accounts`

- **Purpose:** cached balance and lifetime totals for one learner.
- **PK:** `user_id` (one row per learner).
- **FK:** `user_id → users.id`.
- **Unique:** PK.
- **Indexes:** `(balance)` optional for leaderboards; not required.
- **Fields:** `user_id`, `balance INTEGER NOT NULL DEFAULT 0 CHECK(balance>=0)`,
  `lifetime_earned INTEGER NOT NULL DEFAULT 0 CHECK(lifetime_earned>=0)`,
  `lifetime_spent INTEGER NOT NULL DEFAULT 0 CHECK(lifetime_spent>=0)`,
  `updated_at`.
- **Relationships:** projection of `nexa_transactions`; every write happens in
  the same transaction as the ledger row.
- **Retention:** permanent.
- **Rule:** the balance is a cache, not the truth. A reconciliation job
  (read-only) must be able to prove
  `balance = SUM(credit) - SUM(debit)`.

### 2.6 `nexa_transactions`

- **Purpose:** append-only NEXA ledger.
- **PK:** `id`.
- **FK:** `user_id → users.id`, `event_id → gamification_events.id` (nullable),
  `reversal_of → nexa_transactions.id` (nullable),
  `created_by_admin_id → admin_accounts.id` (nullable).
- **Unique:** `idempotency_key TEXT NOT NULL UNIQUE`.
- **Indexes:** `(user_id, created_at)`, `(reference_type, reference_id)`,
  `(event_id)`.
- **Fields:** `id`, `user_id`,
  `direction TEXT NOT NULL CHECK(direction IN ('credit','debit'))`,
  `amount INTEGER NOT NULL CHECK(amount>0)`,
  `balance_after INTEGER NOT NULL CHECK(balance_after>=0)`,
  `reason TEXT NOT NULL`, `reference_type TEXT NOT NULL DEFAULT ''`,
  `reference_id TEXT NOT NULL DEFAULT ''`, `idempotency_key`, `event_id`,
  `reversal_of`, `created_by_admin_id`, `created_at`.
- **Relationships:** a shop purchase writes exactly one debit row whose
  `reference_type='shop_purchase'` and `reference_id` is the purchase id.
- **Retention:** permanent.
- **Constraints enforced by code and by the conditional update:**
  - a debit is only allowed when `balance >= amount`;
  - a credit is only allowed through the reward engine or an admin adjustment;
  - `amount` is never negative;
  - `balance_after` is computed inside the same transaction.

### 2.7 `achievement_definitions`

- **Purpose:** move the 20-entry PHP catalogue into data so an administrator
  can add, disable or reword an achievement without a deploy.
- **PK:** `key TEXT PRIMARY KEY` (stable slug, matches `user_achievements.
  achievement_key`).
- **FK:** none.
- **Unique:** PK.
- **Indexes:** `(enabled, sort_order)`.
- **Fields:** `key`, `title`, `description`, `criteria`, `icon`, `category`,
  `rarity CHECK('common','rare','epic','legendary')`, `metric`, `goal`,
  `xp_reward`, `nexa_reward`, `enabled`, `sort_order`, `created_at`,
  `updated_at`.
- **Relationships:** `metric` names a function in the metrics registry; an
  unknown metric makes the definition invalid and it is not served.
- **Retention:** permanent. A disabled definition stays for users who already
  claimed it.

### 2.8 `avatar_characters`

- **Purpose:** the selectable base characters.
- **PK:** `id`.
- **FK:** none.
- **Unique:** `key`.
- **Indexes:** `(active, sort_order)`.
- **Fields:** `id`, `key`, `name`, `description`, `base_image`, `active`,
  `sort_order`.
- **Retention:** permanent; a retired character stays owned by its users.

### 2.9 `avatar_items`

- **Purpose:** every cosmetic item, including characters offered as items and
  accessories for a specific character.
- **PK:** `id`.
- **FK:** `character_id → avatar_characters.id` (nullable: a shared accessory).
- **Unique:** `key`.
- **Indexes:** `(slot, active)`, `(available_from, available_until)`.
- **Fields:** `id`, `key`, `name`, `slot CHECK('character','hair','face',
  'outfit','accessory','background','frame')`, `rarity`, `price_nexa
  INTEGER NOT NULL CHECK(price_nexa>=0)`, `character_id`, `image`,
  `available_from TEXT NULL`, `available_until TEXT NULL`,
  `permanent INTEGER NOT NULL DEFAULT 1 CHECK(permanent IN (0,1))`, `active`,
  `sort_order`.
- **Relationships:** inventory and avatar equip rows point here.
- **Retention:** permanent. Price changes do not rewrite purchase history
  because `shop_purchases.price_nexa` snapshots the price at purchase time.

### 2.10 `user_inventory`

- **Purpose:** what a learner owns.
- **PK:** `id`.
- **FK:** `user_id → users.id`, `item_id → avatar_items.id`.
- **Unique:** `(user_id, item_id)` — owning the same item twice is meaningless
  for cosmetics.
- **Indexes:** `(user_id, acquired_at)`.
- **Fields:** `id`, `user_id`, `item_id`, `acquired_at`,
  `source CHECK('purchase','reward','grant','season','competition')`,
  `source_ref TEXT NOT NULL DEFAULT ''`.
- **Retention:** permanent.

### 2.11 `user_avatar`

- **Purpose:** the equipped look.
- **PK:** `user_id`.
- **FK:** `user_id → users.id`, `character_id → avatar_characters.id`.
- **Unique:** PK.
- **Indexes:** none.
- **Fields:** `user_id`, `character_id`, `equipped_json TEXT NOT NULL DEFAULT
  '{}' CHECK(json_valid(equipped_json))`, `updated_at`.
- **Equip rule:** `equipped_json` maps `slot → item_id`; the service verifies
  that the item exists, is active, matches the slot, belongs to the chosen
  character (or is shared) and is present in `user_inventory`.
- **Retention:** permanent.

### 2.12 `shop_purchases`

- **Purpose:** the purchase receipt that makes a debit auditable and a retry
  harmless.
- **PK:** `id`.
- **FK:** `user_id → users.id`, `item_id → avatar_items.id`,
  `nexa_transaction_id → nexa_transactions.id`.
- **Unique:** `(user_id, request_key)`, `nexa_transaction_id`.
- **Indexes:** `(user_id, created_at)`, `(item_id)`.
- **Fields:** `id`, `user_id`, `item_id`, `price_nexa INTEGER NOT NULL
  CHECK(price_nexa>=0)`, `request_key TEXT NOT NULL`,
  `nexa_transaction_id`, `created_at`.
- **Retention:** permanent.

### 2.13 `quest_definitions`

- **Purpose:** quest catalogue.
- **PK:** `id`.
- **FK:** none.
- **Unique:** `key`.
- **Indexes:** `(active, starts_at, ends_at)`.
- **Fields:** `id`, `key`, `title`, `description`, `category`, `event_type`,
  `goal INTEGER NOT NULL CHECK(goal>=1)`, `reward_xp`, `reward_nexa`,
  `starts_at`, `ends_at`, `repeatable INTEGER NOT NULL DEFAULT 0`,
  `cooldown_seconds INTEGER NOT NULL DEFAULT 0`, `active`, `sort_order`.
- **Retention:** permanent; expired quests stay readable in history.

### 2.14 `quest_progress`

- **Purpose:** per-learner progress and claim state for one quest period.
- **PK:** `id`.
- **FK:** `user_id → users.id`, `quest_id → quest_definitions.id`.
- **Unique:** `(user_id, quest_id, period_key)` — the key that makes a
  repeatable quest safe.
- **Indexes:** `(user_id, updated_at)`, `(quest_id, completed_at)`.
- **Fields:** `id`, `user_id`, `quest_id`, `period_key TEXT NOT NULL DEFAULT
  ''`, `progress INTEGER NOT NULL DEFAULT 0 CHECK(progress>=0)`,
  `completed_at TEXT NULL`, `claimed_at TEXT NULL`, `updated_at`.
- **Retention:** permanent; a repeatable quest keeps one row per period.

### 2.15 `competitions`

- **Purpose:** competition definition and lifecycle.
- **PK:** `id`.
- **FK:** none.
- **Unique:** `key`.
- **Indexes:** `(status, starts_at)`.
- **Fields:** `id`, `key`, `title`, `description`,
  `status CHECK('draft','registration','running','evaluation','closed')`,
  `starts_at`, `ends_at`, `registration_ends_at`, `max_participants`,
  `rules_json`, `reward_json`, `created_at`, `updated_at`.
- **Retention:** permanent.

### 2.16 `competition_registrations`

- **Purpose:** who entered.
- **PK:** `(competition_id, user_id)`.
- **FK:** `competition_id → competitions.id`, `user_id → users.id`.
- **Unique:** PK.
- **Indexes:** `(competition_id, status)`.
- **Fields:** `competition_id`, `user_id`, `registered_at`,
  `status CHECK('registered','withdrawn','disqualified')`.
- **Retention:** permanent.

### 2.17 `competition_submissions`

- **Purpose:** one immutable submitted attempt per learner per attempt number.
- **PK:** `id`.
- **FK:** `competition_id`, `user_id`, `evaluated_by_admin_id` (nullable).
- **Unique:** `(competition_id, user_id, attempt_no)`.
- **Indexes:** `(competition_id, state)`, `(user_id, submitted_at)`.
- **Fields:** `id`, `competition_id`, `user_id`, `attempt_no`,
  `payload_json`, `state CHECK('draft','submitted','evaluated','rejected')`,
  `submitted_at`, `evaluated_at`, `score INTEGER NULL`,
  `max_score INTEGER NULL`, `evaluated_by_admin_id`, `feedback TEXT`.
- **Retention:** permanent; a rejected submission stays for anti-cheat review.

### 2.18 `competition_scores`

- **Purpose:** the verified ranking input, separate from raw submissions.
- **PK:** `id`.
- **FK:** `competition_id`, `user_id`.
- **Unique:** `(competition_id, user_id)`.
- **Indexes:** `(competition_id, rank)`.
- **Fields:** `id`, `competition_id`, `user_id`, `score`, `max_score`, `rank`,
  `awarded_at`.
- **Rule:** written only by the evaluator after a submission reaches
  `evaluated`; never from a request body.
- **Retention:** permanent.

### 2.19 `league_tiers`

- **Purpose:** tier ladder and its movement rules.
- **PK:** `id`.
- **FK:** none.
- **Unique:** `key`, `rank`.
- **Indexes:** `(rank)`.
- **Fields:** `id`, `key`, `name`, `rank`, `min_score`, `max_members`,
  `promotion_slots`, `demotion_slots`.
- **Retention:** permanent; tier names and counts are **REQUIRES APPROVAL**.

### 2.20 `league_periods`

- **Purpose:** one monthly cycle.
- **PK:** `id`.
- **FK:** none.
- **Unique:** `period_key` (`YYYY-MM`).
- **Indexes:** `(state, ends_at)`.
- **Fields:** `id`, `period_key`, `starts_at`, `ends_at`,
  `state CHECK('open','closing','closed')`, `closed_at`.
- **Retention:** permanent.

### 2.21 `league_members`

- **Purpose:** a learner's tier and running score inside one period.
- **PK:** `id`.
- **FK:** `period_id`, `user_id`, `tier_id`.
- **Unique:** `(period_id, user_id)`.
- **Indexes:** `(period_id, tier_id, score DESC)`, `(user_id, period_id)`.
- **Fields:** `id`, `period_id`, `user_id`, `tier_id`,
  `score INTEGER NOT NULL DEFAULT 0`, `rank INTEGER NULL`, `updated_at`.
- **Retention:** permanent; this is the historical standing.

### 2.22 `league_results`

- **Purpose:** the frozen outcome of a closed period.
- **PK:** `id`.
- **FK:** `period_id`, `user_id`, `tier_id`.
- **Unique:** `(period_id, user_id)`.
- **Indexes:** `(user_id, created_at)`.
- **Fields:** `id`, `period_id`, `user_id`, `tier_id`, `final_rank`,
  `final_score`, `outcome CHECK('promoted','stayed','demoted')`,
  `reward_xp`, `reward_nexa`, `created_at`.
- **Retention:** permanent.

### 2.23 `seasons`

- **Purpose:** a three-month Season.
- **PK:** `id`.
- **FK:** none.
- **Unique:** `key`.
- **Indexes:** `(status, starts_at, ends_at)`.
- **Fields:** `id`, `key`, `title`, `starts_at`, `ends_at`,
  `status CHECK('draft','active','closed')`, `created_at`.
- **Retention:** permanent.
- **Rule:** exactly one season may be `active` at a time — enforced by a
  partial unique index on SQLite and a guarded application check on MySQL
  (MySQL has no partial index).

### 2.24 `season_rewards`

- **Purpose:** the reward ladder for both tracks.
- **PK:** `id`.
- **FK:** `season_id → seasons.id`, `item_id → avatar_items.id` (nullable).
- **Unique:** `(season_id, track, level_no)`.
- **Indexes:** `(season_id, track, level_no)`.
- **Fields:** `id`, `season_id`, `track CHECK('free','premium')`,
  `level_no INTEGER CHECK(level_no>=1)`,
  `reward_type CHECK('xp','nexa','item','badge','discount')`,
  `amount INTEGER NOT NULL DEFAULT 0`, `item_id`, `label`.
- **Retention:** permanent.

### 2.25 `season_progress`

- **Purpose:** a learner's points and premium state within a season.
- **PK:** `(user_id, season_id)`.
- **FK:** `user_id`, `season_id`.
- **Unique:** PK.
- **Indexes:** `(season_id, points DESC)`.
- **Fields:** `user_id`, `season_id`, `points INTEGER NOT NULL DEFAULT 0`,
  `premium_source CHECK('none','pro','purchase')`, `premium_until TEXT NULL`,
  `updated_at`.
- **Retention:** permanent.
- **Note:** `premium_source` records **how** premium was obtained at the moment
  it was granted; entitlement is still resolved live from `subscriptions`
  (see `gamification-open-decisions.md` D-08).

### 2.26 `reward_claims`

- **Purpose:** one generic, idempotent receipt for every claimed reward
  (achievement, quest, season, league, competition).
- **PK:** `id`.
- **FK:** `user_id → users.id`.
- **Unique:** `(user_id, source_type, source_key)`.
- **Indexes:** `(user_id, claimed_at)`, `(source_type, source_key)`.
- **Fields:** `id`, `user_id`,
  `source_type CHECK('achievement','quest','season','league','competition')`,
  `source_key TEXT NOT NULL`, `reward_xp INTEGER NOT NULL DEFAULT 0`,
  `reward_nexa INTEGER NOT NULL DEFAULT 0`, `context_json TEXT NULL`,
  `claimed_at`.
- **Relationships:** the authoritative "already claimed" guard; module tables
  (`user_achievements`, `quest_progress.claimed_at`, `season_progress`) mirror
  it for fast reads but the unique key here is the final protection.
- **Retention:** permanent.

### 2.27 Future tables (not in this epic's first release)

`certificates` and `discount_codes` are listed in the product scope but are
explicitly out of Task 01 and out of the core gamification epic. Their shape is
recorded in `gamification-implementation-roadmap.md` (T16) and must be
designed when that task starts; no columns are invented here.

---

## 3. Data-integrity rules

1. **Ledger first.** `nexa_accounts.balance` is only written by the same
   transaction that inserts the `nexa_transactions` row. A reconciliation query
   must return zero rows:

   ```sql
   SELECT a.user_id
   FROM nexa_accounts a
   LEFT JOIN (
     SELECT user_id,
            SUM(CASE direction WHEN 'credit' THEN amount ELSE -amount END) AS total
     FROM nexa_transactions GROUP BY user_id
   ) t ON t.user_id = a.user_id
   WHERE a.balance <> COALESCE(t.total,0);
   ```

2. **No negative balance.** The debit statement is conditional:

   ```sql
   UPDATE nexa_accounts
   SET balance = balance - ?, lifetime_spent = lifetime_spent + ?, updated_at = ?
   WHERE user_id = ? AND balance >= ?;
   ```

   `rowCount()===0` means insufficient funds and the transaction rolls back.
   On MySQL the account row is also selected `FOR UPDATE` first; on SQLite the
   write lock serialises the two statements.

3. **Idempotency is a database constraint, not a convention.** Every table that
   records a one-time fact has a `UNIQUE` key: `xp_transactions
   (user_id,source,source_key)`, `nexa_transactions.idempotency_key`,
   `shop_purchases (user_id,request_key)`, `reward_claims
   (user_id,source_type,source_key)`, `user_inventory (user_id,item_id)`,
   `gamification_events.idempotency_key`.

4. **Foreign keys are on.** SQLite sets `PRAGMA foreign_keys=ON` at connect
   (`database/connection.php:349`). New tables must not rely on the application
   alone for ownership.

5. **Ownership is part of every write.** A user id comes from the session, never
   from the request; every `WHERE` names it.

6. **History is never rewritten.** No `UPDATE` of an amount and no `DELETE` of a
   ledger row. A correction is a new compensating row plus an audit entry.

7. **JSON columns are validated.** SQLite uses `CHECK(json_valid(...))`; MySQL
   uses the `JSON` type. A malformed payload cannot be stored.

---

## 4. Query performance

| Query | Index used |
| --- | --- |
| Current XP | `idx_xp_transactions_user (user_id, created_at)` |
| XP history page | same, ordered by `created_at DESC, id DESC` |
| NEXA balance | PK on `nexa_accounts.user_id` |
| NEXA history | `(user_id, created_at)` |
| Event dedupe | unique `idempotency_key` and `(source_module,source_entity_type,source_event_id)` |
| Event replay | `(processed_at)` |
| Achievement claims | PK `(user_id, achievement_key)` |
| Inventory lookup | unique `(user_id, item_id)` |
| Shop listing | `(slot, active)` |
| Quest progress | unique `(user_id, quest_id, period_key)` |
| League standings | `(period_id, tier_id, score DESC)` |
| Season ladder | `(season_id, track, level_no)` |

Deliberately **no** denormalised total on `users`: the existing code already
reads `SUM(xp_transactions.amount)` in several places and the ledger is small
per user. If profiling shows a problem, a `gamification_profiles` cache table
can be added later, written in the same transaction — never instead of the
ledger.

---

## 5. Migration and backfill strategy

1. **One change, two files.** Every migration is a pair; `db()` loads it by
   number (VERIFIED pattern, `database/connection.php:376-810`). Adding a file
   also means adding the load line in `db()` and the table to both base
   schemas.
2. **Idempotent by construction.** `CREATE TABLE IF NOT EXISTS`,
   `CREATE INDEX IF NOT EXISTS`, `INSERT OR IGNORE` (SQLite) /
   `INSERT IGNORE` (MySQL).
3. **Backups before rebuilds.** The `xp_transactions` rebuild and any table
   rename require a verified SQLite backup first. The project already stores
   backups under `/var/backups/noventix` (VERIFIED deployment scripts).
4. **Historical backfill is reward-free.** Existing `project_completions`,
   `lesson_progress`, `quiz_attempts` and `darycheh_evaluations` can be
   inserted into `gamification_events` with `reward_status='none'` and
   `payload_json.backfill=true`, so achievements and quests can see history
   without paying twice. The existing XP ledger is already backfilled by
   migration 029 and must not be touched.
5. **No destructive change.** Nothing is dropped except the temporary old
   `xp_transactions` inside its rebuild transaction.
6. **Rollback.** SQLite: restore the pre-migration file. MySQL: the rebuild is
   one transaction; DDL auto-commits in MySQL, so the deploy script must keep a
   logical dump and a tested restore step.

---

## 6. Retention summary

| Data | Retention | Status |
| --- | --- | --- |
| `xp_transactions` | forever | REQUIRED |
| `nexa_transactions` | forever | REQUIRED |
| `gamification_events` | 24 months, then aggregate | REQUIRES APPROVAL |
| `gamification_audit_logs` | 24 months; financial entries forever | REQUIRES APPROVAL |
| `reward_claims` | forever | REQUIRED |
| `league_results`, `league_members` | forever | REQUIRED |
| `season_progress`, `season_claims` (`reward_claims`) | forever | REQUIRED |
| `competition_submissions` | forever (anti-cheat) | REQUIRES APPROVAL |
| `shop_purchases` | forever | REQUIRED |
