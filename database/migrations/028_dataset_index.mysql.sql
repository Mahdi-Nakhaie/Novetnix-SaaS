-- The compatibility verdict the dataset library shows and the importer trusts.
-- One row per dataset holds the importable files of the revision that was
-- checked; the timestamp lets a stale verdict be re-read from the Hub instead
-- of being served forever.
CREATE TABLE IF NOT EXISTS workspace_dataset_index (
    dataset_id VARCHAR(96) NOT NULL PRIMARY KEY,
    revision VARCHAR(40) NOT NULL,
    files_json MEDIUMTEXT NOT NULL,
    bytes INT NOT NULL DEFAULT 0,
    checked_at BIGINT NOT NULL,
    INDEX idx_dataset_index_checked (checked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
