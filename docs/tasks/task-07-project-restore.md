# T07 — Project Restore & Version Rollback

Date: 2026-11-27. Base: `d910d73` (T06.5 complete). Live host: `noventix.ir`
(`/var/www/noventix`, PHP 8.2, SQLite at `storage/noventix.sqlite`).

## 1. Audit

Verified against the code at `d910d73`, not against earlier reports.

| Area | Component | Verdict | Evidence |
|---|---|---|---|
| T06.1 snapshot engine + integrity | `ws_version_snapshot`, `ws_version_manifest_of`, `ws_version_files_of_row`, `ws_version_verify`, blobs in `workspace_version_blobs` | PASS | Content-addressed blobs are re-read and sha256-verified before a restore stages anything (`ws_version_files_of_row` throws on any mismatch) |
| T06.2 commit creation/registration | `ws_version_commit`, `commit_key`, `source='commit'`, `ws_version_reference` | PASS | Commits are immutable rows; restore only reads them |
| T06.3 history + commit detail | `ws_version_commits`, `ws_version_commit_detail` | GAP → closed | The detail could say "this is the live state" but not "the live state came from this commit", so after a restore the panel would have shown the commit as merely current. Added `restored` and `policy.restore` |
| T06.4 comparison/diff | `ws_compare_classify` | PASS | Reused unchanged by the restore plan; no new diff code |
| T06.5 UI | versions pane, `ws-tool` buttons, `ws-restore-dialog` pattern, tokens | PASS | The commit-restore dialog reuses the version-restore dialog's classes, focus handling and result line |
| Workspace storage / current state | `project_workspaces.files_json`, `bytes`, `entrypoint`, `revision`, `ws_manifest`, `ws_path` | PASS | The live state is one JSON row; the restore target is that row |
| Ownership, lifecycle, locks, quotas | `ws_owned`, `ws_lock_user`, `ws_conflict`, `ws_quota`, `deleted_at`, `workspace_runs` | PASS | Used as-is |
| Free/Pro entitlements | `entitlement_versions_enabled`, `entitlement_restore_enabled`, `entitlement_versions_detail` | PASS | Restore is Pro-only; no new entitlement code |
| Atomic operations / cleanup | `ws_save` transaction + guarded UPDATE, `ws_version_record`, `ws_version_trim`, `ws_version_release` | PASS | Restore follows the same shape as a save |
| Version restore (all-versions view) | `ws_version_restore` | GAP → extended | It existed but had no plan, no run guard and no commit scope; both entry points now share one publish path |

MISSING, and added: commit-scoped restore service, restore plan endpoint, run-in-progress guard, shared staging/validation, entry-point repair, confirmation dialog, focused tests.

Integration points: `ws_post` (`workspace/commit-restore`), `ws_get`
(`workspace/restore-plan`), router GET allow-list, `ws_editor` markup, the commits
controller in `workspace.js`.

## 2. Restore semantics

- The restored state is exactly `ws_version_files_of_row()` of the selected
  commit: adds, modifications, deletions, nested directories, empty files and
  empty directories all come from the snapshot manifest.
- Files in the live project that the snapshot does not contain are removed,
  because the published `files_json` is rebuilt from the snapshot alone.
- The commit row, its snapshot and its blobs are read-only inputs. No commit is
  created, modified or deleted by a restore.
- The pre-restore state is written as an ordinary `save` version inside the same
  transaction, and the restored state becomes a new `save` version whose
  `restored_from` names the source. The commit therefore never claims to be the
  live state; the detail says the live state was restored from it.
- Project id, owner, title, plan and datasets are untouched. `datasets/*` are
  not part of `files_json` (identical to `ws_save`, which also publishes
  `hf_local()`), so imported datasets stay on disk and out of the replacement.
- Committing after a restore works unchanged (covered by a test).

## 3. Consistency and atomicity — what is actually guaranteed

The project's files are not a directory on disk; they are a single
`project_workspaces` row. There is therefore no filesystem staging step and no
filesystem rename to claim as atomic. The real strategy is:

