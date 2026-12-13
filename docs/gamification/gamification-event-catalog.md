# Gamification — Event Catalog and Processing

Task 01 deliverable. **Design only.** No event was emitted, no table created,
no code changed.

Labels: **VERIFIED** · **PROPOSED** · **UNKNOWN** · **REQUIRES APPROVAL**.

---

## 1. Why a central event layer

Today each feature decides its own XP:

- `lp_grant()` writes `project_completions` and one `xp_transactions` row
  (VERIFIED).
- `achievement_claim()` writes `user_achievements` and one ledger row
  (VERIFIED).
- `record_activity_event()` writes an analytics row with no uniqueness and no
  reward meaning (VERIFIED).

Adding NEXA, quests, leagues and seasons on top of that would produce N modules
each computing amounts. The brief forbids that. The event layer makes one rule:
**a module reports a verified fact; the reward engine alone decides what it is
worth.**

---

## 2. Event contract

PROPOSED table `gamification_events` (see `gamification-database-design.md`
§2.3). The contract is the column set plus these invariants.

| Field | Type | Required | Meaning |
| --- | --- | --- | --- |
| `event_key` | string (32 hex) | yes | Opaque public id. Generated once; never reused. |
| `event_type` | string | yes | Dotted name from the catalogue in §3. |
| `user_id` | int | yes | The learner the fact belongs to, resolved from the domain row — never from the request. |
| `source_module` | string | yes | `learning`, `course`, `quiz`, `project`, `workspace`, `dataset`, `darycheh`, `community`, `competition`, `quest`, `season`, `admin`. |
| `source_entity_type` | string | yes | `lesson`, `course`, `project`, `run`, `post`, `attempt`, `season`, … |
| `source_entity_id` | int/null | no | The row id when the entity has one. |
| `source_event_id` | string | yes | The natural identity of the fact. Must be stable across retries. |
| `occurred_at` | UTC string | yes | When the fact happened (domain timestamp), not when it was processed. |
| `payload_json` | JSON | yes | Small, non-secret facts needed by rules (score, topic, first-try flag, duration). No content, no PII. |
| `verification_status` | enum | yes | `pending` → `verified` or `rejected`. Only `verified` can pay. |
| `idempotency_key` | string | yes | Unique. Defaults to a hash of `(event_type,user_id,source_event_id)`. |
| `processed_at` | UTC/null | no | Set when the reward engine has decided. |
| `reward_status` | enum | yes | `none`, `granted`, `duplicate`, `ineligible`, `failed`. |
| `created_at` | UTC | yes | Insert time. |

### 2.1 Canonical identity

`source_event_id` is built by the emitting module from the domain's own unique
key, for example:

| Event | `source_event_id` |
| --- | --- |
| lesson completed | `lesson:<lesson_id>:user:<user_id>` |
| quiz passed | `attempt:<attempt_id>` |
| course completed | `course:<course_id>:user:<user_id>` |
| project completed | `project:<project_id>:run:<run_id>` |
| challenge passed | `challenge:<learning_key>:user:<user_id>` |
| dataset imported | `import:<import_id>` |
| darycheh completed | `attempt:<attempt_id>` |
| community post | `post:<post_id>` |
| community reply | `reply:<reply_id>` |
| quest completed | `quest:<quest_id>:period:<period_key>` |
| competition scored | `competition:<id>:user:<user_id>` |
| league closed | `league:<period_key>:user:<user_id>` |
| season claim | `season:<season_id>:reward:<reward_id>:user:<user_id>` |

If a module cannot produce a stable identity, it must supply a request key
(the existing `request_key` pattern from `workspace_runs` and `payment_orders`)
and the emitter uses that. A timestamp alone is not a stable identity.

### 2.2 What an event is **not**

- Not a copy of the domain row. The domain row remains the source of truth; the
  event records that it reached a reward-relevant state.
- Not a queue message. There is no worker (VERIFIED). Processing happens
  synchronously inside the same transaction that writes the domain fact.
- Not user content. `payload_json` never carries a post body, a message, a
  file, an email or a phone number.

---

## 3. Event catalogue

Every row below is **PROPOSED** unless marked VERIFIED. "Reward-eligible"
means the engine may pay XP/NEXA; eligibility is still decided by
`reward_rules` and caps.

### 3.0 Identity and account

| Event type | Producer | Trigger (verified fact) | Payload | Reward-eligible |
| --- | --- | --- | --- | --- |
| `user.registered` | `src/auth.php` | `users` row created | none | No by default; a welcome reward is a rule decision (D-02) |
| `user.verified` | `src/auth.php` | `phone_verified_at` set | none | No |

### 3.1 Learning

