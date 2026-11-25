<?php

// Data-layer integrity for the workspace: the organisation tables can only
// name the owner's own project or tag, both schema families describe the same
// tables with matching key widths, migrations are re-runnable, and deleting an
// account leaves no row behind that still points at it.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
// The database is a throwaway file: the caller may place it anywhere.
putenv('DB_DSN=sqlite:'.(getenv('DATA_DB') ?: '/tmp/nt-data/db.sqlite'));
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad("$what: got ".var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function account(string $phone,string $plan='pro'): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',['data',$phone]);
    $id=(int)db()->lastInsertId();
    if ($plan!=='free') q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$id,$plan,gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    return $id;
}
function refused(callable $fn,string $what): void {
    try { $fn(); } catch (PDOException $e) { ok($what); return; }
    bad($what.': the database accepted it');
}

echo "ownership — organisation rows cannot name another account's project\n";
$owner=account('09994000001');
$stranger=account('09994000002');
$pid=ws_create($owner,0,'owner-project');
$foreign=ws_create($stranger,0,'stranger-project');
q('INSERT INTO project_notes(owner_id,project_id,title,body) VALUES (?,?,?,?)',[$owner,$pid,'یادداشت','متن']);
ok('a note on the owner\'s own project is stored');
refused(fn()=>q('INSERT INTO project_notes(owner_id,project_id,title,body) VALUES (?,?,?,?)',[$stranger,$pid,'x','y']),'a note naming another account\'s project is refused');
q('INSERT INTO project_tasks(owner_id,project_id,title,description) VALUES (?,?,?,?)',[$owner,$pid,'task','']);
ok('a task on the owner\'s own project is stored');
refused(fn()=>q('INSERT INTO project_tasks(owner_id,project_id,title,description) VALUES (?,?,?,?)',[$stranger,$pid,'x','']),'a task naming another account\'s project is refused');
refused(fn()=>q('INSERT INTO project_tasks(owner_id,project_id,title,description) VALUES (?,?,?,?)',[$owner,$foreign,'x','']),'a task naming a project owned by the wrong account is refused');

echo "ownership — tags belong to one account and link only its projects\n";
q("INSERT INTO project_tags(user_id,name,name_key,color) VALUES (?,?,?,'')",[$owner,'ریاضی','ریاضی']);
$tag=(int)db()->lastInsertId();
q("INSERT INTO project_tags(user_id,name,name_key,color) VALUES (?,?,?,'')",[$stranger,'ریاضی','ریاضی']);
ok('two accounts may use the same tag name');
refused(fn()=>q("INSERT INTO project_tags(user_id,name,name_key,color) VALUES (?,?,?,'')",[$owner,'رياضی','ریاضی']),'a duplicate tag name inside one account is refused');
q('INSERT INTO project_tag_links(project_id,tag_id,owner_id) VALUES (?,?,?)',[$pid,$tag,$owner]);
ok('a tag link between the owner\'s project and tag is stored');
refused(fn()=>q('INSERT INTO project_tag_links(project_id,tag_id,owner_id) VALUES (?,?,?)',[$foreign,$tag,$owner]),'a tag link reaching another account\'s project is refused');
refused(fn()=>q('INSERT INTO project_tag_links(project_id,tag_id,owner_id) VALUES (?,?,?)',[$pid,$tag,$stranger]),'a tag link claiming the wrong owner is refused');

echo "schema — both families describe the same workspace tables\n";
$collect=function(array $files): array {
    $tables=[];
    foreach ($files as $file) {
        if (!is_file($file)) continue;
        preg_match_all('~CREATE TABLE IF NOT EXISTS (\w+)~i',(string)file_get_contents($file),$m);
        foreach ($m[1] as $name) $tables[strtolower($name)]=true;
    }
    ksort($tables);
    return array_keys($tables);
};
$shared=fn(array $names): array => array_values(array_filter($names,fn($n)=>preg_match('/^(project_|workspace_|quiz_)/',$n)===1));
$sqliteFiles=[ROOT.'/database/schema.sqlite.sql',...glob(ROOT.'/database/migrations/*.sqlite.sql')];
$mysqlFiles=[ROOT.'/database/schema.mysql.sql',...glob(ROOT.'/database/migrations/*.mysql.sql')];
$sqliteTables=$shared($collect($sqliteFiles));
$mysqlTables=$shared($collect($mysqlFiles));
same(array_values(array_diff($sqliteTables,$mysqlTables)),[],'every SQLite workspace table exists on MySQL');
same(array_values(array_diff($mysqlTables,$sqliteTables)),[],'every MySQL workspace table exists on SQLite');
foreach (['013_project_productivity','007_project_categories','009_workspace_versions','011_workspace_terminal_sessions'] as $migration) {
    $sql=(string)file_get_contents(ROOT.'/database/migrations/'.$migration.'.mysql.sql');
    preg_match_all('/\b(user_id|owner_id|project_id|owner)\s+(TINYINT|SMALLINT|MEDIUMINT|INT|BIGINT)\b(?!\s+UNSIGNED)/i',$sql,$m);
    same($m[1] ?? [],[] ,"$migration: no ownership key is signed");
}

