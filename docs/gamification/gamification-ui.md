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

## Task 04 final — realm, identity and the independent NEXA wallet

The final completion pass kept the four systems independent and turned the
overview into **قلمرو من** (My Realm) and the wallet card into a standalone page.
The previous section describes the 04-C baseline; this section supersedes its
route list, sidebar labels and overview sections.

### Final navigation (three independent experiences)

| Route | Label | Purpose |
| --- | --- | --- |
| `dashboard/gamification/progress` | پیشرفت من | Existing progress report — unchanged |
| `dashboard/gamification` | قلمرو من | Gamification and skill-identity centre |
| `dashboard/gamification/nexa` | کیف پول NEXA | Independent wallet page |
| `dashboard/gamification/achievements` | دستاوردهای من | The 20-achievement catalogue and claim flow — unchanged and still reachable, but no longer summarised on قلمرو من |

Sidebar entries and the page tab switch (`gamification_switch()`) use the same
four labels. Gamification pages remain full page loads, outside
`PANEL_SPA_SECTIONS`.

### قلمرو من

* **Hero** — `.gmv-hero` with the three.js canvas, the learner's name from
  `users.name`, level, XP and progress to the next level from
  `learner_progress_summary()`, and three facts: current medal
  (`medal_current()`), earned specialist badges out of seven, NEXA balance
  (`nexa_summary()`). Not a row of tiny stat cards.
* **«مسیر رشد در یک نگاه»** — `.gmr`: one rail with five nodes (level, XP,
  medal rank, specialist badges, NEXA) that link to the detailed sections.
* **XP card** — level, XP progress bar, recent XP ledger entries, link to
  پیشرفت من. **NEXA card** — coin artwork, real balance, totals, recent
  movements, link «رفتن به کیف پول NEXA», exact empty text.
* **Medal progression path** — `.gmp__path` renders all seven approved ranks as
  connected vertical stages (`.gmp__stage`, `data-gmp-stage`, `data-state`):
  * earned (`is-earned`) — original coloured artwork, earned status label;
  * current (`is-current`) — original coloured artwork, brand-purple stage
    number, current indicator, never a lock;
  * future (`is-locked`) — rank name and number stay readable, the medal area
    shows the metallic chain-lock treatment (`gmp__art--lock` with the `chain`
    and `lock` icons) instead of the full-colour medal.
  A learner without a medal gets the premium empty state
  «هنوز رتبه‌ای برای تو ثبت نشده است» and seven locked stages; Copper is never
  assigned and no medal artwork is rendered. Rank history is shown when present.
* **«نشان‌های تخصصی من»** — earned approved specialist badges only (original
  artwork with `object-fit: contain`, Persian/English title, earned date, counter
  out of seven). Unearned badges render nothing; there are no tiers. The
  achievements summary was removed from this page while the achievements page,
  records, claim API and tables stay intact.

### Selected badges in the skill profile

* «نشان‌های منتخب» on the learner's own skill profile (`member/{id}` when signed
  in as the owner) lists the earned specialist badges as checkboxes plus a
  display-order input (`selected[]`, `order[KEY]`), posted to
  `POST /badges/selected` with CSRF.
* Persistence: `user_badges.featured_order` (migration
  `042_badge_selection.{sqlite,mysql}.sql`, 1..7 or NULL) — no new table.
  `badge_selection_save()` validates ownership/earned/specialist membership,
  rejects duplicates and writes the whole selection in one transaction.
* Visitors see the «نشان‌های منتخب» section only when the learner selected
  something; a learner without a selection has no public section.
* Public profile header: full name on the right, the current global medal on
  the left (`profile_medal_block()`, `data-profile-medal`). A learner without a
  medal gets no medal block and no placeholder. Achievements are not shown
  publicly.

### Community integration

* Learner cards (`/learners`, `.lv-card__medal`) show the user's medal artwork
  above the card before the avatar when the backend returns a medal
  (`learner_directory()` / `medal_map_for_users()`); no fake medal otherwise.
* Feed posts, member rows and follow suggestions show the same `profile_medal_chip()`.
* Community data carries `medal` / `author_medal` as `{key, order, title,
  title_en}` or `null`.

### NEXA wallet page (`src/nexa_views.php`, `nexa-wallet.css`, `nexa-wallet.js`)

Header «کیف پول نکسا» + «دارایی دیجیتال شما در اکوسیستم نوونتیکس». Hero
`.nxw-hero` uses `assets/gamification/currency/nexa_wallet.jpg` (the supplied
3D artwork, copied unchanged from the upload, original 1193×853, `object-fit:
contain`), NOVENTIX and NEXA identity, «موجودی قابل استفاده», the server
balance (`nexa_summary()`) and status «کیف پول فعال». Below it, three cards:
«موجودی فعلی»، «مجموع دریافتی»، «مجموع مصرف‌شده».

History «تاریخچه تراکنش‌ها» lists `nexa_read()` rows with icon, title (reason),
date (Jalali + time), category and flow labels, signed amount and backend status
«موفق». Filters همه/دریافتی‌ها/مصرف‌شده‌ها are links (`?filter=`) and the date
form (`from`, `to`) plus pagination (`page`) are server-rendered through
`nexa_list_filters()`; a filtered empty list reads «تراکنشی با این فیلتر پیدا
نشد», while a truly empty wallet shows the exact «هنوز تراکنشی در کیف پول نکسا
ثبت نشده است.».

Selecting a row (`?entry=ID`, also via `replaceState` + `fetch` on the detail
endpoint `GET /gamification/nexa/transaction/{id}`) opens the detail panel
(side panel on desktop, bottom drawer on ≤720px) with amount, flow, title,
category, status, date, source, reason and reference
(`NEXA-000001`). The selected row is highlighted. Close button and Escape
close it. Loading uses `.nxw-skeleton` placeholders; an API failure renders
`.nxw-error` and never shows a zero balance as a substitute. All values are
server-rendered; the script only fills text nodes with `textContent`.

### Styling and responsiveness

`gamification.css` adds the realm rules, `community-profile.css` the profile
header/featured styles, `learners.css` the card medal, and `nexa-wallet.css`
the wallet with breakpoints at 1080/900/720/430px, RTL layout throughout,
reduced-motion support and no `grayscale` rule (locked medals use the chain-lock
art, not a desaturated image). Assets are versioned by mtime through
`$assetVer` in `src/views.php`.
