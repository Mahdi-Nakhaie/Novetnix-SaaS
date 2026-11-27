# Task 06.2 — Commit creation and registration

Scope: an explicit commit on top of the T06.1 snapshot engine. The history
page, commit details, diff, restore and every later subtask stay out.

## Audit

| Area | Existing implementation | Evidence | Assessment |
|---|---|---|---|
| Snapshot engine | immutable manifest + content-addressed blobs, verified on read | `src/workspace_versions.php`, `ws_version_snapshot()`, `ws_version_files_of_row()` | PASS — reused as is |
| Version table | `workspace_versions` with `project_id`, `owner_id`, `seq`, `revision`, `source`, `created_at`, `message` | `009_*`, `010_*`, `016_*` | PASS — `message` was added by T06.1 as the commit slot |
| Commit operation | none; `ws_version_record()` refused a message and deduplicated identical states | old `ws_version_record()` | MISSING |
| Save / autosave | `ws_save()` and `ws_op()` record the replaced state, no message | `src/workspace.php` | PASS — untouched |
| Ownership | `ws_owned()` joins `projects.user_id`, 404s missing, foreign and archived rows | `src/workspace.php:88` | PASS |
| CSRF | `handle_post()` validates the token before every `workspace/*` POST | `src/app.php`, `src/auth.php:15` | PASS |
| Entitlements | `entitlement_versions_enabled()`, `VERSION_FULL_PLAN='pro'`, `ws_version_gate()` | `src/entitlements.php` | PASS — reused, not duplicated |
| Transactions / locking | `ws_lock_user()` serialises writers; writes run inside one transaction | `ws_save()`, `ws_op()` | PASS |
| Idempotency | none for commits | — | MISSING |
| Commit UI | none | — | MISSING — one toolbar button and a message dialog |
| History page, commit detail, diff, restore | — | — | OUT OF SCOPE (T06.3–T07) |

## What changed, and why

1. **A commit is a version row**, not a second table: `source='commit'`, the
   user's message, and a `commit_key` column (migration 017). It therefore
   inherits the manifest, digest, blob references, integrity checks, ownership
   scoping, quota accounting and cleanup T06.1 already provides. There is no
   parallel commit system to keep in sync.
2. **`ws_version_commit()`** trims the message, refuses an empty one, caps it at
   `WS_COMMIT_MESSAGE_CHARS` (200, the same order as the project title's 180),
   validates the request key, then inside one transaction under the account
   lock: re-reads the project, refuses a stale revision with 409, returns the
   existing row for a repeated key, captures the current state through
   `ws_version_snapshot()`, charges the account quota the way a save does, and
   writes the row.
3. **Idempotency.** The panel generates one UUID per commit attempt and reuses it
   for every retry. `UNIQUE(project_id, commit_key)` makes two simultaneous
   attempts collapse into one row; the account lock is the first line and the
   index is the backstop. A commit does not bump the project revision, so a
   retry still matches the revision it was taken from.
4. **Save stays independent.** `ws_version_record()` lost its message argument:
   only `ws_version_commit()` labels a state, so no save or autosave can produce
   a commit by accident.
5. **Endpoint.** `workspace/commit` accepts exactly `csrf`, `id`, `revision`,
   `message`, `commit_key`; unknown fields are a 422. Authentication, ownership,
   the plan and the revision are all decided server-side; the reply carries the
   commit id, seq, revision, message, timestamp and digest — never a storage
   path or URL.
6. **Minimal UI.** A "کامیت" toolbar button opens a dialog that collects the
   message, saves unsaved edits first (a refused save cancels the commit), sends
   the key, reports duplicates plainly and refreshes the history list if it is
   open. The button is disabled for a plan without version history, but the
   server refuses regardless.
7. **Source list widened.** The table's CHECK listed the sources earlier
   releases wrote. Neither engine can alter a CHECK in place, so
   `db_widen_version_sources()` reads the stored definition and, only when
   `'commit'` is absent, rebuilds the SQLite table (rows and ids copied, indexes
   recreated) or swaps the named MySQL constraint. A second run is a no-op.

## Transaction and retry strategy

```
begin (if the caller has none)
  ws_lock_user(owner)                 -- one writer per account
  ws_owned(owner, project)            -- 404 for missing/foreign/archived
  revision must equal the panel's     -- else 409 with the current revision
  existing row for (project, key)?    -- return it, duplicate: true
  snapshot = ws_version_snapshot()    -- the live state, hashed
  ws_quota(...)                       -- same ceiling as a save
  insert (seq = max+1, source=commit)  -- blobs filed, refs raised
  ws_version_trim()
commit
```
Any failure rolls back the row and the blob references with it. A lost response
is retried with the same key and returns the row already written.

## Schema

| Migration | SQLite | MySQL |
|---|---|---|
| `017_workspace_commits` | `ALTER TABLE ... ADD COLUMN commit_key VARCHAR(64) NULL` + unique index | one statement adding the column and `UNIQUE KEY` |

`commit_key` is NULL for every save and structural version, and both engines
treat NULLs as distinct, so those rows are unaffected by the unique key.

## Tests

`tools/tests/tests-workspace-commits.php` — 90 assertions, registered in
`tools/tests/run.sh` as `workspace-commits`:

- valid commit: id, trimmed message, revision, digest, owner, project, source,
  key, timestamp, manifest, no content copy, verified snapshot, exact content;
- immutability: later edits and saves leave the commit's digest, manifest,
  message and content unchanged;
- message: empty, whitespace-only and over-cap refused, exactly-at-cap accepted,
  malformed and missing keys refused, no row written by any refusal;
- save and structural operation create no commit, carry no message and no key;
- unreadable project state: refused, nothing written;
- stale revision: 409 through the dispatcher, nothing written;
- retry: same id, `duplicate: true`, one row; a new key is a new commit;
- concurrency: two child processes, same key → one row, same id;
- ownership: foreign project 404, missing project 404, owner's project untouched;
- entitlements: a free account cannot commit, a pro account can;
- lifecycle: an archived project refuses a commit, purge removes commits and
  releases their content;
- dispatcher: missing CSRF 419, unknown field 422, blank message 422, bad key
  422, valid request 200 with no path or URL in the answer;
- schema: both migration files, the widened source list, the unique index
  refusing a duplicate key, a second application only reporting the existing
  column, and a second widening changing nothing;
- reference counts still match the manifests that name them.

Regression suites run: `workspace-versions` (89), `restore-ui` (17),
`integration-fixes`, `workspace-lifecycle`, `data-integrity`,
`entitlements-required`, `workspace-payload`, `project-productivity` (140),
`state-sync`, `responsive` (484/7). The two failures (`workspace-lifecycle`'s
rename-form assertion, `responsive`'s search-input padding) fail identically on
the deployed baseline and are unrelated to this task.

## Rehearsal

On a copy of the live SQLite database (30 versions): all 30 rows read back after
the rebuild, ids 1–30 preserved, the source list widened once, both indexes
present, a new commit written and verified, its retry answered as a duplicate,
and a second widening changed nothing.

## Not verified

- MySQL at runtime: no MySQL/MariaDB server on this host (only the PDO client).
  The MySQL migration and constraint swap are written but not executed.
- Browser: automation is not available in this environment, so the dialog is
  covered by markup and dispatcher tests, not by a live click.