echo "migrations — re-running the organisation migration changes nothing\n";
$before=(int)q("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn();
db()->exec((string)file_get_contents(ROOT.'/database/migrations/013_project_productivity.sqlite.sql'));
same((int)q("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn(),$before,'a second application adds no table');

echo "deletion — an account leaves no row pointing at it\n";
$leaving=account('09994000003');
$project=ws_create($leaving,0,'leaving');
q('INSERT INTO workspace_versions(project_id,owner_id,seq,revision,snapshot_json,bytes,digest,source) VALUES (?,?,1,1,?,0,?,?)',[$project,$leaving,'{}',str_repeat('a',64),'save']);
q("INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state) VALUES (?,?,1,'main.py','{}','succeeded')",[$project,'run-1']);
$run=(int)db()->lastInsertId();
q("INSERT INTO project_completions(user_id,learning_key,project_id,run_id,revision,snapshot_hash,assessment_version,xp) VALUES (?,?,?,?,1,?,'v1',10)",[$leaving,'lesson-1',$project,$run,str_repeat('b',64)]);
q("INSERT INTO workspace_usage(owner_id,operation,operation_key,state,reserved_seconds,memory_mb) VALUES (?,'run','run-1','reserved',25,512)",[$leaving]);
q("INSERT INTO workspace_terminal_sessions(id,project_id,owner_id,revision,created_at) VALUES (?,?,?,1,?)",['11111111-1111-4111-8111-111111111111',$project,$leaving,gmdate('Y-m-d H:i:s')]);
q('INSERT INTO workspace_hub_rates(owner,window_start,requests) VALUES (?,?,1)',[$leaving,time()]);
q("INSERT INTO workspace_dataset_imports(id,project_id,owner,dataset_id,revision,fingerprint,state,files_json,metadata_json,bytes,created) VALUES ('dv1',?,?,'d','r','fp','succeeded','{}','{}',10,?)",[$project,$leaving,time()]);
q("INSERT INTO project_categories(user_id,name,name_key) VALUES (?,?,?)",[$leaving,'دسته','دسته']);
$category=(int)db()->lastInsertId();
q('UPDATE projects SET category_id=? WHERE id=?',[$category,$project]);
q("INSERT INTO project_tags(user_id,name,name_key) VALUES (?,?,?)",[$leaving,'برچسب','برچسب']);
$leavingTag=(int)db()->lastInsertId();
q('INSERT INTO project_tag_links(project_id,tag_id,owner_id) VALUES (?,?,?)',[$project,$leavingTag,$leaving]);
q('INSERT INTO project_notes(owner_id,project_id,title,body) VALUES (?,?,?,?)',[$leaving,$project,'n','b']);
q('INSERT INTO project_tasks(owner_id,project_id,title,description) VALUES (?,?,?,?)',[$leaving,$project,'t','']);
q("INSERT INTO course_purchases(user_id,course_slug) VALUES (?,'ai-foundations')",[$leaving]);
q("INSERT INTO courses(slug,title,description,status) VALUES ('data-integrity','t','d','published')");
$course=(int)db()->lastInsertId();
q("INSERT INTO lessons(course_id,title,content,position,status) VALUES (?,?,?,1,'published')",[$course,'l','c']);
$lesson=(int)db()->lastInsertId();
q("INSERT INTO quiz_attempts(user_id,lesson_id,quiz_version,attempt_no,question_order,option_orders,pass_percent,question_count) VALUES (?,?,?,1,'[]','[]',60,1)",[$leaving,$lesson,'v1']);
same((int)q('SELECT COUNT(*) FROM quiz_attempts WHERE user_id=?',[$leaving])->fetchColumn(),1,'the leaving account has an exam attempt to clean up');
same(delete_account($leaving),true,'the account is deleted');
same((int)q('SELECT COUNT(*) FROM users WHERE id=?',[$leaving])->fetchColumn(),0,'the account row is gone');
$leftovers=[];
foreach (db()->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
    $key=q('SELECT * FROM pragma_foreign_key_list(?)',[$table])->fetchAll();
    $columns=[];
    foreach ($key as $fk) if (strtolower((string)$fk['table'])==='users') $columns[]=$fk['from'];
    foreach (array_unique($columns) as $column) {
        $count=(int)q('SELECT COUNT(*) FROM "'.$table.'" WHERE "'.$column.'"=?',[$leaving])->fetchColumn();
        if ($count>0) $leftovers[]=$table.'.'.$column.'='.$count;
    }
}
same($leftovers,[],'no table still references the deleted account');
same((int)q('SELECT COUNT(*) FROM projects WHERE id=?',[$project])->fetchColumn(),0,'the account\'s projects are gone');
same((int)q('SELECT COUNT(*) FROM workspace_usage WHERE owner_id=?',[$leaving])->fetchColumn(),0,'its processing ledger is gone');
same((int)q('SELECT COUNT(*) FROM project_categories WHERE user_id=?',[$leaving])->fetchColumn(),0,'its categories are gone');
same((int)q('SELECT COUNT(*) FROM project_tags WHERE user_id=?',[$leaving])->fetchColumn(),0,'its tags are gone');

echo "\nALL DATA INTEGRITY TESTS PASSED\n";
