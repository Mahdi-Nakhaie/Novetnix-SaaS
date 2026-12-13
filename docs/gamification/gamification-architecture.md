# Gamification — Architecture Blueprint

Task 01 deliverable. Status: **design only**. No feature, table, endpoint or
migration described here has been implemented by this task.

Every statement carries one of four labels:

| Label | Meaning |
| --- | --- |
| **VERIFIED** | Confirmed by reading the current repository (file, table or route named). |
| **PROPOSED** | Recommended design. Not implemented. |
| **UNKNOWN** | Cannot be established from the available evidence. |
| **REQUIRES APPROVAL** | Product decision that is not final. No default is assumed. |

Repository state audited: branch `dev`, commit `147c904`, 2026-12-13.

---

## 1. What exists today

### 1.1 Runtime and layout — VERIFIED

| Concern | Current implementation | Evidence |
| --- | --- | --- |
| Language | Deployment records name PHP 8.2; the code uses PHP 8 syntax (`match`, `str_starts_with`, typed signatures) | `docs/tasks/task-11-gamification.md`, `src/*.php` |
| Framework | None. Native PHP, no Composer, no root `package.json` | repository root |
| Entry point | `public/index.php` → `src/router.php`; `src/app.php` loads the shared layer | `public/index.php`, `src/app.php` |
| Frontend | Server-rendered PHP panel + vanilla JS (`public/assets/panel.js`); one React/TS app only for the workspace editor under `src/workspace-app/` | `src/views.php`, `public/assets/`, `src/workspace-app/` |
| Database | SQLite by default (`DB_DSN` fallback `sqlite:storage/noventix.sqlite`); MySQL supported by parallel schema/migrations | `database/connection.php:340` |
| Data access | `db()` returns the PDO handle; `q($sql,$params)` prepares and executes. All SQL goes through `q()` | `database/connection.php:340,810` |
| Schema | Base schema `database/schema.sqlite.sql` / `schema.mysql.sql`; incremental files `database/migrations/NNN_*.{sqlite,mysql}.sql` | `database/` |
| Migration strategy | `db()` executes the base schema and every migration on **each connection**; files are idempotent (`CREATE TABLE IF NOT EXISTS`, duplicate-column errors tolerated) | `database/connection.php:340-810` |
| Sessions | PHP session, `HttpOnly`, `SameSite=Lax`, `Secure` under HTTPS, 30 min idle / 12 h absolute; remember-me via `auth_tokens` (30 days) | `public/index.php:2-26`, `src/auth.php:267-316` |
| CSRF | `csrf()` / `validate_csrf()` on every state-changing POST | `src/auth.php:4-34` |
| Admin identity | Separate cookie (`noventix_admin`), separate DB-backed session, separate CSRF, login throttle and audit log | `src/admin_auth.php`, `admin_sessions`, `admin_audit_log` |
| Authorization | `require_user()` / `require_admin()` guard surfaces; every resource query names the owner (`WHERE user_id=?`); plan capabilities go through `entitlements.php`. There is no policy/ACL layer | `src/auth.php:57,121`, `src/entitlements.php` |
| Service pattern | No ORM, no repository layer. Each concern is a function module (`src/*.php`) loaded by `app.php`; SQL lives in the module and views live in a separate `*_views.php` | `src/app.php:1-70`, `src/learning_projects.php` |
| Routing | One `if`/regex chain in `src/router.php`; POST handling in `src/app.php` (`handle_auth_post` and the panel POST block) | `src/router.php:25`, `src/app.php` |
| Background jobs | **None in the application.** No queue, worker or scheduler in `src/`; time-based behaviour is computed on read (weekly challenge). The server's crontab is not part of the repository and is **UNKNOWN** | `src/learning_projects.php:8`, repository grep |
| Notification infrastructure | In-app feed only, aggregated from source tables; no email/push channel | `src/notifications.php` |
| Logging | PHP `error_log` (`display_errors=0`); admin actions in `admin_audit_log`; no application log table | `public/index.php:5`, `src/admin_auth.php:368` |
| Deployment | Build a release tarball, copy over SSH to `/var/www/noventix`, back up the previous tree and DB under `/var/backups/noventix`, `php -l`, reload `php8.2-fpm` (clears OPcache), then HTTP smoke checks | `tools/deploy_practice_release.py`, `docs/admin-panel.md:89` |
| Backups | Operator scripts copy the previous tree and the SQLite file before a deploy. The project notes that a raw copy of a live SQLite file is not a safe backup | `tools/deploy_practice_release.py:122-180`, `docs/python-workspace.md:110` |
| Tests | PHP suites via `tools/tests/run.sh` on a throwaway SQLite DB built from schema + migrations; Python `unittest` suites in `tools/` | `tools/tests/run.sh`, `tools/test_gamification.py` |
| Static assets | Versioned query string; nginx caches `css|js` immutably, so every CSS/JS change must bump `?v=` | `CLAUDE.md` §2, `src/views.php` |

