<?php
declare(strict_types=1);

/* The endpoints the React explorer drives.
 *
 * Task 05 is a frontend migration, so this suite exists to prove the two things
 * a frontend migration can break: the contract it now speaks (and which the
 * legacy page still speaks), and the one additive change it needed — a JSON
 * answer for the project rename, which a redirect-plus-flash cannot give a
 * fetch() caller.
 *
 * Every case goes through handle_post()/ws_get() the way the router does, on a
 * throwaway database, so what is tested is the server's real behaviour rather
 * than a copy of it.
 *
 *   EXPLORER_DB=/tmp/nv-explorer/db.sqlite php tools/tests/tests-workspace-explorer.php
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('EXPLORER_DB') ?: '/tmp/nv-explorer/db.sqlite'));
// app.php already loads the workspace module; `require_once` keeps this suite
// from redeclaring it while still letting it call the functions directly.
require_once ROOT.'/src/app.php';
require_once ROOT.'/src/workspace.php';
require_once ROOT.'/src/workspace_foundation.php';

$pass = 0; $fail = 0;
function ok(bool $condition, string $label): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}

/** A request run in its own process, the way the router would dispatch it. */
function probe_script(int $userId, string $path, array $post, bool $csrf = true, array $get = []): string {
    $db = (string)(getenv('EXPLORER_DB') ?: '/tmp/nv-explorer/db.sqlite');
    return "<?php\nputenv(".var_export('DB_DSN=sqlite:'.$db, true).");\n"
        ."\$_SERVER['REQUEST_METHOD']='POST';\n\$_SERVER['REQUEST_URI']='/".$path."';\n"
        // app.php already loads the workspace module; requiring it again would
        // redeclare every function in it.
        ."require ".var_export(ROOT.'/src/app.php', true).";\n"
        ."\$_SESSION['uid']=".$userId.";\n"
        ."\$_POST=array_map('strval',".var_export($post, true).");\n"
        ."\$_GET=".var_export($get, true).";\n"
        .($csrf ? "\$_POST['csrf']=csrf();\n" : '')
        ."handle_post(".var_export($path, true).");\n";
}

function probe(int $userId, string $path, array $post, bool $csrf = true): array {
    $file = tempnam(sys_get_temp_dir(), 'nvexp'); $err = $file.'.err';
    file_put_contents($file, probe_script($userId, $path, $post, $csrf));
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($file).' 2>'.escapeshellarg($err), $out);
    $raw = implode("\n", $out); $stderr = trim((string)@file_get_contents($err));
    unlink($file); @unlink($err);
    $json = json_decode($raw, true);
    return ['raw'=>$raw, 'json'=>is_array($json)?$json:null, 'err'=>$stderr];
}

function account(string $phone, string $plan = 'pro'): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)', ['fixture', $phone]);
    $id = (int)db()->lastInsertId();
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",
        [$id, $plan, gmdate('Y-m-d H:i:s', time() - 60), gmdate('Y-m-d H:i:s', time() + 86400)]);
    return $id;
}

function revision(int $projectId): int {
    return (int)q('SELECT revision FROM project_workspaces WHERE project_id=?', [$projectId])->fetchColumn();
}

function files(int $projectId): array {
    return json_decode((string)q('SELECT files_json FROM project_workspaces WHERE project_id=?', [$projectId])->fetchColumn(), true);
}

function title(int $projectId): string {
    return (string)q('SELECT title FROM project_workspaces WHERE project_id=?', [$projectId])->fetchColumn();
}

$owner = account('09998000101');
$other = account('09998000102');
$project = ws_create($owner, 0, 'پروژهٔ آزمون');
$foreign = ws_create($other, 0, 'پروژهٔ دیگری');

// --- the rename keeps its form answer, and gains a JSON one -----------------
echo "\nrename — the form flow is unchanged\n";
$before = revision($project);
$form = probe($owner, 'workspace/rename', ['id'=>$project, 'revision'=>$before, 'title'=>'نام تازه']);
ok($form['json'] === null && $form['err'] === '', 'without async=1 the answer is still a redirect, not JSON');
ok(title($project) === 'نام تازه', 'and the name is still written');
ok(revision($project) === $before + 1, 'the revision still moves with the name');

