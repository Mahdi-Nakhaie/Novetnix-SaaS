# Gamification — API Design

Task 01 deliverable. **Design only.** No endpoint in this document exists
except the ones explicitly marked VERIFIED.

Labels: **VERIFIED** · **PROPOSED** · **UNKNOWN** · **REQUIRES APPROVAL**.

---

## 1. Conventions

### 1.1 Transport

- Same origin only. The panel is server-rendered; JSON endpoints exist for
  interactive controls, exactly like the existing `POST /achievements/claim`
  (VERIFIED).
- Reads are `GET`; every state change is `POST`. A `GET` never writes a row.
- `POST` requires the session cookie **and** the CSRF token
  (`csrf()` / `validate_csrf()`, VERIFIED `src/auth.php:4-34`). The token is
  sent as the `csrf` form field or the `X-CSRF-Token` header; the server
  accepts the same value either way.
- `Content-Type: application/json; charset=utf-8` for JSON responses;
  `Cache-Control: no-store` on every authenticated response.
- No CORS headers. No API keys for learners. The admin API uses the separate
  admin cookie and `admin_csrf_token()`.

### 1.2 Authentication and authorisation

| Surface | Guard |
| --- | --- |
| Learner endpoints | `require_user()`. An indefinitely blocked account is treated as signed out by `user()`; a dated moderation suspension keeps the session, and the existing write gates refuse new content while it is active. |
| Ownership | Every id is resolved with `WHERE user_id = <session user>`; a foreign id returns 404, never 403 (do not confirm existence). |
| Admin endpoints | `admin_require()` + `admin_csrf_valid()`; the student session is irrelevant. |
| Internal/CLI | Only `tools/` scripts run by the operator; no HTTP route. |

### 1.3 Response envelope

Existing claim endpoint returns a flat object:
`{"ok":true,"claimed":true,"xp":30,"total":430,…}` (VERIFIED).
New endpoints use one envelope so the panel has one parser:

```json
{"ok": true, "data": { … }}
```

The existing claim endpoint keeps its current flat shape (`ok` plus top-level
fields) for compatibility; Task 02 does not change it. New callers read `data`;
old callers keep reading the top level. On failure both use:

```json
{"ok": false, "error": {"code": "insufficient_nexa", "message": "موجودی نکسا کافی نیست."}}
```

A later wrapper can add `data` to the claim response without breaking callers
because the top-level `ok` remains.

### 1.4 Status codes

| Code | When |
| --- | --- |
| 200 | Read or successful idempotent repeat. |
| 201 | A purchase or registration created a new row. |
| 400 | Malformed body (not JSON / missing field). |
| 401 | No session. |
| 403 | Authenticated but not allowed (admin surface, disabled feature). |
| 404 | Target does not exist **or is not owned by the caller**. |
| 409 | Business conflict that is not a duplicate (e.g. item already owned). |
| 422 | Validation failed (unknown key, condition not met, insufficient funds). |
| 429 | Rate limit. Includes `Retry-After`. |
| 500 | Unexpected failure. The message is generic; the detail goes to the log. |

### 1.5 Validation rules that apply everywhere

- The client never sends an amount, a price, a score, a level, a completion
  flag or an entitlement. The server reads those from the database.
- Keys are slugs: `^[a-z0-9]+(-[a-z0-9]+)*$`, max 64.
- `request_key` (when used): `^[A-Za-z0-9_-]{16,64}$`.
- Pagination: `page` (int ≥ 1, capped), `per_page` (int, max 50), never
  interpolated into SQL as a bound parameter in the `LIMIT` position (the
  existing code builds it as an integer; the same rule applies).
- All output is escaped with `h()` in views; JSON is encoded with
  `JSON_UNESCAPED_UNICODE`.

### 1.6 Rate limits

| Endpoint class | Limit | Scope |
| --- | --- | --- |
| Claims (achievement/quest/season) | 12 / minute | session (existing achievement limit) |
| Shop purchase | 10 / minute | session + user |
| Avatar equip | 30 / minute | session |
| Competition submit | 5 / minute | user |
| Reads | 120 / minute | session |

