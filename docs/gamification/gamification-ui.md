# Gamification UI

**Built in task 04-C.** The learner-facing gamification surface is rendered by
`src/gamification_views.php` and styled by `public/assets/gamification.css`
(motion: `public/assets/gamification.js`). It consumes the existing PHP domain
modules directly (the same functions behind the JSON APIs); the views never
compute a level, an XP balance, an award or a NEXA balance.

## Pages and routes

| Route | View | Purpose |
| --- | --- | --- |
| `dashboard/gamification` | `gamification_overview_page()` | Central overview: level/XP, medal, specialist badges, NEXA wallet, achievements summary, recent XP activity |
| `dashboard/gamification/achievements` | `gamification_page()` | The existing 20-achievement catalogue and claim flow (unchanged markup and hooks) |
| `dashboard/gamification/progress` | `gamification_progress_page()` | The existing progress report (summary, figures, charts) |

The three destinations share one tab switch (`gamification_switch()`) rendered
as `.gm-jump` links. Gamification pages load as full page loads: they carry
their own stylesheet, motion script and (overview only) the home page's three.js
scene, so they are not part of `PANEL_SPA_SECTIONS`.

Sidebar entries (learner): «گیمیفیکیشن من» → overview, «دستاوردهای من» →
achievements, «پیشرفت من» → progress. Achievement notifications link to the
achievements page so the claim button is on screen.

## Sections of the overview

1. **Hero** — dark brand surface (`#171321`) with the rotating three.js
   wireframe (`<canvas data-three-scene>`, `three.min.js` + `three-scene.js`,
   same scene as the home page), large headline and five live tiles: level, XP,
   earned specialist badges, medal rank, NEXA balance.
2. **XP and level** — `learner_progress_summary()` for level, total XP, progress
   percentage, remaining XP and next-level threshold; `xp_history()` for the
   last five ledger movements with Persian labels.
3. **Global skill medal** — `medal_read()`: current rank artwork and titles, or
   an honest empty state; the seven approved ranks in order (text only, current
   rank highlighted); history when present.
4. **Specialist badges** — `badge_list($userId, ['kind'=>'badge'])` filtered to
   the seven approved slugs; earned badges only, with their original artwork.
   No tiers, levels, locked silhouettes or placeholders are rendered.
5. **NEXA wallet** — `nexa_read()`: coin artwork, derived balance, lifetime
   credited/debited totals, last five ledger movements with earned/spent
   distinction. No purchase, spend or claim button.
6. **Achievements summary** — received count out of 20, progress bar, claimable
   count when the backend computes one, link to the claim page.

Every section has a rendered empty state; without JavaScript the page is complete
and static (bars are painted by `panel.js` through `data-gm-bar`, and the
progressive motion script only adds a reveal/tilt).

## Specialist badges — no tiers, earned-only artwork

Approved identities and artwork:

| Slug | Persian | English | Artwork |
| --- | --- | --- | --- |
| `python-alchemist` | افسونگر پایتون | Python Alchemist | `assets/gamification/badges/python_alchemist.webp` |
| `neural-architect` | معمار هوشمند | Neural Architect | `assets/gamification/badges/neural_architect.webp` |
| `data-explorer` | کاوشگر داده | Data Explorer | `assets/gamification/badges/data_explorer.webp` |
| `bug-hunter` | شکارچی باگ | Bug Hunter | `assets/gamification/badges/bug_hunter.webp` |
| `analytical-mind` | ذهن تحلیل‌گر | Analytical Mind | `assets/gamification/badges/analytical_mind.webp` |
| `future-builder` | سازنده آینده | Future Builder | `assets/gamification/badges/future_builder.webp` |
| `challenge-conqueror` | فاتح چالش | Challenge Conqueror | `assets/gamification/badges/challenge_conqueror.webp` |

Rules held by the view:

* an earned badge shows its full-colour file; an unearned badge shows no image
  and no placeholder (the card is not rendered);
* the section shows the earned count out of 7 and the earned cards only;
* the badge items exposed to the view (`gamification_specialist_badges()`) carry
  no `current_tier`, `earned_tiers` or `available_tiers` field;
* tier tables and the existing tier API payloads remain in the backend for
  backward compatibility and are not deleted; the new UI simply never reads or
  prints them;
* a badge definition outside the seven approved slugs (legacy definitions) is
  not part of the specialist section;
* `gamification_artwork_url()` returns `null` for a missing file, so a missing
  asset is omitted instead of rendering a broken image.

## Medal artwork

| Rank | Persian | English | Artwork |
| --- | --- | --- | --- |
| `copper` | کارآموز | Copper | `assets/gamification/medals/copper_medal.webp` |
| `bronze` | در حال رشد | Bronze | `assets/gamification/medals/bronze_medal.webp` |
| `silver` | توانمند | Silver | `assets/gamification/medals/silver_medal.webp` |
| `gold` | حرفه‌ای | Gold | `assets/gamification/medals/gold_medal.webp` |
| `platinum` | پیشرفته | Platinum | `assets/gamification/medals/platinum_medal.webp` |
| `diamond` | نخبه | Diamond | `assets/gamification/medals/diamond_medal.webp` |
| `titanium` | استثنایی | Titanium | `assets/gamification/medals/titanium_medal.webp` |

The uploaded file for platinum was named `paltinum_medal.webp`; it was copied
to the approved `platinum_medal.webp` name without re-encoding. Medal artwork
is rendered only for ranks the learner has held (current rank and history).
A learner with no assigned rank sees the empty state and no Copper image.
`medal_ranks.artwork_ref` remains NULL; the rank-key → file mapping lives in the
view (`GAMIFICATION_MEDAL_ARTWORK`).

## NEXA artwork

`assets/gamification/currency/nexa_coin.webp` — the coin icon next to the
balance and in the hero tile.

## Asset format

The approved artwork arrived as WebP (677–865 px squares, transparent). The
files were copied byte-for-byte from `uploads/` to
`public/assets/gamification/{badges,medals,currency}/` (no `.png` conversion,
no re-encoding, no generated substitutes). CSS keeps `object-fit: contain` on
every artwork surface and consistent square boxes per category.

## Motion and 3D

* Overview hero: the home page's 3D wireframe scene, pointer tilt
  (`--gmv-tx` / `--gmv-ty`), soft purple/gold glow.
* Cards reveal with a staggered `IntersectionObserver` animation when motion is
  allowed; bars animate through the existing `panel.js` `data-gm-bar` hook.
* `prefers-reduced-motion: reduce` disables the scene tilt, reveals and
  transitions. Without `gamification.js` the page is fully visible.

## Responsiveness

Breakpoints at 1080px (hero tiles 3 columns), 900px (single-column grid),
720px (two-column tiles, stacked medal card, wrapping activity rows, smaller
badge grid, touch-friendly 44–48px links) and 430px (single-column tiles,
badge grid and wallet facts). All grid children carry `min-inline-size: 0`;
the hero clips its scene, so no horizontal overflow is introduced.

## APIs behind the page

| Data | Module | JSON endpoint |
| --- | --- | --- |
| XP & level | `src/xp.php`, `src/levels.php`, `src/gamification.php` | `GET /gamification/summary`, `GET /gamification/history` |
| Achievements | `src/gamification.php` | `POST /achievements/claim` |
| Specialist badges | `src/badges.php` | `GET /gamification/badges`, `GET /gamification/badges/summary` |
| Medal | `src/medals.php` | `GET /gamification/medal` |
| NEXA | `src/nexa.php` | `GET /gamification/nexa` |

The overview renders the same functions server-side; it makes no extra
client-side fetch, so there are no duplicate requests and no second source of
truth.