echo "\nrename — a JSON client gets the same operation as JSON\n";
$revision = revision($project);
$json = probe($owner, 'workspace/rename', ['id'=>$project, 'revision'=>$revision, 'title'=>'  نامِ    تازه‌تر  ', 'async'=>'1']);
ok(is_array($json['json']), 'async=1 answers JSON');
ok(($json['json']['saved'] ?? null) === true, 'the answer says the save happened');
ok(($json['json']['title'] ?? null) === 'نامِ تازه‌تر', 'the answer carries the trimmed, collapsed name the server stored');
ok((int)($json['json']['revision'] ?? 0) === $revision + 1, 'the answer carries the revision the server now holds');
ok(title($project) === 'نامِ تازه‌تر', 'and the stored name matches it');

// A rename that changes nothing must not invent a revision: the figure is read
// back from the row, not assumed to be the one the client sent plus one.
$same = revision($project);
$noop = probe($owner, 'workspace/rename', ['id'=>$project, 'revision'=>$same, 'title'=>'نامِ تازه‌تر', 'async'=>'1']);
ok(($noop['json']['saved'] ?? null) === true, 'renaming to the same name still answers success');
ok((int)($noop['json']['revision'] ?? 0) === $same, 'and reports the unchanged revision rather than a guessed one');

echo "\nrename — a stale revision is a conflict a client can act on\n";
$staleRevision = revision($project);
probe($owner, 'workspace/rename', ['id'=>$project, 'revision'=>$staleRevision, 'title'=>'برنده', 'async'=>'1']);
$loser = probe($owner, 'workspace/rename', ['id'=>$project, 'revision'=>$staleRevision, 'title'=>'بازنده', 'async'=>'1']);
ok(isset($loser['json']['error']) && !isset($loser['json']['saved']), 'a 409 is an error answer, not a success one');
ok(($loser['json']['conflict'] ?? null) === true, 'the conflict is labelled, so a client can tell it from a bad request');
ok((int)($loser['json']['revision'] ?? 0) === $staleRevision + 1, 'and carries the revision the server actually holds');
ok(title($project) === 'برنده', 'the first write wins and the second changes nothing');

echo "\nrename — what must not change\n";
$bad = probe($owner, 'workspace/rename', ['id'=>$project, 'revision'=>revision($project), 'title'=>'', 'async'=>'1']);
ok(!isset($bad['json']['saved']), 'an empty name is refused');
$unknown = probe($owner, 'workspace/rename', ['id'=>$project, 'revision'=>revision($project), 'title'=>'x', 'async'=>'1', 'owner'=>1]);
ok(!isset($unknown['json']['saved']), 'an unexpected field refuses the whole request');
$intruder = probe($other, 'workspace/rename', ['id'=>$project, 'revision'=>revision($project), 'title'=>'دزدیده', 'async'=>'1']);
ok(!isset($intruder['json']['saved']) && title($project) === 'برنده', "another account cannot rename this project");
$noToken = probe($owner, 'workspace/rename', ['id'=>$project, 'revision'=>revision($project), 'title'=>'بدون توکن', 'async'=>'1'], false);
ok($noToken['json'] === null && title($project) === 'برنده', 'a request without a CSRF token never reaches the rename');

// --- the file operations the explorer calls ---------------------------------
echo "\nfiles — the operations the tree sends\n";
$base = revision($project);
$create = probe($owner, 'workspace/files', ['id'=>$project, 'revision'=>$base, 'operation'=>'folder', 'parent'=>'', 'path'=>'src']);
ok(is_array($create['json']), 'creating a folder answers JSON');
ok((int)($create['json']['revision'] ?? 0) === $base + 1, 'the answer carries the new revision');
ok(isset($create['json']['files']['src']) && $create['json']['files']['src']['kind'] === 'directory', 'the answer carries the whole manifest, including the new folder');
ok(array_keys($create['json']) === ['revision', 'files'], 'the answer shape is exactly the one the client reads');

