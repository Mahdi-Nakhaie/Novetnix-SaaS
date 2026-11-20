-- Sequential exam attempts.
--
-- The exam used to be one page that graded every answer at once and kept only
-- the latest score on lesson_progress. These two tables replace that with an
-- attempt that has its own identity: a question sequence, an option sequence
-- per question, one locked answer per question, and a result that is written
-- once and never edited.
--
-- The question order and the option order are stored as JSON on the attempt,
-- not derived at read time, because a reshuffle on refresh would break every
-- answer already given and because the correct option must keep its original
-- identity. Grading compares option ids, never display positions.
CREATE TABLE IF NOT EXISTS quiz_attempts (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  lesson_id INTEGER NOT NULL,
  quiz_version TEXT NOT NULL,
  attempt_no INTEGER NOT NULL CHECK(attempt_no >= 1),
  question_order TEXT NOT NULL,
  option_orders TEXT NOT NULL,
  pass_percent INTEGER NOT NULL CHECK(pass_percent BETWEEN 1 AND 100),
  question_count INTEGER NOT NULL CHECK(question_count >= 1),
  state TEXT NOT NULL DEFAULT 'active' CHECK(state IN ('active','submitted')),
  position INTEGER NOT NULL DEFAULT 0 CHECK(position >= 0),
  started_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  submitted_at TEXT,
  score_percent INTEGER CHECK(score_percent BETWEEN 0 AND 100),
  correct_count INTEGER,
  incorrect_count INTEGER,
  unanswered_count INTEGER,
  passed INTEGER CHECK(passed IN (0,1)),
  UNIQUE(user_id, lesson_id, attempt_no),
  FOREIGN KEY(user_id) REFERENCES users(id),
  FOREIGN KEY(lesson_id) REFERENCES lessons(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_quiz_attempts_owner ON quiz_attempts(user_id, lesson_id, state);
CREATE INDEX IF NOT EXISTS idx_quiz_attempts_active ON quiz_attempts(user_id, state);

-- One row per question the user has answered. The UNIQUE key is what makes a
-- replayed submission harmless: a second write for the same position finds the
-- row already there and is refused rather than overwriting the first answer.
CREATE TABLE IF NOT EXISTS quiz_attempt_answers (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  attempt_id INTEGER NOT NULL,
  position INTEGER NOT NULL CHECK(position >= 0),
  question_id TEXT NOT NULL,
  option_id TEXT NOT NULL,
  correct INTEGER NOT NULL CHECK(correct IN (0,1)),
  answered_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE(attempt_id, position),
  FOREIGN KEY(attempt_id) REFERENCES quiz_attempts(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_quiz_attempt_answers_attempt ON quiz_attempt_answers(attempt_id, position);
