# Gamification — Implementation Roadmap

Task 01 deliverable. **Design only.** No task below has been started.

Labels: **VERIFIED** · **PROPOSED** · **UNKNOWN** · **REQUIRES APPROVAL**.

Task 01 is this audit and blueprint. The roadmap starts at **T02**. Order is
determined by dependency, not by feature appeal: nothing can pay a reward
before the event engine exists, and nothing can be sold before the NEXA ledger
exists.

---

## 1. Dependency overview

```
T01 discovery (done)
  │
  ▼
T02 core: config + rules + event table + emitter + audit
  │
  ├──────────────▶ T04 XP ledger widen + level curve
  │                     │
  ▼                     ▼
T03 source integration ─┴──▶ T05 achievements in DB
  │                              │
  ├──────────────▶ T06 NEXA ledger
  │                     │
  │                     ├──▶ T07 shop + inventory ──▶ T08 avatar
  │                     │
  ├──────────────▶ T09 quests
  ├──────────────▶ T10 competitions ──▶ T11 leagues
  │                                        │
  └──────────────▶ T12 season pass ◀───────┘ (entitlements, achievements)
                          │
                          ▼
             T13 profile / dashboard / activity
                          │
             T14 notifications
                          │
             T15 admin management
                          │
             T16 certificates & discounts
                          │
             T17 integration, performance, production QA
```

Parallelisable after T02: T03 and T04. After T05/T06: T07 and T09. T10 before
T11 (leagues score competitions as well as learning). T12 needs T05, T06 and
the entitlement resolver. T13–T15 are read/ops layers and can start as soon as
their data exists.

---

## 2. Tasks

### T02 — Core gamification foundation — **IMPLEMENTED**

| Field | Detail |
| --- | --- |
| **Task ID** | T02 |
| **Name** | Event engine, reward rules, configuration, audit |
| **Status** | Built 2026-12-14. See [gamification-event-engine.md](gamification-event-engine.md) for what shipped. |
| **Objective** | Create the one path through which every future reward is decided, without changing any existing user-visible behaviour. |
| **Scope as built** | `gamification_events`, `gamification_audit_logs`; the contract, validation, idempotency, processing, retry and audit services; an operator CLI. `reward_rules`, `gamification_config` and feature flags were deferred to the task that needs them: they are reward policy, and Task 02 explicitly forbids reward implementation. |
| **Required modules** | `src/gamification_events.php`, `src/gamification_engine.php`, migrations 035–036, both schemas, `tools/gamification_events.php`. |
| **Dependencies** | T01. |
| **DB changes** | Two new tables; no change to existing tables. |
| **API changes** | None public, by design: no HTTP route. |
| **Frontend changes** | None. |
| **Security requirements** | Unique keys on both identities; user id from the domain row; a blocked account refused; every decision audited; retry requires an active admin. |
| **Testing requirements** | 119 checks across validation, idempotency, processing, rollback, security, concurrency, audit and integration. |
| **Acceptance criteria** | Met: an event is recorded and processed; a duplicate is refused by the database; four concurrent deliveries produce one row; a failed handler leaves no partial write; no existing page changes. |
| **Deliverables** | Migration pair, two schemas, two services, CLI, suite, doc. |

### T03 — Integrate existing sources — **IMPLEMENTED**

| Field | Detail |
| --- | --- |
| **Task ID** | T03 |
| **Name** | Emit verified events from learning, projects, workspace, datasets, darycheh and community |
| **Objective** | Make every existing verified fact visible to the engine without changing what the learner earns today. |
| **Scope** | Lesson/quiz/course completion, project/challenge completion, dataset import, darycheh completion, community post/reply. Emit only on the verified transition. |
| **Required modules** | `src/app.php` (learning), `src/exam.php`, `src/learning_projects.php`, `src/datasets.php`, `src/darycheh_engine*.php`, `src/community_post.php`. |
| **Status** | Built 2026-12-14 together with T04, because a consumer and its sources are one review. See [gamification-xp-event-integration.md](gamification-xp-event-integration.md). |
| **Dependencies** | T02. |
| **DB changes** | None beyond T02. No backfill was run: replaying history needs an approved policy. |
| **API changes** | None. |
| **Frontend changes** | None. |
| **Security requirements** | Emit after the domain write commits inside the same transaction; no event from a request body; no event for deleted/hidden content. |
| **Testing requirements** | For each source: a real transition emits exactly one event; a repeat emits none; a failed domain write emits none; hidden/deleted content emits none. Backfill is idempotent and pays nothing. |
| **Acceptance criteria** | Every catalogue event is emitted once per real fact; existing XP totals unchanged (compare before/after on a production copy); no new user-visible behaviour. |
| **Deliverables** | Emitter calls, backfill CLI, tests, event-count report. |