$file = probe($owner, 'workspace/files', ['id'=>$project, 'revision'=>revision($project), 'operation'=>'file', 'parent'=>'src', 'path'=>'app.py']);
ok(isset($file['json']['files']['src/app.py']), 'a file is created inside the folder it names');

$renamed = probe($owner, 'workspace/files', ['id'=>$project, 'revision'=>revision($project), 'operation'=>'rename', 'path'=>'src/app.py', 'target'=>'src/main.py']);
ok(isset($renamed['json']['files']['src/main.py']) && !isset($renamed['json']['files']['src/app.py']), 'a rename answers with the new path and not the old one');

probe($owner, 'workspace/files', ['id'=>$project, 'revision'=>revision($project), 'operation'=>'folder', 'parent'=>'', 'path'=>'lib']);
$moved = probe($owner, 'workspace/files', ['id'=>$project, 'revision'=>revision($project), 'operation'=>'move', 'parent'=>'lib', 'path'=>'src/main.py']);
ok(isset($moved['json']['files']['lib/main.py']) && !isset($moved['json']['files']['src/main.py']), 'a move is the operation the tree drops with, and it answers with the new path');

$deleted = probe($owner, 'workspace/files', ['id'=>$project, 'revision'=>revision($project), 'operation'=>'delete', 'path'=>'main.py']);
ok(!isset($deleted['json']['files']['main.py']), 'a delete answers without the removed entry');

echo "\nfiles — a stale revision is refused, not applied\n";
$stale = revision($project);
$first = probe($owner, 'workspace/files', ['id'=>$project, 'revision'=>$stale, 'operation'=>'file', 'parent'=>'', 'path'=>'a.py']);
$second = probe($owner, 'workspace/files', ['id'=>$project, 'revision'=>$stale, 'operation'=>'file', 'parent'=>'', 'path'=>'b.py']);
ok(is_array($first['json']), 'the first write with the current revision lands');
ok(isset($second['json']['error']) && ($second['json']['conflict'] ?? null) === true, 'the second write with the same revision is a labelled 409, not a silent overwrite');
ok(isset(files($project)['a.py']) && !isset(files($project)['b.py']), 'exactly one of the two writes exists');

echo "\nfiles — a non-empty folder needs the recursive flag\n";
probe($owner, 'workspace/files', ['id'=>$project, 'revision'=>revision($project), 'operation'=>'file', 'parent'=>'src', 'path'=>'keep.py']);
$plain = probe($owner, 'workspace/files', ['id'=>$project, 'revision'=>revision($project), 'operation'=>'delete', 'path'=>'src']);
ok(isset($plain['json']['error']) && !isset($plain['json']['files']), 'deleting a non-empty folder without the flag is refused');
$recursive = probe($owner, 'workspace/files', ['id'=>$project, 'revision'=>revision($project), 'operation'=>'delete', 'path'=>'src', 'recursive'=>'1']);
ok(is_array($recursive['json']) && !isset($recursive['json']['files']['src/keep.py']), 'with the flag it removes the folder and its contents');

// --- the shell's default project -------------------------------------------
echo "\nshell — a page without an id still finds a project\n";
$default = ws_foundation_default_project($owner);
ok($default === $project, 'the account’s active project is resolved for the shell');
ok(ws_foundation_default_project($other) === $foreign, 'each account resolves its own');
ok(ws_foundation_default_project(999999) === 0, 'an account with no projects resolves nothing');

$archived = ws_create($owner, 0, 'پروژهٔ بایگانی');
ws_archive($owner, $archived, revision($archived));
ok(ws_foundation_default_project($owner) !== $archived, 'an archived project is never the default');
ok(ws_foundation_owned_project($owner, $archived) === 0, 'and is still refused when it is named explicitly');

echo "\n".($fail === 0 ? 'workspace-explorer: '.$pass." passed, 0 failed\n" : 'workspace-explorer: '.$pass." passed, ".$fail." failed\n");
exit($fail === 0 ? 0 : 1);
