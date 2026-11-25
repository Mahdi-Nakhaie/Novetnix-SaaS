-- MySQL twin of the productivity tables. Keys are unsigned to match users.id
-- and projects.id, which InnoDB requires for the composite ownership keys, and
-- each composite key is backed by a unique index on the parent table.
CREATE TABLE IF NOT EXISTS project_tags (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(60) NOT NULL,
  name_key VARCHAR(60) NOT NULL,
  color VARCHAR(20) NOT NULL DEFAULT '',
  revision INT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_project_tags_name (user_id,name_key),
  UNIQUE KEY uq_project_tags_owner (user_id,id),
  CONSTRAINT chk_project_tags_name CHECK (CHAR_LENGTH(TRIM(name))>0),
  CONSTRAINT chk_project_tags_revision CHECK (revision>0),
  CONSTRAINT fk_project_tags_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS project_tag_links (
  project_id BIGINT UNSIGNED NOT NULL,
  tag_id BIGINT UNSIGNED NOT NULL,
  owner_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY(project_id,tag_id),
  KEY idx_project_tag_links_tag (owner_id,tag_id),
  CONSTRAINT fk_project_tag_links_project FOREIGN KEY (owner_id,project_id) REFERENCES projects(user_id,id),
  CONSTRAINT fk_project_tag_links_tag FOREIGN KEY (owner_id,tag_id) REFERENCES project_tags(user_id,id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS project_notes (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  owner_id BIGINT UNSIGNED NOT NULL,
  project_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(180) NOT NULL DEFAULT '',
  body TEXT NOT NULL,
  pinned TINYINT(1) NOT NULL DEFAULT 0,
  revision INT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_project_notes_project (owner_id,project_id,updated_at),
  CONSTRAINT chk_project_notes_content CHECK (CHAR_LENGTH(title)>0 OR CHAR_LENGTH(body)>0),
  CONSTRAINT chk_project_notes_pinned CHECK (pinned IN (0,1)),
  CONSTRAINT chk_project_notes_revision CHECK (revision>0),
  CONSTRAINT fk_project_notes_project FOREIGN KEY (owner_id,project_id) REFERENCES projects(user_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS project_tasks (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  owner_id BIGINT UNSIGNED NOT NULL,
  project_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(180) NOT NULL,
  description TEXT NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'open',
  priority VARCHAR(10) NOT NULL DEFAULT 'normal',
  position INT NOT NULL DEFAULT 0,
  due_at DATETIME NULL,
  completed_at DATETIME NULL,
  revision INT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_project_tasks_project (owner_id,project_id,status,position),
  CONSTRAINT chk_project_tasks_title CHECK (CHAR_LENGTH(TRIM(title))>0),
  CONSTRAINT chk_project_tasks_status CHECK (status IN ('open','in_progress','done')),
  CONSTRAINT chk_project_tasks_priority CHECK (priority IN ('low','normal','high')),
  CONSTRAINT chk_project_tasks_position CHECK (position>=0),
  CONSTRAINT chk_project_tasks_revision CHECK (revision>0),
  CONSTRAINT fk_project_tasks_project FOREIGN KEY (owner_id,project_id) REFERENCES projects(user_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
