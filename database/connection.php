<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/config/config.php';

function db_glossary_normalize(string $value): string {
    $value=strtr(mb_strtolower($value),['ي'=>'ی','ك'=>'ک']);
    return trim(preg_replace('/\s+/u',' ',$value) ?? '');
}

function glossary_backfill_legacy(PDO $db): void {
    $hasTerms=(int)$db->query('SELECT COUNT(*) FROM glossary_terms')->fetchColumn()>0;
    $source=dirname(__DIR__).'/curriculum/glossary.json';
    if (!is_file($source)) return;
    $data=json_decode((string)file_get_contents($source),true,512,JSON_THROW_ON_ERROR);
    $db->beginTransaction();
    try {
        $taxonomy=[
            'ai-fundamentals'=>'مبانی هوش مصنوعی','python'=>'Python','math-statistics'=>'ریاضیات و آمار','machine-learning'=>'یادگیری ماشین','deep-learning'=>'یادگیری عمیق','neural-networks'=>'شبکه‌های عصبی','transformers'=>'ترنسفورمرها','nlp'=>'پردازش زبان طبیعی','llm'=>'مدل‌های زبانی بزرگ','generative-ai'=>'هوش مصنوعی مولد','prompt-engineering'=>'مهندسی پرامپت','ai-agents'=>'عامل‌های هوش مصنوعی','rag'=>'RAG','embedding'=>'Embedding','vector-database'=>'Vector Database','computer-vision'=>'بینایی ماشین','audio-processing'=>'پردازش صوت','data-science'=>'علم داده','fine-tuning-peft'=>'Fine-tuning و PEFT','model-evaluation'=>'ارزیابی مدل‌ها','quantization'=>'Quantization','deployment'=>'استقرار مدل‌ها','mlops-llmops'=>'MLOps و LLMOps','ai-safety'=>'امنیت و ایمنی هوش مصنوعی','ai-infrastructure'=>'زیرساخت هوش مصنوعی'
        ];
        $legacyMap=['fundamentals'=>'ai-fundamentals','ml'=>'machine-learning','dl'=>'deep-learning','generative'=>'generative-ai','llm'=>'llm','prompt'=>'prompt-engineering','agents'=>'ai-agents','rag'=>'rag','training'=>'fine-tuning-peft','evaluation'=>'model-evaluation','ethics'=>'ai-safety','security'=>'ai-safety','application'=>'data-science','software'=>'mlops-llmops','hardware'=>'ai-infrastructure','math'=>'math-statistics','reinforcement'=>'machine-learning','deployment'=>'deployment','alignment'=>'ai-safety'];
        $categoryInsert=$db->prepare('INSERT INTO glossary_categories(slug,name) VALUES (?,?)');
        $categoryIds=[];
        foreach ($taxonomy as $slug=>$name) {
            $existing=$db->prepare('SELECT id FROM glossary_categories WHERE slug=?');
            $existing->execute([$slug]);
            $categoryIds[$slug]=(int)$existing->fetchColumn();
            if (!$categoryIds[$slug]) { $categoryInsert->execute([$slug,$name]); $categoryIds[$slug]=(int)$db->lastInsertId(); }
        }
        if ($hasTerms) { $db->commit(); return; }
        $termInsert=$db->prepare('INSERT INTO glossary_terms(slug,term_en,term_fa,letter,alternative_translations,short_definition,full_definition,canonical_key,search_text,publication_status) VALUES (?,?,?,?,?,?,?,?,?,?)');
        $termCategoryInsert=$db->prepare('INSERT INTO glossary_term_categories(term_id,category_id) VALUES (?,?)');
        $termIds=[];
        foreach ($data['entries'] as $entry) {
            $term=(string)$entry['term'];
            $title=(string)$entry['title'];
            $definition=(string)$entry['definition'];
            $termInsert->execute([(string)$entry['key'],$term,$title,strtoupper(substr($term,0,1)),'[]',$definition,$definition,db_glossary_normalize($term.' '.$title),db_glossary_normalize((string)($entry['search'] ?? $term.' '.$title.' '.$definition)),'published']);
            $termId=(int)$db->lastInsertId();
            $termIds[(string)$entry['key']]=$termId;
            if (isset($legacyMap[$entry['category']],$categoryIds[$legacyMap[$entry['category']]])) $termCategoryInsert->execute([$termId,$categoryIds[$legacyMap[$entry['category']]]]);
        }
        $relationInsert=$db->prepare("INSERT INTO glossary_term_relations(term_id,related_term_id,relation_type) VALUES (?,?, 'related')");
        $relationKeys=[];
        foreach ($data['entries'] as $entry) foreach (($entry['related'] ?? []) as $related) if (isset($termIds[$entry['key']],$termIds[$related]) && $termIds[$entry['key']]!==$termIds[$related]) {
            $relationKey=$termIds[$entry['key']].':'.$termIds[$related];
            if (isset($relationKeys[$relationKey])) continue;
            $relationKeys[$relationKey]=true;
            $relationInsert->execute([$termIds[$entry['key']],$termIds[$related]]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function glossary_seed_initial_drafts(PDO $db): void {
    $source=dirname(__DIR__).'/curriculum/glossary_initial_drafts.json';
    if (!is_file($source)) return;
    $data=json_decode((string)file_get_contents($source),true,512,JSON_THROW_ON_ERROR);
    if (($data['status'] ?? '')!=='draft' || !is_array($data['entries'] ?? null)) return;
    $db->beginTransaction();
    try {
        $categoryIds=[];
        foreach ($db->query('SELECT id,slug FROM glossary_categories')->fetchAll() as $category) $categoryIds[$category['slug']]=(int)$category['id'];
        $termExists=$db->prepare('SELECT id FROM glossary_terms WHERE slug=? OR canonical_key=?');
        $termInsert=$db->prepare('INSERT INTO glossary_terms(slug,term_en,term_fa,letter,alternative_translations,abbreviation,short_definition,full_definition,beginner_explanation,technical_explanation,advanced_explanation,how_it_works,practical_example,code_example,use_cases,advantages,limitations,search_text,difficulty_level,canonical_key,publication_status,reviewed_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NULL)');
        $categoryInsert=$db->prepare('INSERT INTO glossary_term_categories(term_id,category_id) VALUES (?,?)');
        $sourceLookup=$db->prepare('SELECT id FROM glossary_sources WHERE identifier=?');
        $sourceInsert=$db->prepare('INSERT INTO glossary_sources(title,publisher,source_type,url,identifier) VALUES (?,?,?,?,?)');
        $termSourceInsert=$db->prepare('INSERT INTO glossary_term_sources(term_id,source_id,citation_order) VALUES (?,?,0)');
        $revisionInsert=$db->prepare('INSERT INTO glossary_revisions(term_id,editor_id,snapshot_json) VALUES (?,NULL,?)');
        foreach ($data['entries'] as $entry) {
            $key=(string)$entry['key'];
            $termExists->execute([$key,$key]);
            if ($termExists->fetchColumn()) continue;
            $search=db_glossary_normalize(implode(' ',[(string)$entry['term'],(string)$entry['title'],(string)$entry['short_definition'],implode(' ',(array)$entry['alternative_translations'])]));
            $termInsert->execute([$key,(string)$entry['term'],(string)$entry['title'],strtoupper(substr((string)$entry['term'],0,1)),json_encode($entry['alternative_translations'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),(string)$entry['abbreviation'],(string)$entry['short_definition'],(string)$entry['full_definition'],(string)$entry['beginner_explanation'],(string)$entry['technical_explanation'],(string)$entry['advanced_explanation'],(string)$entry['how_it_works'],(string)$entry['practical_example'],(string)$entry['code_example'],json_encode($entry['use_cases'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),json_encode($entry['advantages'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),json_encode($entry['limitations'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$search,(string)$entry['difficulty_level'],$key,'draft']);
            $termId=(int)$db->lastInsertId();
            if (isset($categoryIds[$entry['category']])) $categoryInsert->execute([$termId,$categoryIds[$entry['category']]]);
            $sourceData=$entry['source'];
            $sourceLookup->execute([(string)$sourceData['url']]);
            $sourceId=(int)$sourceLookup->fetchColumn();
            if (!$sourceId) {
                $sourceInsert->execute([(string)$sourceData['title'],(string)$sourceData['publisher'],str_contains((string)$sourceData['url'],'arxiv.org')?'paper':'documentation',(string)$sourceData['url'],(string)$sourceData['url']]);
                $sourceId=(int)$db->lastInsertId();
            }
            $termSourceInsert->execute([$termId,$sourceId]);
            $revisionInsert->execute([$termId,json_encode($entry,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function glossary_expand_categories(PDO $db, string $release='category-expansion-20261021', string $filename='glossary-category-expansion.json'): void {
    $db->exec('CREATE TABLE IF NOT EXISTS glossary_content_releases (release_key VARCHAR(80) PRIMARY KEY)');
    $check=$db->prepare('SELECT release_key FROM glossary_content_releases WHERE release_key=?');
    $check->execute([$release]);
    if ($check->fetchColumn()) return;
    $data=json_decode((string)file_get_contents(dirname(__DIR__).'/curriculum/'.$filename),true,512,JSON_THROW_ON_ERROR);
    $db->beginTransaction();
    try {
        $claim='INSERT INTO glossary_content_releases(release_key) VALUES (?)';
        $claim.=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? ' ON DUPLICATE KEY UPDATE release_key=glossary_content_releases.release_key' : ' ON CONFLICT(release_key) DO NOTHING';
        $claimed=$db->prepare($claim);
        $claimed->execute([$release]);
        if ($claimed->rowCount()===0) { $db->commit(); return; }
        $lookup=$db->prepare('SELECT id FROM glossary_terms WHERE slug=? OR canonical_key=? OR LOWER(term_en)=LOWER(?)');
        $insert=$db->prepare('INSERT INTO glossary_terms(slug,term_en,term_fa,letter,alternative_translations,short_definition,full_definition,beginner_explanation,technical_explanation,advanced_explanation,how_it_works,practical_example,code_example,use_cases,advantages,limitations,search_text,difficulty_level,canonical_key,publication_status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($data['entries'] as $entry) {
            $canonical=db_glossary_normalize($entry['term'].' '.$entry['title']);
            $lookup->execute([$entry['key'],$canonical,$entry['term']]);
            if ($lookup->fetchColumn()) continue;
            $search=db_glossary_normalize(implode(' ',[$entry['term'],$entry['title'],$entry['definition'],$entry['explanation']]));
            $insert->execute([$entry['key'],$entry['term'],$entry['title'],strtoupper(substr($entry['term'],0,1)),'[]',$entry['definition'],$entry['explanation'],'','','','',$entry['example'],$entry['code'],'[]','[]','[]',$search,'beginner',$canonical,'published']);
        }
        $link=$db->prepare('INSERT INTO glossary_term_categories(term_id,category_id) SELECT t.id,c.id FROM glossary_terms t CROSS JOIN glossary_categories c WHERE t.slug=? AND c.slug=? AND t.publication_status=\'published\' AND NOT EXISTS (SELECT 1 FROM glossary_term_categories tc WHERE tc.term_id=t.id AND tc.category_id=c.id)');
        foreach ($data['categories'] as $category=>$slugs) {
            foreach ($slugs as $slug) $link->execute([$slug,$category]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function seed_foundations_quiz(PDO $db): void {
    $quiz=json_decode((string)file_get_contents(dirname(__DIR__).'/curriculum/ai-foundations-session1-quiz.json'),true,512,JSON_THROW_ON_ERROR);
    $sql='INSERT INTO lesson_quizzes(lesson_id,pass_percent,questions_json) SELECT l.id,?,? FROM lessons l INNER JOIN courses c ON c.id=l.course_id WHERE c.slug=? AND l.position=1';
    $sql.=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? ' ON DUPLICATE KEY UPDATE lesson_id=lesson_quizzes.lesson_id' : ' ON CONFLICT(lesson_id) DO NOTHING';
    $db->prepare($sql)->execute([$quiz['pass_percent'],json_encode($quiz['questions'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),'ai-foundations']);
}

// The version table's CHECK lists the sources the earlier releases wrote, and
// an explicit commit is a new one. Neither engine can widen a CHECK in place:
// SQLite has to rebuild the table, MySQL swaps the named constraint. Both are
// done once, after reading the definition the database actually holds, so a
// database that already carries 'commit' is never touched again. The rebuild
// keeps every row and id, and recreates the indexes the table had.
function db_widen_version_sources(PDO $db, string $driver): void {
    try {
        if ($driver==='mysql') {
            $create=$db->query('SHOW CREATE TABLE workspace_versions')->fetch();
            $definition=(string)($create['Create Table'] ?? '');
            if ($definition==='' || str_contains($definition,"'commit'")) return;
            $db->exec('ALTER TABLE workspace_versions DROP CONSTRAINT chk_workspace_versions_source');
            $db->exec("ALTER TABLE workspace_versions ADD CONSTRAINT chk_workspace_versions_source CHECK (source IN ('create','save','files','import','output','commit'))");
            return;
        }
        $definition=(string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='workspace_versions'")->fetchColumn();
        if ($definition==='' || str_contains($definition,"'commit'")) return;
        $db->beginTransaction();
        try {
            $db->exec('DROP TABLE IF EXISTS workspace_versions_rebuild');
            $db->exec("CREATE TABLE workspace_versions_rebuild (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                project_id INTEGER NOT NULL,
                owner_id INTEGER NOT NULL,
                seq INTEGER NOT NULL,
                revision INTEGER NOT NULL,
                snapshot_json TEXT NOT NULL,
                bytes INTEGER NOT NULL CHECK(bytes>=0),
                digest VARCHAR(64) NOT NULL,
                source VARCHAR(20) NOT NULL CHECK(source IN ('create','save','files','import','output','commit')),
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                manifest_json TEXT NULL,
                message TEXT NULL,
                restored_from INTEGER NULL,
                restored_at TEXT NULL,
                commit_key VARCHAR(64) NULL,
                UNIQUE(project_id, seq),
                FOREIGN KEY(project_id) REFERENCES projects(id),
                FOREIGN KEY(owner_id) REFERENCES users(id)
            )");
            $db->exec('INSERT INTO workspace_versions_rebuild(id,project_id,owner_id,seq,revision,snapshot_json,bytes,digest,source,created_at,manifest_json,message,restored_from,restored_at,commit_key)
                SELECT id,project_id,owner_id,seq,revision,snapshot_json,bytes,digest,source,created_at,manifest_json,message,restored_from,restored_at,commit_key FROM workspace_versions');
            $db->exec('DROP TABLE workspace_versions');
            $db->exec('ALTER TABLE workspace_versions_rebuild RENAME TO workspace_versions');
            $db->exec('CREATE INDEX IF NOT EXISTS idx_workspace_versions_owner ON workspace_versions(owner_id, project_id, seq)');
            $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uniq_workspace_version_commit ON workspace_versions(project_id, commit_key)');
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    } catch (Throwable $e) { }
}

function db_support_ticket_columns(PDO $db,string $driver,string $table): array {
    $names=[];
    if ($driver==='sqlite') {
        foreach ($db->query('PRAGMA table_info('.$table.')') as $column) $names[(string)$column['name']]=true;
    } else {
        $statement=$db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $statement->execute([$table]);
        foreach ($statement->fetchAll() as $column) $names[(string)$column['COLUMN_NAME']]=true;
    }
    return $names;
}

function db_support_ticket_index(PDO $db,string $driver,string $table,string $index): bool {
    if ($driver==='sqlite') {
        $statement=$db->prepare("SELECT 1 FROM sqlite_master WHERE type='index' AND name=?");
        $statement->execute([$index]);
        return (bool)$statement->fetchColumn();
    }
    $statement=$db->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? LIMIT 1');
    $statement->execute([$table,$index]);
    return (bool)$statement->fetchColumn();
}

function db_support_public_id(PDO $db): string {
    for ($i=0;$i<6;$i++) {
        $candidate='NV-'.strtoupper(bin2hex(random_bytes(6)));
        $statement=$db->prepare('SELECT 1 FROM tickets WHERE public_id=? LIMIT 1');
        $statement->execute([$candidate]);
        if (!$statement->fetchColumn()) return $candidate;
    }
    return 'NV-'.strtoupper(bin2hex(random_bytes(8)));
}

// The support tables predate the ticketing lifecycle. Their columns are added
// one by one rather than by replaying migration 023, so a live database that is
// missing some of them still reaches the full shape even if an earlier attempt
// stopped halfway. The function is idempotent: it is safe on every connect.
function db_support_table_exists(PDO $db,string $driver,string $table): bool {
    if ($driver==='sqlite') {
        $statement=$db->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
    } else {
        $statement=$db->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    }
    $statement->execute([$table]);
    return (bool)$statement->fetchColumn();
}

// The columns have to exist before the schema file runs: the schema also
// declares the support indexes, and CREATE INDEX on a column the old table does
// not have yet would fail the whole connect. This half therefore runs first and
// does nothing but add missing columns; the indexes, the attachments table and
// the backfill stay in db_upgrade_support_tickets() below, after the schema.
function db_upgrade_support_columns(PDO $db,string $driver): void {
    $mysql=$driver==='mysql';
    $definitions=[
        'tickets'=>[
            'public_id'=>$mysql?'VARCHAR(24) NULL':'TEXT',
            'category'=>$mysql?"VARCHAR(20) NOT NULL DEFAULT 'other'":"TEXT NOT NULL DEFAULT 'other'",
            'updated_at'=>$mysql?'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP':"TEXT NOT NULL DEFAULT ''",
            'last_message_at'=>$mysql?'DATETIME NULL':'TEXT',
            'closed_at'=>$mysql?'DATETIME NULL':'TEXT',
            'request_key'=>$mysql?'VARCHAR(64) NULL':'TEXT',
        ],
        'ticket_replies'=>[
            'sender_type'=>$mysql?"VARCHAR(16) NOT NULL DEFAULT 'student'":"TEXT NOT NULL DEFAULT 'student'",
            'read_at'=>$mysql?'DATETIME NULL':'TEXT',
            'updated_at'=>$mysql?'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP':"TEXT NOT NULL DEFAULT ''",
            'request_key'=>$mysql?'VARCHAR(64) NULL':'TEXT',
        ],
    ];
    foreach ($definitions as $table=>$columns) {
        // A brand-new database has no support table yet; the schema file will
        // create it complete, so there is nothing to widen here.
        if (!db_support_table_exists($db,$driver,$table)) continue;
        $existing=db_support_ticket_columns($db,$driver,$table);
        foreach ($columns as $column=>$definition) {
            if (isset($existing[$column])) continue;
            try { $db->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' '.$definition); }
            catch (Throwable $e) { db_schema_warning('Support schema column '.$table.'.'.$column.' failed',$e); }
        }
    }
}

// The complete upgrade: widening, indexes, the attachments table and the
// backfill. It repeats the column step so a caller that only has this function
// — the test suite, a maintenance script — still reaches the full shape.
function db_upgrade_support_tickets(PDO $db,string $driver): void {
    db_upgrade_support_columns($db,$driver);
    $mysql=$driver==='mysql';
    $attachments=$mysql
        ? 'CREATE TABLE IF NOT EXISTS ticket_attachments (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, ticket_id BIGINT UNSIGNED NOT NULL, message_id BIGINT UNSIGNED NULL, uploaded_by BIGINT UNSIGNED NULL, storage_path VARCHAR(255) NOT NULL, original_name VARCHAR(255) NOT NULL, mime_type VARCHAR(100) NOT NULL DEFAULT \'application/octet-stream\', size_bytes BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_ticket_attachments_ticket (ticket_id,id), CONSTRAINT fk_ticket_attachments_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE, CONSTRAINT fk_ticket_attachments_message FOREIGN KEY (message_id) REFERENCES ticket_replies(id) ON DELETE CASCADE, CONSTRAINT fk_ticket_attachments_user FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        : 'CREATE TABLE IF NOT EXISTS ticket_attachments (id INTEGER PRIMARY KEY AUTOINCREMENT, ticket_id INTEGER NOT NULL, message_id INTEGER, uploaded_by INTEGER, storage_path TEXT NOT NULL, original_name TEXT NOT NULL, mime_type TEXT NOT NULL DEFAULT \'application/octet-stream\', size_bytes INTEGER NOT NULL CHECK(size_bytes>0), created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(ticket_id) REFERENCES tickets(id) ON DELETE CASCADE, FOREIGN KEY(message_id) REFERENCES ticket_replies(id) ON DELETE CASCADE, FOREIGN KEY(uploaded_by) REFERENCES users(id) ON DELETE SET NULL)';
    try { $db->exec($attachments); } catch (Throwable $e) { db_schema_warning('Support attachments table failed: ',$e); }
    $indexes=[
        ['tickets','uniq_tickets_public','CREATE UNIQUE INDEX uniq_tickets_public ON tickets(public_id)',true],
        ['tickets','uniq_tickets_request','CREATE UNIQUE INDEX uniq_tickets_request ON tickets(user_id,request_key)',true],
        ['tickets','idx_tickets_user_last','CREATE INDEX idx_tickets_user_last ON tickets(user_id,last_message_at)',false],
        ['tickets','idx_tickets_queue','CREATE INDEX idx_tickets_queue ON tickets(status,last_message_at)',false],
        ['ticket_replies','idx_ticket_replies_ticket','CREATE INDEX idx_ticket_replies_ticket ON ticket_replies(ticket_id,id)',false],
        ['ticket_replies','idx_ticket_replies_sender','CREATE INDEX idx_ticket_replies_sender ON ticket_replies(user_id,created_at)',false],
        ['ticket_replies','idx_ticket_replies_unread','CREATE INDEX idx_ticket_replies_unread ON ticket_replies(ticket_id,sender_type,read_at)',false],
        ['ticket_replies','uniq_ticket_replies_request','CREATE UNIQUE INDEX uniq_ticket_replies_request ON ticket_replies(user_id,request_key)',true],
        ['ticket_attachments','idx_ticket_attachments_ticket','CREATE INDEX idx_ticket_attachments_ticket ON ticket_attachments(ticket_id,id)',false],
    ];
    foreach ($indexes as [$table,$index,$sql,$unique]) {
        if (db_support_ticket_index($db,$driver,$table,$index)) continue;
        // SQLite needs a partial unique index: a NULL request key must not
        // collide with another request that also omitted one.
        if ($driver==='sqlite' && $unique && str_contains($sql,'request_key')) $sql.=' WHERE request_key IS NOT NULL';
        // The index names one of the columns added above. If an add failed, the
        // index cannot exist yet; the next connect retries both, so this is
        // reported with its reason instead of hidden behind a class name.
        try { $db->exec($sql); }
        catch (Throwable $e) { db_schema_warning('Support schema index '.$index.' failed',$e); }
    }
    $backfilled=(int)$db->query("SELECT COUNT(*) FROM settings WHERE skey='support_tickets_backfilled'")->fetchColumn();
    if ($backfilled===0) {
        $backfillOk=true;
        try {
            $db->exec("UPDATE tickets SET last_message_at=COALESCE((SELECT MAX(created_at) FROM ticket_replies r WHERE r.ticket_id=tickets.id),created_at) WHERE last_message_at IS NULL OR last_message_at=''");
            $db->exec("UPDATE tickets SET updated_at=COALESCE(NULLIF(last_message_at,''),created_at) WHERE updated_at IS NULL OR updated_at=''");
            $db->exec("UPDATE tickets SET closed_at=COALESCE(NULLIF(updated_at,''),created_at) WHERE status='closed' AND (closed_at IS NULL OR closed_at='')");
            $db->exec("UPDATE ticket_replies SET updated_at=created_at WHERE updated_at IS NULL OR updated_at=''");
            // One-time: a legacy reply written by an admin account is the
            // support side. Later promotions never relabel old student messages.
            $db->exec("UPDATE ticket_replies SET sender_type='admin' WHERE sender_type='student' AND EXISTS (SELECT 1 FROM users WHERE users.id=ticket_replies.user_id AND users.role='admin')");
        } catch (Throwable $e) { $backfillOk=false; db_schema_warning('Support backfill failed: ',$e); }
        // The marker is only written after a complete backfill, so a failed
        // attempt is retried on the next connect instead of being forgotten.
        if ($backfillOk) {
            try {
                if ($mysql) $db->exec("INSERT IGNORE INTO settings(skey,svalue) VALUES ('support_tickets_backfilled','1')");
                else $db->exec("INSERT OR IGNORE INTO settings(skey,svalue) VALUES ('support_tickets_backfilled','1')");
            } catch (Throwable $e) { }
        }
    }
    // A row inserted outside the service (an old script, a manual import) still
    // gets its opaque number the next time the application connects.
    $statement=$db->query("SELECT id FROM tickets WHERE public_id IS NULL OR public_id='' LIMIT 500");
    $pending=$statement ? $statement->fetchAll() : [];
    foreach ($pending as $row) {
        try { $db->prepare('UPDATE tickets SET public_id=? WHERE id=?')->execute([db_support_public_id($db),(int)$row['id']]); }
        catch (Throwable $e) { db_schema_warning('Support public id backfill failed: ',$e); }
    }
}

/* A schema step that could not run. Before this helper these were written with
   error_log, which has no destination under this FPM pool, so a failed
   migration left no trace at all. The message names the step; the exception
   supplies the class and the category. */
function db_schema_warning(string $message,?Throwable $error=null): void {
    if (!function_exists('log_warning')) { error_log($message); return; }
    if ($error!==null) { log_exception($error,'database','schema',['detail'=>$message],'warning'); return; }
    log_warning('database','schema',$message);
}

function db(): PDO {
    static $db;
    if ($db instanceof PDO) return $db;

    try {
        $dsn = (string)config_value('DB_DSN', 'sqlite:'.dirname(__DIR__).'/storage/noventix.sqlite');
        if (str_starts_with($dsn,'sqlite:')) {
            $dir=dirname(substr($dsn,7));
            if (!is_dir($dir) && !mkdir($dir,0750,true) && !is_dir($dir)) throw new RuntimeException('Database storage is unavailable.');
        }
        $db = new PDO($dsn, config_value('DB_USER'), config_value('DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false]);
        $driver=$db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!in_array($driver,['sqlite','mysql'],true)) throw new RuntimeException('Unsupported database driver.');
        if ($driver==='sqlite') $db->exec('PRAGMA foreign_keys=ON');
        // Widen the support tables before the schema file, which also declares
        // their indexes; see db_upgrade_support_columns().
        db_upgrade_support_columns($db,$driver);
        $schema=$driver==='mysql' ? '/database/schema.mysql.sql' : '/database/schema.sqlite.sql';
        $db->exec(file_get_contents(dirname(__DIR__).$schema));
        // Analytics filters activity by event and date and users by signup
        // date. SQLite declares these indexes in the schema file; MySQL has no
        // IF NOT EXISTS for keys, so each one is added once and a database that
        // already has it ignores the duplicate-key error.
        if ($driver==='mysql') {
            foreach ([
                'ALTER TABLE users ADD INDEX idx_users_created (created_at)',
                'ALTER TABLE lesson_progress ADD INDEX idx_lesson_progress_completed (status,completed_at)',
                'ALTER TABLE project_completions ADD INDEX idx_project_completions_completed (completed_at)',
            ] as $analyticsIndex) { try { $db->exec($analyticsIndex); } catch (Throwable $e) { } }
        }
        try { $db->exec('ALTER TABLE users ADD COLUMN profile_image '.($driver==='mysql' ? "VARCHAR(40) NOT NULL DEFAULT ''" : "TEXT NOT NULL DEFAULT ''")); } catch (Throwable $e) { }
        try { $db->exec('ALTER TABLE users ADD COLUMN bio '.($driver==='mysql' ? "VARCHAR(1000) NOT NULL DEFAULT ''" : "TEXT NOT NULL DEFAULT ''")); } catch (Throwable $e) { }
        // Task 04: the account status the users module reads and writes. An
        // existing database gains the columns once; every later attempt is the
        // expected duplicate-column error.
        try { $db->exec("ALTER TABLE users ADD COLUMN status ".($driver==='mysql' ? "VARCHAR(16) NOT NULL DEFAULT 'active'" : "TEXT NOT NULL DEFAULT 'active'")); } catch (Throwable $e) { }
        try { $db->exec('ALTER TABLE users ADD COLUMN suspended_at '.($driver==='mysql' ? 'DATETIME NULL' : 'TEXT')); } catch (Throwable $e) { }
        try { $db->exec('ALTER TABLE users ADD COLUMN suspended_reason '.($driver==='mysql' ? 'VARCHAR(500) NULL' : 'TEXT')); } catch (Throwable $e) { }
        try { $db->exec('ALTER TABLE users ADD COLUMN suspended_by '.($driver==='mysql' ? 'BIGINT UNSIGNED NULL' : 'INTEGER')); } catch (Throwable $e) { }
        // The index is created after the column exists, never from the schema
        // file: on an existing database the table is not re-created, so an
        // index there would run against a column that is not there yet.
        if ($driver==='mysql') { try { $db->exec('ALTER TABLE users ADD INDEX idx_users_status (status,created_at)'); } catch (Throwable $e) { } }
        else { try { $db->exec('CREATE INDEX IF NOT EXISTS idx_users_status ON users(status,created_at)'); } catch (Throwable $e) { } }
        $migration=$driver==='mysql' ? '/database/migrations/001_glossary.mysql.sql' : '/database/migrations/001_glossary.sqlite.sql';
        $db->exec(file_get_contents(dirname(__DIR__).$migration));
        $darychehMigration=$driver==='mysql' ? '/database/migrations/002_darycheh.mysql.sql' : '/database/migrations/002_darycheh.sqlite.sql';
        $db->exec(file_get_contents(dirname(__DIR__).$darychehMigration));
        $adminMigration=$driver==='mysql' ? '/database/migrations/003_darycheh_admin.mysql.sql' : '/database/migrations/003_darycheh_admin.sqlite.sql';
        $db->exec(file_get_contents(dirname(__DIR__).$adminMigration));
        $productMigration=$driver==='mysql' ? '/database/migrations/004_darycheh_products.mysql.sql' : '/database/migrations/004_darycheh_products.sqlite.sql';
        $db->exec(file_get_contents(dirname(__DIR__).$productMigration));
        $cartMigration=$driver==='mysql' ? '/database/migrations/005_cart_orders.mysql.sql' : '/database/migrations/005_cart_orders.sqlite.sql';
        try { $db->exec(file_get_contents(dirname(__DIR__).$cartMigration)); } catch (Throwable $e) { }
        $contactMigration=$driver==='mysql' ? '/database/migrations/006_contact_fields.mysql.sql' : '/database/migrations/006_contact_fields.sqlite.sql';
        try { $db->exec(file_get_contents(dirname(__DIR__).$contactMigration)); } catch (Throwable $e) { }
        $categoryMigration=$driver==='mysql' ? '/database/migrations/007_project_categories.mysql.sql' : '/database/migrations/007_project_categories.sqlite.sql';
        try { $db->exec(file_get_contents(dirname(__DIR__).$categoryMigration)); } catch (Throwable $e) { }
        // Ownership is enforced per user, so a category must belong to the same
        // account as the project. SQLite cannot add this constraint later, so
        // the application checks it in the same transaction as every write.
        try { $db->exec('ALTER TABLE projects ADD COLUMN category_id '.($driver==='mysql' ? 'INT NULL' : 'INTEGER NULL')); } catch (Throwable $e) { }
        try { $db->exec('CREATE INDEX idx_projects_category ON projects(user_id,category_id)'); } catch (Throwable $e) { }
        $entryMigration=$driver==='mysql' ? '/database/migrations/008_workspace_entrypoint.mysql.sql' : '/database/migrations/008_workspace_entrypoint.sqlite.sql';
        try { $db->exec(file_get_contents(dirname(__DIR__).$entryMigration)); } catch (Throwable $e) { }
        $versionMigration=$driver==='mysql' ? '/database/migrations/009_workspace_versions.mysql.sql' : '/database/migrations/009_workspace_versions.sqlite.sql';
        try { $db->exec(file_get_contents(dirname(__DIR__).$versionMigration)); } catch (Throwable $e) { }
        $restoreMigration=$driver==='mysql' ? '/database/migrations/010_workspace_version_restore.mysql.sql' : '/database/migrations/010_workspace_version_restore.sqlite.sql';
        try { $db->exec(file_get_contents(dirname(__DIR__).$restoreMigration)); } catch (Throwable $e) { }
        $terminalMigration=$driver==='mysql' ? '/database/migrations/011_workspace_terminal_sessions.mysql.sql' : '/database/migrations/011_workspace_terminal_sessions.sqlite.sql';
        try { $db->exec(file_get_contents(dirname(__DIR__).$terminalMigration)); } catch (Throwable $e) { }
        // A session keeps its own working directory and the run that last moved
        // it. The statement is retried on every connect, so an existing table
        // gains the columns once and every later attempt is a harmless error.
        $terminalCwdMigration=$driver==='mysql' ? '/database/migrations/018_terminal_cwd.mysql.sql' : '/database/migrations/018_terminal_cwd.sqlite.sql';
        try { $db->exec(file_get_contents(dirname(__DIR__).$terminalCwdMigration)); } catch (Throwable $e) { }
        try { $db->exec('ALTER TABLE workspace_terminal_sessions ADD COLUMN cwd '.($driver==='mysql' ? "VARCHAR(160) NOT NULL DEFAULT ''" : "TEXT NOT NULL DEFAULT ''")); } catch (Throwable $e) { }
        try { $db->exec('ALTER TABLE workspace_terminal_sessions ADD COLUMN cwd_run '.($driver==='mysql' ? 'BIGINT UNSIGNED NULL' : 'INTEGER')); } catch (Throwable $e) { }
        try { $db->exec('ALTER TABLE workspace_runs ADD COLUMN terminal_session '.($driver==='mysql' ? 'VARCHAR(36) NULL' : 'TEXT')); } catch (Throwable $e) { }
        // Attempts replace the single-page quiz; existing lesson_progress rows
        // stay as they are and keep counting as completed lessons.
        $examMigration=$driver==='mysql' ? '/database/migrations/012_quiz_attempts.mysql.sql' : '/database/migrations/012_quiz_attempts.sqlite.sql';
        try { $db->exec(file_get_contents(dirname(__DIR__).$examMigration)); } catch (Throwable $e) { }
        if ($driver==='mysql') {
            // Early MySQL databases created workspace_versions before its keys
            // were defined. The repair runs only while the keys are missing, so
            // a database that is already correct never rebuilds the table.
            try {
                $keys=(int)$db->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='workspace_versions' AND CONSTRAINT_TYPE='FOREIGN KEY'")->fetchColumn();
                if ($keys===0) $db->exec(file_get_contents(dirname(__DIR__).'/database/migrations/014_workspace_versions_mysql_repair.mysql.sql'));
            } catch (Throwable $e) { }
        }
        // Productivity rows name a project and a tag through their owner, so
        // both parent tables need a unique key on (owner,id) for the composite
        // foreign keys in migration 013 to be accepted. SQLite creates that
        // index inside the migration file; MySQL has no IF NOT EXISTS for keys.
        if ($driver==='mysql') {
            try { $db->exec('ALTER TABLE projects ADD UNIQUE KEY uq_projects_owner (user_id,id)'); } catch (Throwable $e) { }
        }
        $productivityMigration=$driver==='mysql' ? '/database/migrations/013_project_productivity.mysql.sql' : '/database/migrations/013_project_productivity.sqlite.sql';
        try { $db->exec(file_get_contents(dirname(__DIR__).$productivityMigration)); } catch (Throwable $e) { }
        // Course reviews carry the learner's rating and written review in one
        // row per course; the unique (course_id,user_id) key is what stops a
        // second submission, so the guard lives in the schema, not in the view.
        $reviewMigration=$driver==='mysql' ? '/database/migrations/015_course_reviews.mysql.sql' : '/database/migrations/015_course_reviews.sqlite.sql';
        try { $db->exec(file_get_contents(dirname(__DIR__).$reviewMigration)); } catch (Throwable $e) { }
        // Snapshot content is stored once per owner and hash. The migration only
        // adds a table and two nullable columns; rows written before it keep
        // their content in snapshot_json and stay readable.
        $blobMigration=$driver==='mysql' ? '/database/migrations/016_workspace_version_blobs.mysql.sql' : '/database/migrations/016_workspace_version_blobs.sqlite.sql';
        try { $db->exec(file_get_contents(dirname(__DIR__).$blobMigration)); } catch (Throwable $e) { }
        // A commit is a version row with a message. Its request key makes a
        // retried commit find the row it already wrote; the unique key is what
        // holds when two retries arrive at the same moment.
        $commitMigration=$driver==='mysql' ? '/database/migrations/017_workspace_commits.mysql.sql' : '/database/migrations/017_workspace_commits.sqlite.sql';
        try { $db->exec(file_get_contents(dirname(__DIR__).$commitMigration)); } catch (Throwable $e) { }
        // A Professional editor setting is a preference per account, never a
        // capability: the plan gate stays in the code, and a lapsed Pro account
        // keeps its row so a renewal restores the same editor.
        $editorSettingsMigration=$driver==='mysql' ? '/database/migrations/019_editor_settings.mysql.sql' : '/database/migrations/019_editor_settings.sqlite.sql';
        try { $db->exec(file_get_contents(dirname(__DIR__).$editorSettingsMigration)); } catch (Throwable $e) { }
        // A notebook is a document plus the identity of the kernel that runs it;
        // the interpreter itself lives only in the runner, so this table holds
        // no runtime state that could go stale.
        $notebookMigration=$driver==='mysql' ? '/database/migrations/020_workspace_notebooks.mysql.sql' : '/database/migrations/020_workspace_notebooks.sqlite.sql';
        try { $db->exec(file_get_contents(dirname(__DIR__).$notebookMigration)); } catch (Throwable $e) { }
        // A notebook belongs to one .ipynb file. The rebuild carries the old
        // project-wide document over under the empty path, so an environment
        // that already had a notebook keeps it. Unlike the other migrations
        // this one has to be asked first: it replaces the table, so re-running
        // it on every connect would collapse every file's document back into
        // the empty path. The path column is the mark that it already ran.
        $notebookPathMigration=$driver==='mysql' ? '/database/migrations/021_notebook_paths.mysql.sql' : '/database/migrations/021_notebook_paths.sqlite.sql';
        $notebookPathsReady=false;
        try {
            if ($driver==='sqlite') {
                foreach ($db->query('PRAGMA table_info(workspace_notebooks)') as $column) {
                    if (($column['name'] ?? '')==='path') { $notebookPathsReady=true; break; }
                }
            } else {
                $notebookPathsReady=(bool)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='workspace_notebooks' AND COLUMN_NAME='path'")->fetchColumn();
            }
        } catch (Throwable $e) { }
        if (!$notebookPathsReady) {
            try { $db->exec(file_get_contents(dirname(__DIR__).$notebookPathMigration)); } catch (Throwable $e) { }
        }
        // One kernel per workspace, not one per .ipynb. Like the path migration
        // above this has to be asked first rather than run on every connect:
        // its backfill resets the kernel state of every notebook, which would
        // throw away a live kernel's busy marker on each page load. The table
        // existing is the mark that it already ran.
        $workspaceKernelsMigration=$driver==='mysql' ? '/database/migrations/022_workspace_kernels.mysql.sql' : '/database/migrations/022_workspace_kernels.sqlite.sql';
        $workspaceKernelsReady=false;
        try {
            if ($driver==='sqlite') {
                $workspaceKernelsReady=(bool)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='workspace_kernels'")->fetchColumn();
            } else {
                $workspaceKernelsReady=(bool)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='workspace_kernels'")->fetchColumn();
            }
        } catch (Throwable $e) { }
        if (!$workspaceKernelsReady) {
            try { $db->exec(file_get_contents(dirname(__DIR__).$workspaceKernelsMigration)); } catch (Throwable $e) { }
        }
        db_upgrade_support_tickets($db,$driver);
        // Task 06: a support reply may be written by the panel owner, who is an
        // admin_accounts row rather than a users row. The column is the mark that
        // the rebuild already ran, so a database that has it is never rebuilt.
        $replyAdminReady=false;
        try {
            if ($driver==='sqlite') {
                foreach ($db->query('PRAGMA table_info(ticket_replies)') as $column) {
                    if (($column['name'] ?? '')==='admin_account_id') { $replyAdminReady=true; break; }
                }
            } else {
                $replyAdminReady=(bool)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ticket_replies' AND COLUMN_NAME='admin_account_id'")->fetchColumn();
            }
        } catch (Throwable $e) { }
        if (!$replyAdminReady) {
            $replyAdminMigration=$driver==='mysql' ? '/database/migrations/027_support_admin_author.mysql.sql' : '/database/migrations/027_support_admin_author.sqlite.sql';
            try { $db->exec(file_get_contents(dirname(__DIR__).$replyAdminMigration)); } catch (Throwable $e) { db_schema_warning('Support reply author migration failed: ',$e); }
        }
        // The indexes are created after the column exists, never from the schema
        // file: on an existing database the table is not re-created, so an index
        // there would run against a column that is not there yet.
        if ($driver==='sqlite') {
            try { $db->exec('CREATE INDEX IF NOT EXISTS idx_ticket_replies_admin ON ticket_replies(admin_account_id,created_at)'); } catch (Throwable $e) { }
            try { $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uniq_ticket_replies_admin_request ON ticket_replies(admin_account_id,request_key) WHERE request_key IS NOT NULL'); } catch (Throwable $e) { }
        } else {
            try { $db->exec('ALTER TABLE ticket_replies ADD INDEX idx_ticket_replies_admin (admin_account_id,created_at)'); } catch (Throwable $e) { }
            try { $db->exec('ALTER TABLE ticket_replies ADD UNIQUE INDEX uniq_ticket_replies_admin_request (admin_account_id,request_key)'); } catch (Throwable $e) { }
        }
        // The dataset library keeps the compatibility verdict of each dataset it
        // has shown, so a search does not re-list the same repository on the Hub
        // for every reader. The table is additive; an existing database only
        // creates it once.
        $datasetIndexReady=false;
        try {
            if ($driver==='sqlite') {
                $datasetIndexReady=(bool)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='workspace_dataset_index'")->fetchColumn();
            } else {
                $datasetIndexReady=(bool)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='workspace_dataset_index'")->fetchColumn();
            }
        } catch (Throwable $e) { }
        if (!$datasetIndexReady) {
            $datasetIndexMigration=$driver==='mysql' ? '/database/migrations/028_dataset_index.mysql.sql' : '/database/migrations/028_dataset_index.sqlite.sql';
            try { $db->exec(file_get_contents(dirname(__DIR__).$datasetIndexMigration)); } catch (Throwable $e) { db_schema_warning('Dataset index migration failed: ',$e); }
        }
        // Gamification: the XP ledger, the collected achievements and the read
        // state of comment notifications. The schema file above already creates
        // them, so the migration only runs for a database whose table is
        // missing; the backfill below is what an existing database needs.
        $gamificationReady=false;
        try {
            if ($driver==='sqlite') {
                $gamificationReady=(bool)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='xp_transactions'")->fetchColumn();
            } else {
                $gamificationReady=(bool)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='xp_transactions'")->fetchColumn();
            }
        } catch (Throwable $e) { }
        if (!$gamificationReady) {
            $gamificationMigration=$driver==='mysql' ? '/database/migrations/029_gamification.mysql.sql' : '/database/migrations/029_gamification.sqlite.sql';
            try { $db->exec(file_get_contents(dirname(__DIR__).$gamificationMigration)); } catch (Throwable $e) { db_schema_warning('Gamification migration failed: ',$e); }
        }
        // Community feed: a post now carries its own kind (question or
        // discussion), its topic and its visibility, and the popular ranking
        // reads a deduplicated view ledger. An existing database gains each
        // column once; a database that already has one skips it, so a partly
        // applied release still ends in the same shape.
        try {
            $postColumns=$db->query('SELECT * FROM community_posts LIMIT 0');
            $postNames=[];
            for ($i=0; $i<$postColumns->columnCount(); $i++) $postNames[]=$postColumns->getColumnMeta($i)['name'];
            foreach ([
                'kind'=>$driver==='mysql' ? "VARCHAR(16) NOT NULL DEFAULT 'discussion'" : "TEXT NOT NULL DEFAULT 'discussion'",
                'category'=>$driver==='mysql' ? "VARCHAR(24) NOT NULL DEFAULT 'general'" : "TEXT NOT NULL DEFAULT 'general'",
                'status'=>$driver==='mysql' ? "VARCHAR(16) NOT NULL DEFAULT 'published'" : "TEXT NOT NULL DEFAULT 'published'",
            ] as $column=>$definition) {
                if (in_array($column,$postNames,true)) continue;
                try { $db->exec('ALTER TABLE community_posts ADD COLUMN '.$column.' '.$definition); }
                catch (Throwable $e) { db_schema_warning('Community feed column '.$column.' failed',$e); }
            }
            $db->exec($driver==='mysql'
                ? 'CREATE TABLE IF NOT EXISTS community_post_views (post_id BIGINT UNSIGNED NOT NULL, viewer_id BIGINT UNSIGNED NOT NULL, first_viewed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (post_id,viewer_id), INDEX idx_post_views_post (post_id), CONSTRAINT fk_post_views_post FOREIGN KEY (post_id) REFERENCES community_posts(id), CONSTRAINT fk_post_views_viewer FOREIGN KEY (viewer_id) REFERENCES users(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                : 'CREATE TABLE IF NOT EXISTS community_post_views (post_id INTEGER NOT NULL, viewer_id INTEGER NOT NULL, first_viewed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(post_id,viewer_id), FOREIGN KEY(post_id) REFERENCES community_posts(id), FOREIGN KEY(viewer_id) REFERENCES users(id))');
            if ($driver==='mysql') {
                foreach ([
                    'ALTER TABLE community_posts ADD INDEX idx_posts_feed (status,created_at,id)',
                    'ALTER TABLE community_posts ADD INDEX idx_posts_kind (kind,status,created_at,id)',
                    'ALTER TABLE community_posts ADD INDEX idx_posts_category (category,status,created_at,id)',
                    'ALTER TABLE post_reactions ADD INDEX idx_reactions_kind (kind,post_id)',
                ] as $communityIndex) { try { $db->exec($communityIndex); } catch (Throwable $e) { } }
            } else {
                foreach ([
                    'CREATE INDEX IF NOT EXISTS idx_posts_feed ON community_posts(status,created_at,id)',
                    'CREATE INDEX IF NOT EXISTS idx_posts_kind ON community_posts(kind,status,created_at,id)',
                    'CREATE INDEX IF NOT EXISTS idx_posts_category ON community_posts(category,status,created_at,id)',
                    'CREATE INDEX IF NOT EXISTS idx_reactions_kind ON post_reactions(kind,post_id)',
                    'CREATE INDEX IF NOT EXISTS idx_post_views_post ON community_post_views(post_id)',
                ] as $communityIndex) { try { $db->exec($communityIndex); } catch (Throwable $e) { } }
            }
        } catch (Throwable $e) { db_schema_warning('Community feed schema failed: ',$e); }
        // Community threads: a reply points at its top-level comment, an edit
        // records when it happened, and a deletion that still has replies is a
        // soft one so the thread keeps its shape. Each column is added once;
        // a database that already has it skips it.
        try {
            $replyColumns=$db->query('SELECT * FROM community_replies LIMIT 0');
            $replyNames=[];
            for ($i=0; $i<$replyColumns->columnCount(); $i++) $replyNames[]=$replyColumns->getColumnMeta($i)['name'];
            foreach ([
                'parent_id'=>$driver==='mysql' ? 'BIGINT UNSIGNED NULL' : 'INTEGER',
                'updated_at'=>$driver==='mysql' ? 'DATETIME NULL' : 'TEXT',
                'deleted_at'=>$driver==='mysql' ? 'DATETIME NULL' : 'TEXT',
            ] as $column=>$definition) {
                if (in_array($column,$replyNames,true)) continue;
                try { $db->exec('ALTER TABLE community_replies ADD COLUMN '.$column.' '.$definition); }
                catch (Throwable $e) { db_schema_warning('Community thread column '.$column.' failed',$e); }
            }
            if ($driver==='mysql') {
                try { $db->exec('ALTER TABLE community_replies ADD INDEX idx_replies_thread (post_id,parent_id,id)'); } catch (Throwable $e) { }
            } else {
                try { $db->exec('CREATE INDEX IF NOT EXISTS idx_replies_thread ON community_replies(post_id,parent_id,id)'); } catch (Throwable $e) { }
            }
        } catch (Throwable $e) { db_schema_warning('Community thread schema failed: ',$e); }
        // Post management: an author can attach one picture, edit their post
        // and remove it. A removed post keeps its row so its comments never
        // lose their parent; every public read filters deleted_at out. Each
        // column is added once, so a partly applied release ends in one shape.
        try {
            $postColumns=$db->query('SELECT * FROM community_posts LIMIT 0');
            $postNames=[];
            for ($i=0; $i<$postColumns->columnCount(); $i++) $postNames[]=$postColumns->getColumnMeta($i)['name'];
            foreach ([
                'image'=>$driver==='mysql' ? "VARCHAR(40) NOT NULL DEFAULT ''" : "TEXT NOT NULL DEFAULT ''",
                'updated_at'=>$driver==='mysql' ? 'DATETIME NULL' : 'TEXT',
                'deleted_at'=>$driver==='mysql' ? 'DATETIME NULL' : 'TEXT',
                'deleted_by'=>$driver==='mysql' ? 'BIGINT UNSIGNED NULL' : 'INTEGER',
            ] as $column=>$definition) {
                if (in_array($column,$postNames,true)) continue;
                try { $db->exec('ALTER TABLE community_posts ADD COLUMN '.$column.' '.$definition); }
                catch (Throwable $e) { db_schema_warning('Community post column '.$column.' failed',$e); }
            }
            if ($driver==='mysql') {
                try { $db->exec('ALTER TABLE community_posts ADD INDEX idx_posts_author_visible (user_id,status,deleted_at,id)'); } catch (Throwable $e) { }
            } else {
                try { $db->exec('CREATE INDEX IF NOT EXISTS idx_posts_author_visible ON community_posts(user_id,status,deleted_at,id)'); } catch (Throwable $e) { }
            }
        } catch (Throwable $e) { db_schema_warning('Community post schema failed: ',$e); }
        // Community administration: a post or a comment may be written by the
        // panel owner, who is an admin_accounts row rather than a users row.
        // user_id becomes nullable and admin_account_id names the owner, exactly
        // as migration 027 did for support replies. The column is the mark that
        // the rebuild already ran, so a database that has it is never rebuilt.
        $communityAdminReady=false;
        try {
            if ($driver==='sqlite') {
                foreach ($db->query('PRAGMA table_info(community_posts)') as $column) {
                    if (($column['name'] ?? '')==='admin_account_id') { $communityAdminReady=true; break; }
                }
            } else {
                $communityAdminReady=(bool)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='community_posts' AND COLUMN_NAME='admin_account_id'")->fetchColumn();
            }
        } catch (Throwable $e) { }
        if (!$communityAdminReady) {
            $communityAdminMigration=$driver==='mysql' ? '/database/migrations/033_community_admin_author.mysql.sql' : '/database/migrations/033_community_admin_author.sqlite.sql';
            try { $db->exec(file_get_contents(dirname(__DIR__).$communityAdminMigration)); } catch (Throwable $e) { db_schema_warning('Community admin author migration failed: ',$e); }
        }
        // Community moderation: reports, the detection queue, violation records,
        // warnings and suspension history. The presence of community_reports is
        // the mark that the release already ran — users.suspended_until cannot
        // be the mark, because the schema file declares it for a fresh database
        // while the new tables are only in this migration. Each statement runs
        // on its own so a fresh database, whose users table already has the
        // column, reports the expected duplicate-column no-op and still reaches
        // the indexes that follow it.
        $moderationReady=false;
        try {
            if ($driver==='sqlite') {
                $moderationReady=(bool)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='community_reports'")->fetchColumn();
            } else {
                $moderationReady=(bool)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='community_reports'")->fetchColumn();
            }
        } catch (Throwable $e) { }
        if (!$moderationReady) {
            $moderationMigration=$driver==='mysql' ? '/database/migrations/034_community_moderation.mysql.sql' : '/database/migrations/034_community_moderation.sqlite.sql';
            try {
                foreach (preg_split('/;\s*\n/',(string)file_get_contents(dirname(__DIR__).$moderationMigration)) as $statement) {
                    $statement=trim($statement);
                    if ($statement==='') continue;
                    try { $db->exec($statement); }
                    catch (Throwable $e) {
                        $message=$e->getMessage();
                        if (stripos($message,'duplicate column')===false && stripos($message,'already exists')===false) {
                            db_schema_warning('Community moderation statement failed: '.$message);
                        }
                    }
                }
            } catch (Throwable $e) { db_schema_warning('Community moderation migration failed: ',$e); }
        }
        // Comment notifications read the replies of the viewer's own posts, so
        // the lookup by post is an index rather than a scan. MySQL has no
        // IF NOT EXISTS for keys, so an existing database ignores the duplicate.
        if ($driver==='mysql') {
            try { $db->exec('ALTER TABLE community_replies ADD INDEX idx_community_replies_post (post_id,id)'); } catch (Throwable $e) { }
        } else {
            try { $db->exec('CREATE INDEX IF NOT EXISTS idx_community_replies_post ON community_replies(post_id,id)'); } catch (Throwable $e) { }
        }
        // Task 03: the XP ledger gains the event that caused each award, the
        // rule version that set it and the row a correction compensates. The
        // presence of event_id is the mark that the widening already ran, so a
        // database that has it never rebuilds the table again.
        $ledgerWidened=false;
        try {
            if ($driver==='sqlite') {
                foreach ($db->query('PRAGMA table_info(xp_transactions)') as $column) {
                    if (($column['name'] ?? '')==='event_id') { $ledgerWidened=true; break; }
                }
            } else {
                $ledgerWidened=(bool)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='xp_transactions' AND COLUMN_NAME='event_id'")->fetchColumn();
            }
        } catch (Throwable $e) { }
        if (!$ledgerWidened) {
            $ledgerMigration=$driver==='mysql' ? '/database/migrations/037_xp_ledger_widen.mysql.sql' : '/database/migrations/037_xp_ledger_widen.sqlite.sql';
            try {
                // The SQLite rebuild drops and renames inside one transaction;
                // running it statement by statement is what lets the DDL commit
                // as a unit instead of leaving a half-renamed table.
                if ($driver==='sqlite') $db->beginTransaction();
                foreach (preg_split('/;\s*\n/',(string)file_get_contents(dirname(__DIR__).$ledgerMigration)) as $statement) {
                    $statement=trim($statement);
                    if ($statement==='') continue;
                    try { $db->exec($statement); }
                    catch (Throwable $e) {
                        $message=$e->getMessage();
                        if (stripos($message,'duplicate column')===false && stripos($message,'already exists')===false && stripos($message,'Duplicate key name')===false) throw $e;
                    }
                }
                if ($driver==='sqlite' && $db->inTransaction()) $db->commit();
            } catch (Throwable $e) {
                if ($driver==='sqlite' && $db->inTransaction()) $db->rollBack();
                db_schema_warning('XP ledger widening failed: ',$e);
            }
        }
        // The two indexes on the new columns are created here, after the
        // column is known to exist, and never from the schema file: on an
        // existing database CREATE TABLE IF NOT EXISTS is a no-op, so an index
        // declared beside it would run against a column that is not there yet
        // and take the whole request down. Each is its own try/catch for the
        // same reason — a missing index is a performance problem, a failed
        // schema is an outage.
        foreach ([
            'CREATE UNIQUE INDEX IF NOT EXISTS uq_xp_transactions_event ON xp_transactions(event_id) WHERE event_id IS NOT NULL',
            'CREATE INDEX IF NOT EXISTS idx_xp_transactions_rule ON xp_transactions(rule_id)',
        ] as $xpLedgerIndex) {
            try {
                $db->exec($driver==='mysql' ? str_replace(['IF NOT EXISTS ',' WHERE event_id IS NOT NULL'],'',$xpLedgerIndex) : $xpLedgerIndex);
            } catch (Throwable $e) {
                $message=$e->getMessage();
                if (stripos($message,'already exists')===false && stripos($message,'Duplicate key name')===false) db_schema_warning('XP ledger index failed: '.$message);
            }
        }
        // Task 03: reward rules, the level formula version and level history.
        // All three are created together; reward_rules is the mark.
        $xpConfigReady=false;
        try {
            if ($driver==='sqlite') {
                $xpConfigReady=(bool)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='reward_rules'")->fetchColumn();
            } else {
                $xpConfigReady=(bool)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reward_rules'")->fetchColumn();
            }
        } catch (Throwable $e) { }
        if (!$xpConfigReady) {
            $xpConfigMigration=$driver==='mysql' ? '/database/migrations/038_xp_rules_and_levels.mysql.sql' : '/database/migrations/038_xp_rules_and_levels.sqlite.sql';
            try {
                foreach (preg_split('/;\s*\n/',(string)file_get_contents(dirname(__DIR__).$xpConfigMigration)) as $statement) {
                    $statement=trim($statement);
                    if ($statement==='') continue;
                    try { $db->exec($statement); }
                    catch (Throwable $e) {
                        $message=$e->getMessage();
                        if (stripos($message,'already exists')===false && stripos($message,'Duplicate')===false) db_schema_warning('XP configuration statement failed: '.$message);
                    }
                }
            } catch (Throwable $e) { db_schema_warning('XP configuration migration failed: ',$e); }
        }
        // Task 04-A.1: badge tiers and the separate medal system.
        //
        // The mark is a *column*, not a table. The base schema above already
        // creates every new table with CREATE TABLE IF NOT EXISTS, so on an
        // existing database those tables appear on the first connection — but
        // `CREATE TABLE IF NOT EXISTS` cannot widen a table that already
        // exists, which is exactly what this migration has to do. Checking for
        // medal_ranks would therefore skip the ALTERs on the one database that
        // needs them. Each statement is tried on its own, because the ALTERs
        // report "duplicate column" on a database the schema file has already
        // widened.
        $medalSchemaReady=false;
        try {
            if ($driver==='sqlite') {
                foreach ($db->query('PRAGMA table_info(badge_definitions)')->fetchAll(PDO::FETCH_ASSOC) as $column) {
                    if ((string)$column['name']==='rule_approved') { $medalSchemaReady=true; break; }
                }
            } else {
                $medalSchemaReady=(bool)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='badge_definitions' AND COLUMN_NAME='rule_approved'")->fetchColumn();
            }
        } catch (Throwable $e) { }
        if (!$medalSchemaReady) {
            $badgeTierMigration=$driver==='mysql' ? '/database/migrations/040_badges_tiers_medals.mysql.sql' : '/database/migrations/040_badges_tiers_medals.sqlite.sql';
            try {
                foreach (preg_split('/;\s*\n/',(string)file_get_contents(dirname(__DIR__).$badgeTierMigration)) as $statement) {
                    $statement=trim($statement);
                    if ($statement==='') continue;
                    try { $db->exec($statement); }
                    catch (Throwable $e) {
                        $message=$e->getMessage();
                        if (stripos($message,'duplicate column')===false && stripos($message,'already exists')===false && stripos($message,'Duplicate')===false) {
                            db_schema_warning('Badge tier migration statement failed: '.$message);
                        }
                    }
                }
            } catch (Throwable $e) { db_schema_warning('Badge tier migration failed: ',$e); }
        }
        // Task 04 final: featured_order on the earned-badge ledger. The base
        // schema declares the column for a fresh database; an existing one is
        // widened once, detected by the column itself.
        $badgeSelectionReady=false;
        try {
            if ($driver==='sqlite') {
                foreach ($db->query('PRAGMA table_info(user_badges)')->fetchAll(PDO::FETCH_ASSOC) as $column) {
                    if ((string)$column['name']==='featured_order') { $badgeSelectionReady=true; break; }
                }
            } else {
                $badgeSelectionReady=(bool)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='user_badges' AND COLUMN_NAME='featured_order'")->fetchColumn();
            }
        } catch (Throwable $e) { }
        if (!$badgeSelectionReady) {
            $badgeSelectionMigration=$driver==='mysql' ? '/database/migrations/042_badge_selection.mysql.sql' : '/database/migrations/042_badge_selection.sqlite.sql';
            try {
                foreach (preg_split('/;\s*\n/',(string)file_get_contents(dirname(__DIR__).$badgeSelectionMigration)) as $statement) {
                    $statement=trim($statement);
                    if ($statement==='') continue;
                    try { $db->exec($statement); }
                    catch (Throwable $e) {
                        $message=$e->getMessage();
                        if (stripos($message,'duplicate column')===false && stripos($message,'already exists')===false && stripos($message,'Duplicate')===false) {
                            db_schema_warning('Badge selection migration statement failed: '.$message);
                        }
                    }
                }
            } catch (Throwable $e) { db_schema_warning('Badge selection migration failed: ',$e); }
        }
        // Task 05: the automatic Skill Medal engine. The policy row is the
        // completion mark, because a fresh schema already contains the tables
        // but still needs the seeded (inactive) policy and the Copper backfill. Reruns
        // are harmless: duplicate ALTERs are ignored and every seed is guarded.
        $medalEngineReady=false;
        try {
            if ($driver==='sqlite') {
                $hasEngineTables=(int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('medal_evaluation_policies','medal_promotion_reads')")->fetchColumn();
                if ($hasEngineTables===2) {
                    $medalEngineReady=(bool)$db->query('SELECT COUNT(*) FROM medal_evaluation_policies')->fetchColumn();
                }
            } else {
                $hasEngineTables=(bool)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('medal_evaluation_policies','medal_promotion_reads')")->fetchColumn();
                if ((int)$hasEngineTables===2) {
                    $medalEngineReady=(bool)$db->query('SELECT COUNT(*) FROM medal_evaluation_policies')->fetchColumn();
                }
            }
        } catch (Throwable $e) { }
        if (!$medalEngineReady) {
            $medalEngineMigration=$driver==='mysql' ? '/database/migrations/043_skill_medal_engine.mysql.sql' : '/database/migrations/043_skill_medal_engine.sqlite.sql';
            try {
                foreach (preg_split('/;\s*\n/',(string)file_get_contents(dirname(__DIR__).$medalEngineMigration)) as $statement) {
                    $statement=trim($statement);
                    if ($statement==='') continue;
                    try { $db->exec($statement); }
                    catch (Throwable $e) {
                        $message=$e->getMessage();
                        if (stripos($message,'duplicate column')===false && stripos($message,'already exists')===false && stripos($message,'Duplicate')===false) {
                            db_schema_warning('Skill medal engine migration statement failed: '.$message);
                        }
                    }
                }
            } catch (Throwable $e) { db_schema_warning('Skill medal engine migration failed: ',$e); }
        }
        if ($driver==='sqlite') {
            // The base schema cannot carry this index: on an existing database
            // the table is not recreated, so the column only arrives with the
            // migration above and the index has to follow it.
            try { $db->exec('CREATE INDEX IF NOT EXISTS idx_user_badges_featured ON user_badges(user_id,featured_order)'); } catch (Throwable $e) { }
        }
        // A learner's total is the sum of the ledger, and the ledger arrived
        // after project completions did. The unique (user, source, source_key)
        // key makes the backfill idempotent; the two counts are what keep it
        // from running on every connect once the ledger has caught up.
        try {
            $receipts=(int)$db->query('SELECT COUNT(*) FROM project_completions')->fetchColumn();
            $awards=(int)$db->query("SELECT COUNT(*) FROM xp_transactions WHERE source='project'")->fetchColumn();
            if ($receipts>$awards) {
                $db->exec($driver==='mysql'
                    ? "INSERT IGNORE INTO xp_transactions(user_id,source,source_key,amount,label,created_at) SELECT user_id,'project',learning_key,xp,'project_completion',completed_at FROM project_completions"
                    : "INSERT OR IGNORE INTO xp_transactions(user_id,source,source_key,amount,label,created_at) SELECT user_id,'project',learning_key,xp,'project_completion',completed_at FROM project_completions");
            }
        } catch (Throwable $e) { db_schema_warning('XP ledger backfill failed: ',$e); }
        db_widen_version_sources($db,$driver);
        glossary_backfill_legacy($db);
        glossary_seed_initial_drafts($db);
        glossary_expand_categories($db);
        glossary_expand_categories($db,'practice-expansion-20261023','glossary-practice-expansion.json');
        $columns=$db->query('SELECT * FROM otp_codes LIMIT 0');
        $names=[];
        for ($i=0; $i<$columns->columnCount(); $i++) $names[]=$columns->getColumnMeta($i)['name'];
        if (in_array('code_hash',$names,true)) $db->exec('ALTER TABLE otp_codes RENAME COLUMN code_hash TO otp_hash');
        if (in_array('sent_at',$names,true)) $db->exec('ALTER TABLE otp_codes RENAME COLUMN sent_at TO created_at');
        if (!in_array('used_at',$names,true)) $db->exec('ALTER TABLE otp_codes ADD COLUMN used_at '.($driver==='mysql' ? 'BIGINT NULL' : 'INTEGER'));
        if (!in_array('pending_password_hash',$names,true)) $db->exec('ALTER TABLE otp_codes ADD COLUMN pending_password_hash '.($driver==='mysql' ? 'VARCHAR(255) NULL' : 'TEXT'));
        if (!in_array('pending_source',$names,true)) $db->exec("ALTER TABLE otp_codes ADD COLUMN pending_source ".($driver==='mysql' ? "VARCHAR(64) NOT NULL DEFAULT 'Unknown'" : "TEXT NOT NULL DEFAULT 'Unknown'"));
        if (!in_array('pending_campaign',$names,true)) $db->exec('ALTER TABLE otp_codes ADD COLUMN pending_campaign '.($driver==='mysql' ? 'VARCHAR(64) NULL DEFAULT NULL' : 'TEXT DEFAULT NULL'));
        try { $db->exec('ALTER TABLE users ADD COLUMN password_hash '.($driver==='mysql' ? "VARCHAR(255) NOT NULL DEFAULT ''" : "TEXT NOT NULL DEFAULT ''")); } catch (Throwable $e) { }
        $userColumns=$db->query('SELECT * FROM users LIMIT 0');
        $hasVerification=false;
        $hasAcquisitionSource=false;
        $hasAcquisitionCampaign=false;
        for ($i=0; $i<$userColumns->columnCount(); $i++) {
            $name=$userColumns->getColumnMeta($i)['name'];
            if ($name==='phone_verified_at') $hasVerification=true;
            if ($name==='acquisition_source') $hasAcquisitionSource=true;
            if ($name==='acquisition_campaign') $hasAcquisitionCampaign=true;
        }
        if (!$hasAcquisitionSource) $db->exec("ALTER TABLE users ADD COLUMN acquisition_source ".($driver==='mysql' ? "VARCHAR(64) NOT NULL DEFAULT 'Unknown'" : "TEXT NOT NULL DEFAULT 'Unknown'"));
        if (!$hasAcquisitionCampaign) $db->exec('ALTER TABLE users ADD COLUMN acquisition_campaign '.($driver==='mysql' ? 'VARCHAR(64) NULL DEFAULT NULL' : 'TEXT DEFAULT NULL'));
        if (!$hasVerification) {
            $db->exec('ALTER TABLE users ADD COLUMN phone_verified_at '.($driver==='mysql' ? 'BIGINT NULL' : 'INTEGER'));
            $db->exec('UPDATE users SET phone_verified_at=(SELECT used_at FROM otp_codes WHERE otp_codes.phone=users.phone AND used_at IS NOT NULL) WHERE EXISTS (SELECT 1 FROM otp_codes WHERE otp_codes.phone=users.phone AND used_at IS NOT NULL)');
        }
        $courseColumns=$db->query('SELECT * FROM courses LIMIT 0');
        $hasCourseDuration=false;
        for ($i=0; $i<$courseColumns->columnCount(); $i++) if ($courseColumns->getColumnMeta($i)['name']==='estimated_duration_minutes') $hasCourseDuration=true;
        if (!$hasCourseDuration) {
            $db->exec('ALTER TABLE courses ADD COLUMN estimated_duration_minutes '.($driver==='mysql' ? 'INT NULL' : 'INTEGER CHECK(estimated_duration_minutes IS NULL OR estimated_duration_minutes>0)'));
            if ($driver==='mysql') $db->exec('ALTER TABLE courses ADD CONSTRAINT chk_courses_duration CHECK (estimated_duration_minutes IS NULL OR estimated_duration_minutes>0)');
        }
        $lessonColumns=$db->query('SELECT * FROM lessons LIMIT 0');
        $hasLessonDuration=false;
        $hasLessonStatus=false;
        for ($i=0; $i<$lessonColumns->columnCount(); $i++) {
            $name=$lessonColumns->getColumnMeta($i)['name'];
            if ($name==='duration_minutes') $hasLessonDuration=true;
            if ($name==='status') $hasLessonStatus=true;
        }
        if (!$hasLessonDuration) {
            $db->exec('ALTER TABLE lessons ADD COLUMN duration_minutes '.($driver==='mysql' ? 'INT NULL' : 'INTEGER CHECK(duration_minutes IS NULL OR duration_minutes>0)'));
            if ($driver==='mysql') $db->exec('ALTER TABLE lessons ADD CONSTRAINT chk_lessons_duration CHECK (duration_minutes IS NULL OR duration_minutes>0)');
        }
        if (!$hasLessonStatus) {
            $db->exec('ALTER TABLE lessons ADD COLUMN status '.($driver==='mysql' ? "VARCHAR(20) NOT NULL DEFAULT 'draft'" : "TEXT NOT NULL DEFAULT 'draft' CHECK(status IN ('draft','published'))"));
            if ($driver==='mysql') $db->exec("ALTER TABLE lessons ADD CONSTRAINT chk_lessons_status CHECK (status IN ('draft','published'))");
        }
        $hasLessonVideo=false;
        for ($i=0; $i<$lessonColumns->columnCount(); $i++) if ($lessonColumns->getColumnMeta($i)['name']==='video_url') $hasLessonVideo=true;
        if (!$hasLessonVideo) $db->exec('ALTER TABLE lessons ADD COLUMN video_url '.($driver==='mysql' ? "VARCHAR(500) NOT NULL DEFAULT ''" : "TEXT NOT NULL DEFAULT ''"));
        $progressColumns=$db->query('SELECT * FROM lesson_progress LIMIT 0');
        $progressNames=[];
        for ($i=0; $i<$progressColumns->columnCount(); $i++) $progressNames[]=$progressColumns->getColumnMeta($i)['name'];
        $progressDefinitions=[
            'watched_seconds'=>$driver==='mysql' ? 'DOUBLE NOT NULL DEFAULT 0' : 'REAL NOT NULL DEFAULT 0',
            'last_position'=>$driver==='mysql' ? 'DOUBLE NOT NULL DEFAULT 0' : 'REAL NOT NULL DEFAULT 0',
            'percentage'=>$driver==='mysql' ? 'DOUBLE NOT NULL DEFAULT 0' : 'REAL NOT NULL DEFAULT 0',
            'completed'=>$driver==='mysql' ? 'TINYINT(1) NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0',
            'quiz_version'=>$driver==='mysql' ? 'VARCHAR(64) NULL' : 'TEXT',
            'quiz_score'=>$driver==='mysql' ? 'INT NULL' : 'INTEGER',
            'quiz_answers'=>$driver==='mysql' ? 'TEXT NULL' : 'TEXT'
        ];
        foreach ($progressDefinitions as $name=>$definition) if (!in_array($name,$progressNames,true)) $db->exec('ALTER TABLE lesson_progress ADD COLUMN '.$name.' '.$definition);
        if (!in_array('completed',$progressNames,true)) $db->exec("UPDATE lesson_progress SET completed=CASE WHEN status='completed' THEN 1 ELSE 0 END");
        $activityColumns=$db->query('SELECT * FROM activities LIMIT 0');
        $activityNames=[];
        for ($i=0; $i<$activityColumns->columnCount(); $i++) $activityNames[]=$activityColumns->getColumnMeta($i)['name'];
        if (in_array('kind',$activityNames,true)) $db->exec('ALTER TABLE activities RENAME COLUMN kind TO event_name');
        if (!in_array('metadata',$activityNames,true)) $db->exec('ALTER TABLE activities ADD COLUMN metadata '.($driver==='mysql' ? 'JSON NULL' : 'TEXT'));
        if ($driver==='mysql') {
            if (!$db->query("SHOW INDEX FROM activities WHERE Key_name='idx_activities_event_created'")->fetch()) $db->exec('CREATE INDEX idx_activities_event_created ON activities(event_name,created_at)');
            if (!$db->query("SHOW INDEX FROM activities WHERE Key_name='idx_activities_created'")->fetch()) $db->exec('CREATE INDEX idx_activities_created ON activities(created_at)');
        } else $db->exec('CREATE INDEX IF NOT EXISTS idx_activities_event_created ON activities(event_name,created_at)');
        $runColumns=$db->query('SELECT * FROM workspace_runs LIMIT 0');
        $runNames=[];
        for ($i=0;$i<$runColumns->columnCount();$i++) $runNames[]=$runColumns->getColumnMeta($i)['name'];
        foreach (['assessment_key','assessment_version'] as $column) if (!in_array($column,$runNames,true)) $db->exec('ALTER TABLE workspace_runs ADD COLUMN '.$column.' '.($driver==='mysql'?'VARCHAR(64) NULL':'TEXT'));
        return $db;
    } catch (Throwable $e) {
        // The database could not be opened or brought up to date. Every request
        // will fail from here, so the cause is written before the exception
        // leaves: without this line the only symptom is a 503 with no reason.
        if (function_exists('log_exception')) {
            // The wrapper is a RuntimeException, but the cause is a database
            // failure; the category is named here so the log groups it with the
            // rest of them instead of with generic runtime errors.
            log_exception($e,'database','initialize',['driver'=>(string)($driver ?? 'unknown'),'error_category'=>'database'],'critical');
        }
        throw new RuntimeException('Database initialization failed.', 0, $e);
    }
}

function q(string $sql, array $params=[]): PDOStatement {
    $statement=db()->prepare($sql);
    $statement->execute($params);
    return $statement;
}

function record_activity_event(int $userId, string $eventName, ?array $metadata=null): int {
    if (trim($eventName)==='' || mb_strlen($eventName)>80) throw new InvalidArgumentException('Invalid event name.');
    q('INSERT INTO activities(user_id,event_name,metadata) VALUES (?,?,?)',[$userId,$eventName,$metadata===null ? null : json_encode($metadata,JSON_THROW_ON_ERROR)]);
    return (int)db()->lastInsertId();
}
