# Task 06.1 — Versioning architecture and snapshot engine

Scope: the storage and service foundation only. Commit creation UI, history UI,
diff UI and the restore workflow stay in T06.2–T07.

## What already existed

`src/workspace_versions.php` (219 lines) recorded a version of the project state
that a change was about to replace: `ws_save()` and `ws_op()` call
`ws_version_record()` inside the same transaction that updates
`project_workspaces`, so the row and the change commit or roll back together.
`seq` is linear per project, `revision` is the project revision the state
belonged to, `ws_version_compare()`, `ws_version_show()` and
`ws_version_restore()` already existed and were wired to the panel.

## Audit

| Capability | Existing implementation | Evidence | Assessment |
|---|---|---|---|
| Version data model | `workspace_versions` with project/owner/seq/revision/source/created_at/restored_from | `database/migrations/009_*`, `010_*`; 30 live rows | PASS (keys and indexes sound; only the storage reference was missing) |
| Snapshot persistence | whole project JSON copied into `snapshot_json` on every record | old `ws_version_record()` line 57 | GAP — full copy per save |
| File/folder preservation | full map of path → `{kind,data}` in the copy | old `ws_version_digest()`/`ws_version_show()` | PASS (paths, folders, empty files all stored) |
| Snapshot integrity | digest stored, never checked on read | old `ws_version_show()` line 101 decoded and served directly | GAP |
| Snapshot integrity (hash correctness) | `base64_decode(...) ?: ''` hashed `"0"` as empty | old line 23 | GAP — a save from `""` to `"0"` recorded nothing |
| Ownership isolation | every query scoped by `owner_id` + `project_id` | old `ws_version_get()`, `ws_version_compare()` | PASS |
| Path safety | paths validated by `ws_path()` before use | `src/workspace.php:56` | PASS |
| Atomic operations | version written inside the caller's transaction under `ws_lock_user()` | `ws_save()`, `ws_op()` | PASS |
| Storage efficiency | every save stores a full second copy | old line 57 | GAP |
| Scalability (SQL) | trim used `LIMIT -1 OFFSET`, SQLite-only | old line 64 | GAP for MySQL |
| Cleanup | `ws_version_purge()` existed but was never called; project purge and account deletion deleted rows directly | `src/workspace.php` purge path, `src/auth.php` | GAP once content is shared |
| Error recovery | rollback covers the row; nothing to recover on disk | — | PASS (nothing is written outside the database) |

## What changed, and why

1. **Content-addressed storage** (`workspace_version_blobs`, migration 016).
   A version keeps a manifest — path, kind, bytes, sha256 — in
   `manifest_json`; the bytes live once per `(owner_id, sha256)`. An edit that
   changes one file adds one blob instead of a second copy of the project.
   Legacy rows keep their content in `snapshot_json` and are read through the
   same materialiser, so the 30 rows already in the live database still read.
2. **Integrity is verified on every read.** Each blob is hashed against the
   hash it was filed under; the manifest digest is re-checked against
   `digest`. A missing or altered blob raises a runtime failure instead of
   serving wrong content, and `ws_version_verify()` reports it without
   materialising the version for the caller.
3. **The digest bug is fixed** for new rows; the old formula is kept only to
   verify rows written by the previous release (`ws_version_digest_legacy()`).
4. **Portable trim.** `LIMIT 1 OFFSET n` replaces `LIMIT -1 OFFSET n`.
5. **Reference-safe cleanup.** `ws_version_purge()` releases each manifest
   entry's blob (guarded by `refs >= n`, deleted only at `refs <= 0`) and is now
   used by the project purge path; account deletion clears the account's blobs.
   The blob table's foreign key cascades on user deletion.
6. **Service boundary** for the next subtasks: `ws_version_meta()`,
   `ws_version_manifest()`, `ws_version_file()`, `ws_version_verify()`, plus the
   existing `ws_version_list()`, `ws_version_show()`, `ws_version_compare()`.
   `message` is a nullable column and an optional argument, unused by this task.

## Deliberately unchanged

- A version still records the state **before** a change, written inside the
  caller's transaction under the account lock.
- `bytes` and the quota charge still mean the logical size of the state
  (`strlen(json_encode(files))`), not the bytes the store happens to keep.
- All existing function names and signatures; `ws_version_record()` only gained
  an optional `$message`.
- Compare and restore behaviour, the panel payload, the plan gates, and
  `ws_save()`/`ws_op()`/`ws_create()` themselves.

## Schema

`workspace_version_blobs(id, owner_id, sha256, bytes, data, refs, created_at)`
with `UNIQUE(owner_id, sha256)`, an index on `(owner_id, refs)` and
`FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE`.
`workspace_versions` gains two nullable columns: `manifest_json`, `message`.
The table is created before the `ALTER TABLE` statements so a re-run on MySQL
(which stops at the first error) still creates the table.

## Integration contracts

- **T06.2** calls `ws_version_record($user,$project,'save',$message)` — the
  commit message is stored, and snapshot logic is not duplicated.
- **T06.3** reads `ws_version_list()` / `ws_version_meta()` /
  `ws_version_manifest()`; no current working file is touched.
- **T06.4** reads content through `ws_version_files_of_row()` (already used by
  `ws_version_compare()`), so diffing never depends on storage layout.
- **T07** restores from `ws_version_files_of_row()` + `ws_version_insert()`,
  exactly as `ws_version_restore()` already does.

## Tests

`tools/tests/tests-workspace-versions.php` (89 checks) covers snapshot
creation, empty projects, nested folders, empty files/folders, a folder with no
empty file beside it, additions/modifications/deletions, path preservation,
integrity hashes, immutability, cross-account access, invalid identifiers, path
traversal, a lost-race save in a child process, an interrupted write, shared
content and purge, editor file operations, archive/purge lifecycle, a legacy
row with the old digest, corruption detection, the message slot, schema
portability and final reference counts.
