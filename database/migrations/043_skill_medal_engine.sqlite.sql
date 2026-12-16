-- Automatic global skill medal engine. Additive only: the approved rank and
-- history tables keep their ownership; policy, verified evidence and scores
-- live beside them.
CREATE TABLE IF NOT EXISTS medal_evaluation_policies (
  policy_version INTEGER PRIMARY KEY CHECK(policy_version>=1),
  weights_json TEXT NOT NULL CHECK(json_valid(weights_json)),
  thresholds_json TEXT NOT NULL CHECK(json_valid(thresholds_json)),
  requirements_json TEXT NOT NULL CHECK(json_valid(requirements_json)),
  active INTEGER NOT NULL DEFAULT 1 CHECK(active IN (0,1)),
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS medal_evidence (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  category TEXT NOT NULL CHECK(category IN ('project','assessment','challenge')),
  source_type TEXT NOT NULL CHECK(length(trim(source_type))>0),
  source_id TEXT NOT NULL CHECK(length(trim(source_id))>0),
  score REAL NOT NULL CHECK(score>=0 AND score<=100),
  complexity REAL NOT NULL DEFAULT 1 CHECK(complexity>0 AND complexity<=1),
  evidence_at TEXT NOT NULL,
  metadata_json TEXT NOT NULL DEFAULT '{}' CHECK(json_valid(metadata_json)),
  policy_version INTEGER NOT NULL CHECK(policy_version>=1),
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE(user_id,category,source_type,source_id),
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_medal_evidence_user ON medal_evidence(user_id,evidence_at,id);
CREATE TABLE IF NOT EXISTS medal_skill_scores (
  user_id INTEGER PRIMARY KEY,
  score REAL NOT NULL CHECK(score>=0 AND score<=100),
  policy_version INTEGER NOT NULL CHECK(policy_version>=1),
  components_json TEXT NOT NULL CHECK(json_valid(components_json)),
  evidence_count INTEGER NOT NULL CHECK(evidence_count>=0),
  calculated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS medal_score_changes (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  previous_score REAL,
  new_score REAL NOT NULL,
  policy_version INTEGER NOT NULL CHECK(policy_version>=1),
  reason TEXT NOT NULL,
  evidence_id INTEGER,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_medal_score_changes_user ON medal_score_changes(user_id,id);
ALTER TABLE user_medal_history ADD COLUMN previous_score REAL;
ALTER TABLE user_medal_history ADD COLUMN new_score REAL;
ALTER TABLE user_medal_history ADD COLUMN policy_version INTEGER;
ALTER TABLE user_medal_history ADD COLUMN evidence_refs_json TEXT;
CREATE TABLE IF NOT EXISTS medal_promotion_reads (
  user_id INTEGER NOT NULL,
  history_id INTEGER NOT NULL,
  read_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY(user_id,history_id),
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY(history_id) REFERENCES user_medal_history(id) ON DELETE CASCADE
);

INSERT OR IGNORE INTO medal_ranks(rank_key,rank_order,title,title_en) VALUES
  ('copper',1,'کارآموز','Copper'),('bronze',2,'در حال رشد','Bronze'),
  ('silver',3,'توانمند','Silver'),('gold',4,'حرفه‌ای','Gold'),
  ('platinum',5,'پیشرفته','Platinum'),('diamond',6,'نخبه','Diamond'),
  ('titanium',7,'استثنایی','Titanium');
-- Policy version 1 is the PROPOSED scoring policy (weights, thresholds and
-- minimum evidence). It is not approved: it is stored with active=0 and the
-- automatic gate stays 0. Product approval of this exact policy is required
-- before either is turned on; nothing in this migration enables promotion.
INSERT OR IGNORE INTO medal_evaluation_policies(policy_version,weights_json,thresholds_json,requirements_json,active) VALUES
  (1,'{"project":40,"assessment":25,"challenge":20,"consistency":15}',
   '{"copper":0,"bronze":30,"silver":45,"gold":60,"platinum":72,"diamond":84,"titanium":93}',
   '{"bronze":{"project":1,"assessment":1,"challenge":0},"silver":{"project":2,"assessment":2,"challenge":1},"gold":{"project":3,"assessment":3,"challenge":2},"platinum":{"project":4,"assessment":4,"challenge":3},"diamond":{"project":5,"assessment":5,"challenge":4},"titanium":{"project":6,"assessment":6,"challenge":5}}',0);
INSERT OR IGNORE INTO gamification_config(skey,svalue) VALUES ('medal_auto_enabled','0');
UPDATE gamification_config SET svalue='0',updated_at=CURRENT_TIMESTAMP WHERE skey='medal_auto_enabled' AND svalue<>'0';

-- Existing accounts start at the genuine Copper rank. A higher existing rank,
-- its history and any prior history are never touched. Both statements are
-- idempotent through the primary key and the NOT EXISTS guards.
INSERT OR IGNORE INTO user_medals(user_id,rank_key,reason,source,rule_version,assigned_by)
  SELECT u.id,'copper','رتبهٔ آغازین بر اساس سیاست مدال مهارت','initial',1,'system'
  FROM users u WHERE NOT EXISTS (SELECT 1 FROM user_medals m WHERE m.user_id=u.id);
INSERT INTO user_medal_history(user_id,previous_rank,new_rank,reason,source,rule_version,assigned_by,new_score,policy_version)
  SELECT m.user_id,NULL,'copper',m.reason,m.source,1,'system',0,NULL FROM user_medals m
  WHERE m.rank_key='copper' AND m.source='initial'
    AND NOT EXISTS (SELECT 1 FROM user_medal_history h WHERE h.user_id=m.user_id AND h.new_rank='copper' AND h.source='initial' AND h.previous_rank IS NULL);
