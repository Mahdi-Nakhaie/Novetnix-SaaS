-- A notebook is a file, not a project.
--
-- Until now one row served the whole project, so two .ipynb files could not be
-- edited without one overwriting the other, and a kernel could outlive the
-- document it was started for. The row now names the path it belongs to, and
-- the primary key names it too, so each file keeps its own cells, outputs,
-- revision and kernel.
--
-- The existing project row is kept under the empty path: that is the document a
-- request without a path still reaches, and dropping it would silently lose a
-- notebook someone is already working in. SQLite cannot widen a primary key in
-- place, so the table is rebuilt and the old row carried across.
--
-- Apply exactly once. This file replaces the table, so running it against a
-- table that already has the path column would copy every file's document back
-- to the empty path and collapse them into one. database/connection.php asks
-- for the column before it applies this, and a fresh database applies it once.

CREATE TABLE IF NOT EXISTS workspace_notebooks_v2 (
    project_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    path TEXT NOT NULL DEFAULT '',
    kernel_id TEXT NOT NULL,
    cells_json TEXT NOT NULL,
    outputs_json TEXT NOT NULL DEFAULT '{}',
    pending_json TEXT,
    revision INTEGER NOT NULL DEFAULT 1,
    execution_count INTEGER NOT NULL DEFAULT 0,
    kernel_state TEXT NOT NULL DEFAULT 'stopped',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (project_id, user_id, path),
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- A kernel belongs to the document it was started for, so the request that
-- creates the file row starts from nothing rather than borrowing a namespace.
INSERT OR IGNORE INTO workspace_notebooks_v2(project_id,user_id,path,kernel_id,cells_json,outputs_json,pending_json,revision,execution_count,kernel_state,created_at,updated_at)
    SELECT project_id,user_id,'',kernel_id,cells_json,outputs_json,pending_json,revision,execution_count,kernel_state,created_at,updated_at
    FROM workspace_notebooks;

DROP TABLE workspace_notebooks;
ALTER TABLE workspace_notebooks_v2 RENAME TO workspace_notebooks;
