-- The kernel belongs to the workspace, not to the file.
--
-- Until now every .ipynb row carried its own kernel_id, so opening a second
-- notebook started a second interpreter with an empty namespace: a value set
-- in one notebook did not exist in the next, and a third notebook hit the
-- runner's host cap and was refused outright. The project's stated model is
-- one persistent kernel per workspace, so the identity moves up a level.
--
-- The notebook row keeps its kernel_id column as a mirror of this table's id;
-- nothing reads it as an authority any more. pending_json moves here too,
-- because "the kernel is running a cell" is a property of the interpreter that
-- the whole workspace shares. A pending record now names the path it came
-- from, so an answer is stored against the notebook that asked for it.
--
-- A kernel that is live at the moment this runs keeps running under its old
-- identity and is stopped by the runner's own idle reaper; the migration never
-- touches a sandbox, because it runs inside a database connection.
--
-- Apply once. database/connection.php asks whether the table exists first, so
-- the backfill below cannot reset a live kernel's state on every request.

CREATE TABLE IF NOT EXISTS workspace_kernels (
    project_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    kernel_id TEXT NOT NULL,
    state TEXT NOT NULL DEFAULT 'stopped',
    pending_json TEXT,
    execution_count INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (project_id, user_id),
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- The workspace keeps the kernel identity of its oldest notebook row, and
-- every row of that workspace is pointed at it, so a reader that still looks
-- at workspace_notebooks.kernel_id sees the one kernel the workspace now has.
INSERT OR IGNORE INTO workspace_kernels(project_id,user_id,kernel_id,state,pending_json,execution_count,created_at,updated_at)
    SELECT project_id,user_id,MIN(kernel_id),'stopped',NULL,MAX(execution_count),MIN(created_at),CURRENT_TIMESTAMP
    FROM workspace_notebooks
    GROUP BY project_id,user_id;

UPDATE workspace_notebooks
    SET kernel_id=(SELECT k.kernel_id FROM workspace_kernels k WHERE k.project_id=workspace_notebooks.project_id AND k.user_id=workspace_notebooks.user_id),
        kernel_state='stopped',
        pending_json=NULL;