1. `ws_lock_user()` (MySQL `SELECT … FOR UPDATE`, SQLite `UPDATE users SET
   name=name`) serialises all writes for the account.
2. The panel's `revision` must still match the row; otherwise 409.
3. No active run (`submitting/queued/running/cancelling`) may exist; otherwise
   409.
4. The commit row is re-read under the lock, its snapshot fully verified and the
   resulting state re-validated with the save rules (`ws_restore_stage`).
5. The backup version is written, quota checked, then one guarded
   `UPDATE … WHERE project_id=? AND revision=? AND deleted_at IS NULL`.
6. The new version row (`restored_from`) and the trim run in the same
   transaction; commit.

Any exception rolls the transaction back, so the project, the version list and
the blob refcounts are all unchanged. A failure cannot leave "half" a project
because there is only one row to publish. The limit of this guarantee: it is
transactional (SQLite/MySQL ACID), not filesystem-level; nothing outside the
database is mutated by a restore.

Path safety is inherited: the snapshot's files go through `hf_local()` →
`ws_manifest()` → `ws_path()`, which rejects traversal, absolute paths, empty
and dot segments, and non-allowlisted extensions, so a crafted snapshot is
refused as `snapshot_invalid` before the UPDATE. No filesystem path from the
client is ever used — the API takes a project id and a commit id.

## 4. Resource and size protection

- `WS_FILE_COUNT` (100) is checked over local files plus dataset refs.
- `ws_manifest($local, $limits['file'], $limits['project'])` enforces the plan's
  per-file and per-project byte ceilings before anything is written.
- Project bytes include dataset bytes plus active import reservations.
- `ws_quota()` charges the new version storage in the same transaction.
- No new quota or retention rule was introduced. For Pro,
  `entitlement_version_max()` is `null`, so the trim call cannot delete commit
  rows.

## 5. Entitlements and authorization

- `workspace/commit-restore` → `ws_restore_commit()`: history gate (403 for
  free), then `entitlement_restore_enabled` (403 `restore_unavailable`), then
  the commit lookup scoped by owner and project (404 `commit_not_found` for a
  foreign, cross-project, non-commit or missing id).
- `workspace/restore-plan` → `ws_restore_plan()`: same gates, read-only.
- Ownership is resolved by `ws_owned()` before the dispatcher runs, so a foreign
  project answers 404 exactly like a missing one.
- Entitlement and ownership are re-evaluated inside the publish transaction,
  after the lock, immediately before the destructive UPDATE.

## 6. API and user feedback

- `GET /workspace/restore-plan?id=&commit=` → commit facts, `identical`,
  change counts, directory counts, up to 50 entries, `truncated`, `policy`.
- `POST /workspace/commit-restore` with `csrf`, `id`, `revision`, `commit` →
  `{revision, restored_from, seq, restored_at, entrypoint, bytes, origin,
  commit:{id,seq,reference}}`; `unchanged:true` when nothing would change.
- Distinct answers: 403 `restore_unavailable`, 404 `commit_not_found`, 409
  `run_in_progress`, 409 revision conflict (`conflict:true`), 409 `source_gone`,
  422 `snapshot_invalid`, 422 `storage_limit`, 419 CSRF, 422 unknown field.
- No internal path, storage id or SQL detail is returned.

## 7. Confirmation UX

The commit-restore dialog is rendered inline by `ws_editor()` in
`workspace_views.php` (`dialog.ws-restore-dialog[data-ws-commit-restore-dialog]`)
using the existing version-restore pattern (native `<dialog>`, not
`window.confirm`):

- facts: commit message, reference, timestamp, file/folder count;
- warning: current files are replaced and files created after the commit are
  removed;
- the history statement: commits are not deleted or rewritten, and the restore
  creates no commit; it is not casually undone from this page;
- a live plan: counts by status, directory changes, the listed paths, a
  truncation note, and the locked note for a plan without restore;