### T04 — XP ledger widening and unlimited levels — **IMPLEMENTED**

| Field | Detail |
| --- | --- |
| **Task ID** | T04 |
| **Name** | Widen `xp_transactions` and replace the fixed level table with a configurable curve |
| **Objective** | Allow every future XP source and unlimited levels while keeping existing totals and history exactly. |
| **Scope** | Rebuild `xp_transactions` (new `source` values, `event_id`, `reversal_of`); replace `SKILL_LEVELS` with a curve read from `gamification_config`; keep `skill_level()` signature. |
| **Required modules** | Migration 039, `src/skill_profile.php`, `src/gamification.php`, `src/data.php` (curve defaults), both schemas. |
| **Dependencies** | T02. |
| **DB changes** | Table rebuild with copy; new indexes. |
| **API changes** | `skill_level()` returns the same keys; `level` may exceed 10. |
| **Frontend changes** | Header and progress page already read `skill_level()`; no markup change expected. Verify the “highest level” copy when `next` is null. |
| **Security requirements** | Rebuild runs in one transaction after a verified backup; no row lost; rollback tested. |
| **Testing requirements** | Row-count and checksum equality before/after; totals unchanged for every user; curve unit tests at boundaries; `tools/test_gamification.py` updated for unlimited levels. |
| **Acceptance criteria** | Existing XP totals identical; a synthetic high XP yields level > 10; the old table is gone; both engines pass. |
| **Deliverables** | Migration pair, curve config, tests, rollback note. |
| **Status** | Built 2026-12-14. The curve is `legacy_continuation` v1: the shipped nine thresholds verbatim, then the same arithmetic continued past level 10. No existing learner's level changes, and there is no ceiling. See [gamification-level-progression.md](gamification-level-progression.md). |
| **Approval** | A different curve family (quadratic, exponential, hybrid) is still **REQUIRES APPROVAL** (D-01). Changing it is a new `level_model_version`, not a code rewrite. |

### T05 — Achievements as data

| Field | Detail |
| --- | --- |
| **Task ID** | T05 |
| **Name** | Move achievement definitions to the database and evaluate through the engine |
| **Objective** | Keep the 20 existing achievements working while making new ones addable without a deploy. |
| **Scope** | `achievement_definitions`; seed from the current catalogue; claim reads the DB; unlock events; `user_achievements` additive columns. |
| **Required modules** | Migration 040, `src/gamification.php`, `src/gamification_views.php` (only the data source), `src/rewards.php`. |
| **Dependencies** | T03, T04. |
| **DB changes** | New table; two additive columns. |
| **API changes** | `POST /achievements/claim` unchanged. `GET /gamification/achievements` added. |
| **Frontend changes** | Card list reads the same fields; no redesign. |
| **Security requirements** | Claim re-evaluates from rows; reward from DB; unique claim key; no client amount. |
| **Testing requirements** | All 20 keys and rewards identical; claim once/refuse twice/refuse locked/refuse unknown; disabled definition cannot be claimed; unlock event emitted once. |
| **Acceptance criteria** | Production parity: same cards, same XP, same statuses; adding a row adds a card without a deploy; existing tests green. |
| **Deliverables** | Migration, seed, service, tests, admin-read API. |

### T06 — NEXA ledger

