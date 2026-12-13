# Gamification — Security and Anti-Abuse

Task 01 deliverable. **Design only.** No control described here was added to
the code by this task.

Labels: **VERIFIED** · **PROPOSED** · **UNKNOWN** · **REQUIRES APPROVAL**.

The model must fit what Noventix already is: native PHP, PDO, SQLite/MySQL,
server-rendered panel, CSRF-guarded POSTs, a separate admin session, and no
background worker.

---

## 1. Trust boundaries

```
Browser ──cookie──▶ PHP request ──PDO──▶ SQLite/MySQL
   │                    │
   │                    ├── session identity (server-side)
   │                    ├── CSRF token (session)
   │                    └── domain service (the only verifier)
   │
   └── untrusted: every field, header, id, amount, score, flag

Workspace runner ──callback──▶ PHP ──▶ DB
   │
   └── semi-trusted: identified by the stored run/remote id, never by body

Admin browser ──separate cookie──▶ /admin ──▶ admin services ──▶ DB
   │
   └── trusted only after admin session + CSRF + role check
```

Rules that follow from this:

1. **The client is never authoritative.** It may name an action or an item; it
   may not state a reward, price, score, level, completion or entitlement.
2. **A domain service is the only verifier.** A gamification endpoint never
   decides that a lesson was completed; it reads the row the learning service
   wrote.
3. **The runner is not a user.** A callback is accepted only when it matches a
   stored `workspace_runs` row (`remote_id`, revision, snapshot hash) — the
   existing `lp_grant()` already enforces this (VERIFIED).

---

## 2. Threat model

Each threat: attack, impact, control, residual risk.

### T-01 Reward manipulation (client asks for XP/NEXA)

- **Attack:** POST a crafted body with `amount`, `xp`, `score` or `level`.
- **Impact:** unlimited currency, broken economy.
- **Control:** no endpoint accepts those fields; the reward engine reads
  `reward_rules` and the domain row. Unknown fields are ignored, not merged.
- **Residual:** none for amount; an attacker can still trigger a legitimate
  event if they can perform the underlying action.

### T-02 Duplicate event submission

- **Attack:** replay a claim/callback/completion request.
- **Impact:** double reward.
- **Control:** `UNIQUE(user_id,source,source_key)` on `xp_transactions`,
  `idempotency_key` on events, `UNIQUE(user_id,request_key)` on purchases,
  `UNIQUE(user_id,source_type,source_key)` on claims. The second write returns
  `duplicate` / `already`.
- **Residual:** none at the database level.

### T-03 Fake completion request

- **Attack:** call `lp_claim`/lesson-complete with a fabricated run or quiz.
- **Impact:** XP for work not done.
- **Control:** the existing verifiers re-read the stored run, compare
  `assessment_key`, `assessment_version`, revision, snapshot hash and every
  check; the lesson path compares the stored quiz hash with the published quiz.
  Gamification does not add a second, weaker path.
- **Residual:** a compromised runner could sign a false pass; that is an
  infrastructure compromise, not an API one (see T-12).

### T-04 Competition score manipulation

- **Attack:** submit a score, edit a submission after evaluation, re-submit a
  better attempt.
- **Impact:** unfair ranking and rewards.
- **Control:** submissions carry no score; evaluation is server-side; a
  submission row moves `draft → submitted` once; `competition_scores` is
  written only by the evaluator; `UNIQUE(competition,user,attempt_no)` prevents
  silent replacement; the audit log records every evaluation.
- **Residual:** a malicious evaluator/admin (T-10).

### T-05 Unauthorised purchase

- **Attack:** buy an item without funds, with a negative price, or on behalf of
  another user.
- **Impact:** free cosmetics, negative balance.
- **Control:** price read from `avatar_items`; `user_id` from the session;
  conditional debit `WHERE balance >= amount`; `UNIQUE(user_id,item_id)`
  prevents owning twice; the purchase, inventory and ledger rows commit
  together.
- **Residual:** none for price/ownership.

### T-06 NEXA balance manipulation

- **Attack:** edit the balance directly through an endpoint; exploit a race to
  spend twice.
- **Impact:** inflated currency.
- **Control:** no endpoint writes `nexa_accounts` except `nexa_credit()` /
  `nexa_debit()`; both write the ledger in the same transaction; the balance is
  a projection and a reconciliation query must return zero mismatches; the
  user lock serialises concurrent spends.
- **Residual:** direct database access (T-13).

### T-07 Inventory manipulation

- **Attack:** equip an unowned item; add an item to inventory via a crafted
  request.
- **Impact:** free cosmetics, broken ownership.
- **Control:** equip checks `user_inventory`; inventory rows are written only
  by purchase/reward/grant services; `UNIQUE(user_id,item_id)`.
