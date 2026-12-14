<?php
declare(strict_types=1);

// Reached through workspace_views.php, which tests load on its own, so the
// logger is loaded here rather than assumed.
require_once __DIR__.'/logger.php';

// Project organisation and productivity: tags, sticky notes and tasks.
//
// Every function takes the account id first and puts it in the WHERE clause, so
// a row belonging to another account can never be read or written even when its
// numeric id is known. Projects are resolved through the same ownership join the
// workspace uses, and an archived project is treated as absent for every write.
//
// The Pro gate is not re-implemented here: tags reuse the category plan rules,
// which read the central entitlement system, so the plan boundary lives in one
// place.

require_once __DIR__.'/project_categories.php';

const PP_NOTE_TITLE_CHARS = 120;
const PP_NOTE_BODY_CHARS = 8000;
const PP_TASK_TITLE_CHARS = 160;
const PP_TASK_DESCRIPTION_CHARS = 4000;
const PP_TAG_NAME_CHARS = 24;
const PP_TAG_LIMIT = 20;
const PP_TASK_STATUSES = ['open','in_progress','done'];
const PP_TASK_PRIORITIES = ['low'=>'low','normal'=>'normal','high'=>'high'];
// A tag colour is a name from this list, never free text: the class it becomes
// is written in CSS, so an arbitrary value could never reach the stylesheet.
const PP_TAG_COLORS = ['', 'purple', 'gold', 'slate', 'green'];

function pp_tables_ready(): bool {
    return ws_table_exists('project_tags') && ws_table_exists('project_tag_links')
        && ws_table_exists('project_notes') && ws_table_exists('project_tasks');
}

// The organisation gate, expressed once. `paid` is what the category rules
// already decide from the subscription, so Free and Pro can never disagree
// between categories and tags.
function pp_organize_rules(?array $user): array {
    $rules = project_category_plan_rules($user);
    return [
        'plan' => $rules['plan'],
        'paid' => $rules['paid'],
        'locked' => !$rules['paid'],
    ];
}

function pp_require_paid(array $rules, string $what): void {
    if (!$rules['paid']) throw new InvalidArgumentException($what.' در پلن پرو فعال می‌شود؛ با ارتقای پلن این بخش باز می‌شود.');
}