### 1.2 User and account model — VERIFIED

- `users`: `id`, `phone` (unique), `name`, `password_hash`, `role` (`student|owner|admin`), `status` (`active|suspended`), `profile_image`, `bio`, timestamps, suspension fields.
- Registration is phone-first; SMS OTP is currently **off** (`SMS_VERIFICATION_ENABLED=false`), so accounts are created immediately and `phone_verified_at` stays null until a later verification pass.
- Account deletion (`delete_account`) cascades through user-owned tables.
- Profile: `name`, `bio`, `profile_image` (a 32-hex file name under `/uploads/profiles/`); the public skill profile is derived from completions and the XP ledger.
- Preferences: there is **no** dedicated preferences table. Editor preferences live in `workspace_editor_settings`; notification or display preferences do not exist. Whether they are planned is **UNKNOWN**.
- `admin_accounts` has exactly one role, `owner` (`CHECK(role IN ('owner'))`). The student `role='admin'` is a separate, legacy admin surface guarded by `require_admin()`.
- Plan is resolved by `plan_for()` from an active `subscriptions` row; `entitlement_effective_plan()` may raise it with a temporary grant stored in `entitlement_settings` (`grant:<user id>`).

### 1.3 Existing gamification — VERIFIED

This is the part most likely to be misread from older documents, so it is
stated precisely.

| Capability | Exists? | Implementation |
| --- | --- | --- |
| XP ledger | **Yes** | `xp_transactions(id, user_id, source, source_key, amount, label, created_at)`, `UNIQUE(user_id,source,source_key)`, `source CHECK IN ('project','achievement')`. Total is `SUM(amount)`. |
| Levels | **Yes, bounded** | `SKILL_LEVELS = [500,1200,2200,3400,5000,7000,9500,12500,16000]` in `src/skill_profile.php`; `skill_level($xp)` returns `level,xp,floor,next,progress`. Maximum level 10. |
| Achievements | **Yes, code-defined** | 20 entries in `const ACHIEVEMENTS` in `src/gamification.php`; condition is `metric` + `goal`, evaluated from stored rows. Claims write `user_achievements` + one `xp_transactions` row in one transaction under a user lock. |
| Achievement claim endpoint | **Yes** | `POST /achievements/claim` (JSON), CSRF-checked, per-session throttle 12/min. |
| XP for projects | **Yes** | `lp_grant()` writes `project_completions` and the ledger row in one transaction; `lp_claim()` is the only award path. |
| Notification feed | **Yes** | `src/notifications.php`: messages, support replies, comments, warnings, suspensions, reports, claimable achievements. Read state lives in the source row or `notification_reads`. |
| Header controls | **Yes** | Level badge + popover, XP figure, bell. `gamification_header_controls()`. |
| Pages | **Yes** | `dashboard/gamification` (cards) and `dashboard/gamification/progress` (report/charts). |
| NEXA currency | **No** | No table, route, constant or view. |
| Shop / inventory | **No** | No table or route. |
| Avatar system | **No** | No table or route. `users.profile_image` is a photo, not an avatar. |
| Quests / missions | **No** | No table or route. |
| Competitions | **No** | No table or route. |
| Leagues | **No** | No table or route. |
| Season Pass | **No** | No table or route. |
| Mystery boxes | **No** | No table or route. |
| Gamification admin module | **No** | `admin_routes.php` has no gamification entry. A legacy label array in `src/views.php:206` mentions "Gamification" but no admin page exists. |
| Background processing | **No** | No queue/worker/scheduler. |

Two naming traps to avoid:

1. `const CHALLENGES` in `src/data.php` (9 marketing-style items) and the
   `challenge_progress` table are a **bookmark list**: `POST /challenges/start`
   only records that the learner added an item. It is **not** an assessment.
   The graded "challenge" is a project from `curriculum/catalog.json`, evaluated
   by the workspace runner and recorded in `project_completions`.
2. `const BADGES` in `src/data.php` is static demo copy that **no file
   references**. It is not connected to `user_achievements`. It must not be
   treated as a badge system.