- **Residual:** none via HTTP.

### T-08 Reward-claim abuse

- **Attack:** claim a locked achievement/quest/season reward; claim twice;
  claim a premium reward without entitlement.
- **Impact:** unearned rewards.
- **Control:** the claim re-evaluates the condition from stored rows under the
  user lock; the reward comes from the definition; the unique claim key is the
  final guard; premium is resolved live from entitlements at claim time.
- **Residual:** a condition that is itself gameable (e.g. community spam) —
  mitigated by caps (T-09).

### T-09 Farming / collusion

- **Attack:** post low-value content, run trivial code, answer one's own
  questions, trade likes.
- **Impact:** economy inflation, meaningless leaderboards.
- **Control:** per-event daily caps in `reward_rules`; minimum body length;
  "reply to another member" rule (already in the achievement metrics);
  community rewards behind a feature flag; league scores capped per source;
  admin visibility of top earners and event volume.
- **Residual:** determined collusion. **REQUIRES APPROVAL** for caps and
  detection policy.

### T-10 Privilege escalation / admin abuse

- **Attack:** reach `/admin/gamification/*` with a student session; use an
  admin account to credit NEXA to oneself.
- **Impact:** full economy compromise.
- **Control:** the admin panel has its own cookie, session table, CSRF secret,
  login throttle and audit log (VERIFIED `src/admin_auth.php`). Student
  `role='admin'` is a separate legacy surface; gamification admin lives only in
  the `/admin` panel. Manual adjustments require a reason, write both audit
  logs, and are visible in the admin audit list. No self-service adjustment.
- **Residual:** the owner account is a single point of trust. **REQUIRES
  APPROVAL** whether a second admin role is introduced; today
  `admin_accounts.role` allows only `owner` (VERIFIED).

### T-11 Subscription / entitlement abuse

- **Attack:** claim premium season rewards with an expired or forged Pro;
  keep premium after expiry.
- **Impact:** free premium track.
- **Control:** premium is computed by `entitlement_effective_plan()` from the
  `subscriptions` table and temporary grants — the same function every other
  feature uses. No gamification table stores an independent entitlement. A
  claimed reward is recorded permanently; a later expiry blocks new claims but
  does not revoke the claim (product decision, see D-09).
- **Residual:** clock/timezone mistakes. All comparisons are UTC strings, the
  existing convention.

### T-12 Race conditions

- **Attack:** fire two claims/purchases/closure requests simultaneously.
- **Impact:** double reward, negative balance, double closure.
- **Control:** user row lock (`SELECT … FOR UPDATE` on MySQL,
  `UPDATE users SET id=id` on SQLite — the existing pattern), conditional
  debit, unique keys, closure guarded by `state`/`closed_at`, single
  transaction per operation.
- **Residual:** none for the listed operations. Deadlock risk is controlled by
  one documented lock order: **user → account → event → ledger**.

### T-13 Database / infrastructure compromise

- **Attack:** direct DB or filesystem access; stolen backup.
- **Impact:** everything.
- **Control:** `storage/` is outside the document root and git-ignored
  (VERIFIED); secrets live in the environment, not the repo; backups are
  access-controlled on the server. This is outside the application threat
  model and must be handled operationally.
- **Residual:** accepted, documented.

### T-14 XSS / injection

- **Attack:** inject script through a title, label, bio or admin-entered item
  name.
- **Impact:** session theft, defacement.
- **Control:** all SQL through `q()` with bound parameters; all HTML through
  `h()`; JSON with `JSON_UNESCAPED_UNICODE` (no HTML context); CSP is already
  strict (`script-src 'self'` + nonce) (VERIFIED `public/index.php`). New
  gamification text is admin-entered, so it is escaped on output like any
  other.
- **Residual:** none expected; a new view that forgets `h()` is a code-review
  item.

### T-15 CSRF

- **Attack:** make a logged-in learner purchase/claim/equip from another site.
- **Impact:** unwanted state change.
- **Control:** every POST validates `csrf()`; `SameSite=Lax` cookies; no
  state-changing GET; `form-action 'self'`.
- **Residual:** none.

### T-16 Denial of service / enumeration

- **Attack:** hammer claim/purchase endpoints; probe ids.
- **Impact:** load, information leak.
- **Control:** per-session rate limits; ownership-scoped queries return 404 for
  foreign ids; no endpoint returns another user's balance or inventory;
  leaderboards expose only display name, level and score.
- **Residual:** volumetric DoS is an infrastructure concern.

### T-17 Ledger tampering through the application