// --- Projects -------------------------------------------------------------
function pp_project_row(int $userId, int $projectId): ?array {
    if ($userId <= 0 || $projectId <= 0) return null;
    $row = q('SELECT w.project_id,w.title,w.bytes,w.revision,w.deleted_at,w.updated_at,p.catalog_index,p.category_id
              FROM project_workspaces w JOIN projects p ON p.id=w.project_id
              WHERE p.id=? AND p.user_id=?', [$projectId, $userId])->fetch();
    return $row === false ? null : $row;
}

// Writes need a live project; the hub can still show an archived one.
function pp_live_project(int $userId, int $projectId): array {
    $row = pp_project_row($userId, $projectId);
    if (!$row) throw new InvalidArgumentException('پروژه پیدا نشد.');
    if ($row['deleted_at'] !== null) throw new InvalidArgumentException('این پروژه در سطل بازیافت است؛ برای تغییر، ابتدا آن را بازیابی کنید.');
    return $row;
}

// --- Tags -----------------------------------------------------------------
function pp_tag_key(string $name): string {
    // The category normaliser already folds Arabic letters, ZWNJ and diacritics,
    // so «ریاضی» and «رياضي» cannot become two tags in one account.
    return project_category_normalize_name($name);
}

function pp_tag_validate(int $userId, mixed $name, mixed $color, int $ignoreId = 0): array {
    if (!is_string($name)) throw new InvalidArgumentException('نام برچسب باید متنی باشد.');
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    $length = mb_strlen($name);
    if ($length < 1) throw new InvalidArgumentException('نام برچسب را وارد کنید.');
    if ($length > PP_TAG_NAME_CHARS) throw new InvalidArgumentException('نام برچسب حداکثر '.fa(PP_TAG_NAME_CHARS).' نویسه است.');
    if (preg_match('/[\x00-\x1F\x7F\x{202A}-\x{202E}]/u', $name)) throw new InvalidArgumentException('نام برچسب نویسهٔ کنترلی ندارد.');
    $key = pp_tag_key($name);
    if ($key === '') throw new InvalidArgumentException('نام برچسب باید دست‌کم یک حرف داشته باشد.');
    $color = is_string($color) ? $color : '';
    if (!in_array($color, PP_TAG_COLORS, true)) $color = '';
    if (q('SELECT id FROM project_tags WHERE user_id=? AND name_key=? AND id<>?', [$userId, $key, $ignoreId])->fetchColumn()) {
        throw new InvalidArgumentException('برچسب دیگری با همین نام دارید.');
    }
    return ['name' => $name, 'name_key' => $key, 'color' => $color];
}

// Live projects only: a recycled project does not keep a tag "in use".
function pp_tag_list(int $userId): array {
    return q('SELECT t.id,t.name,t.name_key,t.color,t.revision,(SELECT COUNT(*) FROM project_tag_links l JOIN project_workspaces w ON w.project_id=l.project_id AND w.deleted_at IS NULL WHERE l.tag_id=t.id AND l.owner_id=t.user_id) AS project_count
              FROM project_tags t WHERE t.user_id=? ORDER BY t.name', [$userId])->fetchAll();
}

function pp_tag_map(int $userId): array {
    $map = [];
    foreach (q('SELECT l.project_id,t.id,t.name,t.color FROM project_tag_links l JOIN project_tags t ON t.id=l.tag_id AND t.user_id=l.owner_id WHERE l.owner_id=? ORDER BY t.name', [$userId])->fetchAll() as $row) {
        $map[(int)$row['project_id']][] = ['id' => (int)$row['id'], 'name' => $row['name'], 'color' => $row['color']];
    }
    return $map;
}

function pp_project_tags(int $userId, int $projectId): array {
    return q('SELECT t.id,t.name,t.color FROM project_tag_links l JOIN project_tags t ON t.id=l.tag_id AND t.user_id=l.owner_id WHERE l.owner_id=? AND l.project_id=? ORDER BY t.name', [$userId, $projectId])->fetchAll();
}

function pp_tag_create(int $userId, array $rules, mixed $name, mixed $color = ''): int {
    pp_require_paid($rules, 'ساخت برچسب');
    $clean = pp_tag_validate($userId, $name, $color);
    $pdo = db(); $owns = !$pdo->inTransaction();
    if ($owns) $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        if ((int)q('SELECT COUNT(*) FROM project_tags WHERE user_id=?', [$userId])->fetchColumn() >= PP_TAG_LIMIT) {
            throw new InvalidArgumentException('سقف برچسب‌های حساب ('.fa(PP_TAG_LIMIT).') تکمیل است؛ یک برچسب را حذف کنید.');
        }
        q('INSERT INTO project_tags(user_id,name,name_key,color) VALUES (?,?,?,?)', [$userId, $clean['name'], $clean['name_key'], $clean['color']]);
        $id = (int)$pdo->lastInsertId();
        if ($owns) $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) $pdo->rollBack();
        // A concurrent insert trips the unique index; it means the same thing
        // as the duplicate check above.
        if ($e instanceof PDOException && (string)$e->getCode() === '23000') throw new InvalidArgumentException('برچسب دیگری با همین نام دارید.');
        throw $e;
    }
}

