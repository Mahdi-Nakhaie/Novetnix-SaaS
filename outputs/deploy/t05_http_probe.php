<?php
declare(strict_types=1);

// Live HTTP check for T05, run on the server against the deployed code.
//
//   php t05_http_probe.php seed     builds a throwaway database and two sessions
//   php t05_http_probe.php check    drives the running app over HTTP
//
// The application is served by `php -S 127.0.0.1:PORT -t public public/index.php`
// with DB_DSN pointing at the throwaway file, so nothing here touches the live
// database. Every request below is a real HTTP request through the real router,
// the real CSRF check and the real session: this is the HTTP layer, not a unit
// test. It prints one line per assertion and exits non-zero if any fails.

$root = getenv('APP_ROOT') ?: '/var/www/noventix';
$dir = sys_get_temp_dir().'/t05-http';
$dbPath = $dir.'/db.sqlite';

if (($argv[1] ?? '') === 'seed') {
    if (is_dir($dir)) { exec('rm -rf '.escapeshellarg($dir)); }
    mkdir($dir, 0770, true);
    putenv('DB_DSN=sqlite:'.$dbPath);
    require $root.'/src/app.php';

    function probe_user(string $phone, bool $pro): array {
        q('INSERT INTO users(name,phone) VALUES (?,?)', ['کاربر آزمایشی', $phone]);
        $id = (int)db()->lastInsertId();
        if ($pro) q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,'pro','active',?,?)",
            [$id, gmdate('Y-m-d H:i:s', time()-60), gmdate('Y-m-d H:i:s', time()+86400)]);
        return q('SELECT * FROM users WHERE id=?', [$id])->fetch();
    }

    $pro = probe_user('09997000001', true);
    $free = probe_user('09997000002', false);

    $proProject = ws_create((int)$pro['id'], 0, 'پروژهٔ پرو');
    $freeProject = ws_create((int)$free['id'], 0, 'پروژهٔ رایگان');
    // Categories read their own rule set; tags, notes and tasks read the
    // organisation one. Both resolve to the same entitlement, but each function
    // takes the keys it declares.
    $proCategoryRules = project_category_plan_rules($pro);
    $proRules = pp_organize_rules($pro);
    $category = project_category_create((int)$pro['id'], $proCategoryRules, 'دستهٔ پرو', '');
    project_category_assign((int)$pro['id'], $proCategoryRules, $proProject, (string)$category);
    $tagAttached = pp_tag_create((int)$pro['id'], $proRules, 'برچسب چسبیده', 'purple');
    pp_tag_set((int)$pro['id'], $proRules, $proProject, $tagAttached, true);
    $tagSpare = pp_tag_create((int)$pro['id'], $proRules, 'برچسب آزاد', 'gold');
    $proNote = pp_note_create((int)$pro['id'], $proProject, 'یادداشت پرو', 'متن اصلی');
    // One task on the Pro screen before any write, so the rendered page can be
    // checked for the row, its chips and its Persian deadline.
    pp_task_create((int)$pro['id'], $proProject, ['title' => 'کار پرو', 'description' => 'توضیح کار', 'priority' => 'high', 'due_at' => gmdate('Y-m-d', time() + 3 * 86400)]);
    $freeNote = pp_note_create((int)$free['id'], $freeProject, 'یادداشت رایگان', 'متن رایگان');
    $freeTask = pp_task_create((int)$free['id'], $freeProject, ['title' => 'کار رایگان', 'due_at' => '2026-12-20']);

    // A session file per account, written through PHP's own session handler so
    // the running server accepts it with no shortcut around authentication.
    $sessions = [];
    foreach (['pro' => $pro, 'free' => $free] as $slot => $user) {
        $sid = bin2hex(random_bytes(16));
        $csrf = bin2hex(random_bytes(32));
        session_id($sid);
        session_start();
        $_SESSION = ['uid' => (int)$user['id'], 'csrf' => $csrf, 'authenticated_at' => time(), 'last_seen' => time()];
        session_write_close();
        $file = session_save_path() ?: sys_get_temp_dir();
        file_put_contents($dir.'/sessions.log', $slot.' '.$sid.' '.$file.'/sess_'.$sid."\n", FILE_APPEND);
        $sessions[$slot] = ['sid' => $sid, 'csrf' => $csrf, 'uid' => (int)$user['id']];
    }

    file_put_contents($dir.'/state.json', json_encode([
        'sessions' => $sessions,
        'pro_project' => $proProject, 'free_project' => $freeProject,
        'category' => $category, 'tag_attached' => $tagAttached, 'tag_spare' => $tagSpare,
        'pro_note' => (int)$proNote['id'], 'free_note' => (int)$freeNote['id'], 'free_task' => (int)$freeTask['id'],
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo "seeded\n";
    exit(0);
}

$state = json_decode((string)file_get_contents($dir.'/state.json'), true, 512, JSON_THROW_ON_ERROR);
$port = getenv('PROBE_PORT') ?: '8099';

$pass = 0; $fail = 0;
function ok(bool $condition, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label".($detail !== '' ? " — $detail" : '')."\n"; }
}

function req(string $method, string $path, array $fields = [], string $sid = '', array $headers = []): array {
    global $port;
    $header = "Accept: text/html,application/json\r\n";
    if ($sid !== '') $header .= "Cookie: PHPSESSID=$sid\r\n";
    foreach ($headers as $key => $value) $header .= "$key: $value\r\n";
    $opts = ['http' => ['method' => $method, 'header' => $header, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 15]];
    if ($fields) {
        $opts['http']['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
        $opts['http']['content'] = http_build_query($fields);
    }
    $body = (string)@file_get_contents("http://127.0.0.1:$port$path", false, stream_context_create($opts));
    $status = 0; $location = '';
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m)) $status = (int)$m[1];
        if (stripos($line, 'Location:') === 0) $location = trim(substr($line, 9));
    }
    return ['status' => $status, 'body' => $body, 'location' => $location];
}

