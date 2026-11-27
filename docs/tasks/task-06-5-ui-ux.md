# Task 06.5 — Versioning UI/UX, entitlements and final integration QA

Scope: the user-facing versioning experience — version history, the commit
list, commit details, the comparison bar, the change summary, the file diff and
the Free/Pro state — built on the T06.1–T06.4 services without changing their
contracts. Restore belongs to T07 and was not touched.

## Audit

| Area | Existing implementation | Evidence | Assessment |
|---|---|---|---|
| Snapshot engine (T06.1) | content-addressed blobs, manifest digest, verified reads | `src/workspace_versions.php`, `workspace-versions` suite | PASS — untouched; the panel only reads its answers |
| Commit registration (T06.2) | `ws_version_commit()`, retry-safe `commit_key`, short reference | `workspace-commits` suite | PASS — untouched |
| Commit list and detail (T06.3) | `ws_version_commits()` (paged), `ws_version_commit_detail()` (verified snapshot) | `workspace-history` suite | PASS (service) |
| History tabs | two real tabs, meanings preserved | `src/workspace_views.php:545` | GAP — tabs and the refresh button stayed visible under a locked plan, where both lead only to the same notice |
| Commit refresh | header button | `workspace.js` `showPane()` | GAP — on the commits tab it reloaded only when the list had never loaded, so it looked dead after a successful load |
| Commit detail actions | none | — | MISSING — no route back to the list, no route from a commit into the comparison |
| Comparison bar (T06.4) | two native selects mirrored into the shared dropdown | `nv-select.js` | GAP — a value set by script never reached the styled trigger, so "compare from this commit" left the visible field on the old commit |
| Comparison result | counts, filters, file list, diff | `workspace.js` `renderCompare*` | GAP — no older/newer marking, and every filter/file re-render dropped keyboard focus |
| Rendering path | one docked pane `#ws-pane-versions` inside `.ws-bottom__body` | `src/workspace_views.php:545` | PASS — every `ws-` class the pane uses is defined in `public/assets/workspace.css` only (checked mechanically: 119 classes, 0 unstyled) |
| Design tokens | `--ws-*` on `.ws-shell` mapped to the brand values (#6A0DAD, #708090, #B8860B, #F5F5F5) | `workspace.css:1` | PASS — reused, no second token layer |
| Default-styled controls | native `<select>` in the comparison bar | `workspace.css` | GAP — OS chrome visible; the styled trigger was 36px and 13px |
| Loading feedback | `animation:ws-spin` on three status lines | `workspace.css` | GAP — the `ws-spin` keyframe was never defined, so the busy ring did not turn |
| Typography | body 15px, metadata 13px | `workspace.css` section G | GAP — metadata sat on the 13px floor and the heading read as a card title |
| Responsive | one `max-width:760px` block | `workspace.css` | GAP — the compare bar wrapped into ragged rows, the lock card and commit facts kept their two columns, nothing addressed ≤430px |
| Entitlements | `entitlement_versions_enabled()` + server gate on every history endpoint | `src/entitlements.php`, `src/workspace_versions.php` | PASS (backend); the UI showed the lock notice but kept the dead tabs |
| Restore | `data-ws-restore-*` panel, T07 scope | `src/workspace_views.php` | OUT OF SCOPE — untouched |

Known failure patterns checked explicitly: the CSS edits are in the stylesheet
the page actually loads (single `workspace.css`, version-bumped), the JS hooks
are asserted against the rendered markup (a test walks every `[data-ws-*]` the
history controller queries and fails if one is absent), and the DOM-double suite
runs the shipped script against the server-rendered page.

## What changed, and why

1. **`public/assets/workspace.css`** — section G (version history) rebuilt:
   panel header with title/lead/tools, segmented tabs, commit rows with an
   accent bar and chevron, commit detail card with a fact grid and a snapshot
   status line, comparison bar with styled fields, swap and primary action,
   versus line with older/newer tags, count chips, filter pills, file rows and
   a code surface (`ws-diff-view` + `ws-diff-lines` with two gutters, a sign
   column and a monospace text column), the Pro lock card, and a `≤430px` block.
   The legacy restore preview was renamed to `ws-diff-pairs` so it can no longer
   collide with the new line list. The missing `@keyframes ws-spin` was added.
2. **`public/assets/workspace.js`** — the wiring defects behind the visuals:
   `setCompareValue()` sets a select and announces it with a guarded `change`
   event (the shared dropdown only mirrors on `change`); the swap and
   "compare from this commit" use it; a `cmpSyncing` flag stops that echo from
   being read as a user choice; `refreshCompareOptions()` disables the
   detail-compare button below two commits; `showHistoryLocked()` hides the tabs
   and the refresh button and `hideHistoryLocked()` restores them; the refresh
   button now reloads whichever view is open (`commitsReload`); commit rows get a
   chevron; detail back/compare buttons restore focus and preselect; filter and
   file lists put focus back on the pressed item; the comparison result marks
   the older and newer side; the diff renders escaped text with line numbers.
3. **`src/workspace_views.php`** — pane class `ws-pane--versions`, a shorter
   lead, the detail's two actions, `role="region" tabindex="0"` on the diff
   surface, and the asset pins `workspace.css?v=33` / `workspace.js?v=34`.
4. **Tests** — `tests-workspace-versions-ui.js` (new, 17 checks) drives the real
   script against the rendered page; `tests-responsive-audit.php` gains a
   per-width block for the versioning dock; `tests-workspace-compare.php` and
   `tests-workspace-history.php` gained hook/asset assertions; `ui-harness.js`
   gained document-level focus/listeners and `dispatchEvent`; `run.sh` registers
   `versions-ui`.

## Type scale

| Element | Before | Now | Basis |
|---|---:|---:|---|
| Panel heading | 20 | 24 | design-system H2; the brief's 22–26 section range |
| Lead / status | 13 | 14 | Body-sm, readable Persian |
| Commit message | 15 | 16 | Body-lg, primary information |
| Commit metadata, references | 13 | 14 | Body-sm / metadata range |
| Detail and compare titles | 17 | 20 | H3 card-group title |
| Facts, entries, paths | 13–14 | 14 | Body-sm; code paths in the mono face |
| Buttons, filters | 14 | 15–16 | button range |
| Selects | 13 | 16 | field size, 44px box |
| Diff code | 13 | 14 | mono, 1.7 line height, LTR |

The pane is a docked panel inside the editor, not a page, so the brief's
page-level targets (28–34px heading) are applied through the design system's
panel level (24/20) instead of a hero scale inside a 260px dock.

## Responsive

Checked by resolving the shipped stylesheet at 320/375/430/768/1024/1366/1440:
the commit body and the compare layout collapse to one column at 760px; the
compare fields take a full row, the swap stays a 44px target beside the primary
button; the lock card and the fact grid stack; the diff keeps a `minmax(0,1fr)`
code column with its own scroll box at every width; at ≤430px the pane padding
tightens, the tabs go full width and the diff gutters narrow to 2rem. Every
width keeps the message at 16px, metadata at 14px, selects at 16px/44px and tabs
at ≥40px.

## Interaction

`0.14s ease` on colour/border/shadow transitions, the tab and row selected
state carried by border + background + accent bar (not colour alone), focus
rings on every control, the busy ring on the status lines, and
`@media(prefers-reduced-motion:reduce)` already disables all transitions and
animations for the shell.

## Entitlements

Backend unchanged and authoritative: both history endpoints and the comparison
endpoints call the same gate and answer 403 for Free; a 403 is turned into the
same lock card, never into raw authorization text. The lock card names the plan,
lists three concrete benefits and links to the existing `/courses#plans` path —
no price, quota or benefit was invented. The tabs and the refresh button are
hidden while locked, so no visible control leads to a dead end. Restore was not
touched.

## Skills

Read and applied from the project's installed inventory: `investigate-first`
(audit before edit), `surgical-patch` (narrowest layer per defect), `code-quality`,
`verify-and-stop` (focused gates, honest pass/fail/unavailable), `brand-foundations`
(brand values and tone), `spacing-layout` (4px scale), `pixel-prefect-redesign`
(installed under that spelling; read the real behaviour before redesign), and the
design-system documents `DESIGN-TOKENS.md` / `BRAND-FOUNDATIONS.md`. Not installed
in this workspace, therefore not invoked: `spacing-and-layout`, `typography`,
`scale-motion`. `noventix-rtk-usage` was not used; no hook or setting was changed.

## Tests

| Suite | Result |
|---|---|
| `workspace-versions` | 89 passed, 0 failed |
| `workspace-commits` | 90 passed, 0 failed |
| `workspace-history` | 141 passed, 0 failed |
| `workspace-compare` | 244 passed, 0 failed |
| `restore-ui` | 17 passed, 0 failed |
| `responsive` | 554 passed, 7 failed |
| `versions-ui` (new, node) | 17 passed, 0 failed |
| `workspace-ui` (node) | 7 passed, 2 failed |

Baseline failures, each reproduced on a copy with this task's source changes
reverted:

- `responsive`, 7 assertions: header stacking at 1024/1366/1440, the heading
  width, and the search input padding (`.pp-*` rules from an earlier page).
- `workspace-lifecycle`, 1 assertion: the rename form posts natively — the page
  renders `pp-modal__body`, not the `stack-form` the test looks for.
- `workspace-ui`, 2 assertions: both expect the gold plan label `طلایی` while the
  workspace maps `pro` to `پرو`.
- `productivity-ui` (node) crashes on the same assertion at HEAD; unrelated page.

No new failure was introduced.

## Deployment

Deployed to `/var/www/noventix` on 2026-11-27. The live tree was still on the
pre-T06 code (asset pin v28, no `workspace_diff.php`, no commit or compare
routes), so the whole T06 stack went out, not only the stylesheet:

- updated: `src/workspace.php`, `src/workspace_versions.php`,
  `src/workspace_views.php`, `src/router.php`, `src/auth.php`,
  `database/connection.php`, `public/assets/workspace.css`,
  `public/assets/workspace.js`;
- added: `src/workspace_diff.php`, migrations `016_*` and `017_*` (SQLite and
  MySQL variants);
- left untouched: `src/coins.php`, `src/connection.php` and
  `public/assets/projects.js`, which exist on the server but not in the
  repository, so they were never overwritten.

Backups before the change: `/root/noventix-backups/pre-t06-20261127-145513.tar.gz`
(the replaced files) and `/root/noventix-backups/noventix-20261127-145517.sqlite`
(the database).

Migrations run from `db()` on the first request: `manifest_json`, `message` and
`commit_key` were added to `workspace_versions`, `workspace_version_blobs` was
created, and the guarded `source` CHECK rebuild ran. Row counts are unchanged
(46 versions, 23 projects, 13 users before and after).

Post-deploy checks: `php -l` clean on all seven PHP files; `GET
/assets/workspace.css?v=33` and `/assets/workspace.js?v=34` both 200 at
71,826 and 183,062 bytes with the new rules present; the whole T06 suite set run
against a copy of the live tree (89/90/141/244/17, all 0 failed) and the width
audit at 554 passed / 7 failed (the same baseline); `/`, `/courses` and `/login`
200, `/dashboard/workspace` and `/workspace/data` 303 to login as expected;
no new PHP or nginx error. HTML is served `private, no-store` and there is no
CDN in front, so no cache purge was needed — the new pins load the new files.

### Routing defect found after the first deployment

The commit list opened with «پاسخ سرور قابل خواندن نبود؛ وضعیت واقعی را با
بازخوانی نسخه از سرور بررسی کنید» on every load.

- **Cause:** `ws_get()` handles `workspace/commits` and
  `workspace/commit-detail`, but the router's GET allow-list in
  `src/router.php:44` named neither. The request therefore never reached the
  dispatcher; it fell through to the HTML 404, and the page can only report a
  non-JSON answer as an unreadable one.
- **Proof:** on the live host, `GET /workspace/commits` and
  `GET /workspace/commit-detail` answered `404 text/html`, while the already
  registered `GET /workspace/compare` answered `303` (login redirect). After
  adding the two paths, all five history and comparison GETs answer `303`.
- **Fix:** both paths added to the router list, with a comment stating that the
  list and the dispatcher must name the same paths.
- **Guard:** `workspace-history` now parses the `ws_get()` body and the router
  list and fails when a handled GET path is not routed, plus a direct check for
  the two history paths. On the pre-fix tree the guard fails with exactly those
  two paths; on the fixed tree the suite is 143 passed, 0 failed.

## Not verified

- **Browser: NOT VERIFIED.** Browser automation is prohibited in this
  environment, so no screenshot, no viewport inspection and no click-through
  were possible. The strongest available substitute was used: the shipped
  script executed against the server-rendered page in a DOM double (17 states,
  including a free plan, a 403 refusal, an unverified snapshot, a binary file,
  a stale response and an XSS payload), plus the stylesheet cascade resolved at
  the seven required widths. Visual acceptance is therefore **not claimed**.
- The authenticated workspace page was not opened as a logged-in user (no
  credentials are used here); its markup, hooks and asset pins are verified
  through the rendered output the tests read from the deployed source.
