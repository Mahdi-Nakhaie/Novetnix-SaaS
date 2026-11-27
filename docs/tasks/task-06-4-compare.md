# Task 06.4 — Version comparison and diff engine

Scope: comparing two commit snapshots of one project, classifying what changed
and showing a bounded line diff for one file. Restore (T07), commit creation,
history paging and the live-state comparison the restore panel already uses stay
out.

## Audit

| Area | Existing implementation | Evidence | Assessment |
|---|---|---|---|
| Snapshot manifests | `{kind,bytes,sha256}` per path, digest over paths and hashes | `ws_version_manifest_of_row()`, `ws_version_manifest_digest()` | PASS — the comparison reads manifests and never re-derives them |
| Content storage | content-addressed blobs per `(owner_id, sha256)`, hash verified on read | `ws_version_blobs()` | PASS — one file's bytes are read by hash, verified, and shared between versions |
| Legacy rows | content inline in `snapshot_json` | `ws_version_files_of_row()` | PASS — a legacy commit is compared through the same helper |
| Commit identity | `source='commit'`, message, `commit_key` | `ws_version_commit()` (T06.2) | PASS — untouched |
| History and detail | paged commit list, verified detail, short reference | `ws_version_commits()`, `ws_version_commit_detail()` (T06.3) | PASS — reused for references and the plan policy |
| Ownership | `ws_owned()` 404s missing, foreign and archived projects | `src/workspace.php` | PASS — the route resolves it before the service runs, and the service scopes every query by `owner_id` |
| Entitlements | `entitlement_versions_enabled()`, `ws_version_history_gate()` | `src/entitlements.php`, `src/workspace_versions.php` | PASS — the same gate, not a second model |
| Path validation | `ws_path()` rejects traversal, absolute, hidden and malformed paths | `src/workspace.php` | PASS — reused for the requested file path |
| Existing comparison | `ws_version_compare()` / `ws_version_diff()`: index-by-index, no alignment, no renames, no limits, `WS_DIFF_LINE_CAP=200` | `src/workspace_versions.php:600` | GAP — it answers the restore panel's "compare with live" question only. Kept untouched (its contract is in use) and not extended |
| Line diff, rename detection, file diff endpoint | none | — | MISSING |
| Restore, rollback, merge, branching | — | — | OUT OF SCOPE (T07 and later) |

**Contracts available before implementing:** `ws_version_manifest_of_row($row)`
→ `path => {kind,bytes,sha256}`; `ws_version_manifest_digest($manifest)`;
`ws_version_blobs($userId,$shas)` → `sha => raw` (verified, throws on missing or
altered content); `ws_version_files_of_row($userId,$row)` for legacy rows;
`ws_version_reference($row)`; `ws_version_history_gate($userId)`.

## What changed, and why

1. **`src/workspace_diff.php`** (new) holds the whole comparison: the line diff,
   classification, resolution of the two commits, and the per-file diff. It is
   required from `src/workspace.php` beside `workspace_versions.php`, so no
   caller needs to know it exists.
2. **Classification is manifest-first.** `ws_compare_classify()` walks the two
   manifests and produces one entry per file: `added`, `modified`, `deleted`,
   `renamed`, `unchanged`, with `from_bytes`/`to_bytes`, `kind`, and a `diff`
   hint (`none`, `pending`, `too_large`) computed from sizes alone. Directories
   are counted separately (`added`/`deleted`/`unchanged`) instead of being
   listed as files. Changed files are listed before unchanged ones so a capped
   list can never hide a change behind noise.
3. **Renames are proved, not guessed.** A deleted file and an added file are
   paired only when exactly one of each carries the same content hash. Two
   candidates on either side, or an empty file (whose hash every empty file
   shares), are reported as a deletion plus an addition. No name or size
   similarity is used.
4. **`ws_diff_compute()`** is a bounded Myers line diff: the common head and
   tail are trimmed, the middle is walked with the trace kept for backtracking,
   and when the edit distance passes `WS_DIFF_MAX_EDITS` the middle becomes
   "everything here changed" (`approximate:true`) instead of unbounded work.
   Rows carry the line number on each side; only `WS_DIFF_CONTEXT` unchanged
   lines around a change are kept, and at most `WS_DIFF_MAX_ROWS` rows are
   emitted.
5. **`ws_compare_commits()` / `ws_compare_public()`** resolve both commits,
   verify both manifests against their stored digests, classify, and return the
   summary, the entries and the plan policy. The internal content references
   (`refs`) are dropped by `ws_compare_public()` before the route replies.