function json_body(string $raw): array { $data = json_decode($raw, true); return is_array($data) ? $data : []; }

$pro = $state['sessions']['pro'];
$free = $state['sessions']['free'];
$proPath = '/dashboard/projects/'.$state['pro_project'];
$freePath = '/dashboard/projects/'.$state['free_project'];

echo "pages\n";
$proPage = req('GET', $proPath, [], $pro['sid']);
ok($proPage['status'] === 200, 'the hub answers 200 for its owner', (string)$proPage['status']);
ok(str_contains($proPage['body'], 'data-pp-hub'), 'the page is the productivity hub');
ok(str_contains($proPage['body'], 'data-pp-note-form'), 'with the note editor');
ok(str_contains($proPage['body'], 'data-pp-task'), 'and the task list');
ok(str_contains($proPage['body'], 'برچسب چسبیده'), 'showing the tag the project carries');
ok(str_contains($proPage['body'], 'دستهٔ پرو'), 'and its category');
ok(!str_contains($proPage['body'], 'data-pp-lock'), 'a Pro owner sees no lock');
ok(str_contains($proPage['body'], 'name="csrf"'), 'and the forms carry a CSRF token');
// The redesigned screen, as it actually leaves the server.
ok(str_contains($proPage['body'], 'data-pp-select-trigger'), 'every select ships with a NOVENTIX trigger beside the native control');
ok(str_contains($proPage['body'], 'aria-haspopup="listbox"'), 'announced as a listbox before any script runs');
ok(str_contains($proPage['body'], 'data-pp-date-trigger'), 'the deadline ships with its own trigger too');
ok(str_contains($proPage['body'], 'aria-haspopup="dialog"'), 'announced as a calendar dialog');
ok(preg_match('~<span data-pp-task-due-label>[^<]*[۰-۹]~u', $proPage['body']) === 1,
    'and the deadline it shows is a Persian date, not an ISO string');
