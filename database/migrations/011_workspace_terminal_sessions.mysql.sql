-- Terminal sessions tie consecutive commands to one account and one project so
-- each command's output stays attributable and a user can never address another
-- user's session. The runner remains the only place a command executes.
CREATE TABLE IF NOT EXISTS workspace_terminal_sessions (
    id VARCHAR(36) PRIMARY KEY,
    project_id BIGINT UNSIGNED NOT NULL,
    owner_id BIGINT UNSIGNED NOT NULL,
    revision INT NOT NULL,
    commands INT NOT NULL DEFAULT 0,
    state VARCHAR(16) NOT NULL DEFAULT 'open',
    created_at DATETIME NOT NULL,
    last_command_at DATETIME NULL,
    closed_at DATETIME NULL,
    CONSTRAINT fk_terminal_sessions_project FOREIGN KEY(project_id) REFERENCES projects(id),
    CONSTRAINT fk_terminal_sessions_owner FOREIGN KEY(owner_id) REFERENCES users(id),
    CONSTRAINT chk_terminal_sessions_commands CHECK(commands>=0),
    CONSTRAINT chk_terminal_sessions_state CHECK(state IN ('open','closed','expired'))
);
CREATE INDEX idx_terminal_sessions_owner ON workspace_terminal_sessions(owner_id,project_id,state);
