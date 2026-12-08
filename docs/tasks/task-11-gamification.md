# Gamification — XP, levels, achievements and notifications

Date: 2026-12-05. Live host: `noventix.ir` (`/var/www/noventix`, PHP 8.2, SQLite at
`storage/noventix.sqlite`). Branch: `dev`.

## What existed before

- XP was **derived**, never stored: every total was `SUM(project_completions.xp)`
  (`lp_xp()`, `skill_profile_for()`, the learner directory, the admin user
  detail and the analytics card). Only a graded challenge award wrote a row.
- Levels came from `SKILL_LEVELS` in `src/skill_profile.php` and were already a
  single source; there was no ledger, no achievement table and no per-user
  notification read state.
- The panel's "پیشرفت و امتیازها" page (`lp_progress_view`) listed the
  completions as plain cards. The header had no level, XP or bell.
- Messages and support replies already had their own `read_at` columns. The
  support module's comment said the platform has no per-user notification
  table; its badge surface was the unread count.

## What was built

### Data (migration `029_gamification` + both base schemas)

| table | purpose |
| --- | --- |
| `xp_transactions` | one row per award, `UNIQUE(user_id, source, source_key)`; the only source of a total |
| `user_achievements` | one row per collected achievement, `PRIMARY KEY(user_id, achievement_key)` |
| `notification_reads` | read state for **comment** notifications only; messages and support keep their own `read_at` |

The migration backfills the ledger from `project_completions` with
`INSERT OR IGNORE … SELECT`, keeping `created_at = completed_at`, so no total
changed when the ledger arrived. `db()` runs the same idempotent backfill only
while the receipt count is larger than the award count.

### XP and level

`src/gamification.php` owns the ledger (`learner_xp`, `learner_xp_award`) and
`skill_level()` remains the only level rule. `lp_grant()` writes the ledger row
in the same transaction as the `project_completions` receipt; `lp_xp()` now
delegates to `learner_xp()`, and the profile, directory, admin and analytics
figures read the ledger. A challenge that was already awarded cannot be awarded
again even if its receipt row is removed.

### Achievements (20, all measurable from stored rows)

`ACHIEVEMENTS` in `src/gamification.php`. Metrics: verified lessons (same quiz
hash rule as the course path), graded challenges, workspace projects created and
run successfully, successful runs, datasets imported, completed courses,
first-try challenges (first assessment run per project), catalogue topics
(`Machine Learning` → AI, `Data Analysis` → data), community posts and replies,
streak, comeback, night activity (00:00–06:00 site time, UTC) and total XP.

`کدنویس مستقل` is **not** shipped: the platform has no valid criterion for
"built without a ready-made solution", and the page says so.

Claiming re-evaluates the condition inside one transaction under the learner's
lock, reads the reward from the catalogue, and is guarded by the primary key.
The endpoint (`POST /achievements/claim`) is CSRF-checked by `handle_post()`,
accepts only `key`, and is throttled per session (12/minute).

### Header

`panel_nav()` now renders, between the site link and the account block: a level
badge with a hover/focus popover (level, XP, bar to the next level, remaining
XP), the XP figure, and the bell with its unread count. The site link, the
divider and the account block are unchanged; no height was added.

### Notifications

`src/notifications.php` builds one feed from the sources that exist: unread
direct messages (grouped per sender), unread support replies, replies under the
learner's own posts, and completed achievements waiting to be collected. Read
state is written to the row that owns it. A source with no real event is absent,
not faked. The bell panel shows title, excerpt, relative time and read state,
marks one or all read through the server, and links to the page that owns the
event.

### Page

`dashboard/gamification` renders «دستاوردهای من» — the achievement grid with
five filters — and `dashboard/gamification/progress` renders «پیشرفت من»: the
level summary, eight figures and three charts. A compact switch at the top of
both pages links the two. A chart with fewer than two points of data shows an
explanatory empty state instead of a row of zeroes. Bars are painted from
`data-value` by `panel.js`, so the percentage is also printed as text.

