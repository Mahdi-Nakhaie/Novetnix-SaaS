# Task 06.3 — Version history and commit details

Scope: the history view a user opens to read the commits of one project, and the
detail of a single commit. Diff, restore and every later subtask stay out.

## Audit

| Area | Existing implementation | Evidence | Assessment |
|---|---|---|---|
| Snapshot engine | immutable manifest + content-addressed blobs, verified on read | `src/workspace_versions.php`, `ws_version_snapshot()`, `ws_version_verify()` | PASS — reused as is |
| Commits | a version row with `source='commit'`, message and `commit_key` | `ws_version_commit()` (T06.2), migration `017_*` | PASS — untouched |
| Version list | `workspace/versions` + `ws_version_panel()` returns every stored version, newest first | `src/workspace.php`, `ws_version_list()` | PASS for its own purpose — GAP for this task: it mixes saves, structural operations and commits, and has no paging |
| Commit listing | none | — | MISSING |
| Commit detail | `workspace/version` returns files and text of any version | `ws_version_show()` | OUT OF SCOPE for this view — it reads content, which a commit detail must not |
| Ownership | `ws_owned()` joins `projects.user_id`, 404s missing, foreign and archived rows | `src/workspace.php` | PASS — reused, so a foreign project is 404 before the plan is consulted |
| Entitlements | `entitlement_versions_enabled()`, `entitlement_versions_detail()`, `VERSION_FULL_PLAN='pro'` | `src/entitlements.php` | PASS — reused, not duplicated |
| Pagination convention | keyset by `seq DESC` is how the version table is ordered and indexed | `idx_workspace_versions_owner(owner_id, project_id, seq)` | PASS — the same index serves the commit query |
| Modal / card / timeline conventions | `.ws-timeline*`, `.ws-version-badge`, `.ws-versions-lock`, `ws-tool` | `public/assets/workspace.css`, `src/workspace_views.php` | PASS — reused; no second design system |
| Diff, restore, rollback | — | — | OUT OF SCOPE (T06.4, T07) |

## What changed, and why

1. **`ws_version_commits($userId,$projectId,$before,$limit)`** lists one page of
   commits of one project, newest first. The query is
   `owner_id=? AND project_id=? AND source='commit' [AND seq<?] ORDER BY seq DESC
   LIMIT ?+1`; the extra row says whether another page exists, so no second
   count query is needed to decide. A `total` is returned for the panel's
   summary line. A row carries id, seq, revision, message, timestamp, a short
   reference (`c<seq>-<7 hex of the digest>`) and the creator's display name —
   nothing else.
2. **`ws_version_commit_detail($userId,$projectId,$commitId)`** reads the row
   scoped by owner, project *and* `source='commit'`, so a save id, a foreign
   project's commit and a missing id all answer 404 identically. It then calls
   the existing `ws_version_verify()` and summarises the stored manifest
   (path, kind, bytes; at most `WS_COMMIT_ENTRY_MAX` = 100 entries, with the
   count of what was omitted). No content is read for this view and none is
   returned; `current` compares the commit's digest with the live state's.
3. **`WsHistoryRefused`** carries the status a refusal should answer with:
   403 when the plan has no history, 404 when the commit is not reachable
   through this project. `ws_get()` catches it before
   `InvalidArgumentException`, so the two refusal families keep their own
   status codes.
4. **Routes.** `GET workspace/commits?id=&limit=&before=` and
   `GET workspace/commit-detail?id=&commit=`. `ws_get()` already resolved the
   project through `ws_owned()`, so authentication, ownership and the archived
   state are settled before the service runs. Cursor and page size are
   validated in the route (`before` a positive int, `limit` an int), and the
   service bounds the page size again (1…`WS_COMMITS_PAGE_MAX` = 50).
5. **UI.** The existing history pane gained a tab strip: **کامیت‌ها** (the
   default) and **همهٔ نسخه‌ها** (the T06.1 list, unchanged). The commits tab is
   a two-column layout — a timeline of commit cards and a detail panel — that
   collapses to one column at 760px. Cards show the message, timestamp, creator
   and the short reference; the detail shows the same metadata, the revision,
   the file/folder counts and total size, the verified snapshot status, and the
   manifest entries. States: loading, empty ("هنوز کامیتی ثبت نشده است…"),
   error, unavailable snapshot, and the plan lock. The lock notice is shared by
   both tabs, so a free account reads the same explanation whichever it opens.