| Field | Detail |
| --- | --- |
| **Task ID** | T06 |
| **Name** | NEXA account and append-only ledger |
| **Objective** | Introduce the currency with the same rigour as XP, and no way to create it from a request. |
| **Scope** | `nexa_accounts`, `nexa_transactions`; `nexa_credit()`, `nexa_debit()`, `nexa_balance()`; reward rules may pay NEXA; reconciliation query. |
| **Required modules** | Migration 041, `src/nexa.php`, `src/rewards.php`, both schemas. |
| **Dependencies** | T02, T04. |
| **DB changes** | Two tables; no change to `users`. |
| **API changes** | `GET /gamification/nexa`, `GET /gamification/nexa/transactions`. |
| **Frontend changes** | Balance in the profile payload; no shop yet. |
| **Security requirements** | No public credit; conditional debit; balance non-negative; one transaction; unique idempotency key. |
| **Testing requirements** | Credit/debit math; concurrent debit leaves no negative balance; replay writes one row; reconciliation zero; a crafted request cannot credit. |
| **Acceptance criteria** | Balance always equals ledger sum; a double debit request debits once; 100 parallel debits never go below zero. |
| **Deliverables** | Migration pair, service, reconciliation test, API reads. |

### T07 — Shop and inventory

| Field | Detail |
| --- | --- |
| **Task ID** | T07 |
| **Name** | Cosmetic catalogue, purchase, ownership |
| **Objective** | Let a learner spend NEXA on cosmetics with an auditable, idempotent purchase. |
| **Scope** | `avatar_items`, `shop_purchases`, `user_inventory`; listing, purchase, ownership; rotating and permanent items; no random boxes. |
| **Required modules** | Migration 042, `src/shop.php`, `src/shop_views.php`, `src/nexa.php`. |
| **Dependencies** | T06. |
| **DB changes** | Three tables. |
| **API changes** | `GET /gamification/shop`, `POST /gamification/shop/purchase`, `GET /gamification/inventory`. |
| **Frontend changes** | Shop page, item cards, balance, owned state, insufficient-funds state. |
| **Security requirements** | Price from DB; conditional debit; unique request key; ownership check; no client price. |
| **Testing requirements** | Purchase success; insufficient funds; already owned; replay; concurrent purchase; price change does not alter history; unavailable item refused. |
| **Acceptance criteria** | One debit and one inventory row per purchase; replay returns the same purchase; balance never negative; item appears in inventory immediately. |
| **Deliverables** | Migration, services, page, tests. |

### T08 — Avatar studio

| Field | Detail |
| --- | --- |
| **Task ID** | T08 |
| **Name** | Modular 2D avatar and equipping |
| **Objective** | A cosmetic identity that is independent of level. |
| **Scope** | `avatar_characters`, `user_avatar`; slots; equip/unequip; ownership validation; character selection. |
| **Required modules** | Migration 043, `src/avatar.php`, `src/avatar_views.php`. |
| **Dependencies** | T07. |
| **DB changes** | Two tables. |
| **API changes** | `GET /gamification/avatar`, `POST /gamification/avatar/equip`, `POST /gamification/avatar/unequip`. |
| **Frontend changes** | Avatar studio page; layered preview; slot picker; locked/owned states. |
| **Security requirements** | Owned-only equip; slot match; character match; no level-driven appearance. |
| **Testing requirements** | Equip owned; refuse unowned; refuse wrong slot; unequip empty is a no-op; character change resets incompatible slots safely. |
| **Acceptance criteria** | Equipped map persists; a level change never changes appearance; a foreign item id returns 404. |
| **Deliverables** | Migration, service, page, tests, art asset contract. |
| **Approval** | Art direction and character set are **REQUIRES APPROVAL** (D-11). |

### T09 — Quests

| Field | Detail |
| --- | --- |
| **Task ID** | T09 |
| **Name** | Quest definitions, progress, claims |
| **Objective** | Repeatable goals driven by verified events, not by frontend calls. |
| **Scope** | `quest_definitions`, `quest_progress`; event-driven progress; claim; expiry; repeatability/cooldown. |
| **Required modules** | Migration 044, `src/quests.php`, `src/quests_views.php`, `src/rewards.php`. |
| **Dependencies** | T03, T05, T06. |
| **DB changes** | Two tables. |
| **API changes** | `GET /gamification/quests`, `POST /gamification/quests/claim`. |
| **Frontend changes** | Quest list and progress; claim state; empty state. |
| **Security requirements** | Progress only from events; claim re-check under lock; unique claim. |
| **Testing requirements** | Progress increments once per event; a second event does not over-count; repeatable quest uses a new period key; claim twice refused; expired quest not claimable. |
| **Acceptance criteria** | A quest cannot be completed by a request; progress equals verified events; rewards match the definition. |
| **Deliverables** | Migration, services, page, tests. |