ok(substr_count($proPage['body'], '<details class="pp-task__edit"') >= 1, 'each task keeps its edit form in a native disclosure');
ok(str_contains($proPage['body'], 'class="pp-task__row"'), 'inside a row that is read, not typed into');
ok(str_contains($proPage['body'], 'data-pp-task-due-label'), 'with its deadline stated in words');
// R2: the three things that were measurably wrong on the rendered page.
ok(substr_count($proPage['body'], 'data-pp-task-search') === 1, 'the task search renders exactly one field');
preg_match('~<div class="pp-task-bar"[^>]*>(.*?)</div>\s*<div class="pp-select~s', $proPage['body'], $bar);
ok(substr_count($bar[1] ?? '', '<input') === 1, 'inside one search component, not a field inside a field');
ok(str_contains($proPage['body'], 'data-pp-task-clear'), 'with its own clear control in the markup');
ok(str_contains($proPage['body'], 'class="pp-card pp-meta"'), 'the project figures share one metadata card');
ok(!str_contains($proPage['body'], 'pp-head__meta'), 'and are no longer scattered in the header strip');
ok(str_contains($proPage['body'], 'pp-meta__row') && str_contains($proPage['body'], '>حجم فایل<'), 'which states the file size');
ok(str_contains($proPage['body'], '>نسخه<') && str_contains($proPage['body'], '>آخرین تغییر<'), 'the version and the last change');
preg_match('~<span class="pp-task__box"[^>]*>.*?<svg.*?</svg>~s', $proPage['body'], $tick);
ok(isset($tick[0]), 'the completion control contains a drawn tick, not a coloured square');
ok(str_contains($tick[0] ?? '', 'M5 12.6'), 'which is the tick path itself');
// R3: the notes rail, the header line, and the page every note lives on.
ok(str_contains($proPage['body'], 'pp-notes__railcard'), 'the notes sit in a card of their own under the writing box');
ok(str_contains($proPage['body'], 'data-pp-notes-tally'), 'with a tally of how many of them it is showing');
$railStart = strpos($proPage['body'], 'pp-notes__rail"');
$railHtml = $railStart === false ? '' : substr($proPage['body'], $railStart, 40000);
ok(substr_count($railHtml, 'data-pp-note ') <= 7, 'the rail never holds more than seven notes');
ok(str_contains($proPage['body'], 'pp-head__line'), 'the badges and the two buttons share one line');
ok(str_contains($proPage['body'], 'pp-head__brief'), 'and a written brief sits under them');
ok(str_contains($proPage['body'], 'pp-note__stamp'), 'each note states when it was last touched');
ok(str_contains($proPage['body'], 'class="nv-layer"') === false, 'the menu layer is the script\'s to add, not the server\'s');

$notesPath = '/dashboard/projects/'.$state['pro_project'].'/notes';
$notesPage = req('GET', $notesPath, [], $pro['sid']);
ok($notesPage['status'] === 200, 'the all-notes page answers its owner', (string)$notesPage['status']);
ok(str_contains($notesPage['body'], 'همهٔ یادداشت‌ها'), 'titled for what it lists');
ok(str_contains($notesPage['body'], 'data-pp-notes-modal'), 'with the edit popup in the page');
ok(str_contains($notesPage['body'], 'data-pp-notes-data'), 'and the notes it edits, as data');
ok(str_contains($notesPage['body'], 'بازگشت به سازمان پروژه'), 'a way back to the hub, beside the title');
ok(str_contains($notesPage['body'], 'ویرایش یادداشت‌ها'), 'and the button that opens the popup');
ok(str_contains($notesPage['body'], 'pp-notes__rail--all'), 'the same cards, laid out as a board');
$freeNotes = req('GET', '/dashboard/projects/'.$state['free_project'].'/notes', [], $free['sid']);
ok($freeNotes['status'] === 200, 'a Free account reaches its own notes page', (string)$freeNotes['status']);
$stolenNotes = req('GET', $notesPath, [], $free['sid']);
ok($stolenNotes['status'] === 404, 'and another account\'s is not found', (string)$stolenNotes['status']);
$anonNotes = req('GET', $notesPath);
ok($anonNotes['status'] === 303, 'a visitor is sent to login', (string)$anonNotes['status']);
ok(str_contains($proPage['body'], 'pp-lock__list') === false, 'a Pro owner gets no lock list');
preg_match('~productivity\.js\?v=(\d+)~', $proPage['body'], $ver);
ok(isset($ver[1]) && (int)$ver[1] > 1000, 'and the page loads the script, cache-keyed by its own file stamp', $ver[1] ?? '');

$freePage = req('GET', $freePath, [], $free['sid']);
ok($freePage['status'] === 200, 'the hub answers 200 for a Free owner', (string)$freePage['status']);
ok(str_contains($freePage['body'], 'data-pp-lock'), 'who sees the locked organise panel');
ok(str_contains($freePage['body'], 'data-pp-upgrade'), 'with an upgrade call to action');
ok(!str_contains($freePage['body'], 'action="/workspace/tags"'), 'and no tag form to post');
ok(str_contains($freePage['body'], 'data-pp-note-form'), 'file management, notes and tasks stay open to Free');
ok(str_contains($freePage['body'], 'data-pp-task'), 'including the task list');

ok(req('GET', $proPath, [], $free['sid'])['status'] === 404, 'another account gets 404 for that project');
ok(req('GET', $freePath, [], $pro['sid'])['status'] === 404, 'and the reverse is true too');
ok(req('GET', '/dashboard/projects/999999', [], $pro['sid'])['status'] === 404, 'a project that does not exist is 404');
$anonymous = req('GET', $proPath);
ok($anonymous['status'] === 303 && str_contains($anonymous['location'], '/login'), 'a visitor without a session is sent to login');

