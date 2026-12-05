-- The compatibility verdict the dataset library shows and the importer trusts.
-- One row per dataset holds the importable files of the revision that was
-- checked; the timestamp lets a stale verdict be re-read from the Hub instead
-- of being served forever.
CREATE TABLE IF NOT EXISTS workspace_dataset_index (
    dataset_id TEXT PRIMARY KEY,
    revision TEXT NOT NULL,
    files_json TEXT NOT NULL,
    bytes INTEGER NOT NULL DEFAULT 0,
    checked_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_dataset_index_checked ON workspace_dataset_index(checked_at);