function pp_tag_delete(int $userId, array $rules, int $tagId): void {
    pp_require_paid($rules, 'حذف برچسب');
    $pdo = db(); $owns = !$pdo->inTransaction();
    if ($owns) $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $row = q('SELECT id FROM project_tags WHERE id=? AND user_id=?', [$tagId, $userId])->fetch();
        if (!$row) throw new InvalidArgumentException('برچسب پیدا نشد.');
        q('DELETE FROM project_tag_links WHERE tag_id=? AND owner_id=?', [$tagId, $userId]);
        if (q('DELETE FROM project_tags WHERE id=? AND user_id=?', [$tagId, $userId])->rowCount() !== 1) throw new RuntimeException('tag delete refused');
        if ($owns) $pdo->commit();
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function pp_tag_set(int $userId, array $rules, int $projectId, int $tagId, bool $on): void {
    pp_require_paid($rules, 'برچسب‌گذاری پروژه');
    $pdo = db(); $owns = !$pdo->inTransaction();
    if ($owns) $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        pp_live_project($userId, $projectId);
        $tag = q('SELECT id FROM project_tags WHERE id=? AND user_id=?', [$tagId, $userId])->fetch();
        if (!$tag) throw new InvalidArgumentException('برچسب پیدا نشد.');
        if ($on) {
            if (q('SELECT 1 FROM project_tag_links WHERE project_id=? AND tag_id=? AND owner_id=?', [$projectId, $tagId, $userId])->fetchColumn()) {
                if ($owns) $pdo->commit();
                return;
            }
            q('INSERT INTO project_tag_links(project_id,tag_id,owner_id) VALUES (?,?,?)', [$projectId, $tagId, $userId]);
        } else {
            q('DELETE FROM project_tag_links WHERE project_id=? AND tag_id=? AND owner_id=?', [$projectId, $tagId, $userId]);
        }
        if ($owns) $pdo->commit();
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// --- Sticky notes ---------------------------------------------------------
// Notes are their own rows with their own revision: they are not tasks and are
// never counted as work completed.
function pp_notes(int $userId, int $projectId): array {
    return q('SELECT id,owner_id,project_id,title,body,pinned,revision,created_at,updated_at FROM project_notes WHERE owner_id=? AND project_id=? ORDER BY pinned DESC,updated_at DESC,id DESC', [$userId, $projectId])->fetchAll();
}

function pp_note_validate(mixed $title, mixed $body): array {
    if (!is_string($title) || !is_string($body)) throw new InvalidArgumentException('عنوان و متن یادداشت باید متنی باشند.');
    $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
    $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
    if (mb_strlen($title) > PP_NOTE_TITLE_CHARS) throw new InvalidArgumentException('عنوان یادداشت حداکثر '.fa(PP_NOTE_TITLE_CHARS).' نویسه است.');
    if (mb_strlen($body) > PP_NOTE_BODY_CHARS) throw new InvalidArgumentException('متن یادداشت حداکثر '.fa(PP_NOTE_BODY_CHARS).' نویسه است.');
    if ($title === '' && $body === '') throw new InvalidArgumentException('یادداشت خالی ذخیره نمی‌شود؛ یک عنوان یا متن بنویسید.');
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', $title.$body)) throw new InvalidArgumentException('یادداشت نویسهٔ کنترلی ندارد.');
    return ['title' => $title, 'body' => $body];
}

function pp_note_row(int $userId, int $noteId): array {
    $row = q('SELECT * FROM project_notes WHERE id=? AND owner_id=?', [$noteId, $userId])->fetch();
    if (!$row) throw new InvalidArgumentException('یادداشت پیدا نشد.');
    return $row;
}

function pp_note_create(int $userId, int $projectId, mixed $title, mixed $body): array {
    $clean = pp_note_validate($title, $body);
    $pdo = db(); $owns = !$pdo->inTransaction();
    if ($owns) $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        pp_live_project($userId, $projectId);
        q('INSERT INTO project_notes(owner_id,project_id,title,body) VALUES (?,?,?,?)', [$userId, $projectId, $clean['title'], $clean['body']]);
        $id = (int)$pdo->lastInsertId();
        if ($owns) $pdo->commit();
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $row = pp_note_row($userId, $id);
    return ['id' => $id, 'revision' => (int)$row['revision'], 'updated_at' => $row['updated_at']];
}

function pp_note_save(int $userId, int $noteId, int $revision, mixed $title, mixed $body): array {
    $clean = pp_note_validate($title, $body);
    $pdo = db(); $owns = !$pdo->inTransaction();
    if ($owns) $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $row = pp_note_row($userId, $noteId);
        // A note only belongs to a project that still exists: an archived
        // project keeps its notes but they cannot be edited from a stale tab.
        pp_live_project($userId, (int)$row['project_id']);
        if ((int)$row['revision'] !== $revision) throw new InvalidArgumentException('این یادداشت در جای دیگری تغییر کرده؛ صفحه را تازه کنید.');
        if ($row['title'] === $clean['title'] && $row['body'] === $clean['body']) {
            if ($owns) $pdo->commit();
            return ['id' => $noteId, 'revision' => (int)$row['revision'], 'updated_at' => $row['updated_at'], 'unchanged' => true];
        }
        $saved = q('UPDATE project_notes SET title=?,body=?,revision=revision+1,updated_at=CURRENT_TIMESTAMP WHERE id=? AND owner_id=? AND revision=?', [$clean['title'], $clean['body'], $noteId, $userId, $revision]);
        if ($saved->rowCount() !== 1) throw new InvalidArgumentException('این یادداشت در جای دیگری تغییر کرده؛ صفحه را تازه کنید.');
        if ($owns) $pdo->commit();
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $row = pp_note_row($userId, $noteId);
    return ['id' => $noteId, 'revision' => (int)$row['revision'], 'updated_at' => $row['updated_at']];
}

function pp_note_delete(int $userId, int $noteId, int $revision): void {
    $pdo = db(); $owns = !$pdo->inTransaction();
    if ($owns) $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $row = pp_note_row($userId, $noteId);
        if ((int)$row['revision'] !== $revision) throw new InvalidArgumentException('این یادداشت در جای دیگری تغییر کرده؛ صفحه را تازه کنید.');
        if (q('DELETE FROM project_notes WHERE id=? AND owner_id=? AND revision=?', [$noteId, $userId, $revision])->rowCount() !== 1) {
            throw new InvalidArgumentException('این یادداشت در جای دیگری تغییر کرده؛ صفحه را تازه کنید.');
        }
        if ($owns) $pdo->commit();
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// --- Tasks ----------------------------------------------------------------
// The schema has no archive column, so completion is the terminal state a task
// can reach; nothing here invents an "archived" flag the database cannot hold.
function pp_tasks(int $userId, int $projectId): array {
    return q("SELECT id,owner_id,project_id,title,description,status,priority,position,due_at,completed_at,revision,created_at,updated_at
              FROM project_tasks WHERE owner_id=? AND project_id=?
              ORDER BY CASE status WHEN 'open' THEN 0 WHEN 'in_progress' THEN 1 ELSE 2 END,
                       CASE priority WHEN 'high' THEN 0 WHEN 'normal' THEN 1 ELSE 2 END,
                       position,id", [$userId, $projectId])->fetchAll();
}

function pp_task_validate(array $input, bool $partial = false): array {
    $out = [];
    if (!$partial || array_key_exists('title', $input)) {
        $title = is_string($input['title'] ?? null) ? trim(preg_replace('/\s+/u', ' ', (string)$input['title']) ?? '') : '';
        if ($title === '') throw new InvalidArgumentException('عنوان کار را وارد کنید.');
        if (mb_strlen($title) > PP_TASK_TITLE_CHARS) throw new InvalidArgumentException('عنوان کار حداکثر '.fa(PP_TASK_TITLE_CHARS).' نویسه است.');
        $out['title'] = $title;
    }
    if (!$partial || array_key_exists('description', $input)) {
        $description = is_string($input['description'] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $input['description'])) : '';
        if (mb_strlen($description) > PP_TASK_DESCRIPTION_CHARS) throw new InvalidArgumentException('توضیح کار حداکثر '.fa(PP_TASK_DESCRIPTION_CHARS).' نویسه است.');
        $out['description'] = $description;
    }
    if (!$partial || array_key_exists('status', $input)) {
        $status = is_string($input['status'] ?? null) ? $input['status'] : 'open';
        if (!in_array($status, PP_TASK_STATUSES, true)) throw new InvalidArgumentException('وضعیت کار معتبر نیست.');
        $out['status'] = $status;
    }
    if (!$partial || array_key_exists('priority', $input)) {
        $priority = is_string($input['priority'] ?? null) ? $input['priority'] : 'normal';
        if (!isset(PP_TASK_PRIORITIES[$priority])) throw new InvalidArgumentException('اولویت کار معتبر نیست.');
        $out['priority'] = $priority;
    }
    if (!$partial || array_key_exists('due_at', $input)) {
        $due = is_string($input['due_at'] ?? null) ? trim($input['due_at']) : '';
        if ($due === '') $out['due_at'] = null;
        else {
            // Only a real calendar date is stored; the field is a date input,
            // so an impossible day has to be refused here rather than shown.
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $due, new DateTimeZone('UTC'));
            $errors = DateTimeImmutable::getLastErrors();
            if (!$parsed || ($errors && ($errors['warning_count'] ?? 0) > 0) || $parsed->format('Y-m-d') !== $due) throw new InvalidArgumentException('مهلت کار باید یک تاریخ معتبر باشد.');
            $out['due_at'] = $due;
        }
    }
    return $out;
}

function pp_task_row(int $userId, int $taskId): array {
    $row = q('SELECT * FROM project_tasks WHERE id=? AND owner_id=?', [$taskId, $userId])->fetch();
    if (!$row) throw new InvalidArgumentException('کار پیدا نشد.');
    return $row;
}

function pp_task_create(int $userId, int $projectId, array $input): array {
    $clean = pp_task_validate($input);
    $pdo = db(); $owns = !$pdo->inTransaction();
    if ($owns) $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        pp_live_project($userId, $projectId);
        $position = (int)q('SELECT COALESCE(MAX(position),0)+1 FROM project_tasks WHERE owner_id=? AND project_id=?', [$userId, $projectId])->fetchColumn();
        $completed = $clean['status'] === 'done' ? gmdate('Y-m-d H:i:s') : null;
        q('INSERT INTO project_tasks(owner_id,project_id,title,description,status,priority,position,due_at,completed_at) VALUES (?,?,?,?,?,?,?,?,?)',
            [$userId, $projectId, $clean['title'], $clean['description'], $clean['status'], $clean['priority'], $position, $clean['due_at'], $completed]);
        $id = (int)$pdo->lastInsertId();
        if ($owns) $pdo->commit();
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $row = pp_task_row($userId, $id);
    return ['id' => $id, 'revision' => (int)$row['revision'], 'status' => $row['status'], 'priority' => $row['priority'], 'due_at' => $row['due_at'], 'completed_at' => $row['completed_at'], 'updated_at' => $row['updated_at']];
}

function pp_task_update(int $userId, int $taskId, int $revision, array $input): array {
    $clean = pp_task_validate($input);
    $pdo = db(); $owns = !$pdo->inTransaction();
    if ($owns) $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $row = pp_task_row($userId, $taskId);
        pp_live_project($userId, (int)$row['project_id']);
        if ((int)$row['revision'] !== $revision) throw new InvalidArgumentException('این کار در جای دیگری تغییر کرده؛ صفحه را تازه کنید.');
        // Completion time follows the status rather than being typed in, so a
        // task cannot claim "done" with no completion recorded.
        $completed = $clean['status'] === 'done'
            ? ($row['completed_at'] !== null && $row['completed_at'] !== '' ? $row['completed_at'] : gmdate('Y-m-d H:i:s'))
            : null;
        $saved = q('UPDATE project_tasks SET title=?,description=?,status=?,priority=?,due_at=?,completed_at=?,revision=revision+1,updated_at=CURRENT_TIMESTAMP WHERE id=? AND owner_id=? AND revision=?',
            [$clean['title'], $clean['description'], $clean['status'], $clean['priority'], $clean['due_at'], $completed, $taskId, $userId, $revision]);
        if ($saved->rowCount() !== 1) throw new InvalidArgumentException('این کار در جای دیگری تغییر کرده؛ صفحه را تازه کنید.');
        if ($owns) $pdo->commit();
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $row = pp_task_row($userId, $taskId);
    return ['id' => $taskId, 'revision' => (int)$row['revision'], 'status' => $row['status'], 'priority' => $row['priority'], 'due_at' => $row['due_at'], 'completed_at' => $row['completed_at'], 'updated_at' => $row['updated_at']];
}

function pp_task_delete(int $userId, int $taskId, int $revision): void {
    $pdo = db(); $owns = !$pdo->inTransaction();
    if ($owns) $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $row = pp_task_row($userId, $taskId);
        if ((int)$row['revision'] !== $revision) throw new InvalidArgumentException('این کار در جای دیگری تغییر کرده؛ صفحه را تازه کنید.');
        if (q('DELETE FROM project_tasks WHERE id=? AND owner_id=? AND revision=?', [$taskId, $userId, $revision])->rowCount() !== 1) {
            throw new InvalidArgumentException('این کار در جای دیگری تغییر کرده؛ صفحه را تازه کنید.');
        }
        if ($owns) $pdo->commit();
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// Due state is derived, never stored: a task is overdue when its deadline is
// before today and it is not done.
function pp_task_due_state(array $task): string {
    if ($task['status'] === 'done') return 'done';
    $due = $task['due_at'] ?? null;
    if ($due === null || $due === '') return 'none';
    if (substr((string)$due, 0, 10) < gmdate('Y-m-d')) return 'overdue';
    if (substr((string)$due, 0, 10) === gmdate('Y-m-d')) return 'today';
    return 'upcoming';
}

// The wording of a deadline, written once so the page and the JSON reply can
// never say different things about the same task.
function pp_task_due_label(array $task): string {
    $due = $task['due_at'] ?? null;
    if ($due === null || $due === '') return '';
    $label = function_exists('jdate') ? jdate((string)$due) : substr((string)$due, 0, 10);
    return match (pp_task_due_state($task)) {
        'overdue' => 'مهلت گذشته: '.$label,
        'today' => 'مهلت امروز: '.$label,
        'done' => 'انجام‌شده · مهلت '.$label,
        default => 'مهلت '.$label,
    };
}

// --- Request handling -----------------------------------------------------
// One endpoint per concept. A browser form is answered with a redirect and a
// flash; the page's own script asks for JSON, so autosave reports "saving" and
// "saved" without a page reload. Both go through the same functions.
function pp_wants_json(): bool {
    return ($_POST['async'] ?? '') === '1' || strtolower((string)($_SERVER['HTTP_X_NV_ASYNC'] ?? '')) === '1';
}

function pp_reply(array $payload, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function pp_post(string $path): never {
    $u = require_user(); $userId = (int)$u['id'];
    $rules = pp_organize_rules($u);
    $json = pp_wants_json();
    $back = 'dashboard/projects/' . (int)($_POST['project_id'] ?? 0);
    try {
        if ($path === 'workspace/tags') {
            $tagId = (int)($_POST['tag_id'] ?? 0);
            if ($tagId > 0 && ws_table_exists('project_tag_links')) {
                $linked = (int)q('SELECT project_id FROM project_tag_links WHERE tag_id=? AND owner_id=? ORDER BY created_at DESC', [$tagId, $userId])->fetchColumn();
                if ($linked > 0) $back = 'dashboard/projects/' . $linked;
            }
        }
        if (array_diff(array_keys($_POST), ['csrf', 'action', 'project_id', 'id', 'tag_id', 'revision', 'title', 'description', 'name', 'color', 'body', 'status', 'priority', 'due_at', 'on', 'async', 'return'])) {
            throw new InvalidArgumentException('فیلد ناشناخته در درخواست وجود دارد.');
        }
        $projectId = (int)($_POST['project_id'] ?? 0);
        if ($projectId > 0) $back = 'dashboard/projects/' . $projectId;
        $action = (string)($_POST['action'] ?? '');
        if ($path === 'workspace/tags') {
            $render = static fn(): array => ($projectId > 0 && function_exists('pp_organize_section')) ? pp_organize_payload($u, $rules, $projectId) : [];
            switch ($action) {
                case 'create':
                    $tagId = pp_tag_create($userId, $rules, $_POST['name'] ?? '');
                    $projectId > 0 ? pp_tag_set($userId, $rules, $projectId, $tagId, true) : null;
                    $tag = q('SELECT id,name,color FROM project_tags WHERE id=? AND user_id=?', [$tagId, $userId])->fetch();
                    if ($json) pp_reply(['ok' => true, 'tag' => ['id' => (int)$tag['id'], 'name' => $tag['name'], 'color' => $tag['color']]] + $render());
                    flash('برچسب ساخته شد.');
                    break;
                case 'attach':
                    pp_tag_set($userId, $rules, $projectId, (int)($_POST['tag_id'] ?? 0), true);
                    if ($json) pp_reply(['ok' => true, 'attached' => true] + $render());
                    flash('برچسب به پروژه اضافه شد.');
                    break;
                case 'detach':
                    pp_tag_set($userId, $rules, $projectId, (int)($_POST['tag_id'] ?? 0), false);
                    if ($json) pp_reply(['ok' => true, 'attached' => false] + $render());
                    flash('برچسب از پروژه برداشته شد.');
                    break;
                case 'delete':
                    pp_tag_delete($userId, $rules, (int)($_POST['tag_id'] ?? 0));
                    if ($json) pp_reply(['ok' => true, 'deleted' => true] + $render());
                    flash('برچسب حذف شد؛ پروژه‌ها حذف نشدند.');
                    $back = 'dashboard/projects';
                    break;
                default:
                    throw new InvalidArgumentException('عملیات برچسب معتبر نیست.');
            }
        } elseif ($path === 'workspace/notes') {
            switch ($action) {
                case 'create':
                    $note = pp_note_create($userId, $projectId, $_POST['title'] ?? '', $_POST['body'] ?? '');
                    if ($json) pp_reply(['ok' => true, 'note' => pp_note_payload($userId, $note['id'])]);
                    flash('یادداشت ساخته شد.');
                    break;
                case 'save':
                    $note = pp_note_save($userId, (int)($_POST['id'] ?? 0), (int)($_POST['revision'] ?? 0), $_POST['title'] ?? '', $_POST['body'] ?? '');
                    if ($json) pp_reply(['ok' => true, 'note' => pp_note_payload($userId, $note['id'])]);
                    flash('یادداشت ذخیره شد.');
                    break;
                case 'delete':
                    pp_note_delete($userId, (int)($_POST['id'] ?? 0), (int)($_POST['revision'] ?? 0));
                    if ($json) pp_reply(['ok' => true, 'deleted' => true]);
                    flash('یادداشت حذف شد.');
                    break;
                default:
                    throw new InvalidArgumentException('عملیات یادداشت معتبر نیست.');
            }
        } elseif ($path === 'workspace/tasks') {
            switch ($action) {
                case 'create':
                    $task = pp_task_create($userId, $projectId, $_POST);
                    if ($json) pp_reply(['ok' => true, 'task' => pp_task_payload($userId, $task['id'])]);
                    flash('کار ساخته شد.');
                    break;
                case 'update':
                    $task = pp_task_update($userId, (int)($_POST['id'] ?? 0), (int)($_POST['revision'] ?? 0), $_POST);
                    if ($json) pp_reply(['ok' => true, 'task' => pp_task_payload($userId, $task['id'])]);
                    flash('کار ذخیره شد.');
                    break;
                case 'delete':
                    pp_task_delete($userId, (int)($_POST['id'] ?? 0), (int)($_POST['revision'] ?? 0));
                    if ($json) pp_reply(['ok' => true, 'deleted' => true]);
                    flash('کار حذف شد.');
                    break;
                default:
                    throw new InvalidArgumentException('عملیات کار معتبر نیست.');
            }
        } else {
            http_response_code(404); exit;
        }
    } catch (InvalidArgumentException $e) {
        if ($json) pp_reply(['ok' => false, 'error' => $e->getMessage()], 422);
        flash($e->getMessage(), 'error');
        if (!preg_match('~^dashboard/projects(?:/[1-9][0-9]*)?$~D', $back)) $back = 'dashboard/projects';
        redirect($back);
    } catch (Throwable $e) {
        app_error_log('productivity write failed',$e);
        if ($json) pp_reply(['ok' => false, 'error' => 'ذخیره انجام نشد؛ دادهٔ قبلی حفظ شد.'], 500);
        flash('ذخیره انجام نشد؛ دادهٔ قبلی حفظ شد.', 'error');
        if (!preg_match('~^dashboard/projects(?:/[1-9][0-9]*)?$~D', $back)) $back = 'dashboard/projects';
        redirect($back);
    }
    if (!preg_match('~^dashboard/projects(?:/[1-9][0-9]*)?$~D', $back)) $back = 'dashboard/projects';
    redirect($back);
}

function pp_organize_payload(array $u, array $rules, int $projectId): array {
    $userId = (int)$u['id'];
    $project = pp_project_row($userId, $projectId);
    if (!$project) return ['organize' => '', 'meta_tags' => ''];
    ob_start();
    pp_organize_section($u, $project, $rules);
    $organize = (string)ob_get_clean();
    ob_start();
    if ($rules['paid']) pp_meta_tags_block(pp_project_tags($userId, $projectId));
    $metaTags = (string)ob_get_clean();
    return ['organize' => $organize, 'meta_tags' => $metaTags];
}

function pp_note_payload(int $userId, int $noteId): array {
    $row = pp_note_row($userId, $noteId);
    $html = '';
    // The card's markup is printed by the same function the page uses, so a
    // note added without a reload is identical to one that was always there.
    if (function_exists('pp_note_item')) {
        ob_start();
        pp_note_item($row);
        $html = (string)ob_get_clean();
    }
    return ['id' => (int)$row['id'], 'title' => $row['title'], 'body' => $row['body'], 'revision' => (int)$row['revision'], 'updated_at' => $row['updated_at'], 'updated_label' => jdate((string)$row['updated_at']), 'html' => $html];
}

function pp_task_payload(int $userId, int $taskId): array {
    $row = pp_task_row($userId, $taskId);
    $html = '';
    if (function_exists('pp_task_item')) {
        ob_start();
        pp_task_item($row, pp_task_labels());
        $html = (string)ob_get_clean();
    }
    return ['id' => (int)$row['id'], 'title' => $row['title'], 'description' => $row['description'], 'status' => $row['status'], 'priority' => $row['priority'], 'due_at' => $row['due_at'], 'completed_at' => $row['completed_at'], 'revision' => (int)$row['revision'], 'updated_at' => $row['updated_at'], 'updated_label' => function_exists('jdate') ? jdate((string)$row['updated_at']) : '', 'due_state' => pp_task_due_state($row), 'due_label' => pp_task_due_label($row), 'html' => $html];
}