### T10 — Competitions

| Field | Detail |
| --- | --- |
| **Task ID** | T10 |
| **Name** | Educational competitions |
| **Objective** | Registration, submission, server-side evaluation, ranking and rewards. |
| **Scope** | `competitions`, `competition_registrations`, `competition_submissions`, `competition_scores`; lifecycle; anti-cheat basics. |
| **Required modules** | Migration 045, `src/competitions.php`, `src/competition_views.php`, assessment/workspace integration. |
| **Dependencies** | T03, T05, T06. |
| **DB changes** | Four tables. |
| **API changes** | List, register, submit, standings. |
| **Frontend changes** | Competition page, registration, submission, standings. |
| **Security requirements** | No client score; immutable submission; one attempt number; evaluator identity recorded; disqualified state blocks ranking. |
| **Testing requirements** | Register twice; submit after close; evaluate once; rank ties; disqualified excluded; replay submission. |
| **Acceptance criteria** | Score exists only after evaluation; standings derive from `competition_scores`; rewards paid once. |
| **Deliverables** | Migration, services, pages, evaluator integration, tests. |
| **Approval** | Cadence, scoring and anti-cheat policy are **REQUIRES APPROVAL** (D-12). |

### T11 — Monthly leagues

| Field | Detail |
| --- | --- |
| **Task ID** | T11 |
| **Name** | Monthly leagues, tiers, promotion and demotion |
| **Objective** | A recurring competitive layer built on verified activity. |
| **Scope** | `league_tiers`, `league_periods`, `league_members`, `league_results`; score aggregation; idempotent closure; rewards. |
| **Required modules** | Migration 046, `src/leagues.php`, `src/league_views.php`, `tools/gamification_close_periods.php`. |
| **Dependencies** | T03, T10 (optional scoring source), T05, T06. |
| **DB changes** | Four tables. |
| **API changes** | `GET /gamification/leagues/current`, `/history`; `POST /gamification/leagues/refresh` (admin). |
| **Frontend changes** | League page, tier ladder, standings, previous result. |
| **Security requirements** | Score only from verified events; closure idempotent; no read-triggered writes; rewards once. |
| **Testing requirements** | Aggregation matches event sum; closure twice pays once; promotion/demotion at boundaries; ties; empty tier; month boundary in UTC. |
| **Acceptance criteria** | A closed period is immutable; a re-run changes nothing; every member has one result row. |
| **Deliverables** | Migration, services, page, closure CLI, tests. |
| **Approval** | Tier names, sizes and movement counts are **REQUIRES APPROVAL** (D-06). |

### T12 — Season Pass

| Field | Detail |
| --- | --- |
| **Task ID** | T12 |
| **Name** | Three-month season with Free and Premium tracks |
| **Objective** | A seasonal reward ladder whose premium access reuses the subscription system. |
| **Scope** | `seasons`, `season_rewards`, `season_progress`, `reward_claims`; points; claim; premium resolver; closure. |
| **Required modules** | Migration 047, `src/seasons.php`, `src/season_views.php`, `src/entitlements.php` (read only), `src/rewards.php`. |
| **Dependencies** | T05, T06, entitlements; T11 only if league results feed season points (D-07). |
| **DB changes** | Three tables + generic claims. |
| **API changes** | `GET /gamification/season`, `POST /gamification/season/claim`. |
| **Frontend changes** | Season page, two tracks, level ladder, claim states, premium explanation. |
| **Security requirements** | Premium from entitlements at claim time; unique claim; no revocation of claimed rewards; no second subscription store. |
| **Testing requirements** | Pro active → premium claim allowed; Pro expired → blocked but prior claims remain; seasonal purchase → premium without Pro; duplicate claim refused; season closed → no claim. |
| **Acceptance criteria** | Claim matrix matches D-08; no new subscription row is created for a seasonal purchase; claimed rewards survive expiry. |
| **Deliverables** | Migration, services, page, tests, entitlement matrix. |
| **Approval** | D-08 (entitlement model), D-07 (season anchor and reward ladder), D-09 (revocation) are **REQUIRES APPROVAL**. |