echo "\nCSRF and ownership\n";
$noCsrf = req('POST', '/workspace/notes', ['action' => 'save', 'id' => $state['pro_note'], 'body' => 'بی‌توکن'], $pro['sid']);
ok($noCsrf['status'] === 419, 'a write without a CSRF token is refused with 419', (string)$noCsrf['status']);
$badCsrf = req('POST', '/workspace/notes', ['csrf' => 'x', 'action' => 'save', 'id' => $state['pro_note'], 'body' => 'بد'], $pro['sid']);
ok($badCsrf['status'] === 419, 'and so is a forged one', (string)$badCsrf['status']);

$idor = req('POST', '/workspace/notes', ['csrf' => $pro['csrf'], 'async' => '1', 'action' => 'save', 'id' => $state['free_note'], 'project_id' => $state['free_project'], 'body' => 'دستکاری'], $pro['sid']);
ok($idor['status'] === 422, 'a note of another account cannot be saved', (string)$idor['status']);
$idorTask = req('POST', '/workspace/tasks', ['csrf' => $pro['csrf'], 'async' => '1', 'action' => 'update', 'id' => $state['free_task'], 'project_id' => $state['free_project'], 'status' => 'done'], $pro['sid']);
ok($idorTask['status'] === 422, 'a task of another account cannot be updated', (string)$idorTask['status']);
$idorPage = req('POST', '/workspace/tasks', ['csrf' => $pro['csrf'], 'async' => '1', 'action' => 'create', 'project_id' => $state['free_project'], 'title' => 'نفوذ'], $pro['sid']);
ok($idorPage['status'] === 422, 'a task cannot be created in another account\'s project', (string)$idorPage['status']);

echo "\nFree plan refuses categorisation and tagging on the server\n";
$freeTag = req('POST', '/workspace/tags', ['csrf' => $free['csrf'], 'async' => '1', 'action' => 'create', 'name' => 'برچسب رایگان', 'project_id' => $state['free_project']], $free['sid']);
$freeTagBody = json_body($freeTag['body']);
ok($freeTag['status'] === 422, 'a Free account cannot create a tag', (string)$freeTag['status']);
ok(str_contains((string)($freeTagBody['error'] ?? ''), 'پرو'), 'and is told the plan it needs', (string)($freeTagBody['error'] ?? ''));
$freeAttach = req('POST', '/workspace/tags', ['csrf' => $free['csrf'], 'async' => '1', 'action' => 'attach', 'tag_id' => $state['tag_spare'], 'project_id' => $state['free_project']], $free['sid']);
ok($freeAttach['status'] === 422, 'a Free account cannot attach a tag either', (string)$freeAttach['status']);
// The same attempt as a plain form (no async): it must be refused too, with a
// redirect and a flash, so the gate is not a property of the JSON path.
$freeTagPlain = req('POST', '/workspace/tags', ['csrf' => $free['csrf'], 'action' => 'create', 'name' => 'برچسب رایگان', 'project_id' => $state['free_project']], $free['sid']);
ok($freeTagPlain['status'] === 303, 'a plain tag form is redirected rather than accepted', (string)$freeTagPlain['status']);
$freeAssign = req('POST', '/workspace/category/assign', ['csrf' => $free['csrf'], 'project_id' => $state['free_project'], 'category_id' => $state['category']], $free['sid']);
ok($freeAssign['status'] === 303, 'a Free account is refused a category assignment too, by redirect', (string)$freeAssign['status']);

echo "\nPro plan writes persist\n";
$attach = req('POST', '/workspace/tags', ['csrf' => $pro['csrf'], 'async' => '1', 'action' => 'attach', 'tag_id' => $state['tag_spare'], 'project_id' => $state['pro_project']], $pro['sid']);
ok($attach['status'] === 200 && (json_body($attach['body'])['ok'] ?? false) === true, 'a Pro account can attach a tag', (string)$attach['status']);
$afterAttach = req('GET', $proPath, [], $pro['sid']);
ok(str_contains($afterAttach['body'], 'برچسب آزاد'), 'and the tag appears on the project page');
$detach = req('POST', '/workspace/tags', ['csrf' => $pro['csrf'], 'async' => '1', 'action' => 'detach', 'tag_id' => $state['tag_spare'], 'project_id' => $state['pro_project']], $pro['sid']);
ok($detach['status'] === 200, 'and can take it off again', (string)$detach['status']);