### Refinement pass (copy, type, hover)

- The card field is labelled «معیار تکمیل» everywhere (card, disabled-button
  tooltip, section lead, claim error, achievement notification). Each card now
  carries two different facts: the description motivates, the criterion states
  a number or a time window (`tools/test_gamification.py` asserts they are never
  equal or nested and that every criterion contains a digit).
- The progress page sets its own type steps under `.gm` — figures at 40–50px,
  labels at 17px, hints and axes at 16px, chart titles at 26px — and its page
  title uses the new optional `panel_head(..., $variant)` with
  `.panel-heading--display`; no other panel page changes size. Mobile drops the
  figure step to 36px and keeps the chart labels at 13px.
- Hover is a surface change: a faded tint layer (`::after`, because gradients
  are not animatable), a soft shadow, a 4px lift and a scaled icon. Locked cards
  get a neutral raised surface and no accent; in-progress cards brighten the
  meter; claimable cards scale the XP figure and deepen the button shadow;
  claimed cards ring the gold icon. All of it is inside
  `@media (hover: hover) and (pointer: fine)`, with `:focus-within` giving
  keyboard users the same surface, and `prefers-reduced-motion` removing every
  transform. The card keeps its box size, so nothing around it moves.

## Tests

- `tools/test_gamification.py` — 46 checks: catalogue shape and copy, ledger-only
  totals, claim ordering and locking, request shape, CSRF placement, schema
  constraints, migration idempotency, header order, accessible names, page copy,
  empty states, scripted claim, the `.gm` type scale, the per-state hover rules
  and the reduced-motion block.
- `tools/test_core_schema.py` — the table count was stale (39); it now matches
  the 50 tables both engines declare, and asserts the three new tables.
- Real behaviour on a copy of the production database (`outputs/gm_harness.php`,
  39 checks): project-award and achievement-award parity, card states from real
  data, claim once / refuse twice / refuse locked / refuse unknown, feed and read
  ownership, rendered page and shell header, the «معیار تکمیل» label on every
  card, the copy split and a brand-new account's empty states.
- Concurrency (`outputs/gm_race.php`): two processes claiming the same card at
  the same instant — six runs, each with exactly one award, one `already`
  answer and one row.
- `tools/tests/tests-responsive-audit.php` — 617 cascade checks at
  320/375/430/768/1024/1366/1440, all passing, including the 13px literal floor
  (the bell badge moved from 12px to 13px).
- `tools/tests/test_design_system.py` — 32 checks, all passing.

## Production

Deployed 2026-12-05 15:55 UTC; backup `pre-gamification-20261205-155452.tar.gz`
and `noventix-20261205-155452.sqlite`. The schema created the three tables and
the comment index on the first request; the ledger was empty because production
has no project completions yet. A real signed-in session then collected five
achievements (15:56–15:57), each `POST /achievements/claim` answering 200 and
writing exactly one ledger row; the database holds five `user_achievements`
rows and 430 XP. A token-less POST answers 419 and writes nothing. `/`,
`/courses`, `/projects`, `/login`, `/glossary` return 200 and
`/dashboard/gamification` redirects to login as expected; no 5xx in the log.

The refinement pass was deployed 2026-12-05 16:24 UTC (backup
`/var/backups/noventix/refine-20261205-162357.tar.gz`): `php -l` clean on all
four files, the 39-check harness green on a copy of the production database,
`/assets/panel.css` serving the new rules at 200, and the responsive audit at
617/617 against the deployed stylesheet. No schema or data change was involved.

## Not verified

Browser automation is prohibited here, so layout, hover states and the bell's
animation were not observed in a browser. The strongest substitute used was the
server-rendered markup (structure, order, ARIA attributes, data hooks), the
cascade audit at seven widths, and the script's syntax check; visual acceptance
is **not** claimed.

