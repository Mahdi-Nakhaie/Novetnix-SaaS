CREATE TABLE IF NOT EXISTS workspace_versions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id INT NOT NULL,
  owner_id INT NOT NULL,
  seq INT NOT NULL,
  revision INT NOT NULL,
  snapshot_json LONGTEXT NOT NULL,
  bytes BIGINT NOT NULL,
  digest VARCHAR(64) NOT NULL,
  source VARCHAR(20) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_workspace_version_seq (project_id, seq),
  KEY idx_workspace_versions_owner (owner_id, project_id, seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
