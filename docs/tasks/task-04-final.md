# Task 04 final — Gamification redesign, identity, NEXA wallet and integration

Date: 2026-12-15. Branch `dev`. Staging: `http://62.60.191.247:8080`.
Production `/var/www/noventix` untouched (no 04-final files, no migration 042,
no `featured_order` column).

Labels: **IMPLEMENTED**, **VERIFIED**, **NOT VERIFIED**, **BLOCKED**,
**REQUIRES PRODUCT APPROVAL**.

## 1. Audit

Baseline `ef1dd24` (task 04-C): PHP 8.2 native, server-rendered views, no
React/Vite/MUI in this repository. Existing pieces reused: `src/xp.php`,
`src/levels.php`, `src/gamification.php` (20 achievements, claim flow),
`src/badges.php` + `badge_definitions`/`user_badges`, `src/medals.php` +
`medal_ranks`/`user_medals`/`user_medal_history`, `src/nexa.php` +
`nexa_transactions`, `src/skill_profile.php`, `src/community_*.php`,
`src/views.php` panel/nav/assets. No duplicate systems were created.

## 2. Final architecture

* Three independent destinations: `dashboard/gamification/progress` (پیشرفت من,
  unchanged), `dashboard/gamification` (قلمرو من), `dashboard/gamification/nexa`
  (کیف پول NEXA, new independent route + nav entry); `dashboard/gamification/achievements`
  remains the separate achievements page.
* Four systems stay independent: XP/levels, achievements, specialist badges,
  global skill medal. NEXA is a separate ledger.

## 3. Migrations / database

* `database/migrations/042_badge_selection.{sqlite,mysql}.sql`: additive
  `user_badges.featured_order` (1..7 or NULL) + index
  `idx_user_badges_featured`; no new table.
* `database/schema.{sqlite,mysql}.sql` carry the column for fresh databases.
* `database/connection.php` applies 042 on connect when the column is absent
  (column-based mark), then ensures the SQLite index. Base schema deliberately
  does not create that index (it would fail on a pre-042 database).
* Staging backup before migration:
  `/var/backups/noventix-staging-pre-04f-20261215152158.sqlite`
  (`PRAGMA integrity_check` → `ok`; counts users 6, xp_transactions 9,
  user_badges 5, badge_definitions 8, user_medals 1, user_medal_history 1,
  nexa_transactions 1).
* MySQL migration written in MySQL syntax, statically reviewed: **NOT VERIFIED**
  (no MySQL server on the host).

## 4. APIs

* `GET /gamification/nexa?filter=all|incoming|outgoing&from=&to=&page=&per_page=`
  — filtered history, 422 on invalid filters; summary unchanged.
* `GET /gamification/nexa/transaction/{id}` — own transaction detail, 404 for
  missing/foreign id, 401 unauthenticated.
* `POST /badges/selected` — CSRF-protected, uses the signed-in user id only,
  calls `badge_selection_save()`; redirects to `member/{id}#featured-badges`.
* Existing read APIs (`/gamification/badges`, `/gamification/medal`, etc.)
  unchanged; profile/community data now include `medal`, `selected_badges`,
  `author_medal`.

## 5. UI

* قلمرو من: hero (name, level, XP, next-level progress, medal, badge count,
  NEXA balance), «مسیر رشد در یک نگاه» rail, XP + NEXA cards, vertical 7-stage
  medal progression (earned artwork / current purple stage & artwork / future
  chain-lock over the medal area / no-medal empty state), «نشان‌های تخصصی من»
  earned-only grid, no achievements display.
* Skill profile: header medal block (name right, medal left), «نشان‌های منتخب»
  manager (select/remove/reorder/save) for owner and public display for
  visitors when selected; no achievements on the public profile.
* Community: medal above learner cards (`/learners`), medal chips on feed
  posts, member rows and suggestions; nothing when no medal.
