-- Professional editor settings, one row per account. A setting is a preference,
-- never a capability: the plan gate stays in the backend, and a lapsed Pro
-- account keeps this row untouched so a renewal restores the same editor.
CREATE TABLE IF NOT EXISTS workspace_editor_settings (
    user_id INTEGER NOT NULL PRIMARY KEY,
    settings_json TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
