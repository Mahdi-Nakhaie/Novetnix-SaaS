-- One notebook per project. The cells are the durable document; the kernel is
-- a runtime that lives only while it is running, so kernel_id names the
-- sandbox the runner may still hold and never a saved interpreter state.
-- Outputs are written by the server when a cell finishes and kept apart from
-- cells_json, so an autosave can never overwrite the answer of a running cell.
CREATE TABLE IF NOT EXISTS workspace_notebooks (
    project_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    kernel_id VARCHAR(36) NOT NULL,
    cells_json LONGTEXT NOT NULL,
    outputs_json LONGTEXT NOT NULL,
    pending_json LONGTEXT NULL,
    revision INT NOT NULL DEFAULT 1,
    execution_count INT NOT NULL DEFAULT 0,
    kernel_state VARCHAR(16) NOT NULL DEFAULT 'stopped',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_workspace_notebooks_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    CONSTRAINT fk_workspace_notebooks_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
