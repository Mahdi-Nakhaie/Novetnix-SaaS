-- Course reviews and ratings. See the SQLite twin for the reasoning; only the
-- types, the engine and the index syntax differ.
CREATE TABLE IF NOT EXISTS course_reviews (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  course_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  rating TINYINT UNSIGNED NOT NULL,
  body TEXT NOT NULL,
  status ENUM('approved','hidden') NOT NULL DEFAULT 'approved',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_course_reviews_author (course_id, user_id),
  KEY idx_course_reviews_course (course_id, status, created_at),
  KEY idx_course_reviews_user (user_id),
  CONSTRAINT chk_course_reviews_rating CHECK (rating BETWEEN 1 AND 5),
  CONSTRAINT fk_course_reviews_course FOREIGN KEY (course_id) REFERENCES courses(id),
  CONSTRAINT fk_course_reviews_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