- **Attack:** use an admin "edit" feature to rewrite history.
- **Impact:** unauditable economy.
- **Control:** there is no edit. Corrections are compensating rows with
  `reversal_of`; the audit log records actor, reason and time. The admin UI
  offers "reverse", never "change amount".
- **Residual:** direct SQL (T-13).

---

## 3. Controls mapped to the existing architecture

| Control | Where it already exists | What gamification adds |
| --- | --- | --- |
| Server-side verification | `lp_grant`, `exam_*`, `darycheh_engine` | reuse, no second path |
| Parameterised SQL | `q()` | new queries use it |
| Output escaping | `h()` | new views use it |
| CSRF | `csrf()`/`validate_csrf()` | every new POST |
| Session | PHP session + admin session | unchanged |
| Rate limiting | OTP, admin login, achievement claim | per-endpoint counters |
| Audit | `admin_audit_log` | `gamification_audit_logs` |
| Ownership | every query names `user_id` | unchanged rule |
| Entitlements | `entitlements.php` | read-only use |
| Immutable ledger | `xp_transactions` (append-only by convention) | explicit `reversal_of`, no updates |
| CSP/headers | `public/index.php` | no change needed |

---

## 4. Administrative model

- **Who:** the owner account in `admin_accounts` (only role that exists).
- **What they may do:** edit rules, definitions, items, seasons, leagues;
  credit/debit NEXA with a reason; reverse a transaction; close a period.
- **What they may not do:** edit or delete a ledger row; change a claimed
  reward's amount; grant themselves an item without an inventory row; bypass
  the audit log.
- **Every write** produces:
  1. a `gamification_audit_logs` row (`actor_type='admin'`, action, subject,
     detail);
  2. an `admin_audit_log` row for the panel action (existing mechanism);
  3. for money-like changes, a ledger row with `created_by_admin_id`.
- **Separation:** a support/admin user cannot silently adjust balances because
  the route requires the admin session; the student `role='admin'` surface is
  not given these routes.
- **Four-eyes:** **REQUIRES APPROVAL** whether large adjustments need a second
  approval. Not assumed.

---

## 5. Entitlement model for Season Pass premium

The only correct source is the existing subscription system.

```
premium_active(user) =
    entitlement_effective_plan(user) === 'pro'          -- active subscription or grant
 OR season_progress.premium_source === 'purchase'
    AND season_progress.premium_until > now
```

- No new subscription table, no new plan, no copied expiry.
- A seasonal purchase is recorded as a **season entitlement** (a row in
  `season_progress` with `premium_source='purchase'` and `premium_until`), not
  as a fake `subscriptions` row, so `plan_for()` is not polluted and the
  workspace does not accidentally gain Pro capabilities.
- **REQUIRES APPROVAL:** whether a seasonal purchase should also grant Pro
  workspace features. The brief says Premium track access, not Pro features;
  the design assumes **no**.
- Claim records `entitlement_source` at claim time. Expiry later does not
  revoke the claim (D-09).

---

## 6. Economy safety invariants (must hold after every transaction)

1. `nexa_accounts.balance >= 0`.
2. `balance = SUM(credit) - SUM(debit)` per user.
3. Every `nexa_transactions` row has exactly one cause (event, purchase,
   admin adjustment, reversal).
4. Every `xp_transactions` row has a positive amount and a unique
   `(user, source, source_key)`.
5. Every `reward_claims` row has a matching ledger row for its non-zero
   rewards.
6. No `UPDATE` or `DELETE` on either ledger table, ever.
7. A period closes once: `closed_at` is set once and never changed.
8. A season reward is claimable at most once per user.

These become automated tests in T17 (integration and production QA).

---

## 7. Logging and monitoring

- **Application log:** `error_log`, as today. No new log file.
- **Audit:** `gamification_audit_logs` for every engine decision; the admin
  audit log for every panel action.
- **Signals worth watching** (read-only admin page, PROPOSED):
  - events per hour by type (a spike is farming or a bug);
  - `failed` events;
  - balance reconciliation mismatches (must be zero);
  - claims refused by reason;
  - top NEXA earners and spenders per day;
  - purchases with repeated `request_key` collisions (client retry storm).
- **Alerting:** none exists today (VERIFIED). **REQUIRES APPROVAL** whether to
  add a daily digest or rely on the admin page.

---

## 8. Security acceptance criteria for later tasks

A gamification task is not complete unless:

- every new POST validates CSRF and ownership;
- no endpoint accepts an amount, price, score or entitlement from the body;
- every one-time fact has a database unique key;
- every money-like write is inside one transaction with its ledger row;
- the reconciliation query returns zero rows on a production copy;
- the admin surface is unreachable with a student session;
- a replayed request is proven harmless by an automated test;
- the audit log records the decision, not just the success.