Limits are enforced with a small counter table or the session, like the
existing `$_SESSION['achievement_rate']` (VERIFIED). A per-IP counter is not
used for authenticated actions because the account is the identity.

---

## 2. Profile

### `GET /gamification/profile` — PROPOSED

- **Auth:** learner. **Authz:** own profile only.
- **Request:** none.
- **Response:**

```json
{"ok":true,"data":{
  "xp":430,"level":3,"level_progress":42,"next_level_xp":1200,
  "nexa":275,"achievements":5,"achievements_total":20,
  "streak_current":4,"streak_best":11,
  "avatar":{"character":"nova","equipped":{"hair":12,"outfit":7}}
}}
```

- **Validation:** none.
- **Errors:** 401.
- **Idempotency:** read.

### `GET /gamification/xp` — PROPOSED

- **Request:** `?page=1&per_page=20`.
- **Response:** `{items:[{id,source,label,amount,created_at}], total, page, pages}`.
- **Rule:** the total is `SUM(amount)`; the page is ordered
  `created_at DESC, id DESC`.
- **Errors:** 401.

### `GET /gamification/nexa` — PROPOSED

- **Response:** `{balance, lifetime_earned, lifetime_spent, items:[…]}`.
- **Rule:** `balance` must equal the ledger sum; a mismatch is logged, never
  silently corrected in the response.

---

## 3. Achievements

### `POST /achievements/claim` — VERIFIED

Current behaviour: body `key=<slug>`, CSRF, re-evaluates the condition from
stored rows under the user lock, reads the reward from `ACHIEVEMENTS`, writes
`user_achievements` + ledger in one transaction. Returns
`{ok, claimed, already, xp, total, level, level_up, …}`. Second call returns
`already=true`. Throttled 12/min.

Task 02 keeps the path and response shape; it only moves the definition source
from the PHP constant to `achievement_definitions` (same keys, same values).

### `GET /gamification/achievements` — PROPOSED

- **Response:** `{items:[{key,title,description,criteria,icon,category,rarity,
  status,value,goal,percent,xp_reward,nexa_reward,claimed_at}], counts:{…}}`.
- **Status:** `locked | in_progress | claimable | claimed` — the same four
  states the current page uses.
- **Rule:** the server computes status; the client filters only.

---

## 4. NEXA

NEXA has no direct write endpoint. It is credited by the reward engine and
debited by the shop. A learner cannot "add NEXA" from any route.

### `GET /gamification/nexa/transactions` — PROPOSED

- **Request:** `?page=1&per_page=20&direction=credit|debit`.
- **Response:** `{items:[{id,direction,amount,balance_after,reason,reference,
  created_at}], total, page, pages}`.
- **Errors:** 401.

### Admin only

`POST /admin/gamification/nexa/adjust` — PROPOSED, admin session + admin CSRF.
Body `{user_id, direction, amount, reason, request_key}`. Requires a reason of
at least 8 characters; writes one ledger row and one audit row; never edits an
existing row. Rate-limited and available only to the owner role (the only role
that exists today, VERIFIED).

---

## 5. Avatar

### `GET /gamification/avatar` — PROPOSED

- **Response:** characters, owned items grouped by slot, equipped map,
  locked items with their price.
- **Rule:** locked items are listed but never equippable.

### `POST /gamification/avatar/equip` — PROPOSED

- **Body:** `{item_id, slot}` (or `{character_id}` for the base character).
- **Validation:** item exists and is active; `item.slot === slot`; item is in
  `user_inventory`; item belongs to the equipped character or is shared;
  character exists and is owned.
- **Response:** the new equipped map.
- **Errors:** 404 (not owned — do not reveal), 409 (wrong slot), 422.
- **Idempotency:** equipping the same item twice is a no-op success.
- **Rate limit:** 30/min.

### `POST /gamification/avatar/unequip` — PROPOSED

- **Body:** `{slot}`. Removing an empty slot is a no-op success.

---

## 6. Shop

### `GET /gamification/shop` — PROPOSED

- **Request:** `?slot=&rarity=&page=1`.
- **Response:** items with `price_nexa`, `owned`, `available_from`,
  `available_until`, `permanent`, and the learner's balance.
