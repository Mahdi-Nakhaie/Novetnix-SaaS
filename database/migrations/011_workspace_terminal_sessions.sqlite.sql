-- Terminal sessions tie consecutive commands to one account and one project so
-- each command's output stays attributable and a user can never address another
-- user's session. The runner remains the only place a command executes.
CREATE TABLE IF NOT EXISTS workspace_terminal_sessions (
    id TEXT PRIMARY KEY,
    project_id INTEGER NOT NULL,
    owner_id INTEGER NOT NULL,
    revision INTEGER NOT NULL,
    commands INTEGER NOT NULL DEFAULT 0 CHECK(commands>=0),
    state TEXT NOT NULL DEFAULT 'open' CHECK(state IN ('open','closed','expired')),
    created_at TEXT NOT NULL,
    last_command_at TEXT,
    closed_at TEXT,
    FOREIGN KEY(project_id) REFERENCES projects(id),
    FOREIGN KEY(owner_id) REFERENCES users(id)
);
CREATE INDEX IF NOT EXISTS idx_terminal_sessions_owner ON workspace_terminal_sessions(owner_id,project_id,state);