### T13 — Profile, dashboard and activity feed

| Field | Detail |
| --- | --- |
| **Task ID** | T13 |
| **Name** | Learner-facing gamification surfaces |
| **Objective** | Show XP, level, NEXA, achievements, avatar and league standing in one coherent place. |
| **Scope** | Profile header, dashboard cards, activity feed, public skill profile (optional avatar). |
| **Required modules** | `src/gamification_views.php`, `src/profile_views.php`, `src/views.php`, `public/assets/panel.css`, `panel.js`. |
| **Dependencies** | T04, T05, T06, T08, T11, T12 (read models). |
| **DB changes** | None. |
| **API changes** | `GET /gamification/profile` (and the reads it composes). |
| **Frontend changes** | New cards and sections; responsive at 320–1440; RTL; asset version bump. |
| **Security requirements** | Own data only; public profile exposes name, level, avatar, achievements — never balance or transaction history. |
| **Testing requirements** | Empty states for a new account; large numbers; no horizontal overflow; keyboard access; contrast. |
| **Acceptance criteria** | Every figure comes from a server read model; no view computes a level or a total; responsive audit passes. |
| **Deliverables** | Views, CSS/JS, tests, visual QA report (static only). |

### T14 — Notifications for new events

| Field | Detail |
| --- | --- |
| **Task ID** | T14 |
| **Name** | Extend the feed with level, quest, season, league and competition events |
| **Objective** | Tell the learner what changed without duplicating source data. |
| **Scope** | New feed sources in `src/notifications.php`; read-state policy per kind; bell counts. |
| **Required modules** | `src/notifications.php`, `src/gamification_views.php`. |
| **Dependencies** | T05, T06, T09, T12. |
| **DB changes** | None if the feed stays derived; otherwise a read-state table (REQUIRES APPROVAL). |
| **API changes** | `GET /notifications/feed` (optional); existing read endpoints unchanged. |
| **Frontend changes** | New icons/labels in the bell. |
| **Security requirements** | Viewer-scoped queries; no content from another account. |
| **Testing requirements** | Each new kind appears once; marking read works or is refused by design; unread count matches the list. |
| **Acceptance criteria** | The feed never invents an event that did not happen; no duplicate rows per source fact. |
| **Deliverables** | Feed sources, tests. |

### T15 — Admin management

| Field | Detail |
| --- | --- |
| **Task ID** | T15 |
| **Name** | Gamification administration in the existing admin panel |
| **Objective** | Operate the economy without touching SQL. |
| **Scope** | Overview, rules, achievements, shop items, NEXA adjustments and reversals, leagues/seasons, audit viewer. |
| **Required modules** | `src/admin_routes.php`, `src/admin_gamification*.php`, admin views. |
| **Dependencies** | T02–T12. |
| **DB changes** | None. |
| **API changes** | `/admin/gamification/*` (see API doc §12). |
| **Frontend changes** | Admin pages in the existing panel shell. |
| **Security requirements** | Admin session + CSRF; reason required; audit both logs; no ledger edit. |
| **Testing requirements** | Student session refused; CSRF missing refused; adjustment writes one ledger + two audit rows; reversal compensates; audit filters. |
| **Acceptance criteria** | Every admin write is auditable; no route can change a historical amount. |
| **Deliverables** | Admin module, tests. |

### T16 — Certificates and discounts

| Field | Detail |
| --- | --- |
| **Task ID** | T16 |
| **Name** | Certificates and discount rewards |
| **Objective** | Let achievements/seasons grant a certificate or a discount without inventing a second commerce system. |
| **Scope** | Certificate issuance for completed courses; discount codes as a reward type; redemption in the existing cart. |
| **Required modules** | New `src/certificates.php`, `src/discounts.php`, cart/payment integration. |
| **Dependencies** | T05, T12, T15. |
| **DB changes** | `certificates`, `discount_codes`, `discount_redemptions` (design at task start). |
| **API changes** | Certificate download; discount validation at checkout. |
| **Frontend changes** | Certificate page; discount field in cart. |
| **Security requirements** | Certificate serial unguessable; one certificate per user/course; discount single-use and server-validated; no client percent. |
| **Testing requirements** | Duplicate certificate refused; expired/used discount refused; discount cannot exceed total; redemption atomic. |
| **Acceptance criteria** | A discount cannot be reused; a certificate cannot be forged; existing payment flow unchanged for non-discount orders. |
| **Deliverables** | Migrations, services, pages, tests. |
| **Approval** | Whether certificates/discounts are in this epic at all is **REQUIRES APPROVAL** (D-14). |

