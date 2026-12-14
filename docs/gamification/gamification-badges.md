# Badges & Medals — backend

Task 04-A. Status of each statement is labelled **VERIFIED**, **PROPOSED**,
**IMPLEMENTED**, **REQUIRES APPROVAL** or **BLOCKED**, the same vocabulary the
task 01 blueprint uses.

Repository state audited: branch `dev`, after task 03.5 (`7066a9b`).

---

## 1. Phase 0 audit

### 1.1 What the previous tasks already provide — VERIFIED

| Infrastructure | Where | What this task reuses |
| --- | --- | --- |
| Event catalogue (19 types, 9 sources) | `GAMIFICATION_EVENT_TYPES`, `src/gamification_events.php:35` | The only source of facts a badge may be earned from |
| Event recording, idempotency | `gamification_event_record()` | Two unique keys make a replayed fact one row |
| Processing lifecycle | `gamification_event_process()` | Claim, transaction, terminal status, backoff, stale recovery |
| Handler registry | `gamification_handler_register()` | Where a badge evaluator attaches |
| Audit trail | `gamification_audit_logs` | Durable record of each award and each refusal |
| XP ledger and levels | `src/xp.php`, `src/levels.php` | Read-only: a badge award never writes XP |
| Central logger and correlation | `src/logger.php`, task 03.5 | `event_id` + `correlation_id` on every badge line |
| Migration pipeline | `database/migrations/NNN_*.{sqlite,mysql}.sql`, applied by `db()` | Migration 039 in the same pattern |
| Operator CLI | `tools/gamification_events.php`, `tools/logs.php` | Style and `diagnose` integration |
| Test runner | `tools/tests/run.sh`, throwaway SQLite per suite | New `badges` suite |
| Staging environment | `http://62.60.191.247:8080`, task 03.5 | Where the API is verified |

### 1.2 What exists for badges today — VERIFIED

**Nothing.** There is no badge table, route, handler, definition or service.
`const BADGES` in `src/data.php:270` is six lines of demo copy that no file
references; the task 01 blueprint explicitly says it "must not be treated as a
badge system". `user_achievements` is a different concept: 20 code-defined
achievements that a learner **claims** after the server confirms the condition.

### 1.3 What is missing — the scope of this task

1. A definition store: a badge has a stable key, copy, a kind, a category, a
   condition and a rules version.
2. An award store: which learner earned which badge, when, and from which event.
3. An evaluator: decide from a verified event whether the condition is met.
4. An idempotent writer: a repeated event or two concurrent ones must produce
   one row.
5. A read API: earned, locked, progress and counts for the signed-in learner.
6. Operator tooling to define and enable badges without a deploy.
7. Documentation and tests.

### 1.4 Dependencies

* The event engine must be able to run **two consumers** on the same event
  (XP and badges). Today it cannot — see §1.6.
* A badge condition may only count facts the engine already recorded; no badge
  may read a client-supplied number.

### 1.5 Decisions that are not in the documents — REQUIRES APPROVAL

| # | Decision | Status here |
| --- | --- | --- |
| B-01 | **The badge catalogue itself**: which badges exist, their titles, descriptions, icons and conditions. The task 01 documents contain no approved list. | No definition ships. The mechanism is built; the catalogue is an operator action once approved. |
| B-02 | **Badge vs medal taxonomy**: whether a medal is a tier of a badge, a separate object, or an award of a season/competition. | One table with a `kind` column (`badge` \| `medal`). Both behave identically. The distinction is copy, not logic, until a decision exists. |
| B-03 | **Rewards**: may earning a badge also pay XP or NEXA? | **No.** No reward column, no ledger write, no NEXA. The task forbids it unless a document approves it, and no document does. |
| B-04 | **Revocation** (open decision D-09): may an earned badge be taken away? | **Not implemented.** An award is permanent; the default in the blueprint is permanent claims, and revocation needs an approved policy. |
| B-05 | **Admin surface**: a page to manage badges, or an operator CLI? | CLI only (`tools/gamification_badges.php`). A page is frontend work, which this task forbids. |
| B-06 | **Visibility of locked badges**: may a learner see badges they have not earned? | Yes, for their own account only. The existing achievements page already shows locked entries, so this is the established pattern; the alternative would make the feature unexplainable. |

