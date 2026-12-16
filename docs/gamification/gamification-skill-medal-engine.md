# Automatic Skill Medal engine — task 05

**Built in task 05.** The engine turns verified learning evidence into a
server-calculated Skill Score and, only when both the gate and an approved
policy are active, promotes the learner by at most one rank through the
existing `medal_assign()` writer. It does not read XP, NEXA, badges, login
activity or any client-supplied score.

| Item | Value |
| --- | --- |
| Module | `src/medal_engine.php` |
| Extension points | `src/medals.php` (details on `medal_assign()`, extended read model), `src/notifications.php` (promotion feed), `src/auth.php` (initial Copper), `src/gamification_views.php` + `public/assets/gamification.css` (UI) |
| Migration | `database/migrations/043_skill_medal_engine.sqlite.sql` and `.mysql.sql`; both schemas carry the final shape; `database/connection.php` applies 043 on connect when the policy tables are absent |
| Tests | `tools/tests/tests-medal-engine.php` (`medal-engine` suite), plus updates to `tests-tiers-medals.php`, `tests-medal-proposal.php`, `tests-gamification-ui.php`, `tools/test_core_schema.py` |
| Automatic promotion switch | `gamification_config.medal_auto_enabled` — ships `0` |
| Seeded policy | `medal_evaluation_policies` version 1 — stored with `active=0` |
| Status | **IMPLEMENTED**; automatic promotion is **REQUIRES PRODUCT APPROVAL**; MySQL execution is **NOT VERIFIED** |

## 1. Shipped-off guarantee

Two independent conditions must both hold before the engine can promote:

1. `medal_auto_enabled` is `1` in `gamification_config` (ships `0`).
2. An active row exists in `medal_evaluation_policies`.

`medal_event_handler()` returns `skip=rules_disabled` when the gate is off and
`skip=policy_not_approved` when the gate is on but no policy is active. With
either condition missing, the handler records no evidence and writes no score.
The seeded policy version 1 is a **proposal**: migration 043 inserts it with
`active=0` and never enables anything. Activating the proposed policy or the
gate is **REQUIRES PRODUCT APPROVAL**.

## 2. Data model (migration 043)

Additive tables:

- `medal_evaluation_policies` — one row per policy version: `weights_json`,
  `thresholds_json`, `requirements_json`, `active`. A new policy is a new row;
  old score changes and promotions keep the version they were calculated
  under.
- `medal_evidence` — one verified fact per row. Unique key
  `(user_id, category, source_type, source_id)` is the anti-farming boundary.
  `category ∈ {project, assessment, challenge}`, `score ∈ [0,100]`,
  `complexity ∈ (0,1]`.
- `medal_skill_scores` — current calculated score per learner, policy version,
  component breakdown and evidence count.
- `medal_score_changes` — append-only score history (previous/new score,
  policy version, reason, optional evidence id).
- `medal_promotion_reads` — per-learner read mark for genuine promotions in
  `user_medal_history`.

Additive columns on `user_medal_history`:

- `previous_score`, `new_score`, `policy_version`, `evidence_refs_json`.

Seed and backfill in 043:

- Ensures the seven approved ranks exist (`INSERT IGNORE`).
- Inserts proposed policy version 1 with `active=0`.
- Inserts `medal_auto_enabled='0'` and forces any existing value back to `0`.
- Existing accounts without a rank receive the genuine initial Copper row and
  its `user_medal_history` row, guarded by `NOT EXISTS` / primary key so a
  rerun adds nothing and a higher existing rank is never touched.
- New registrations (SMS-free and verification paths in `src/auth.php`) receive
  the same initial Copper row inside the registration transaction.

## 3. Policy

A policy row supplies every rule; there is deliberately no code fallback.

- Weights (must total 100, non-negative): `project`, `assessment`, `challenge`,
  `consistency`.
- Thresholds: strictly rising per active rank, Copper must be `0`, maximum
  `100`.
- Minimum evidence per rank and category (`project`, `assessment`,
  `challenge`), non-negative integers.

`medal_policy_save()` validates and saves a new version: it deactivates the
previous row and inserts the new one with `active=1` in one transaction. No
HTTP route calls it (trusted backend/operator code only).

### Proposed policy version 1 (inactive — REQUIRES PRODUCT APPROVAL)

| Component | Weight |
| --- | ---: |
| project | 40 |
| assessment | 25 |
| challenge | 20 |
| consistency | 15 |

| Rank | Min score | project | assessment | challenge |
| --- | ---: | ---: | ---: | ---: |
| copper | 0 | 0 | 0 | 0 |
| bronze | 30 | 1 | 1 | 0 |
| silver | 45 | 2 | 2 | 1 |
| gold | 60 | 3 | 3 | 2 |
| platinum | 72 | 4 | 4 | 3 |
| diamond | 84 | 5 | 5 | 4 |
| titanium | 93 | 6 | 6 | 5 |