| Event type | Producer | Trigger (verified fact) | Payload | Reward-eligible |
| --- | --- | --- | --- | --- |
| `learning.lesson_started` | `exam`/course player | `lesson_progress` row created with `status='started'` | `course_id`, `lesson_id` | No (telemetry only) |
| `learning.lesson_completed` | `exam_record_lesson_progress()` | transition to `completed=1` **and** quiz hash matches the published quiz | `course_id`, `lesson_id`, `quiz_score` | Yes, once per lesson |
| `learning.quiz_passed` | `exam_finalize()` | `quiz_attempts.state='submitted'` and `passed=1` | `lesson_id`, `attempt_id`, `score_percent`, `attempt_no` | Yes, first pass only |
| `learning.course_completed` | `course_lessons_complete()` | every published lesson verified | `course_id` | Yes, once per course |
| `learning.lesson_reopened` | course service | a previously verified lesson no longer verifies because its quiz changed | `lesson_id`, `reason` | No; may trigger a reversal review |

### 3.2 Projects and workspace

| Event type | Producer | Trigger | Payload | Reward-eligible |
| --- | --- | --- | --- | --- |
| `project.created` | workspace | `projects` row inserted | `project_id`, `catalog_index` | No |
| `workspace.run_succeeded` | workspace runner callback | `workspace_runs.state='succeeded'` | `run_id`, `project_id`, `seconds` | No (anti-farming: runs are not XP) |
| `project.completed` | `lp_grant()` | `project_completions` inserted after a passing assessment | `project_id`, `learning_key`, `run_id`, `xp` | Yes, once per learning key |
| `challenge.passed` | `lp_grant()` | same fact, when the catalogue entry is a challenge | `learning_key`, `run_id`, `first_try` | Yes, once per challenge |
| `dataset.imported` | dataset service | `workspace_dataset_imports.state='succeeded'` | `dataset_id`, `project_id` | Yes, first import per dataset per project |

### 3.3 Darycheh (scenario practice)

| Event type | Producer | Trigger | Payload | Reward-eligible |
| --- | --- | --- | --- | --- |
| `darycheh.started` | `darycheh_engine` | attempt row created | `attempt_id`, `scenario_key` | No |
| `darycheh.completed` | `darycheh_engine` | `darycheh_attempts.status='completed'` | `attempt_id`, `scenario_key`, `ending`, `independent` | Yes; `independent=0` may be excluded by rule |

`darycheh_evaluations.is_independent` is a verified column that already
distinguishes unaided work (VERIFIED schema), so a rule can reward only
independent completion without inventing a metric.

### 3.4 Community

| Event type | Producer | Trigger | Payload | Reward-eligible |
| --- | --- | --- | --- | --- |
| `community.post_published` | `community_post` | post `status='published'`, `deleted_at IS NULL` | `post_id`, `kind` | Yes, capped (anti-spam) |
| `community.reply_published` | `community_post` | reply to another member's post, not deleted | `reply_id`, `post_id` | Yes, capped |
| `community.post_hidden` | moderation | status changed to `hidden` | `post_id`, `reason` | No; may trigger reversal |

Community rewards are the most abuse-prone. PROPOSED: a per-day cap and a
minimum body length are rule conditions, not module logic.

### 3.5 Commerce and entitlement

| Event type | Producer | Trigger | Payload | Reward-eligible |
| --- | --- | --- | --- | --- |
| `subscription.activated` | `payment_grant()` | subscription row inserted `active` | `plan`, `subscription_id`, `expires_at` | No (never pays XP/NEXA) |
| `subscription.expired` | read-time resolver | active row's `expires_at` passed | `subscription_id`, `plan` | No |
| `shop.purchase` | `src/shop.php` | a purchase row and its NEXA debit commit | `item_id`, `price_nexa`, `purchase_id` | No (the debit is the transaction) |

These events exist so season premium access and analytics can react without a
second entitlement store. They **never** grant currency.

### 3.6 Gamification-internal

| Event type | Producer | Trigger | Reward-eligible |
| --- | --- | --- | --- |
| `achievement.unlocked` | reward engine | an achievement condition became true | No (the claim pays) |
| `reward.granted` | reward engine | a reward allocation committed | No (informational) |
| `level.up` | level service | total XP crossed a threshold | No (informational) |
| `quest.completed` | quest service | progress reached goal | No (the claim pays) |
| `competition.registered` | competition service | registration row inserted | No |
| `competition.scored` | competition evaluator | submission evaluated | Yes, once per competition |
| `league.period_closed` | league closure | period state → `closed` | Yes, once per period per member |
| `season.closed` | season closure | season state → `closed` | No (claims already paid) |
| `admin.adjustment` | admin module | an administrator credits/debits/reverses | No automatic reward |