- **Rule:** an item outside its availability window is returned with
  `available:false` and cannot be purchased; it is not hidden, so a rotating
  item's return is understandable.

### `POST /gamification/shop/purchase` — PROPOSED

- **Body:** `{item_id, request_key}`.
- **Server steps (one transaction):**
  1. Load the item and its price from `avatar_items`.
  2. Reject if inactive, outside its window, already owned, or the learner
     lacks funds.
  3. `nexa_debit()` conditional update.
  4. Insert `shop_purchases` (unique `user_id,request_key`) and
     `user_inventory` (unique `user_id,item_id`).
  5. Insert the ledger row with `reference_type='shop_purchase'`.
  6. Emit `shop.purchase` for audit.
- **Response 201:** `{ok, purchase_id, balance, item}`.
- **Idempotency:** the same `request_key` returns the stored purchase with 200,
  not a second debit. A different key for an owned item returns 409.
- **Errors:** 409 owned, 422 insufficient funds / unavailable, 429.
- **Security:** price is never read from the body. A manipulated request can
  only name a different item, and that item's real price is charged.

### `GET /gamification/inventory` — PROPOSED

- **Response:** owned items with `acquired_at`, `source`, `equipped`.

---

## 7. Quests

### `GET /gamification/quests` — PROPOSED

- **Response:** active and recent quests with `progress`, `goal`, `status`
  (`locked|in_progress|claimable|claimed|expired`), rewards.
- **Rule:** progress is read from `quest_progress`, which is updated by the
  event engine — never by this endpoint.

### `POST /gamification/quests/claim` — PROPOSED

- **Body:** `{quest_key, request_key?}`.
- **Server:** loads the definition, checks `completed_at IS NOT NULL` and
  `claimed_at IS NULL` under the user lock, writes `reward_claims` (unique
  `user_id,source_type,source_key`) and the ledger, sets `claimed_at`.
- **Response:** `{ok, claimed, xp, nexa, total_xp, balance}`.
- **Errors:** 422 not complete, 409 already claimed (or 200 with
  `already:true`, matching the achievement endpoint — **REQUIRES APPROVAL**
  which shape to standardise on).
- **Idempotency:** unique claim key; a replay returns `already`.

---

## 8. Competitions

### `GET /gamification/competitions` — PROPOSED

- **Response:** list with status, window, registration state, participant
  count, and the caller's submission state.

### `POST /gamification/competitions/register` — PROPOSED

- **Body:** `{competition_key, request_key?}`.
- **Validation:** status `registration`; now within the registration window;
  capacity not reached; not already registered.
- **Response 201:** registration row.
- **Idempotency:** PK `(competition_id,user_id)`; a repeat returns 200.
- **Errors:** 409 closed/full/already, 422.

### `POST /gamification/competitions/submit` — PROPOSED

- **Body:** `{competition_key, payload}` where `payload` is the competition's
  own shape (e.g. a workspace run id, or answers).
- **Validation:** registered; status `running`; one active submission per
  attempt number; payload validated against `rules_json`.
- **Rule:** the client never sends a score. Evaluation is a separate server
  step (existing assessment engine or admin rubric) that writes
  `competition_submissions.score` and `competition_scores`.
- **Response 201:** `{submission_id, state:'submitted'}`.
- **Errors:** 409 not registered / closed, 422 invalid payload.

### `GET /gamification/competitions/{key}/standings` — PROPOSED

- **Response:** ranked list from `competition_scores` only. A submission that
  has not been evaluated does not appear with a score.

---

## 9. Leagues

### `GET /gamification/leagues/current` — PROPOSED

- **Response:** current period, the caller's tier, score, rank, the tier table
  and the movement rules (promotion/demotion slots), plus the previous period's
  result.
- **Rule:** read-only. If the period has ended and not been closed, the response
  says `state:'awaiting_closure'`; it does **not** close it.

### `POST /gamification/leagues/refresh` — PROPOSED

- **Auth:** admin, or a CLI script with the same function.
- **Purpose:** run the idempotent closure for any period whose `ends_at` has
  passed. Body: `{period_key?}`.