## 4. Verified evidence and scoring

Only three verified domain records may enter the ledger, and each adapter
re-reads the domain row rather than trusting the event payload:

| Event | Source type | Verification |
| --- | --- | --- |
| `project.completed` | `project_run` | `project_completions` + `workspace_runs` + `projects` belong to the learner; succeeded run; snapshot hash matches; assessment passed and matches key/version; every check passed |
| `learning.quiz_passed` | `quiz_attempt` | submitted attempt owned by the learner; `passed=1`; score ≥ `pass_percent`; lesson matches |
| `darycheh.completed` | `darycheh_evaluation` | completed attempt; summary evaluation; `is_independent=1`; `support_level='none'`; passed; scenario key matches; difficulty 1–3 |

Scoring:

- One canonical signal per competence: best result per project, lesson and
  scenario; repeated attempts cannot add a second contribution.
- Category aggregation uses a diminishing-return curve
  `100 × (1 − e^(−Σ contributions))`.
- Consistency uses distinct evidence days, canonical signal volume, category
  coverage and improvement — never login or activity counters.
- Component weights come from the active policy and sum to a 0–100 score rounded
  to two decimals.
- Evidence time is accepted only as a canonical UTC `YYYY-MM-DD HH:MM:SS`
  string.
- A repeated identical evidence key is reported as a duplicate and never
  scores twice.

`medal_recalculate()` locks the learner, reads evidence and score inside the
same transaction, writes `medal_skill_scores` and an appended
`medal_score_changes` row when the score changed. Inactivity is not an input,
so a missing event never lowers a score or revokes a rank. When automatic
promotion is enabled (requires product approval) it promotes at most one rank
per recalculation through `medal_assign()`, which stores the score,
policy version and evidence references on the history row.

## 5. Read model and UI

`medal_read()` keeps every existing key and adds:

- `score`, `skill`, `progress`, `next_rank`, `policy_version`,
  `evaluation_status`.

`medal_read()` history entries now include `previous_score`, `new_score`,
`policy_version` and `evidence_refs`; earned ranks also include ranks held
earlier in history.

The realm overview (`dashboard/gamification`) shows, when a policy exists:

- current rank artwork and title,
- the server-calculated Skill Score out of 100 (Persian digits),
- the next rank's progress bar, remaining score and per-category prerequisites
  (met/unmet),
- an honest empty state before any verified evidence,
- a note that XP, NEXA and specialist badges are not inputs,
- a top-rank state when the learner holds the highest rank.

The UI reads only `medal_read()`; no value is hardcoded client-side. When no
policy/progress exists the previous rank display and the inactive-evaluation
note are shown instead.

## 6. Promotion notifications

`src/notifications.php` adds a `medal` feed source that lists only genuine
promotions (`new_rank.rank_order > previous_rank.rank_order`) from
`user_medal_history`, not the initial Copper row. Reading a notification or
mark-all-read stores a row in `medal_promotion_reads`; another learner cannot
mark someone else's promotion read. The feed's unread badge counts these rows
like other sources.

## 7. Security and invariants

- No HTTP route writes a rank, evidence, score or policy.
- All rank writes still pass through `medal_assign()`; `assigned_by` is
  `system` or `admin` and admin assignment still requires an active admin.
- Learner row locks serialize concurrent recalculations and promotions in both
  SQLite and MySQL paths.
- Initialization never overwrites an existing/higher rank.
- Client-supplied event payload values are cross-checked against stored domain
  rows.
- Evidence and history are append-only in normal operation; score changes keep
  the policy version they were calculated under.
- XP, NEXA, badge counts and login activity are never read by the engine.

## 8. Verification

| Check | Result |
| --- | --- |
| PHP lint of every changed PHP file | VERIFIED |
| `medal-engine` suite | VERIFIED — all checks pass |
| `tiers-medals`, `medal-proposal`, `gamification-ui` (270 UI checks), `badges`, `badge-selection`, `nexa`, `xp`, `gamification-events`, `observability` | VERIFIED — 10/10 suites pass on server SQLite |
| `tools/test_core_schema.py` | 16/17 pass; one pre-existing failure in the legacy `activities` migration test (also fails on the baseline commit, unrelated to task 05) |
| MySQL migration execution | **NOT VERIFIED** — no MySQL server available |
| Browser-level visual/responsive inspection | NOT VERIFIED — browser automation is not permitted; stylesheet and HTML contracts are covered by the UI suite |
| Production/staging deploy | Not performed in task 05; production stays on the previous commit |

Automatic promotion remains **REQUIRES PRODUCT APPROVAL**.
