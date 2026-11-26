-- Course reviews and ratings.
--
-- The product page used to state that no rating backend existed; this table is
-- that backend. One row per learner per course (the UNIQUE key is the duplicate
-- guard), a whole-star rating, and an optional written review. Nothing is
-- aggregated into the course table: the average is always read from the rows
-- that exist, so a score can never drift away from the reviews it describes.
--
-- A review is public only while its status is 'approved'. The column exists so
-- a review can be withdrawn without deleting the learner's history; submission
-- itself publishes, which is the same policy the community posts already use.
CREATE TABLE IF NOT EXISTS course_reviews (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  course_id INTEGER NOT NULL,
  user_id INTEGER NOT NULL,
  rating INTEGER NOT NULL CHECK(rating BETWEEN 1 AND 5),
  body TEXT NOT NULL DEFAULT '' CHECK(length(body) <= 2000),
  status TEXT NOT NULL DEFAULT 'approved' CHECK(status IN ('approved','hidden')),
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE(course_id, user_id),
  FOREIGN KEY(course_id) REFERENCES courses(id),
  FOREIGN KEY(user_id) REFERENCES users(id)
);
CREATE INDEX IF NOT EXISTS idx_course_reviews_course ON course_reviews(course_id, status, created_at);
CREATE INDEX IF NOT EXISTS idx_course_reviews_user ON course_reviews(user_id);