- **Response:** `{closed:[…], skipped:[…]}`.
- **Idempotency:** `league_periods.state` + `closed_at`; a second call closes
  nothing.
- **Why not lazy-on-read:** the brief separates reads from writes. A `GET` must
  not mutate a period. The CLI (`tools/gamification_close_periods.php`) is the
  primary path; this endpoint is the fallback when no scheduler exists.

### `GET /gamification/leagues/history` — PROPOSED

- **Response:** closed periods with final rank, tier and outcome.

---

## 10. Season Pass

### `GET /gamification/season` — PROPOSED

- **Response:** active season, days remaining, the caller's points, premium
  state (`none|pro|purchase`), both tracks with per-level
  `claimable|claimed|locked`, and the claim rules.
- **Rule:** premium state is resolved live from `subscriptions` +
  `entitlements` + `season_progress.premium_source`; the endpoint never invents
  an entitlement.

### `POST /gamification/season/claim` — PROPOSED

- **Body:** `{season_key, reward_id, request_key?}`.
- **Validation:** season active; reward belongs to the season; level reached;
  for a premium reward, premium is active **at claim time**; not already
  claimed.
- **Server:** unique `reward_claims (user, 'season', season:reward)`; writes
  ledger + audit; records `entitlement_source` in `context_json`.
- **Response:** `{ok, claimed, xp, nexa, item_id}`.
- **Errors:** 422 level not reached / premium required, 409 already claimed.
- **Rule:** a later subscription expiry does **not** delete a claim. It only
  blocks future premium claims.

---

## 11. Notifications

Existing (VERIFIED): the feed is rendered server-side by
`gamification_header_controls()`; `POST /notifications/read` and
`POST /notifications/read-all` mark rows read against the viewer's own data.

PROPOSED additions:

### `GET /notifications/feed` — PROPOSED

- **Response:** the same items the panel renders, as JSON, for a future client.
- **Rule:** an achievement is read by claiming it; the endpoint refuses to mark
  one read (current behaviour).

### New feed sources — PROPOSED

| Kind | Source | Read state |
| --- | --- | --- |
| `level` | level-up event | none (informational) |
| `quest` | quest completed | none |
| `season` | season reward claimable | none |
| `league` | period result | none |
| `competition` | score published | none |

These are derived from tables, not stored as notification rows, matching the
current feed's design (VERIFIED `src/notifications.php`).

---

## 12. Admin API

All under `/admin/gamification/*`, admin session + admin CSRF, owner role.

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/admin/gamification` | overview: totals, top earners, recent events |
| GET | `/admin/gamification/rules` | reward rules |
| POST | `/admin/gamification/rules/save` | create/update a rule |
| GET | `/admin/gamification/achievements` | definitions |
| POST | `/admin/gamification/achievements/save` | create/update/disable |
| GET | `/admin/gamification/shop` | items |
| POST | `/admin/gamification/shop/save` | create/update item |
| POST | `/admin/gamification/nexa/adjust` | manual credit/debit with reason |
| POST | `/admin/gamification/nexa/reverse` | compensating reversal |
| GET | `/admin/gamification/leagues` | periods and results |
| POST | `/admin/gamification/leagues/close` | close a period |
| GET | `/admin/gamification/seasons` | seasons and ladder |
| POST | `/admin/gamification/seasons/save` | create/edit season |
| GET | `/admin/gamification/audit` | audit log with filters |

Every admin write appends to `gamification_audit_logs` and, where money-like
data changes, to `admin_audit_log` as well.

---

## 13. Compatibility with existing routes

| Existing | Fate |
| --- | --- |
| `POST /achievements/claim` | Kept. Same request and response. |
| `dashboard/gamification` | Kept. |
| `dashboard/gamification/progress` | Kept. |
| `POST /notifications/read`, `/read-all` | Kept. |
| `POST /challenges/start` | Kept as the bookmark action; it is **not** a gamification write. |

New routes are added to the `$allowed` list in `src/router.php` and to the
panel navigation only when their page exists. A route is never advertised
before it works (the existing admin registry uses the same rule: `enabled`
false means the dispatcher answers 404).
