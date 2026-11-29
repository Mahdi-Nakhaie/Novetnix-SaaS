-- One notebook per project. The cells are the durable document; the kernel is
-- a runtime that lives only while it is running, so kernel_id names the
-- sandbox the runner may still hold and never a saved interpreter state.
-- Outputs are written by the server when a cell finishes and kept apart from
-- cells_json, so an autosave can never overwrite the answer of a running cell.
CREATE TABLE IF NOT EXISTS workspace_notebooks (
    project_id INTEGER NOT NULL PRIMARY KEY,
    user_id INTEGER NOT NULL,
    kernel_id TEXT NOT NULL,
    cells_json TEXT NOT NULL,
    outputs_json TEXT NOT NULL DEFAULT '{}',
    pending_json TEXT,
    revision INTEGER NOT NULL DEFAULT 1,
    -- The highest execution number this document has shown. Jupyter numbers
    -- cells per kernel, but the count is kept here too so a saved notebook
    -- still reports it before a kernel is started again.
    execution_count INTEGER NOT NULL DEFAULT 0,
    kernel_state TEXT NOT NULL DEFAULT 'stopped',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