$createTask = req('POST', '/workspace/tasks', ['csrf' => $pro['csrf'], 'async' => '1', 'action' => 'create', 'project_id' => $state['pro_project'], 'title' => 'کار HTTP', 'priority' => 'high', 'due_at' => '2026-12-31'], $pro['sid']);
$createdTask = json_body($createTask['body'])['task'] ?? [];
ok($createTask['status'] === 200 && (int)($createdTask['id'] ?? 0) > 0, 'a task is created', (string)$createTask['status']);
ok(($createdTask['priority'] ?? '') === 'high' && ($createdTask['due_state'] ?? '') === 'upcoming', 'with its priority and an upcoming deadline');
$badDate = req('POST', '/workspace/tasks', ['csrf' => $pro['csrf'], 'async' => '1', 'action' => 'create', 'project_id' => $state['pro_project'], 'title' => 'تاریخ بد', 'due_at' => '2026-02-30'], $pro['sid']);
ok($badDate['status'] === 422, 'an impossible date is refused', (string)$badDate['status']);
$blankTask = req('POST', '/workspace/tasks', ['csrf' => $pro['csrf'], 'async' => '1', 'action' => 'create', 'project_id' => $state['pro_project'], 'title' => '   '], $pro['sid']);
ok($blankTask['status'] === 422, 'a blank title is refused', (string)$blankTask['status']);
$unknown = req('POST', '/workspace/tasks', ['csrf' => $pro['csrf'], 'async' => '1', 'action' => 'update', 'id' => (int)($createdTask['id'] ?? 0), 'project_id' => $state['pro_project'], 'owner_id' => 1], $pro['sid']);
ok($unknown['status'] === 422, 'an unknown field cannot ride along with a write', (string)$unknown['status']);

$saveNote = req('POST', '/workspace/notes', ['csrf' => $pro['csrf'], 'async' => '1', 'action' => 'save', 'id' => $state['pro_note'], 'project_id' => $state['pro_project'], 'revision' => '1', 'title' => 'یادداشت پرو', 'body' => 'متن تازه'], $pro['sid']);
$savedNote = json_body($saveNote['body'])['note'] ?? [];
ok($saveNote['status'] === 200, 'a note saves', (string)$saveNote['status']);
ok((int)($savedNote['revision'] ?? 0) === 2, 'and its revision moves forward', (string)($savedNote['revision'] ?? ''));
$stale = req('POST', '/workspace/notes', ['csrf' => $pro['csrf'], 'async' => '1', 'action' => 'save', 'id' => $state['pro_note'], 'project_id' => $state['pro_project'], 'revision' => '1', 'body' => 'چیز دیگر'], $pro['sid']);
ok($stale['status'] === 422, 'a stale revision is refused instead of overwriting', (string)$stale['status']);
$afterSave = req('GET', $proPath, [], $pro['sid']);
ok(str_contains($afterSave['body'], 'متن تازه'), 'and the page shows the saved text');
ok(!str_contains($afterSave['body'], 'چیز دیگر'), 'never the text of the refused write');

$updateTask = req('POST', '/workspace/tasks', ['csrf' => $pro['csrf'], 'async' => '1', 'action' => 'update', 'id' => (int)$createdTask['id'], 'project_id' => $state['pro_project'], 'revision' => (int)$createdTask['revision'], 'title' => 'کار HTTP', 'status' => 'done', 'priority' => 'low', 'due_at' => '2026-12-31'], $pro['sid']);
$updated = json_body($updateTask['body'])['task'] ?? [];
ok($updateTask['status'] === 200 && ($updated['status'] ?? '') === 'done', 'a task status is updated', (string)$updateTask['status']);
ok(($updated['due_state'] ?? '') === 'done', 'and a finished task reports itself done rather than late');
$deleteTask = req('POST', '/workspace/tasks', ['csrf' => $pro['csrf'], 'async' => '1', 'action' => 'delete', 'id' => (int)$createdTask['id'], 'project_id' => $state['pro_project'], 'revision' => (int)($updated['revision'] ?? 0)], $pro['sid']);
ok($deleteTask['status'] === 200, 'a task is deleted', (string)$deleteTask['status']);
ok(!str_contains(req('GET', $proPath, [], $pro['sid'])['body'], 'کار HTTP'), 'and leaves the page');

echo "\n----------------------------------------\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