- confirm stays disabled until the plan is loaded and restorable; the dialog
  blocks duplicate submits, keeps a loading line, and only shows success after
  the server answers; a 409 re-reads the project before retry.

## 8. UI/UX

Same tokens, `ws-tool`, `ws-tool--danger`, `ws-restore-*` classes and `dir="ltr"`
path isolation as T06.5. The restore button is secondary-danger, not the
primary action of the detail. Keyboard: the dialog is opened from a real button,
focus moves to cancel, Escape is blocked while restoring, and focus returns to
the restore button only if the detail is still open. Reduced-motion users get
the existing no-spin behaviour; the new CSS adds no animation of its own.
Responsive rules stack the fact grid and the entry list at ≤430px.

## 9. Files changed

- `src/workspace_versions.php`: `WS_RESTORE_PLAN_MAX`, `WS_RESTORE_ACTIVE_STATES`,
  `ws_restore_commit_row`, `ws_restore_entrypoint`, `ws_restore_stage`,
  `ws_restore_plan`, `ws_restore_publish`, `ws_restore_commit`, `WsRestoreRefused`;
  `ws_version_restore` resolves the row before publishing; commit detail gains
  `restored` and `policy.restore`.
- `src/workspace.php`: `workspace/restore-plan` GET, `workspace/commit-restore`
  POST, `WsRestoreRefused` mapping.
- `src/router.php`: `workspace/restore-plan` in the GET allow-list.
- `src/workspace_views.php`: restore button, note and dialog; asset pins
  `workspace.css?v=34`, `workspace.js?v=36`.
- `public/assets/workspace.js`: commit-restore controller.
- `public/assets/workspace.css`: dialog, facts, plan and entry rules.
- `tools/tests/tests-workspace-restore.php` (new), `tools/tests/run.sh`,
  `tests-workspace-history.php` (detail contract), `tests-workspace-compare.php`
  (asset pins), `tests-workspace-versions-ui.js` (+8 cases),
  `tests-workspace-ui.js` (plan label), `ui-harness.js` (restore fixtures,
  `childElementCount`, fetch timing), `outputs/editor-fixture.html`
  (regenerated from the shipped markup).
- Migrations: none. T07 needs no schema change (`restored_from`/`restored_at`
  and `workspace_version_blobs` already exist from T06).

## 10. Locking and concurrency

Account-level DB lock + revision guard + run-state check + guarded UPDATE. Two
simultaneous restores: one wins, the other answers 409 and writes nothing. A
save, import or run racing the restore either holds the lock first (the restore
then sees a newer revision) or fails its own revision check. A lost response is
safe to retry: the identical-state short circuit writes nothing.

## 11. Failure recovery and cleanup

Everything is one transaction: no staging directory, so nothing to clean up on
disk. A failure after the UPDATE but before commit rolls back the row, the
backup version and the new version together; blob refcounts move with the
transaction. Tests force a failure with a SQLite trigger on the final version
insert and assert that files, revision, version rows and blob orphans are
unchanged.

## 12. Skills read

Read: `investigate-first`, `code-architect`, `lean-build`, `surgical-patch`,
`code-quality`, `code-review`, `verify-and-stop`, `noventix-rtk-usage`,
`rtl-and-accessibility`, `db-migration-planner`, plus the installed inventory in
`_LIBRARY.md`. No skill was invoked as a slash command (the panel does not run
them from here); their checklists were applied manually. RTK was not used and no
hook, setting or configuration was changed.

## 13. Tests

On a staging copy of the tree (`/tmp/nv-app-t064`, PHP 8.2):