### 1.6 A concrete defect this task depends on fixing — VERIFIED

`gamification_handler_register()` stores **one** callable per event type:

```php
$GLOBALS['gamification_event_handlers'][$eventType]=$handler;   // line 40
```

Task 03 registered `xp_event_handler` for nine event types. If the badge
evaluator registers for `learning.lesson_completed`, it **silently replaces**
the XP handler and XP stops being awarded — no error, no log, just a silent
behaviour change. That is a demonstrated defect, not a preference, so the
registry is widened to a list of handlers and the engine runs them in order
inside the existing transaction. The lifecycle, the claim, the backoff and the
recovery are untouched; see `gamification-event-engine.md` §"Multiple
consumers".

### 1.7 Contradictions found between documents and code

1. `gamification-database-design.md` §2.7 defines `achievement_definitions` —
   **achievements**, not badges. Reading it as a badge design would be a
   mistake; it is claim-based and the claim re-evaluates a metric.
2. The same document lists `reward_type CHECK('xp','nexa','item','badge',
   'discount')` in the shop section, which treats a **badge as a reward**. This
   task treats a badge as an **earned artifact**. Both can exist, but they are
   different tables and must not be merged.
3. The blueprint's `BADGES` constant is demo copy; it is not seeded and not
   referenced. It stays untouched.

---

## 2. Architecture — IMPLEMENTED

```
verified event ──▶ engine ──▶ handler chain (same transaction)
                              ├─ xp_event_handler      (pays XP, task 03)
                              └─ badge_event_handler   (records badges)
                                     │
                                     ├─ active definitions whose criteria
                                     │  name this event type
                                     ├─ metric = count of processed events
                                     │  of that type for this learner
                                     └─ threshold reached?
                                          ├─ yes → INSERT user_badges
                                          └─ no  → skip (criteria_not_met)
```

### 2.1 Why evaluation happens on the event, not on a claim

The task requires that a learner cannot obtain a badge by sending a request.
A badge is therefore never claimable: there is no POST endpoint at all. The
only writer is `badge_event_handler()`, which runs inside the engine's
processing transaction on a fact the engine already verified.

### 2.2 Why the metric is a count of events

A condition needs a number the server already stores. `gamification_events`
holds one row per verified fact with `user_id`, `event_type` and `status`, so
"complete 10 lessons" is a count, not a new counter table. This satisfies the
rule against storing a computable value in several places: there is no
`badge_progress` table to drift out of sync.

A verified fact counts once the engine accepted it, whether a consumer acted on
it or skipped it: a lesson completed while XP is disabled is still a completed
lesson, and its event ends `skipped`. The metric counts `processed` and
`skipped` rows plus the event being processed right now (the claim is
exclusive, so `id = <this event>` names exactly it). A failed event counts only
after a retry succeeds.

### 2.3 Rule versioning

A definition carries `rules_version`. An award stores the version it was
granted under, so a later edit to a condition never rewrites history.

---

## 3. Data model — IMPLEMENTED

### 3.1 `badge_definitions`

| Column | Type | Meaning |
| --- | --- | --- |
| `badge_key` | TEXT PK | stable slug, `^[a-z0-9]+(-[a-z0-9]+)*$`, ≤ 64. Named `badge_key` because `key` is a reserved word in MySQL. |
| `title` | TEXT | display name (≤ 120) |
| `description` | TEXT | one sentence (≤ 500) |
| `kind` | TEXT | `badge` \| `medal` |
| `category` | TEXT | free slug for grouping (≤ 32), default `general` |
| `criteria_json` | TEXT | `{"event_type":…,"metric":"count","threshold":N}` |
| `rules_version` | INT ≥ 1 | bumped when the condition changes |
| `active` | INT 0/1 | inactive definitions are not evaluated and not served |
| `sort_order` | INT | display order |
| `created_at`, `updated_at` | TEXT | |

Indexes: `(active, sort_order)`.

### 3.2 `user_badges`

