-- Immutable project snapshots. Column types must match the unsigned parent
-- keys (users.id, projects.id) or InnoDB rejects the foreign keys; the SQLite
-- twin is the reference for the constraints.
CREATE TABLE IF NOT EXISTS workspace_versions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id BIGINT UNSIGNED NOT NULL,
  owner_id BIGINT UNSIGNED NOT NULL,
  seq INT NOT NULL,
  revision INT NOT NULL,
  snapshot_json LONGTEXT NOT NULL,
  bytes BIGINT NOT NULL,
  digest VARCHAR(64) NOT NULL,
  source VARCHAR(20) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_workspace_version_seq (project_id, seq),
  KEY idx_workspace_versions_owner (owner_id, project_id, seq),
  CONSTRAINT chk_workspace_versions_bytes CHECK (bytes >= 0),
  CONSTRAINT chk_workspace_versions_source CHECK (source IN ('create','save','files','import','output')),
  CONSTRAINT fk_workspace_versions_project FOREIGN KEY (project_id) REFERENCES projects(id),
  CONSTRAINT fk_workspace_versions_owner FOREIGN KEY (owner_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
