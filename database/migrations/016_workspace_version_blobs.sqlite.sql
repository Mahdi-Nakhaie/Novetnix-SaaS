-- Deduplicated snapshot content. A version keeps a manifest of paths, kinds,
-- sizes and sha256 hashes in manifest_json; the bytes live here once per owner
-- and hash, with refs counting the manifest entries that name them. Both
-- columns are nullable additions: rows written by an earlier release keep their
-- content in snapshot_json and are read through the same code path.
-- The table comes first so a database that already has the columns still gets
-- it: MySQL stops executing the rest of a file at the first error.
CREATE TABLE IF NOT EXISTS workspace_version_blobs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  owner_id INTEGER NOT NULL,
  sha256 VARCHAR(64) NOT NULL,
  bytes INTEGER NOT NULL CHECK(bytes>=0),
  data TEXT NOT NULL,
  refs INTEGER NOT NULL DEFAULT 0 CHECK(refs>=0),
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE(owner_id, sha256),
  FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_workspace_version_blobs_owner ON workspace_version_blobs(owner_id, refs);

ALTER TABLE workspace_versions ADD COLUMN manifest_json TEXT NULL;
ALTER TABLE workspace_versions ADD COLUMN message TEXT NULL;
