-- MySQL mirror of 043_skill_medal_engine.sqlite.sql. Additive only.
CREATE TABLE IF NOT EXISTS medal_evaluation_policies (
  policy_version INT PRIMARY KEY,
  weights_json JSON NOT NULL,
  thresholds_json JSON NOT NULL,
  requirements_json JSON NOT NULL,
  active TINYINT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT chk_medal_policy_version CHECK (policy_version>=1),
  CONSTRAINT chk_medal_policy_active CHECK (active IN (0,1))
);
CREATE TABLE IF NOT EXISTS medal_evidence (
  id BIGINT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  category VARCHAR(16) NOT NULL,
  source_type VARCHAR(64) NOT NULL,
  source_id VARCHAR(190) NOT NULL,
  score DOUBLE NOT NULL,
  complexity DOUBLE NOT NULL DEFAULT 1,
  evidence_at DATETIME NOT NULL,
  metadata_json JSON NOT NULL,
  policy_version INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_medal_evidence(user_id,category,source_type,source_id),
  KEY idx_medal_evidence_user(user_id,evidence_at,id),
  CONSTRAINT chk_medal_evidence_score CHECK (score>=0 AND score<=100),
  CONSTRAINT chk_medal_evidence_complexity CHECK (complexity>0 AND complexity<=1),
  CONSTRAINT chk_medal_evidence_category CHECK (category IN ('project','assessment','challenge')),
  CONSTRAINT fk_medal_evidence_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS medal_skill_scores (
  user_id BIGINT UNSIGNED PRIMARY KEY,
  score DOUBLE NOT NULL,
  policy_version INT NOT NULL,
  components_json JSON NOT NULL,
  evidence_count INT NOT NULL,
  calculated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT chk_medal_score_range CHECK (score>=0 AND score<=100),
  CONSTRAINT chk_medal_score_count CHECK (evidence_count>=0),
  CONSTRAINT fk_medal_score_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS medal_score_changes (
  id BIGINT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  previous_score DOUBLE NULL,
  new_score DOUBLE NOT NULL,
  policy_version INT NOT NULL,
  reason VARCHAR(500) NOT NULL,
  evidence_id BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_medal_score_changes_user(user_id,id),
  CONSTRAINT fk_medal_score_changes_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
ALTER TABLE user_medal_history ADD COLUMN previous_score DOUBLE NULL;
ALTER TABLE user_medal_history ADD COLUMN new_score DOUBLE NULL;
ALTER TABLE user_medal_history ADD COLUMN policy_version INT NULL;
ALTER TABLE user_medal_history ADD COLUMN evidence_refs_json JSON NULL;
CREATE TABLE IF NOT EXISTS medal_promotion_reads (
  user_id BIGINT UNSIGNED NOT NULL,
  history_id BIGINT UNSIGNED NOT NULL,
  read_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY(user_id,history_id),
  CONSTRAINT fk_medal_promotion_reads_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_medal_promotion_reads_history FOREIGN KEY(history_id) REFERENCES user_medal_history(id) ON DELETE CASCADE
);

INSERT IGNORE INTO medal_ranks(rank_key,rank_order,title,title_en) VALUES
  ('copper',1,'کارآموز','Copper'),('bronze',2,'در حال رشد','Bronze'),
  ('silver',3,'توانمند','Silver'),('gold',4,'حرفه‌ای','Gold'),
  ('platinum',5,'پیشرفته','Platinum'),('diamond',6,'نخبه','Diamond'),
  ('titanium',7,'استثنایی','Titanium');
-- Policy version 1 is the PROPOSED scoring policy (weights, thresholds and
-- minimum evidence). It is not approved: it is stored with active=0 and the
-- automatic gate stays 0. Product approval of this exact policy is required
-- before either is turned on; nothing in this migration enables promotion.
INSERT IGNORE INTO medal_evaluation_policies(policy_version,weights_json,thresholds_json,requirements_json,active) VALUES
  (1,'{"project":40,"assessment":25,"challenge":20,"consistency":15}',
   '{"copper":0,"bronze":30,"silver":45,"gold":60,"platinum":72,"diamond":84,"titanium":93}',
   '{"bronze":{"project":1,"assessment":1,"challenge":0},"silver":{"project":2,"assessment":2,"challenge":1},"gold":{"project":3,"assessment":3,"challenge":2},"platinum":{"project":4,"assessment":4,"challenge":3},"diamond":{"project":5,"assessment":5,"challenge":4},"titanium":{"project":6,"assessment":6,"challenge":5}}',0);
INSERT IGNORE INTO gamification_config(skey,svalue) VALUES ('medal_auto_enabled','0');
UPDATE gamification_config SET svalue='0',updated_at=CURRENT_TIMESTAMP WHERE skey='medal_auto_enabled' AND svalue<>'0';
INSERT IGNORE INTO user_medals(user_id,rank_key,reason,source,rule_version,assigned_by)
  SELECT u.id,'copper','رتبهٔ آغازین بر اساس سیاست مدال مهارت','initial',1,'system'
  FROM users u WHERE NOT EXISTS (SELECT 1 FROM user_medals m WHERE m.user_id=u.id);
INSERT INTO user_medal_history(user_id,previous_rank,new_rank,reason,source,rule_version,assigned_by,new_score,policy_version)
  SELECT m.user_id,NULL,'copper',m.reason,m.source,1,'system',0,NULL FROM user_medals m
  WHERE m.rank_key='copper' AND m.source='initial'
    AND NOT EXISTS (SELECT 1 FROM user_medal_history h WHERE h.user_id=m.user_id AND h.new_rank='copper' AND h.source='initial' AND h.previous_rank IS NULL);
