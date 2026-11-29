-- A notebook is a file, not a project; see 021_notebook_paths.sqlite.sql for
-- why the table is rebuilt instead of altered. MySQL cannot widen a primary key
-- in place either, and dropping it while a foreign key still depends on it is
-- refused, so the new table is built beside the old one and swapped in.
--
-- Apply exactly once: re-running it would copy every file's document back to
-- the empty path. database/connection.php asks for the path column first.

CREATE TABLE IF NOT EXISTS workspace_notebooks_v2 (
    project_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    path VARCHAR(255) NOT NULL DEFAULT '',
    kernel_id VARCHAR(36) NOT NULL,
    cells_json LONGTEXT NOT NULL,
    outputs_json LONGTEXT NOT NULL,
    pending_json LONGTEXT NULL,
    revision INT NOT NULL DEFAULT 1,
    execution_count INT NOT NULL DEFAULT 0,
    kernel_state VARCHAR(16) NOT NULL DEFAULT 'stopped',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (project_id, user_id, path),
    CONSTRAINT fk_workspace_notebooks2_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    CONSTRAINT fk_workspace_notebooks2_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO workspace_notebooks_v2(project_id,user_id,path,kernel_id,cells_json,outputs_json,pending_json,revision,execution_count,kernel_state,created_at,updated_at)
    SELECT project_id,user_id,'',kernel_id,cells_json,outputs_json,pending_json,revision,execution_count,kernel_state,created_at,updated_at
    FROM workspace_notebooks;

DROP TABLE IF EXISTS workspace_notebooks;
RENAME TABLE workspace_notebooks_v2 TO workspace_notebooks;