* NEXA wallet: header, hero with real 3D wallet artwork, balance, status, three
  stats, filter tabs + date form, pagination, history list, detail side panel
  (bottom drawer on mobile) fetched from the detail API, selected-row highlight,
  empty/loading/error states, responsive RTL.

## 6. Assets (actual paths)

* Medals: `public/assets/gamification/medals/{copper,bronze,silver,gold,platinum,diamond,titanium}_medal.webp`
* Badges: `public/assets/gamification/badges/{python_alchemist,neural_architect,data_explorer,bug_hunter,analytical_mind,future_builder,challenge_conqueror}.webp`
* Currency: `public/assets/gamification/currency/nexa_coin.webp`
* Wallet artwork: `public/assets/gamification/currency/nexa_wallet.jpg` (from
  `uploads/photo_1_2026-12-15_17-45-58.jpg`, original bytes, 1193×853)

## 7. Automatic medal evaluation

Read-only proposal (`src/medal_evaluation.php`,
`database/seeds/gamification/medal-evaluation-proposal.php`,
`tools/gamification_medal_simulation.php`). Criteria/weights/thresholds are
documented in `docs/gamification/gamification-medal-evaluation-proposal.md`.
`medal_auto_enabled` stays `0`; no real medal was modified. Staging simulation:
all 6 learners score 0, suggested none; user 9's manual silver fixture stays
silver. **REQUIRES PRODUCT APPROVAL** before activation.

## 8. Security

* Ownership: every NEXA read/detail uses the session user id; a foreign
  transaction id returns 404; badge selection is scoped to the session user and
  only earned approved specialist badges.
* CSRF on the selection POST; output escaped with `h()`/`fa()`; wallet JS uses
  `textContent` only; no balance writes over HTTP; financial values server-side.
* Race/duplicate: badge selection runs in one transaction; NEXA idempotency
  unchanged.

## 9. Verification

| Check | Result |
| --- | --- |
| PHP lint of changed files (server) | VERIFIED |
| Targeted suites `nexa gamification-ui badge-selection medal-proposal` | VERIFIED — 4/4 pass |
| Affected suites after connection fix (`badges tiers-medals nexa gamification-ui badge-selection medal-proposal`) | VERIFIED — 6/6 pass |
| Full regression (`tools/tests/run.sh`) | VERIFIED — 90 suites, 84 passed, 6 failed; failures are the pre-existing environment failures: `editor-capabilities`, `terminal`, `terminal-ui`, `terminal-security`, `help`, `concurrency` |
| Staging deploy + migration 042 + assets 200 | VERIFIED |
| Staging public pages `/member/7`, `/member/9`, `/learners`, `/community` | VERIFIED (medal on 9, none on 7; card medal on 9; API 401 unauthenticated) |
| Staging panel render smoke (CLI rendering as www-data, users 7 and 9) | VERIFIED — 37/37 checks |
| Responsive layout | NOT VERIFIED visually (no browser automation permitted; CSS breakpoints 1080/900/820/720/430 reviewed and tests assert their presence) |
| Mahdi Nakhaei (user 7) on staging | VERIFIED — real account has 0 NEXA, no medal, no specialist badge: empty wallet text, seven locked medal stages, premium empty states; no fabricated data |
| Staging fixtures (user 9 + temporary python-alchemist badge) | VERIFIED — silver current stage, earned/locked split, wallet balance 50 and transaction detail, filters, featured badge own/visitor profile; fixture removed afterwards and verified restored |

## 10. Remaining limitations / approvals

* Automatic medal evaluation (formula, weights, thresholds): REQUIRES PRODUCT APPROVAL.
* NEXA earning/spending rules: still inactive (unchanged from 04-C).
* MySQL execution: NOT VERIFIED.
* Browser-level visual/responsive verification: NOT VERIFIED (environment
  prohibits browser automation).
* Full staging flows requiring authenticated HTTP sessions were exercised by
  rendering the real views and endpoints through the staging application stack
  as `www-data`, not by a browser.
