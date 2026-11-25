-- Project organisation and productivity data. Every row carries its owner and
-- the composite foreign keys point at projects(user_id,id) and
-- project_tags(user_id,id), so a note, task or tag link can only name a project
-- or tag that belongs to the same account. Nothing here is exposed in the UI
-- yet; the tables exist so the later screens have one owner-checked home.
CREATE UNIQUE INDEX IF NOT EXISTS uq_projects_owner ON projects(user_id,id);
CREATE TABLE IF NOT EXISTS project_tags (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  name TEXT NOT NULL CHECK(trim(name)<>''),
  name_key TEXT NOT NULL CHECK(trim(name_key)<>''),
  color TEXT NOT NULL DEFAULT '',
  revision INTEGER NOT NULL DEFAULT 1 CHECK(revision>0),
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(user_id) REFERENCES users(id)
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_project_tags_name ON project_tags(user_id,name_key);
CREATE UNIQUE INDEX IF NOT EXISTS uq_project_tags_owner ON project_tags(user_id,id);
CREATE TABLE IF NOT EXISTS project_tag_links (
  project_id INTEGER NOT NULL,
  tag_id INTEGER NOT NULL,
  owner_id INTEGER NOT NULL,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY(project_id,tag_id),
  FOREIGN KEY(owner_id,project_id) REFERENCES projects(user_id,id),
  FOREIGN KEY(owner_id,tag_id) REFERENCES project_tags(user_id,id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_project_tag_links_tag ON project_tag_links(owner_id,tag_id);
CREATE TABLE IF NOT EXISTS project_notes (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  owner_id INTEGER NOT NULL,
  project_id INTEGER NOT NULL,
  title TEXT NOT NULL DEFAULT '',
  body TEXT NOT NULL,
  pinned INTEGER NOT NULL DEFAULT 0 CHECK(pinned IN (0,1)),
  revision INTEGER NOT NULL DEFAULT 1 CHECK(revision>0),
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CHECK(title<>'' OR body<>''),
  FOREIGN KEY(owner_id,project_id) REFERENCES projects(user_id,id)
);
CREATE INDEX IF NOT EXISTS idx_project_notes_project ON project_notes(owner_id,project_id,updated_at);
CREATE TABLE IF NOT EXISTS project_tasks (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  owner_id INTEGER NOT NULL,
  project_id INTEGER NOT NULL,
  title TEXT NOT NULL CHECK(trim(title)<>''),
  description TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'open' CHECK(status IN ('open','in_progress','done')),
  priority TEXT NOT NULL DEFAULT 'normal' CHECK(priority IN ('low','normal','high')),
  position INTEGER NOT NULL DEFAULT 0 CHECK(position>=0),
  due_at TEXT,
  completed_at TEXT,
  revision INTEGER NOT NULL DEFAULT 1 CHECK(revision>0),
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(owner_id,project_id) REFERENCES projects(user_id,id)
);
CREATE INDEX IF NOT EXISTS idx_project_tasks_project ON project_tasks(owner_id,project_id,status,position);