---

## 4. Processing pipeline

The brief lists eleven steps. They map to functions as follows (PROPOSED
module `src/rewards.php` + `src/gamification_events.php`).

| # | Step | Where | Rule |
| --- | --- | --- | --- |
| 1 | Event creation | `gamification_emit()` | Called by the domain service **inside** its transaction, after its own write succeeded. |
| 2 | Event validation | `gamification_event_validate()` | Type is in the catalogue; user exists and is not blocked; payload shape is valid; `occurred_at` is not in the future beyond a small skew. |
| 3 | Event identity | `gamification_event_identity()` | Builds `event_key` and `idempotency_key`; rejects an empty `source_event_id`. |
| 4 | Source identification | emitter | `source_module` and `source_entity_type` must be from the allowed list; a mismatched pair is rejected. |
| 5 | User identification | emitter | The user id comes from the domain row, never from `$_POST`. |
| 6 | Idempotency validation | `INSERT ... ON CONFLICT DO NOTHING` | `rowCount()===0` → return `duplicate`, do not pay. |
| 7 | Reward eligibility | `reward_rule_for()` | No active rule → `ineligible`. Daily cap reached → `ineligible`. Feature flag off → `ineligible`. |
| 8 | Reward calculation | `reward_rule_for()` | Amounts come from the rule row only. No arithmetic on request values. |
| 9 | Reward allocation | `reward_grant()` | One XP row and/or one NEXA row, each with its own idempotency key derived from the event. |
| 10 | Transaction recording | same transaction | Ledger rows and the balance projection commit together. |
| 11 | Audit logging | `gamification_audit()` | One row per decision, including refusals and duplicates. |

### 4.1 Transaction boundary

```
BEGIN
  domain write (lesson_progress / project_completions / …)
  INSERT gamification_events           ← unique idempotency key
  UPDATE/INSERT xp_transactions        ← unique (user, source, source_key)
  UPDATE/INSERT nexa_accounts + nexa_transactions
  INSERT gamification_audit_logs
  UPDATE gamification_events SET processed_at, reward_status
COMMIT
```

If any step throws, the whole transaction rolls back — including the domain
write. That is intentional: a reward and the fact that earned it must not
diverge. A domain fact that is valid but not reward-eligible (rule disabled)
still commits; the event row says `ineligible`.

**Exception — long external work.** The workspace runner result arrives by
callback. The domain write (`workspace_runs.state`) commits first; the event is
emitted in that same callback request. If the callback is replayed, the unique
key absorbs it. No reward is ever paid from the runner process itself.

### 4.2 Concurrency

- **SQLite:** one writer at a time; `BEGIN IMMEDIATE` is used for award paths so
  a concurrent claim cannot read a stale balance. The existing code already
  serialises claims with `UPDATE users SET id=id WHERE id=?` (VERIFIED
  `achievement_claim()`); the engine keeps that lock order: **user lock →
  event → ledger**.
- **MySQL:** `SELECT ... FOR UPDATE` on `users` and `nexa_accounts` in the same
  order. A different order in two code paths is how deadlocks are created, so
  the order is documented and enforced in one function.
- **No retry loop inside a transaction.** A duplicate is a normal outcome, not
  an error.

### 4.3 Failure and retry

| Failure | Behaviour |
| --- | --- |
| Unique collision on event | `duplicate`; no reward; audit row; HTTP success to the caller. |
| Unique collision on ledger | `duplicate`; the event is marked `duplicate`. |
| Rule missing / disabled | `ineligible`; event committed; no retry. |
| Exception during allocation | transaction rollback; the caller sees a 5xx; a retry re-runs from scratch and either succeeds or dedupes. |
| Event inserted but never processed (crash between insert and process) | `processed_at IS NULL`. An optional CLI `gamification_process_pending()` re-processes them in id order, idempotently. Correctness does not require it; it is a repair tool. |
| Runner callback lost | the domain row stays `submitting`; the existing workspace retry/claim path re-reads it. No event exists, so nothing was paid. |

There is **no queue** (VERIFIED). The design does not pretend there is one.
If a scheduler is later added (REQUIRES APPROVAL), it calls the same functions;
it never becomes the only path.

---

## 5. Idempotency matrix

The brief lists seven duplicate sources. Each is stopped by a database key,
not by application memory.