| Column | Type | Meaning |
| --- | --- | --- |
| `user_id` | INT | FK `users(id)` ON DELETE CASCADE |
| `badge_key` | TEXT | FK `badge_definitions(key)` |
| `awarded_at` | TEXT | server time |
| `event_id` | INT NULL | FK `gamification_events(id)` — the fact that earned it |
| `rule_version` | INT | the definition version in force |
| `awarded_by` | TEXT | `system` \| `admin` |

**PK `(user_id, badge_key)`** is the duplicate guard: a replayed event, a retry
or two concurrent processes cannot produce a second row.

Indexes: `(badge_key, awarded_at)` for per-badge statistics,
`(user_id, awarded_at)` for the learner's history.

### 3.3 What is deliberately absent

* No `xp_reward` / `nexa_reward` column (B-03).
* No `badge_progress` table (computable, §2.2).
* No seed rows: a definition is an operator decision (B-01).

---

## 4. Award rules — IMPLEMENTED

For each active definition whose `criteria.event_type` equals the event's type:

1. Validate the definition once when it is created; an invalid definition can
   never be stored, so the handler does not re-validate.
2. Compute `current` = count of this learner's events of that type with
   `status IN ('processing','processed')`.
3. If `current >= threshold`, insert the award with `INSERT OR IGNORE`
   (`INSERT IGNORE` on MySQL).
4. `rowCount() === 1` means this call awarded it: log `info`, write an audit row
   (`subject_type='badge'`, `action='accepted'`).
5. `rowCount() === 0` means it was already earned: log `debug`, write an audit
   row with `outcome='duplicate'`. This is not an error and does not fail the
   event.
6. If no definition targets the event type, the handler returns
   `['skip' => 'no_badge_rule']`; if definitions exist but none is met,
   `['skip' => 'criteria_not_met']`.

A thrown exception inside the handler rolls the whole processing transaction
back and is recorded by the engine exactly like any other handler failure.

---

## 5. API contract — IMPLEMENTED

Two read-only endpoints, both for the signed-in learner. There is **no** write
endpoint; that is the security property, not an omission.

### 5.1 `GET /gamification/badges`

Query parameters (all optional):

| Name | Values | Default |
| --- | --- | --- |
| `status` | `all` \| `earned` \| `locked` | `all` |
| `kind` | `badge` \| `medal` | all |
| `key` | one definition slug | all |
| `page` | integer ≥ 1 | 1 |
| `per_page` | 1…50 | 20 |

Response `200`:

```json
{
  "ok": true,
  "data": {
    "items": [
      {
        "key": "first-lesson",
        "title": "اولین قدم",
        "description": "اولین درس را کامل کن.",
        "kind": "badge",
        "category": "learning",
        "rules_version": 1,
        "earned": true,
        "awarded_at": "2026-12-14 09:12:44",
        "progress": {"current": 1, "target": 1, "percent": 100}
      },
      {
        "key": "ten-lessons",
        "title": "ده درس",
        "description": "ده درس را کامل کن.",
        "kind": "badge",
        "category": "learning",
        "rules_version": 1,
        "earned": false,
        "awarded_at": null,
        "progress": {"current": 3, "target": 10, "percent": 30}
      }
    ],
    "counts": {"total": 2, "earned": 1, "locked": 1},
    "page": 1,
    "pages": 1,
    "per_page": 20
  }
}
```

`progress.current` is capped at `target`; `percent` is an integer 0–100.

Errors:

| Code | Body |
| --- | --- |
| 401 | `{"ok":false,"error":{"code":"unauthenticated","message":"ورود لازم است."}}` |
| 422 | `{"ok":false,"error":{"code":"invalid_filter","message":"…"}}` |

### 5.2 `GET /gamification/badges/summary`

```json
{"ok":true,"data":{"total":2,"earned":1,"locked":1,"by_kind":{"badge":2,"medal":0},"latest":{"key":"first-lesson","title":"اولین قدم","awarded_at":"…"}}}
```

`latest` is `null` when nothing has been earned.

### 5.3 Rules that apply to both

* The account is resolved from the session; there is no user parameter.
* `Cache-Control: private, no-store`.
* JSON is encoded with `JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP |
  JSON_HEX_APOS | JSON_HEX_QUOT`, matching the existing XP endpoints.
