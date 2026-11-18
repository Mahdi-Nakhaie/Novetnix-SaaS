CREATE TABLE IF NOT EXISTS workspace_versions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  project_id INTEGER NOT NULL,
  owner_id INTEGER NOT NULL,
  seq INTEGER NOT NULL,
  revision INTEGER NOT NULL,
  snapshot_json TEXT NOT NULL,
  bytes INTEGER NOT NULL CHECK(bytes>=0),
  digest VARCHAR(64) NOT NULL,
  source VARCHAR(20) NOT NULL CHECK(source IN ('create','save','files','import','output')),
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE(project_id, seq),
  FOREIGN KEY(project_id) REFERENCES projects(id),
  FOREIGN KEY(owner_id) REFERENCES users(id)
);
CREATE INDEX IF NOT EXISTS idx_workspace_versions_owner ON workspace_versions(owner_id, project_id, seq);
