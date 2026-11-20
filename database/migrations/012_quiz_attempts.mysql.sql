-- Sequential exam attempts. See the SQLite twin for the reasoning; the only
-- difference here is the engine's types and InnoDB's index length rules.
CREATE TABLE IF NOT EXISTS quiz_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  lesson_id BIGINT UNSIGNED NOT NULL,
  quiz_version CHAR(64) NOT NULL,
  attempt_no INT UNSIGNED NOT NULL,
  question_order LONGTEXT NOT NULL,
  option_orders LONGTEXT NOT NULL,
  pass_percent INT NOT NULL,
  question_count INT UNSIGNED NOT NULL,
  state ENUM('active','submitted') NOT NULL DEFAULT 'active',
  position INT UNSIGNED NOT NULL DEFAULT 0,
  started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  submitted_at DATETIME NULL,
  score_percent INT NULL,
  correct_count INT NULL,
  incorrect_count INT NULL,
  unanswered_count INT NULL,
  passed TINYINT(1) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_quiz_attempt_number (user_id, lesson_id, attempt_no),
  KEY idx_quiz_attempts_owner (user_id, lesson_id, state),
  KEY idx_quiz_attempts_active (user_id, state),
  CONSTRAINT chk_quiz_attempt_no CHECK (attempt_no >= 1),
  CONSTRAINT chk_quiz_attempt_pass CHECK (pass_percent BETWEEN 1 AND 100),
  CONSTRAINT chk_quiz_attempt_count CHECK (question_count >= 1),
  CONSTRAINT chk_quiz_attempt_position CHECK (position >= 0),
  CONSTRAINT chk_quiz_attempt_score CHECK (score_percent IS NULL OR score_percent BETWEEN 0 AND 100),
  CONSTRAINT fk_quiz_attempts_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_quiz_attempts_lesson FOREIGN KEY (lesson_id) REFERENCES lessons(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quiz_attempt_answers (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  attempt_id BIGINT UNSIGNED NOT NULL,
  position INT UNSIGNED NOT NULL,
  question_id VARCHAR(64) NOT NULL,
  option_id VARCHAR(64) NOT NULL,
  correct TINYINT(1) NOT NULL,
  answered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_quiz_answer_position (attempt_id, position),
  CONSTRAINT chk_quiz_answer_position CHECK (position >= 0),
  CONSTRAINT fk_quiz_answers_attempt FOREIGN KEY (attempt_id) REFERENCES quiz_attempts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