| Suite | Result |
|---|---|
| workspace-restore (new) | 104 passed, 0 failed |
| workspace-history | 144 passed, 0 failed |
| workspace-compare | 244 passed, 0 failed |
| workspace-commits | 90 passed, 0 failed |
| workspace-versions | 89 passed, 0 failed |
| restore-ui | 17 passed, 0 failed |
| workspace-payload | all passed |
| data-integrity | all passed |
| versions-ui (node) | 25 passed, 0 failed |
| workspace-ui (node) | 9 cases, all passed |
| workspace-lifecycle | 1 failed — identical at HEAD |
| responsive audit | 554 passed, 7 failed — identical at HEAD (42 failures at the pre-T06.5 tree) |
| productivity-ui (node) | crashes at HEAD too; its files are untouched by T07 |

The new suite covers: exact restore of adds/modifications/deletions, nested and
empty directories, empty files, commit and snapshot immutability, history intact,
repeated restore, entry point repair, plan counts, stranger/cross-project/invalid
ids, Free refusal twice, crafted paths, corrupt blob, stale revision, active run,
forced failure rollback with an orphan check, file-count ceiling, 1 MB byte-exact
restore, commit-after-restore, compare-after-restore, archived project, CSRF,
unknown field, non-numeric commit, rendered panel markers and no `window.confirm`.

The lifecycle failure is `the rename form posts natively`: the test expects
`class="stack-form"`, the page has rendered `class="pp-modal__body"` since the
rename dialog redesign, at HEAD as well. Left as-is (unrelated page).

## 14. Verification limits

- No browser was launched (browser automation is not permitted in this
  environment), so there are no screenshots and no real-browser visual check.
  UI behaviour was verified with the DOM harness against the shipped markup, and
  the shipped markup was rendered from the deployed tree.
- The live database is SQLite; the MySQL branch of `ws_lock_user()` and the
  MySQL migrations were not exercised here.
- No authenticated session was created on production and no production project
  was restored, so the live restore path was proven by probes (CSRF 419, routes
  303/404), not by a live data change.

## 15. Deployment

Deployed to `/var/www/noventix` on 2026-11-27 with backups
`/root/noventix-backups/pre-t07-20261127-155313.tar.gz` (the six replaced files)
and `noventix-pre-t07-20261127-155313.sqlite` (database).

- `php -l` clean on the four PHP files; deployed files are md5-identical to the
  tested staging tree.
- `/assets/workspace.css?v=34` → 200, 75,873 bytes; `/assets/workspace.js?v=36`
  → 200, 194,846 bytes; both contain the new restore rules.
- `GET /workspace/restore-plan`, `/workspace/commits`, `/workspace/commit-detail`,
  `/workspace/compare` → 303 to login; `POST /workspace/commit-restore` → 419
  (CSRF runs before anything else); `/` and `/login` → 200.
- The workspace page rendered from the deployed tree contains the commit-restore
  dialog and the v34/v36 pins.
- Live row counts unchanged: 52 versions, 25 projects, 13 users, 4 blobs.

### Restore reported as failed although it succeeded

Reported from production: restoring a saved version from «همهٔ نسخه‌ها» worked
(every request in the access log answered 200) but the dialog said
«بازیابی انجام نشد» and stayed open.

- **Cause:** in `runRestore` the success path reloaded the editor and the
  version list before writing its message, and `loadVersions()` rebuilds the
  timeline, which clears `current`. The message then read `current.seq` on a
  `null`, threw, and the outer `catch` replaced the success line with a failure
  and skipped the `dialog.close()`. Confirmed in the DOM harness: status
  `error`, text «بازیابی انجام نشد: Cannot read properties of null (reading
  'seq')», dialog still open.
- **Fix:** the version's seq and id are read once before the request, and the
  message and the close use those values. The commit-restore path already kept
  its own `plan` copy and was not affected.
- **Test:** a new workspace-ui case drives the whole flow against the shipped
  markup and asserts the success state, the message, the status line and the
  closed dialog.
- Redeployed 2026-11-27 with backup `pre-t07r-20261127-160751.tar.gz`; the pin
  moved to `workspace.js?v=36` and the live asset serves the fix.

The implementation commit is `5dc5953`; this report is committed after it, and
the live tree already serves the code from `5dc5953` (deployed 2026-11-27).