6. **Asset pins** moved to `workspace.css?v=30` and `workspace.js?v=31`.

## Backend contract

```
GET /workspace/commits?id=<project>[&limit=1..50][&before=<seq>]
  200 {policy, commits:[{id,seq,revision,message,created_at,reference,author}],
       next:<seq|null>, total}
  403 plan without history · 404 missing/foreign/archived project
  422 invalid cursor, page size or project id

GET /workspace/commit-detail?id=<project>&commit=<id>
  200 {id,seq,revision,message,created_at,author,reference,digest,
       snapshot:{ok,problems,files,bytes},
       summary:{files,folders,bytes,total,shown}, entries:[{path,kind,bytes}],
       current, policy}
  403 plan without history · 404 not a commit / another project / missing
  422 invalid commit id
```

## Entitlement enforcement

`ws_version_history_gate()` calls the existing
`entitlement_versions_enabled()` and throws 403 — the same service T06.1 and
T06.2 use, so there is no second copy of the plan rule. The panel also disables
the commit button and draws the lock, but the server refuses regardless of what
the browser sends.

## Pagination strategy

Keyset by `seq`, not `OFFSET`: the cursor is the last `seq` of the page just
shown, the query walks the existing `(owner_id, project_id, seq)` index
backwards, and a page costs the same whether it is the first or the tenth. A
row inserted while the reader is paging shifts nothing, because the cursor
names a row, not a position. `next` is null exactly on the last page.

## Tests

`tools/tests/tests-workspace-history.php` — 138 assertions, registered in
`tools/tests/run.sh` as `workspace-history`:

- list: commits only, newest first, one project only, the exact row shape, the
  reference format, creator and revision;
- save and structural operation create no commit and are absent from the list
  while present in the version list;
- paging: page sizes 1…50, the cursor equals the last row shown, three pages of
  25 cover every commit exactly once, the last page has no cursor, a cursor
  past the newest row restarts at the top, zero/negative/over-cap sizes and
  zero/negative cursors are refused;
- detail: every documented field, digest, verified snapshot, manifest summary,
  entry shape, `current`; 404 for a missing id, a save id, another project's
  commit, another account's commit and a missing project;
- endpoints: 200 for the owner, 404 for a foreign project and for a missing
  project, 404 for a commit read through the wrong project, 422 for every
  malformed cursor, page size and commit id, 404 for a well-formed unknown id;
- entitlements: free is refused 403 by both endpoints and by both services, and
  gets 404 for a project it does not own (existence is not revealed);
- lifecycle: an archived project hides its history;
- missing and invalid snapshots: deleted blobs and a corrupt manifest are
  reported as `ok:false` with metadata still readable, never thrown;
- no leakage: no `/storage/`, no `snapshot_json`/`files_json`, no URL, no
  content hash in the list, no file content or server path in the detail;
- empty history: empty list, zero total, no cursor, 200;
- the rendered editor page carries the tab strip, both tabpanels, the hidden
  detail and paging controls, the status regions, `dir="rtl"` and the current
  asset versions;
- regression: a save still writes no commit, a new commit appears on top, a
  retry still answers as a duplicate.

Regression suites run on the same tree: `workspace-commits` (90),
`workspace-versions` (89), `restore-ui` (17), `data-integrity`. `responsive`
(484 passed, 7 failed) and `workspace-lifecycle` (one failed assertion) were
compared with an untouched copy of the same tree and fail identically there:
the failures are the known baseline ones (search-input padding, rename-form
assertion) and are unrelated to this task.

## Not verified

- Browser: browser automation is not available in this environment, so the
  panel was not clicked or screenshotted. Verification is the rendered markup
  produced by the shipped view code, the service and dispatcher tests, and the
  stylesheet width audit — not a visual check.
- MySQL at runtime: no MySQL/MariaDB server on this host. This task adds no
  schema of its own; it reads the table T06.2 already migrated.