* Unknown query values are refused with 422 rather than silently ignored.

---

## 6. Security — IMPLEMENTED

| Threat | Control |
| --- | --- |
| Client awards a badge | No endpoint writes `user_badges`; the only writer is the event handler |
| Client forges the user | The id comes from the session; no request field is trusted |
| IDOR | Every query is scoped to the session user; there is no id parameter |
| Replay | PK `(user_id, badge_key)`; a second write is a zero-row insert |
| Race | The engine claim is a conditional UPDATE and runs one transaction; the PK is the final guard |
| Fake completion | Badge conditions read only events the engine verified |
| Failed operation awards | The handler runs inside the processing transaction; a throw rolls it back |
| Reward manipulation | No reward exists to manipulate |
| Log leakage | No session, token, phone or payload is logged |

---

## 7. Observability — IMPLEMENTED

Uses the task 03.5 logger. Every line carries the event's `correlation_id`
(adopted by the engine) and the `event_id`.

| Moment | Module / operation | Level |
| --- | --- | --- |
| definition created / enabled / disabled | `badges` / `define` | info |
| definition refused | `badges` / `define` | warning |
| award granted | `badges` / `award` | info |
| award already present | `badges` / `award` | debug |
| no rule for the event type | `badges` / `evaluate` | debug |
| criteria not met | `badges` / `evaluate` | debug |
| database error | `badges` / `award` | error (via the engine's failure path) |

`tools/gamification_events.php diagnose` gains a badge section: active
definitions, awards per definition, and definitions whose event type has no
handler.

---

## 8. Tests

See §10 for the executed results.

---

## 9. Limitations

1. **No badge catalogue ships.** Until B-01 is approved there is nothing to
   earn; the pipeline is live and idle, exactly like `reward_rules` in task 03.
2. **One metric only: `count` of an event type.** A "streak", "distinct
   courses" or "score above X" condition needs another metric and is not
   invented here.
3. **No revocation** (B-04).
4. **No admin page** (B-05).
5. **No notification** when a badge is earned. The notification feed is a
   separate surface; adding a source there would change what the header bell
   shows, which is user-facing and outside this task.
6. **Definitions added while a request is in flight** are visible from the next
   request, because the handler registration is computed at bootstrap.

## 10. Results

| Check | Status | Evidence |
| --- | --- | --- |
| Definition create, retrieve, update, enable/disable | VERIFIED | `tools/tests/tests-badges.php` §A–D |
| Award when the condition is met | VERIFIED | §E: third lesson awards, row names the event and the rule version |
| No award when the condition is not met | VERIFIED | §E, §H: threshold not reached, higher threshold does not fire early |
| Duplicate prevention | VERIFIED | §G: second write refused, replayed event awards nothing |
| Concurrent identical events | VERIFIED | §I: four processes, exactly one award |
| Different events for one learner | VERIFIED | §H: two definitions on one event type award independently |
| Own data only | VERIFIED | §L: another learner sees none of it |
| No client award | VERIFIED | §M: no POST route, only `badges.php` writes `user_badges` |
| Handler failure | VERIFIED | §K: event fails, nothing committed, failure logged |
| Rollback | VERIFIED | §K: no badge row and no XP row survive |
| Migration on an existing database | VERIFIED | §N: re-applied on a populated database, no change |
| Event engine compatibility | VERIFIED | §J: XP and badges both run on one event |
| API and error responses | VERIFIED | staging: 200 with a session, 401 without, 422 on an invalid filter |
| Logging and correlation | VERIFIED | staging `logs.php trace`: badge and XP lines under one correlation id |

Staging: `http://62.60.191.247:8080`, after defining `staging-first-lesson`
(threshold 1) and emitting one lesson event, `GET /gamification/badges` returns
the earned badge at 100 percent and `GET /gamification/badges/summary` reports
`earned: 1`.

Full regression: 61 suites, 60 passed; the only failure is the pre-existing
`editor-capabilities` plans-page check.

Production is unchanged: no table, route or definition exists there until the
production step is approved.