### 1.4 Integration points that can produce gamification events — VERIFIED

| Domain | Source of truth | Where a verified fact is written |
| --- | --- | --- |
| Lesson completion | `lesson_progress` (`completed=1`, `status='completed'`, `quiz_version` = hash of the published quiz) | `exam_record_lesson_progress()` |
| Video playback | `lesson_progress.watched_seconds/last_position/percentage` via `POST /progress/save` | `save_lesson_progress()` |
| Quiz attempts | `quiz_attempts`, `quiz_attempt_answers` | `exam_start_attempt()`, `exam_submit_answer()`, `exam_finalize()` |
| Course completion | Derived: every published lesson of an enrolled course is verified | `dashboard_course_progress_for_course()`, `course_lessons_complete()` |
| Project/challenge completion | `project_completions` + `workspace_runs` (assessment result) | `lp_grant()` |
| Workspace activity | `projects`, `project_workspaces`, `workspace_runs`, `workspace_usage`, `workspace_versions` | workspace services |
| Dataset use | `workspace_dataset_imports` (`state='succeeded'`) | dataset import service |
| Darycheh scenarios | `darycheh_attempts`, `darycheh_evaluations` | `darycheh_engine*.php` |
| Community | `community_posts`, `community_replies`, reactions, follows | `community_*.php` |
| Subscription | `subscriptions` (`status='active'`, `starts_at<=now<expires_at`) | `plan_for()`, `payment_grant()` |
| Activity stream | `activities(user_id, event_name, metadata, created_at)` | `record_activity_event()`, `record_learning_event_once()` |

Terminology: the flagship course's copy calls a lesson a “session”; in the
schema it is a `lessons` row. There is no separate learning-session table, and
no video-completion record beyond `lesson_progress` — completion is verified by
the quiz, not by watch time.

`activities` already carries the platform's event vocabulary:
`user_registered`, `user_verified`, `user_logged_in`, `course_started`,
`lesson_started`, `lesson_completed`, `course_completed`, `project_completed`,
`achievement_claimed`, `darycheh_started`, `darycheh_completed`,
`message_sent`. It is an analytics feed, **not** a reward ledger: it has no
uniqueness constraint and no monetary meaning.

---

## 2. Integration matrix

Columns: feature → source files → tables → existing API → possible gamification
events → integration change → missing capability.

| Feature | Source files | Tables | Existing API | Possible events | Required change | Missing |
| --- | --- | --- | --- | --- | --- | --- |
| Registration | `src/auth.php` | `users`, `otp_codes` | `POST register` | `user.registered` | Emit event after commit | — |
| Lesson completion | `src/app.php`, `src/exam.php` | `lesson_progress`, `quiz_attempts` | `POST progress/quiz` | `learning.lesson_completed`, `learning.quiz_passed` | Emit only on the verified transition | Idempotent event identity |
| Video playback | `src/app.php` | `lesson_progress` | `POST progress/save` | `learning.lesson_started` (telemetry) | No reward on watch alone | Watch time is not a verified completion |
| Course completion | `src/app.php` | `courses`, `lessons`, `lesson_progress`, `enrollments` | course page | `learning.course_completed` | Derive once per course | No completion receipt row |
| Project/challenge | `src/learning_projects.php`, `src/workspace*.php` | `projects`, `workspace_runs`, `project_completions` | workspace endpoints, `lp_claim` | `project.completed`, `challenge.passed` | Wrap existing award with event emission | XP `source` enum has no challenge value |
| Workspace run | `src/workspace*.php` | `workspace_runs`, `workspace_usage` | workspace JSON API | `workspace.run_succeeded` | Emit on terminal `succeeded` | Event may be retried by runner callback |
| Dataset import | `src/datasets.php` | `workspace_dataset_imports` | dataset endpoints | `dataset.imported` | Emit on `succeeded` | — |
| Darycheh | `src/darycheh*.php` | `darycheh_attempts`, `darycheh_evaluations` | darycheh routes | `darycheh.completed` | Emit on completed attempt | Independent-evaluation flag exists and can gate rewards |
| Community | `src/community_*.php` | `community_posts`, `community_replies` | community routes | `community.post_published`, `community.reply_published` | Emit after moderation state is `published` | Deleted/hidden posts need reversal policy |
| Subscription | `src/payments.php`, `src/entitlements.php` | `subscriptions`, `payment_orders`, `entitlement_settings` | payment callback | `subscription.activated`, `subscription.expired` | Read-only for gamification; no new entitlement store | Season premium access needs a resolver |
| Notifications | `src/notifications.php` | source tables, `notification_reads` | `/notifications/read` | `reward.granted`, `level.up` | Add new feed sources | No persistent notification row |
| Admin | `src/admin_*.php` | `admin_*` | `/admin/*` | `admin.adjustment` | New admin module | No gamification admin surface |
| Analytics | `src/analytics.php` | `activities`, `xp_transactions` | admin analytics | — | Read new tables | No NEXA/league reporting |

