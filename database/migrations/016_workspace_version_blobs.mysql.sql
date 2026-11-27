-- Deduplicated snapshot content. A version keeps a manifest of paths, kinds,
-- sizes and sha256 hashes in manifest_json; the bytes live here once per owner
-- and hash, with refs counting the manifest entries that name them. Both
-- columns are nullable additions: rows written by an earlier release keep their
-- content in snapshot_json and are read through the same code path.
-- Column types match the unsigned parent key or InnoDB rejects the foreign key.
-- The table comes first so a database that already has the columns still gets
-- it: MySQL stops executing the rest of a file at the first error.
CREATE TABLE IF NOT EXISTS workspace_version_blobs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  owner_id BIGINT UNSIGNED NOT NULL,
  sha256 CHAR(64) NOT NULL,
  bytes BIGINT NOT NULL,
  data LONGTEXT NOT NULL,
  refs INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_workspace_version_blob (owner_id, sha256),
  KEY idx_workspace_version_blobs_owner (owner_id, refs),
  CONSTRAINT chk_workspace_version_blobs_bytes CHECK (bytes >= 0),
  CONSTRAINT chk_workspace_version_blobs_refs CHECK (refs >= 0),
  CONSTRAINT fk_workspace_version_blobs_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE workspace_versions ADD COLUMN manifest_json LONGTEXT NULL;
ALTER TABLE workspace_versions ADD COLUMN message TEXT NULL;