6. **`ws_compare_file_diff()`** re-resolves and re-authorises the same pair,
   checks that the requested path belongs to the comparison (as a path or as a
   rename source), refuses a directory, then reads only that file's blob on each
   side. Binary, oversized, missing and unchanged files answer with a reason and
   no lines; the change metadata is always kept.
7. **Routes.** `GET workspace/compare` and `GET workspace/compare-diff` are
   added in `ws_get()` after `workspace/version-compare`, and to the router
   whitelist in `src/router.php`. Both ids are parsed in the route, so a
   malformed value never reaches the service.
8. **UI.** The commits tab gained a comparison card: two labelled selects fed by
   the commits the list has loaded, a swap button, and an explicit "مقایسه"
   button. The result shows which two versions are compared, a count per change
   type, filter chips (همه/افزوده/تغییر یافته/حذف شده/تغییر نام), a file list
   with a change tag and sizes, and an LTR monospace diff with two gutters, a
   visible `+`/`−` sign and a screen-reader word per row. Every state the brief
   names has its own message: identical, unchanged, binary, too large,
   unavailable, whitespace-only, approximate, truncated. The existing
   "مقایسه با وضعیت فعلی" button in the versions tab is untouched.
9. **Asset pins** moved to `workspace.css?v=31` and `workspace.js?v=32`; the
   T06.3 suite's pin assertion was updated to match.

## Comparison algorithm and rename strategy

- Lines keep their terminator, so `a\n` and `a\r\n` are different lines and a
  change of line endings is visible; the diff text is shown without it.
- Myers greedy walk with the `V` array snapshotted per edit distance `d`;
  backtracking reconstructs the script. Prefix and suffix are trimmed first, so
  a one-line change in a large file costs one step.
- Caps: 256 KiB per side (`WS_DIFF_MAX_BYTES`), 2000 lines per side
  (`WS_DIFF_MAX_LINES`), edit distance 256 (`WS_DIFF_MAX_EDITS`), 600 rows
  (`WS_DIFF_MAX_ROWS`), 3 context lines, 500 listed entries
  (`WS_COMPARE_FILE_MAX`). A file past the byte or line cap reports
  `too_large` and keeps its metadata; a middle past the edit cap reports
  `approximate` and still returns rows.
- `whitespace_only` is true when every line is the same once trailing blanks
  and the terminator are ignored — a reindent, a CRLF save or a final newline.
- No external dependency was added: the algorithm is ~50 lines of plain PHP.

## API and data contracts

```
GET /workspace/compare?id=<project>&from=<commit>&to=<commit>
  200 {from:{id,seq,revision,reference,message,created_at},
       to:{…}, identical, summary:{added,modified,deleted,renamed,unchanged,total},
       directories:{added,deleted,unchanged},
       files:[{path,status,kind,from_path,from_bytes,to_bytes,diff}],
       total, truncated, policy}
  403 plan without history · 404 commit/project not found or not a commit
  422 same commit twice, zero/negative/malformed id, unverifiable snapshot

GET /workspace/compare-diff?id=<project>&from=<commit>&to=<commit>&path=<file>
  200 {path,status,from_path,from_bytes,to_bytes,
       available,reason,lines:[{type,a,b,text}],truncated,
       whitespace_only,approximate}
  reason: null | unchanged | binary | too_large | unavailable
  403 plan without history · 404 commit/project not found
  422 path missing, invalid, outside the comparison, or a directory
```

`ws_compare_commits()` keeps `refs` (the two content hashes per path) for the
service's own use; `ws_compare_public()` removes it, and the route only ever
replies with the public shape.

## Security and entitlements

- The route resolves the project through `ws_owned()` first: authentication,
  ownership, the archived state and a missing project all answer before the
  service is called.
- The service re-scopes every row by `owner_id`, `project_id` **and**
  `source='commit'`, so a commit of another project, another account or a save
  id all answer 404 identically — a comparison cannot be used to test whether an
  id exists elsewhere.
- `ws_version_history_gate()` is the only entitlement check, and it runs before
  the commits are looked up: a free account gets 403 from both endpoints and
  both services regardless of the ids it sends, and 404 for a project it does
  not own. No new entitlement model was introduced.
- Both manifests must hash to their stored digest before anything is compared;
  a tampered or unreadable manifest refuses the whole comparison (422) instead
  of producing a diff against content the server cannot vouch for.
- A blob that is missing or no longer matches its hash does not fail the
  comparison: the file's diff answers `available:false, reason:'unavailable'`
  while the change metadata stands.
- The requested path goes through `ws_path()` and must then be a member of the
  comparison (or the source of a rename); a traversal, an absolute path, a
  hidden path or a directory is refused before any content is read.