---

## 3. Target architecture

### 3.1 Principles

1. **One reward engine.** Only `src/rewards.php` (PROPOSED) may write XP or
   NEXA. Domain modules verify their own fact, then call the engine. No module
   computes an amount.
2. **Event first, reward second.** A reward exists because a stored, verified
   event exists — not because a request asked for it.
3. **Ledgers are append-only.** Balances are projections of the ledger, written
   in the same transaction.
4. **Server decides everything.** The client names an action or an item; it
   never sends an amount, a score, a completion flag or an entitlement.
5. **Existing architecture wins.** Native PHP services, `q()`, the dual
   SQLite/MySQL schema, server-rendered views, CSRF on POST, separate admin
   session. No framework, no queue, no Node runtime on the server.
6. **Simplest thing that holds.** A table and a service function, not an
   abstraction layer, unless two modules genuinely share it.

### 3.2 Layers

```
HTTP (src/router.php, src/app.php POST block)
  │  session + CSRF + ownership + rate limit
  ▼
Domain services (existing)
  learning / exam / learning_projects / workspace / datasets / community /
  payments / entitlements
  │  verify the fact inside their own transaction, then:
  ▼
Gamification emitter  (src/gamification_events.php)   PROPOSED
  │  validate contract → insert event (unique idempotency key)
  ▼
Reward engine  (src/rewards.php)                      PROPOSED
  │  eligibility → rule lookup → XP + NEXA → ledger → audit
  ▼
Read models (src/gamification.php, src/shop.php, src/avatar.php, …)  PROPOSED
  │
  ▼
Views (src/gamification_views.php and new *_views.php) — render, never decide
```

### 3.3 Module boundaries

| Module | Owns | May read | Must not |
| --- | --- | --- | --- |
| `gamification_events` | event contract, insert, dedupe | domain tables for verification | grant rewards |
| `rewards` | reward rules, XP/NEXA allocation, audit | events, config, ledgers | verify domain facts |
| `gamification` (existing) | XP read model, achievement catalogue/evaluation | ledger, domain tables | write NEXA |
| `nexa` (PROPOSED) | NEXA account + ledger | rewards, shop | price items |
| `shop` (PROPOSED) | catalog, purchases, inventory | NEXA ledger, avatar items | write ledger directly |
| `avatar` (PROPOSED) | characters, equipped state | inventory | grant items |
| `quests` (PROPOSED) | definitions, progress, claims | events, rewards | invent progress |
| `competitions` (PROPOSED) | definitions, registration, submissions, ranking | assessment engine | accept client scores |
| `leagues` (PROPOSED) | periods, membership, scores, results | verified events | rank from raw client data |
| `seasons` (PROPOSED) | seasons, rewards, progress, claims | entitlements | create a second subscription system |

### 3.4 Request flows

**A. Passive award (lesson, project, challenge).**

```
learner action
→ domain service verifies and commits its own fact
→ same transaction: gamification_emit(type, user, source, source_event_id, payload)
→ reward engine inserts XP/NEXA ledger rows + gamification_audit_logs
→ commit
→ response (page or JSON) reads the new totals
```

**B. Claim (achievement, quest, season reward).**

```
POST + CSRF
→ service loads definition from DB (not request)
→ re-evaluates condition from stored rows under the user lock
→ inserts claim row (unique key) → calls reward engine
→ commit; second call returns already=true
```

**C. Purchase (shop item).**

```
POST + CSRF + request_key
→ load item and price from DB
→ debit NEXA (conditional UPDATE balance>=price)
→ insert purchase row (unique request_key) + inventory row
→ ledger row referencing purchase
→ commit
```

**D. Period closure (league month, season end).**

```
idempotent closure function (CLI or explicit admin POST)
→ recompute standings from verified events in [start,end)
→ write league_results / season snapshot
→ mark period closed
→ distribute rewards exactly once
```

No scheduler exists (VERIFIED). Closure is therefore an **idempotent command**
guarded by `league_periods.state`/`closed_at` and `seasons.status`:

- primary path: `tools/gamification_close_periods.php` run by the operator at
  deploy and, if a scheduler is later approved, on a schedule;
- fallback path: `POST /gamification/leagues/refresh` from the admin panel;
- **never** on a `GET`. The brief separates reads from state changes, so a
  read that finds an ended-but-open period reports `awaiting_closure` and
  changes nothing.

Correctness must not depend on the command running on time: every query that
reads standings filters by period, and rewards are paid by the closure
transaction, not by the read.

### 3.5 Event-processing diagram

```
 ┌──────────────┐   verified fact    ┌────────────────────┐
 │ Domain module│──────────────────▶│ gamification_events│
 └──────────────┘  same transaction  │  UNIQUE(idem_key)  │
                                    │  UNIQUE(source,    │
                                    │         source_id) │
                                    └─────────┬──────────┘
                                              │ process (sync)
                                    ┌─────────▼──────────┐
                                    │  reward_rules      │
                                    │  (type → xp/nexa)  │
                                    └─────────┬──────────┘
                          ┌───────────────────┼───────────────────┐
                          ▼                   ▼                   ▼
                 ┌────────────────┐  ┌────────────────┐  ┌────────────────┐
                 │ xp_transactions│  │nexa_transactions│ │gamification_   │
                 │  (append-only) │  │  (append-only)  │ │ audit_logs     │
                 └───────┬────────┘  └───────┬─────────┘ └────────────────┘
                         ▼                   ▼
                 ┌────────────────┐  ┌────────────────┐
                 │ level (derived)│  │nexa_accounts   │
                 │                │  │ (balance cache)│
                 └────────────────┘  └────────────────┘
```

---

## 4. Product constraints carried into the design

These come from the Task 01 brief and are treated as binding.

1. NEXA is the currency name (**نکسا**); its primary purpose is cosmetic items
   and avatar personalisation. It must not buy competitive advantage.
2. XP has unlimited levels. The curve is **not** approved (see
   `gamification-open-decisions.md`).
3. Achievements are extensible; conditions live in one place, never in the
   modules that emit events.
4. Avatar is modular 2D; level does **not** change appearance.
5. Shop sells cosmetics; rotating and permanent items; no random mechanics in
   this epic until a probability model is approved.
6. Quests are completed by trusted events, never by a frontend request.
7. Competitions need registration, submission, evaluation, ranking, rewards and
   anti-cheat.
8. Leagues are monthly with promotion/demotion.
9. A Season is three months with Free and Premium tracks; Premium is a seasonal
   purchase **or** an active Pro subscription.
10. No independent subscription/entitlement system may be created.
11. Claimed rewards are never assumed to be revoked by a later expiry.
12. Read operations and state-changing operations are separate endpoints.

### 4.1 Subsystem requirements and design consequence

| Subsystem | Confirmed requirement | Design consequence | Open decision |
| --- | --- | --- | --- |
| NEXA | Cosmetic currency; no competitive advantage; no real-money purchase assumed | Closed-loop ledger; spend only in shop; no transfer | D-03, D-04 |
| XP and levels | Accumulate, unlimited levels, history, progress to next | Append-only ledger + formula-driven level service | D-01, D-02 |
| Achievements | Extensible definitions, conditions, rarity, rewards, history | Definitions in DB; metric registry; claim receipt | D-02 |
| Avatar | Modular 2D, multiple characters, cosmetics; level does not change look | Characters + slots + inventory + equipped map | D-11 |
| Shop | Catalog, categories, availability, price, ownership, equip, rotating/permanent | Item table with window; purchase receipt; inventory | D-03 |
| Mystery boxes | Not in this epic | No random mechanic, no probability table | D-10 |
| Quests | Definitions, progress, rewards, expiry, repeatability, claim | Event-driven progress + period key + claim | D-02 |
| Competitions | Registration, submission, evaluation, ranking, rewards, anti-cheat | Immutable submissions + evaluator-written scores | D-12 |
| Leagues | Monthly, ranking, aggregation, promotion/demotion, closure, history | Period + membership + frozen results; idempotent closure | D-06 |
| Season Pass | 3 months, Free/Premium, Pro or purchase, claim lifecycle | Season + ladder + progress + generic claims | D-07, D-08, D-09 |
| Profile/dashboard | One coherent learner view | Read models only; no view computes | — |
| Notifications | Inform on reward/level/league events | Extend the derived feed; no duplicate storage | — |
| Admin | Operate rules, items, periods, adjustments | Admin module over the same services; audit both logs | — |
| Certificates/discounts | Future integration | Separate task, no tables now | D-14 |
| Analytics | Reporting on the new economy | Read ledgers/events; no second totals table | D-15 |

