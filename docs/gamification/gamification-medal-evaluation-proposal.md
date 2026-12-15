# Proposed automatic medal evaluation — REQUIRES PRODUCT APPROVAL

**Built in task 04 final (read-only, NOT ACTIVE).** The product direction
approves automatic medal evaluation, but the formula, weights and thresholds
still require product approval. This proposal is an architecture plus a
simulator; it cannot change a medal and nothing calls it in production traffic.

| Item | Value |
| --- | --- |
| Proposal data | `database/seeds/gamification/medal-evaluation-proposal.php` (`proposal_id: medal-evaluation-v1`, `version: 1`, `status: proposed`, `approved: false`, `active: false`) |
| Module | `src/medal_evaluation.php` (no INSERT/UPDATE/DELETE, no handler registration, no `medal_assign` call) |
| Operator CLI (read-only) | `tools/gamification_medal_simulation.php` (`proposal`, `--user=<id>`, `--json`) |
| Activation switch | `gamification_config.medal_auto_enabled` — stays `0`; `medal_evaluation_is_active()` is false |
| Tests | `tools/tests/tests-medal-proposal.php` (`medal-proposal` suite) |

## Architecture

1. **Evidence** — `medal_evaluation_evidence($userId)` reads the existing
   `learner_achievement_metrics($userId, true)` counters (verified work, not
   claimed achievements). No new counter table.
2. **Scoring** — `medal_evaluation_score($evidence, $proposal)` computes
   `Σ weight × min(1, value / target) / Σ weight × 100`, rounded to an integer
   0..100, and returns a per-criterion breakdown (value, target, weight, points,
   ratio).
3. **Thresholds** — `medal_evaluation_rank_for_score($score)` returns the
   highest approved rank whose minimum score is reached, or `null` below the
   first threshold (no default Copper).
4. **Simulation** — `medal_evaluation_suggest($userId)` and
   `medal_evaluation_simulate($userIds)` return `score`, `breakdown`,
   `suggested_rank`, the `current_rank` actually stored, and
   `proposed: true, active: false, proposal_id, proposal_version`.
5. **Future activation (not built)** — once approved, an event-engine handler
   would call the existing `medal_assign_authorized()` /
   `medal_assign()` path with an audit row; reassessment and history would
   reuse `user_medal_history`. Wiring it requires a separate approved task.

Versioning: a future proposal is a new seed file version (new `proposal_id` or
`version`); comparisons stay possible because results record the version.

## Proposed criteria (XP deliberately excluded — the medal is not the XP level)

| Key | Metric (existing) | Weight | Target |
| --- | --- | --- | --- |
| `verified_projects` | verified projects / challenges | 25 | 8 |
| `verified_lessons` | verified lessons | 15 | 24 |
| `assessment_results` | first-try assessment results | 15 | 10 |
| `technical_output` | successful technical runs | 15 | 60 |
| `project_breadth` | distinct projects run | 15 | 8 |
| `progression` | active days | 15 | 30 |
| **Total** | | **100** | |

## Proposed rank thresholds

| Order | Rank | Persian | Min score |
| --- | --- | --- | --- |
| 1 | copper | کارآموز | 8 |
| 2 | bronze | در حال رشد | 18 |
| 3 | silver | توانمند | 30 |
| 4 | gold | حرفه‌ای | 44 |
| 5 | platinum | پیشرفته | 58 |
| 6 | diamond | نخبه | 72 |
| 7 | titanium | استثنایی | 86 |

The thresholds are intentionally demanding: reaching Titanium requires near
full evidence on every criterion.

## Staging simulation (2026-12-15, read-only, `--json`)

Run as `www-data` against `/var/www/noventix-staging/storage/noventix.sqlite`
before/after migration 042. No medal row, history row or config value changed.

| User | Name | Score | Suggested | Current (stored) |
| --- | --- | --- | --- | --- |
| 1 | Staging Probe | 0 | none | none |
| 2 | Staging Probe | 0 | none | none |
| 3 | Staging Probe | 0 | none | none |
| 4 | Staging Probe | 0 | none | none |
| 7 | مهدی نخعی | 0 | none | none |
| 9 | Staging Badge Learner | 0 | none | silver (manual fixture, untouched) |

All staging learners have zero verified-project/assessment evidence, so the
proposal suggests no rank for anyone and would not revoke or duplicate the
existing manual fixture. A populated simulation can be run later with
`php tools/gamification_medal_simulation.php --user=<id>` once real evidence
exists (or in the throwaway fixture database of `tests-medal-proposal.php`).

## Status

* Evaluation architecture, proposal data and simulator: **IMPLEMENTED**.
* Scoring math and the no-write guarantee: **VERIFIED** (SQLite suite).
* Staging simulation: **VERIFIED** (read-only on staging data).
* Automatic medal changes in the application: **NOT ACTIVE / REQUIRES PRODUCT
  APPROVAL** — formula, weights and thresholds need sign-off before wiring.
