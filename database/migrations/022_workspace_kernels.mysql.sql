-- The kernel belongs to the workspace, not to the file. See the SQLite twin of
-- this migration for the reasoning; the statements are the same in both.
--
-- Apply once. database/connection.php asks whether the table exists first, so
-- the backfill below cannot reset a live kernel's state on every request.

CREATE TABLE IF NOT EXISTS workspace_kernels (
    project_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    kernel_id VARCHAR(36) NOT NULL,
    state VARCHAR(16) NOT NULL DEFAULT 'stopped',
    pending_json LONGTEXT NULL,
    execution_count INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (project_id, user_id),
    CONSTRAINT fk_workspace_kernels_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    CONSTRAINT fk_workspace_kernels_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO workspace_kernels(project_id,user_id,kernel_id,state,pending_json,execution_count,created_at,updated_at)
    SELECT project_id,user_id,MIN(kernel_id),'stopped',NULL,MAX(execution_count),MIN(created_at),CURRENT_TIMESTAMP
    FROM workspace_notebooks
    GROUP BY project_id,user_id;

UPDATE workspace_notebooks n
    JOIN workspace_kernels k ON k.project_id=n.project_id AND k.user_id=n.user_id
    SET n.kernel_id=k.kernel_id,
        n.kernel_state='stopped',
        n.pending_json=NULL;