### 4.2 Engineering standards for later tasks

- One responsibility per module; a module that emits events does not also
  compute rewards.
- Views render; services decide; the router only routes.
- No new abstraction until two modules need it. A function module is preferred
  over a class hierarchy.
- Every public function has a typed signature and a docblock only where the
  reason is not obvious from the code.
- No dead code, no unused constant (the existing unused `BADGES` is an example
  of what not to add).
- Errors are handled where they can be acted on; no empty `catch`.
- Every write is testable without a browser: a service function takes ids and
  returns a result, so a PHP suite can call it directly.
- Database access stays in the module that owns the data; a view never queries.

### 4.3 Economic configuration model

No economic value is hardcoded in a module, a view or a test fixture. Each
value has exactly one home:

| Value | Stored in | Edited by | Notes |
| --- | --- | --- | --- |
| XP per event | `reward_rules.xp_amount` | admin | one active rule per event type/variant |
| NEXA per event | `reward_rules.nexa_amount` | admin | same rule row |
| Daily caps | `reward_rules.daily_cap` | admin | null = no cap |
| Level curve | `gamification_config` (`level_a`, `level_b`, `level_model`) | admin | formula choice is D-01 |
| Quest rewards | `quest_definitions.reward_xp/reward_nexa` | admin | per quest |
| Competition rewards | `competitions.reward_json` + `reward_rules` | admin | JSON validated on save |
| Item prices | `avatar_items.price_nexa` | admin | snapshot copied to purchase |
| League rewards | `gamification_config` + `league_tiers` | admin | per outcome |
| Season rewards | `season_rewards` | admin | per track and level |
| Feature flags | `gamification_config` | admin | community rewards, shop, seasons |

Read path: typed accessors (`gamification_config_int`,
`reward_rule_for`) validate and cache per request. A missing or invalid value
is a hard failure in a write path and a safe default in a read path; it is
never silently replaced by a number invented in code. Every change is written
to `gamification_audit_logs`.

---

## 5. Module dependency graph

```
                    ┌────────────────────┐
                    │ gamification_config│  (curve, caps, feature flags)
                    └─────────┬──────────┘
                              │
        ┌─────────────────────┼──────────────────────┐
        ▼                     ▼                      ▼
┌───────────────┐     ┌───────────────┐      ┌───────────────┐
│ event emitter │────▶│ reward engine │◀─────│ reward_rules  │
└───────┬───────┘     └───────┬───────┘      └───────────────┘
        ▲                     │
        │                     ├──────────────┬──────────────┐
        │                     ▼              ▼              ▼
        │             ┌──────────────┐ ┌────────────┐ ┌────────────┐
        │             │ XP ledger    │ │NEXA ledger │ │ audit log  │
        │             └──────┬───────┘ └──────┬─────┘ └────────────┘
        │                    │                │
        │                    ▼                ▼
        │             ┌──────────────┐ ┌────────────┐
        │             │ levels       │ │ shop       │
        │             └──────────────┘ └──────┬─────┘
        │                                     ▼
        │                              ┌────────────┐
        │                              │ inventory  │
        │                              └──────┬─────┘
        │                                     ▼
        │                              ┌────────────┐
        │                              │ avatar     │
        │                              └────────────┘
        │
   domain sources: learning, quiz, project, workspace, dataset, darycheh,
   community, competition, quest, season, admin
        │
        ▼
┌───────────────┐   ┌───────────────┐   ┌───────────────┐
│ achievements  │   │ quests        │   │ leagues       │
└───────────────┘   └───────────────┘   └───────────────┘
        │                   │                   │
        └───────────────────┴───────────────────┘
                            ▼
                    ┌───────────────┐
                    │ season pass   │◀── entitlements (read-only)
                    └───────┬───────┘
                            ▼
              profile / dashboard / notifications / admin / analytics
```

**Independently buildable after the core:** shop, avatar, quests,
competitions, leagues, season pass, certificates. **Must come first:** event
contract, reward engine, ledger widening, level curve, config.

---

## 6. Non-goals of Task 01

No XP, level, NEXA, shop, avatar, quest, competition, league or season code.
No table creation, no migration, no endpoint, no UI change. No modification of
`src/gamification.php`, `src/skill_profile.php`, `src/entitlements.php` or any
other module. The only artifacts are the seven documents in this directory and
the Persian report delivered in chat.