### T17 — Integration, performance and production QA

| Field | Detail |
| --- | --- |
| **Task ID** | T17 |
| **Name** | End-to-end verification and production readiness |
| **Objective** | Prove the whole system on a production copy before and after deploy. |
| **Scope** | Reconciliation, load of key queries, regression of existing features, smoke checks, rollback drill. |
| **Required modules** | `tools/tests/run.sh` suites, new integration suite, deploy script. |
| **Dependencies** | All previous. |
| **DB changes** | None. |
| **API changes** | None. |
| **Frontend changes** | None. |
| **Security requirements** | Full threat-model test pass; replay tests; ownership tests; admin isolation. |
| **Testing requirements** | Reconciliation zero; 100-way concurrency; duplicate matrix; period closure twice; season claim matrix; responsive audit; existing suites green. |
| **Acceptance criteria** | Every Definition-of-Done item in the task brief is evidenced; no regression; rollback rehearsed; production smoke after deploy. |
| **Deliverables** | Test report, performance note, deploy record, rollback note. |

---

## 3. Suggested sequencing

| Wave | Tasks | Why |
| --- | --- | --- |
| 1 | T02 | Everything depends on the engine. |
| 2 | T03, T04 | Emit facts and allow all XP sources; can run in parallel. |
| 3 | T05, T06 | Achievements and currency; both need the engine. |
| 4 | T07, T09 | Shop and quests; independent of each other. |
| 5 | T08, T10 | Avatar needs shop; competitions need the engine. |
| 6 | T11, T12 | Leagues need activity; season needs currency and achievements. |
| 7 | T13, T14, T15 | Read surfaces and operations. |
| 8 | T16, T17 | Optional commerce extensions, then QA. |

No task is split for size alone. T03 is one task because all source emitters
share one contract and one test harness; splitting per source would duplicate
the same review. T15 is one task because the admin pages share the same guard
and audit path.

---

## 4. Definition of done for the epic

- Every reward in the product is traceable to a stored event and a ledger row.
- No module outside the reward engine writes XP or NEXA.
- Every one-time fact has a database unique key.
- Balances reconcile exactly.
- A replayed request is harmless in an automated test.
- Entitlements come only from `subscriptions` / `entitlements.php`.
- Claimed rewards are never silently revoked.
- Admin actions are audited and cannot rewrite history.
- Existing learner-facing behaviour is unchanged unless a task explicitly
  changes it.
- Every task ships with tests, a migration pair when it changes schema, and a
  production verification record.

---

## 5. Delivery record (beyond the original T02–T17 plan)

The epic was extended after Task 01; these deliveries are documented in their
own files and do not change the task definitions above.

| Delivery | Status | Document |
| --- | --- | --- |
| Task 02–03 event engine, XP domain and level curve | IMPLEMENTED | [gamification-event-engine.md](gamification-event-engine.md), [gamification-xp-system.md](gamification-xp-system.md) |
| Task 04-A / 04-A.1 badges, tiers, medal module and catalogs | IMPLEMENTED | [gamification-architecture-evolution.md](gamification-architecture-evolution.md), [gamification-medal.md](gamification-medal.md) |
| Task 04-C NEXA ledger and learner UI | IMPLEMENTED | [gamification-nexa.md](gamification-nexa.md), [gamification-ui.md](gamification-ui.md) |
| Task 04 final: قلمرو من, NEXA wallet, featured badges, read-only evaluation proposal | IMPLEMENTED; automatic evaluation REQUIRES PRODUCT APPROVAL | [gamification-medal-evaluation-proposal.md](gamification-medal-evaluation-proposal.md) |
| Task 05: automatic Skill Medal engine, verified evidence, policy versions, Skill Score, gated promotion, promotion notifications | IMPLEMENTED; automatic promotion REQUIRES PRODUCT APPROVAL; MySQL NOT VERIFIED | [gamification-skill-medal-engine.md](gamification-skill-medal-engine.md) |