- Content is never treated as markup: the server returns it as JSON and the
  panel writes every path, tag and line with `textContent`; the diff region is
  `dir="ltr"` inside the RTL page.

## Performance and limits

- Manifests are compared before any content is read; classification costs one
  JSON decode per side.
- Content is read only for the one file the reader selects, and only that
  file's two blobs; an unchanged or renamed file is answered without a read.
- Blobs are content-addressed and read by hash, so an identical file on both
  sides is one row and one read.
- Every step is bounded: entries per list, bytes and lines per side, edit
  distance, rows per file, context lines. No worker, queue or background job
  was added.

## Tests

`tools/tests/tests-workspace-compare.php` — 237 assertions, registered in
`tools/tests/run.sh` as `workspace-compare`:

- the diff itself: line splitting for LF/CRLF/CR/no-final-newline, a changed
  line as removal plus addition with both numbers, alignment of an inserted and
  a deleted line, empty→content, content→empty, both empty, trailing whitespace,
  CRLF, missing final newline, the 3-line context window, the 600-row cap, the
  edit-distance fallback, the 2000-line cap, and `ws_diff_is_text` for NUL,
  invalid UTF-8 and control characters;
- classification: every status at once, changed-before-unchanged ordering, the
  entry shape, sizes, the `diff` hint, summary, total, `identical`, policy, and
  `refs` present internally but absent from the public answer;
- renames: two exact-content renames, an ambiguous pair reported as
  deletion + addition, two empty files never paired, a similar file at the same
  path as a modification;
- file diffs: modified/added/deleted/unchanged/renamed, binary, an added empty
  file, nested paths, a 330 000-byte file (`too_large` from the manifest, no
  diff), a non-UTF-8 file (`binary`);
- identical snapshots: `identical:true`, every file unchanged, no invented
  change;
- corrupt snapshots: classification still works without blobs, a missing blob
  degrades one file to `unavailable`, an unreadable manifest and a digest
  mismatch refuse the comparison from either side, and the endpoint answers 422;
- authorization: a commit of another project (both directions), another
  account, an unknown commit, an unknown project, a save id, a non-commit
  version, the same commit twice, zero and negative ids, a foreign project at
  the endpoint, and a path in neither snapshot, a traversal, an absolute path, a
  hidden path and a directory (both a stray path and one inside the comparison);
- endpoints: 200 with the same summary the service built, the file diff, no
  `refs`, 404 for foreign project/commit, 422 for every malformed parameter, and
  an extra parameter ignored rather than trusted;
- entitlements: free refused 403 by both endpoints and both services, and 404
  for a project it does not own;
- leakage: no `sha256`, `/storage/`, `/var/`, `/tmp/`, `blob`, `http`,
  `snapshot_json`, `files_json` or data URL in either answer;
- XSS: a script payload in file content comes back as text unchanged, the panel
  paints with `textContent`, the path is sent through `encodeURIComponent`, and
  a markup file name is not a valid workspace path;
- bounds: 60 files classified with 30 changes, identical answers twice, one
  file's diff read without changing the comparison;
- regression: a save between two commits is the reported change, references
  match history, the history list and commit detail still answer, the
  compare-with-live contract still works, and a commit retry still dedupes;
- lifecycle: an archived project hides its comparison;
- the rendered panel: the comparison region inside the commits tabpanel (also
  parsed with DOM and XPath, not only searched as text), two labelled selects,
  the swap button, the disabled start button, the live hint, the named filter
  group, the hidden LTR diff region, the current asset pins, the CSS rules
  (two-column layout, one-column collapse, per-type row marking, focus rings,
  narrow gutters) and the JS hooks.

Regression suites on the same tree: `workspace-history` (138),
`workspace-commits` (90), `workspace-versions` (89), `restore-ui` (17),
`data-integrity` (its own "ALL DATA INTEGRITY TESTS PASSED"). `responsive`
(484 passed, 7 failed) and `workspace-lifecycle` (1 failed) were run on an
untouched copy of the same tree and fail with exactly the same eight
assertions, so they are the known baseline failures (header stacking at 1024/
1366/1440, search-input padding, rename-form assertion) and unrelated to this
task.

## Not verified

- Browser: browser automation is not permitted in this environment, so the
  panel was not clicked, screenshotted or visually inspected at any viewport.
  Verification is the rendered markup (including a DOM/XPath parse of the
  comparison region), the service and dispatcher tests, and the stylesheet width
  audit — not a visual check.
- MySQL at runtime: no MySQL/MariaDB server on this host. This task adds no
  schema and no migration; it reads the tables T06.1/T06.2 already migrated, and
  its SQL is the same parameterised form those suites run on SQLite.