| Duplicate source | Protection |
| --- | --- |
| Duplicate HTTP request | `UNIQUE(user_id,source,source_key)` on the ledger; the second request finds the row. |
| Repeated callback | `UNIQUE(source_module,source_entity_type,source_event_id)` on events; `workspace_runs` already has `UNIQUE(project_id,request_key)`. |
| Browser refresh | the page re-reads; a claim POST without a new key returns `already=true` (existing behaviour). |
| Retry after network failure | the same `request_key`/`idempotency_key` is reused by the client; server returns the stored outcome. |
| Concurrent requests | user lock + unique key; one transaction wins, the other sees `duplicate`. |
| Repeated evaluation submissions | `project_completions` PK `(user_id,learning_key)`; `competition_submissions` unique `(competition,user,attempt_no)`; evaluation writes a score once. |
| Background job retries | no background job exists; if one is added, it re-processes by event id and the unique keys absorb it. |

### 5.1 Client request keys

State-changing gamification endpoints accept an optional `request_key`
(16–64 chars, `[A-Za-z0-9_-]`). The panel script generates one per user action
and reuses it on retry. When absent, the server derives a key from the
session + action + target, which makes a double click safe but a legitimate
second purchase of the same item a new request. Purchases therefore require a
key. Claims do not, because the claim itself is unique by definition.

---

## 6. Event state machine

```
            ┌─────────┐
 insert ───▶│ pending │
            └────┬────┘
        validate │
      ┌──────────┴──────────┐
      ▼                     ▼
 ┌──────────┐         ┌──────────┐
 │ verified │         │ rejected │  (invalid shape / blocked user)
 └────┬─────┘         └──────────┘
      │ reward rule
  ┌───┴────┬─────────┬──────────┐
  ▼        ▼         ▼          ▼
granted  duplicate  ineligible  failed
```

`failed` is only set when the transaction committed the event but allocation
was deliberately skipped after an internal error that was logged; it is a
repair signal, not a normal path. A `failed` event is retried by
`gamification_process_pending()`.

---

## 7. Event examples

### 7.1 Lesson completed

```json
{
  "event_key": "9f2c1e7a4b6d4c1e8a0f3b5d7c9e1a2b",
  "event_type": "learning.lesson_completed",
  "user_id": 412,
  "source_module": "learning",
  "source_entity_type": "lesson",
  "source_entity_id": 88,
  "source_event_id": "lesson:88:user:412",
  "occurred_at": "2026-12-13T18:04:11Z",
  "payload": {"course_id": 12, "quiz_score": 90},
  "verification_status": "verified",
  "idempotency_key": "sha256:…",
  "reward_status": "granted"
}
```

### 7.2 Shop purchase (debit)

```json
{
  "event_type": "shop.purchase",
  "user_id": 412,
  "source_module": "shop",
  "source_entity_type": "purchase",
  "source_event_id": "purchase:request:7c1e…",
  "payload": {"item_id": 31, "price_nexa": 250}
}
```

The event is recorded for audit; the debit itself is written by the shop
service through `nexa_debit()` with the same idempotency key. A purchase is not
a reward, so `reward_rules` has no entry and `reward_status` stays `none`.

### 7.3 League closure

```json
{
  "event_type": "league.period_closed",
  "user_id": 412,
  "source_module": "league",
  "source_entity_type": "period",
  "source_event_id": "league:2026-12:user:412",
  "payload": {"tier": "silver", "rank": 7, "outcome": "promoted"}
}
```

One event per member, emitted inside the closure transaction. The closure is
guarded by `league_periods.state` and `closed_at`, so a second read after the
period ends finds `closed` and emits nothing.

---

## 8. Backfill

Historical rows that predate the event layer can be imported **without
rewards**:

- `project_completions` → `project.completed` events with
  `payload.backfill=true`, `reward_status='none'`.
- `lesson_progress` completed rows → `learning.lesson_completed`, same flags.
- `darycheh_attempts` completed → `darycheh.completed`, same flags.
- `quiz_attempts` passed → `learning.quiz_passed`, same flags.

The existing XP ledger is already complete for projects and achievements
(migration 029 backfilled it). Backfilled events must never insert XP rows;
otherwise the totals double. The importer uses
`INSERT ... ON CONFLICT DO NOTHING` and a deterministic
`idempotency_key` prefixed `backfill:` so it can be re-run safely.

---

## 9. Open questions for this layer

- Whether `learning.lesson_started` is stored at all or only counted in
  `activities` (storage cost vs. quest conditions). **REQUIRES APPROVAL.**
- Whether community rewards are on at launch or behind a feature flag.
  **REQUIRES APPROVAL.**
- Whether `workspace.run_succeeded` ever pays XP. The current product says no
  (runs are practice, completions pay). **REQUIRES APPROVAL** to change.
- Event retention window (24 months proposed). **REQUIRES APPROVAL.**
