<?php
declare(strict_types=1);

/* T05 — project organisation and productivity.
 *
 * The suite drives the real model functions against a throwaway database and
 * the real views against the markup they render, so the three promises the
 * brief makes are each checked where they are enforced:
 *   - ownership: a row of another account is never read or written;
 *   - the Pro gate: categories and tags are refused on the server for Free,
 *     while notes and tasks stay open to everyone;
 *   - data integrity: revisions, deadlines, archived projects and empty input.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('PRODUCTIVITY_DB') ?: '/tmp/nv-productivity/db.sqlite'));
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';
require ROOT.'/src/workspace_views.php';
// The hub view is deliberately not required here: the router only loads
// workspace_views.php, so if the page's own views are not reachable through it
// the route would fail with a fatal error in production. Requiring it here
// would hide exactly that mistake, so the first assertion below checks it.

$pass = 0; $fail = 0;
function ok(bool $condition, string $label): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}
function same($got, $want, string $label): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label (got ".var_export($got,true).', expected '.var_export($want,true).")\n"; }
}
function refused(callable $fn, string $label): ?string {
    global $pass, $fail;
    try { $fn(); } catch (InvalidArgumentException $e) { $pass++; echo "  ok  $label\n"; return $e->getMessage(); }
    catch (Throwable $e) { $fail++; echo "  FAIL $label (wrong type: ".get_class($e).': '.$e->getMessage().")\n"; return null; }
    $fail++; echo "  FAIL $label (accepted)\n"; return null;
}

$schema = file_get_contents(ROOT.'/database/schema.sqlite.sql');
db()->exec($schema);
// The runner builds the database from the base schema and then the migrations,
// exactly as production was built, so the organisation tables are already here.

echo "the page is reachable from the router's own includes\n";
{
    ok(function_exists('pp_project_page'), 'loading the projects views brings the hub page with it');
    ok(function_exists('pp_organize_section') && function_exists('pp_notes_section') && function_exists('pp_tasks_section'),
        'and every section it composes');
}

function account(string $phone, string $plan = 'free'): array {
    q('INSERT INTO users(name,phone) VALUES (?,?)', ['نمونه', $phone]);
    $id = (int)db()->lastInsertId();
    if ($plan !== 'free') q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)", [$id, $plan, gmdate('Y-m-d H:i:s', time()-60), gmdate('Y-m-d H:i:s', time()+86400)]);
    return q('SELECT * FROM users WHERE id=?', [$id])->fetch();
}

$free = account('09995000001', 'free');
$pro = account('09995000002', 'pro');
$other = account('09995000003', 'pro');
$_SESSION['uid'] = (int)$pro['id'];

$freeProject = ws_create((int)$free['id'], 0, 'free-project');
$proProject = ws_create((int)$pro['id'], 0, 'pro-project');
$otherProject = ws_create((int)$other['id'], 0, 'other-project');
$archived = ws_create((int)$pro['id'], 0, 'archived-project');
ws_archive((int)$pro['id'], $archived, (int)q('SELECT revision FROM project_workspaces WHERE project_id=?', [$archived])->fetchColumn());

echo "tables and gates\n";
{
    ok(pp_tables_ready(), 'the organisation tables from migration 013 are present');
    $freeRules = pp_organize_rules($free);
    $proRules = pp_organize_rules($pro);
    ok($freeRules['locked'] === true, 'a free account is locked');
    ok($proRules['locked'] === false, 'a pro account is not locked');
    // The gate is the category rule, not a second copy of the plan check.
    same($freeRules['paid'], project_category_plan_rules($free)['paid'], 'the tag gate reads the category plan rules');
    same($proRules['paid'], entitlement_can_customize_categories($pro), 'and those rules read the entitlement system');
}

echo "\nfree accounts are refused on the server\n";
{
    $freeRules = pp_organize_rules($free);
    refused(fn() => pp_tag_create((int)$free['id'], $freeRules, 'ریاضی'), 'creating a tag is refused for free');
    refused(fn() => project_category_create((int)$free['id'], project_category_plan_rules($free), 'دسته', ''), 'creating a category is refused for free');
    same((int)q('SELECT COUNT(*) FROM project_tags WHERE user_id=?', [(int)$free['id']])->fetchColumn(), 0, 'no tag row was written for the free account');
    same((int)q('SELECT COUNT(*) FROM project_categories WHERE user_id=?', [(int)$free['id']])->fetchColumn(), 0, 'no category row was written for the free account');
    // A free account can still see the feature; only the write is refused.
    $freeNotes = pp_notes((int)$free['id'], $freeProject);
    same($freeNotes, [], 'reading notes is open to free');
}

echo "\ntags — pro only, one account at a time\n";
{
    $rules = pp_organize_rules($pro);
    $tagId = pp_tag_create((int)$pro['id'], $rules, 'تحلیل داده', 'purple');
    ok($tagId > 0, 'a pro account can create a tag');
    same(pp_tag_list((int)$pro['id'])[0]['name'], 'تحلیل داده', 'the tag is listed for its owner only');
    same(pp_tag_list((int)$other['id']), [], 'another account does not see it');
    // The category normaliser folds Arabic letters and spacing, so a look-alike
    // name cannot become a second tag.
    refused(fn() => pp_tag_create((int)$pro['id'], $rules, '  تحليل  داده '), 'a name that normalises to an existing tag is refused');
    refused(fn() => pp_tag_create((int)$pro['id'], $rules, ''), 'an empty tag name is refused');
    refused(fn() => pp_tag_create((int)$pro['id'], $rules, str_repeat('ب', PP_TAG_NAME_CHARS + 1)), 'an over-long tag name is refused');
    refused(fn() => pp_tag_create((int)$pro['id'], $rules, "بد\x07افزاری"), 'a control character is refused');

    pp_tag_set((int)$pro['id'], $rules, $proProject, $tagId, true);
    same(count(pp_project_tags((int)$pro['id'], $proProject)), 1, 'the tag is attached to the project');
    pp_tag_set((int)$pro['id'], $rules, $proProject, $tagId, true);
    same(count(pp_project_tags((int)$pro['id'], $proProject)), 1, 'attaching twice keeps one link');
    refused(fn() => pp_tag_set((int)$pro['id'], $rules, $otherProject, $tagId, true), 'attaching to another account\'s project is refused');
    refused(fn() => pp_tag_set((int)$pro['id'], $rules, $proProject, (int)q('SELECT id FROM project_tags WHERE user_id=?', [(int)$other['id']])->fetchColumn() ?: 999999, true), 'attaching another account\'s tag is refused');
    refused(fn() => pp_tag_set((int)$pro['id'], $rules, $archived, $tagId, true), 'attaching to a recycled project is refused');

    $map = pp_tag_map((int)$pro['id']);
    same($map[$proProject][0]['name'], 'تحلیل داده', 'the card map carries the tag name');
    same(count(pp_tag_list((int)$pro['id'])[0]), 6, 'the tag list reports its own columns only');

    pp_tag_delete((int)$pro['id'], $rules, $tagId);
    same(pp_project_tags((int)$pro['id'], $proProject), [], 'deleting a tag removes its links');
    ok((int)q('SELECT COUNT(*) FROM project_workspaces WHERE project_id=?', [$proProject])->fetchColumn() === 1, 'and leaves the project in place');
}

echo "\nnotes — their own rows, owner-scoped, revision-guarded\n";
{
    $note = pp_note_create((int)$pro['id'], $proProject, 'تصمیم', 'داده‌ها را از CSV می‌خوانیم.');
    ok($note['id'] > 0, 'a note is created');
    same($note['revision'], 1, 'a new note starts at revision 1');
    same(count(pp_notes((int)$pro['id'], $proProject)), 1, 'the note belongs to its project');
    same(pp_notes((int)$other['id'], $proProject), [], 'another account sees no note for that project');
    refused(fn() => pp_note_create((int)$other['id'], $proProject, 'x', 'y'), 'writing a note onto another account\'s project is refused');
    refused(fn() => pp_note_create((int)$pro['id'], $proProject, '', ''), 'an entirely empty note is refused');
    refused(fn() => pp_note_create((int)$pro['id'], $archived, 'x', 'y'), 'a note on a recycled project is refused');
    refused(fn() => pp_note_create((int)$pro['id'], $proProject, str_repeat('ب', PP_NOTE_TITLE_CHARS + 1), 'x'), 'an over-long note title is refused');
    refused(fn() => pp_note_save((int)$other['id'], $note['id'], 1, 'hack', 'hack'), 'another account cannot save the note');

    $saved = pp_note_save((int)$pro['id'], $note['id'], 1, 'تصمیم نهایی', 'داده‌ها را از CSV می‌خوانیم و پاک‌سازی می‌کنیم.');
    same($saved['revision'], 2, 'saving increments the revision');
    same(pp_notes((int)$pro['id'], $proProject)[0]['body'], 'داده‌ها را از CSV می‌خوانیم و پاک‌سازی می‌کنیم.', 'the new body is stored');
    ok(pp_notes((int)$pro['id'], $proProject)[0]['updated_at'] !== '', 'the row keeps its last-edited stamp');
    refused(fn() => pp_note_save((int)$pro['id'], $note['id'], 1, 'x', 'y'), 'a stale revision is refused rather than overwriting');
    $same = pp_note_save((int)$pro['id'], $note['id'], 2, 'تصمیم نهایی', 'داده‌ها را از CSV می‌خوانیم و پاک‌سازی می‌کنیم.');
    same($same['revision'], 2, 'saving identical text does not churn the revision');
    ok(!empty($same['unchanged']), 'and the reply says nothing changed');
    refused(fn() => pp_note_delete((int)$other['id'], $note['id'], 2), 'another account cannot delete the note');
    refused(fn() => pp_note_delete((int)$pro['id'], $note['id'], 1), 'deleting with a stale revision is refused');
    pp_note_delete((int)$pro['id'], $note['id'], 2);
    same(pp_notes((int)$pro['id'], $proProject), [], 'the note is gone after a guarded delete');
}

echo "\nnotes and tasks stay separate models\n";
{
    $note = pp_note_create((int)$pro['id'], $proProject, 'نکته', 'متن');
    pp_task_create((int)$pro['id'], $proProject, ['title' => 'کار']);
    same(count(pp_notes((int)$pro['id'], $proProject)), 1, 'a task does not appear among notes');
    same(count(pp_tasks((int)$pro['id'], $proProject)), 1, 'a note does not appear among tasks');
    same((int)q('SELECT COUNT(*) FROM project_notes WHERE id=?', [$note['id']])->fetchColumn(), 1, 'the note row is untouched by task writes');
    pp_note_delete((int)$pro['id'], $note['id'], 1);
    pp_task_delete((int)$pro['id'], (int)q('SELECT id FROM project_tasks WHERE owner_id=? AND project_id=?', [(int)$pro['id'], $proProject])->fetchColumn(), 1);
}

echo "\ntasks — required fields, status, priority, deadline\n";
{
    $task = pp_task_create((int)$pro['id'], $proProject, ['title' => 'پاک‌سازی داده', 'description' => 'ستون‌های خالی', 'priority' => 'high', 'due_at' => gmdate('Y-m-d', time() + 86400)]);
    same($task['status'], 'open', 'a task starts open');
    same($task['priority'], 'high', 'the priority is stored');
    same((int)$task['revision'], 1, 'a task starts at revision 1');
    $row = q('SELECT * FROM project_tasks WHERE id=?', [$task['id']])->fetch();
    ok($row['created_at'] !== '' && $row['updated_at'] !== '', 'creation and update stamps are recorded');
    same($row['completed_at'], null, 'an open task has no completion time');

    refused(fn() => pp_task_create((int)$pro['id'], $proProject, ['title' => '   ']), 'a blank title is refused');
    refused(fn() => pp_task_create((int)$pro['id'], $proProject, ['title' => str_repeat('ب', PP_TASK_TITLE_CHARS + 1)]), 'an over-long title is refused');
    refused(fn() => pp_task_create((int)$pro['id'], $proProject, ['title' => 'x', 'status' => 'archived']), 'an unknown status is refused');
    refused(fn() => pp_task_create((int)$pro['id'], $proProject, ['title' => 'x', 'priority' => 'urgent']), 'an unknown priority is refused');
    refused(fn() => pp_task_create((int)$pro['id'], $proProject, ['title' => 'x', 'due_at' => '2026-02-30']), 'an impossible date is refused');
    refused(fn() => pp_task_create((int)$pro['id'], $proProject, ['title' => 'x', 'due_at' => 'next week']), 'a non-date deadline is refused');
    refused(fn() => pp_task_create((int)$other['id'], $proProject, ['title' => 'x']), 'creating a task on another account\'s project is refused');
    refused(fn() => pp_task_create((int)$pro['id'], $archived, ['title' => 'x']), 'creating a task on a recycled project is refused');

    $done = pp_task_update((int)$pro['id'], $task['id'], 1, ['title' => 'پاک‌سازی داده', 'description' => '', 'status' => 'done', 'priority' => 'low', 'due_at' => '']);
    same($done['status'], 'done', 'the status can be changed');
    ok($done['completed_at'] !== null, 'marking done records the completion time');
    same((int)$done['revision'], 2, 'updating a task increments the revision');
    $reopened = pp_task_update((int)$pro['id'], $task['id'], 2, ['title' => 'پاک‌سازی داده', 'description' => '', 'status' => 'in_progress', 'priority' => 'normal', 'due_at' => '']);
    same($reopened['completed_at'], null, 'reopening clears the completion time');
    refused(fn() => pp_task_update((int)$pro['id'], $task['id'], 1, ['title' => 'x']), 'a stale revision is refused');
    refused(fn() => pp_task_update((int)$other['id'], $task['id'], 3, ['title' => 'hack']), 'another account cannot update the task');

    // Due state is derived from the date and the status, never stored.
    $yesterday = gmdate('Y-m-d', time() - 86400);
    $overdue = pp_task_create((int)$pro['id'], $proProject, ['title' => 'دیرشده', 'due_at' => $yesterday]);
    same(pp_task_due_state(q('SELECT * FROM project_tasks WHERE id=?', [$overdue['id']])->fetch()), 'overdue', 'a past deadline reads as overdue');
    $today = pp_task_create((int)$pro['id'], $proProject, ['title' => 'امروز', 'due_at' => gmdate('Y-m-d')]);
    same(pp_task_due_state(q('SELECT * FROM project_tasks WHERE id=?', [$today['id']])->fetch()), 'today', 'today reads as due today');
    $later = pp_task_create((int)$pro['id'], $proProject, ['title' => 'بعداً', 'due_at' => gmdate('Y-m-d', time() + 3 * 86400)]);
    same(pp_task_due_state(q('SELECT * FROM project_tasks WHERE id=?', [$later['id']])->fetch()), 'upcoming', 'a future deadline is upcoming');
    $undated = pp_task_create((int)$pro['id'], $proProject, ['title' => 'بی‌مهلت']);
    same(pp_task_due_state(q('SELECT * FROM project_tasks WHERE id=?', [$undated['id']])->fetch()), 'none', 'no deadline reads as none');
    q('UPDATE project_tasks SET status=? WHERE id=?', ['done', (int)$overdue['id']]);
    same(pp_task_due_state(q('SELECT * FROM project_tasks WHERE id=?', [$overdue['id']])->fetch()), 'done', 'a finished task is never overdue');

    $ordering = array_column(pp_tasks((int)$pro['id'], $proProject), 'status');
    same($ordering[count($ordering) - 1], 'done', 'done tasks sort to the end');

    refused(fn() => pp_task_delete((int)$other['id'], $overdue['id'], 1), 'another account cannot delete the task');
    pp_task_delete((int)$pro['id'], (int)$undated['id'], 1);
    same((int)q('SELECT COUNT(*) FROM project_tasks WHERE id=?', [(int)$undated['id']])->fetchColumn(), 0, 'a guarded delete removes the row');
}

echo "\narchived projects keep their rows but refuse writes\n";
{
    $note = pp_note_create((int)$pro['id'], $proProject, 'موقت', 'متن');
    ws_archive((int)$pro['id'], $proProject, (int)q('SELECT revision FROM project_workspaces WHERE project_id=?', [$proProject])->fetchColumn());
    refused(fn() => pp_note_save((int)$pro['id'], $note['id'], 1, 'x', 'y'), 'editing a note under a recycled project is refused');
    same(count(pp_notes((int)$pro['id'], $proProject)), 1, 'the note itself is preserved');
    ws_restore((int)$pro['id'], $proProject, (int)q('SELECT revision FROM project_workspaces WHERE project_id=?', [$proProject])->fetchColumn());
    pp_note_delete((int)$pro['id'], $note['id'], 1);
}

echo "\nrendering — the hub page for a pro account\n";
{
    $proRow = pp_project_row((int)$pro['id'], $proProject);
    ok($proRow !== null, 'the project resolves for its owner');
    same(pp_project_row((int)$other['id'], $proProject), null, 'and not for another account');
    $tagId = pp_tag_create((int)$pro['id'], pp_organize_rules($pro), 'مهم', 'gold');
    pp_tag_set((int)$pro['id'], pp_organize_rules($pro), $proProject, $tagId, true);
    pp_note_create((int)$pro['id'], $proProject, 'یادداشت اول', 'متن یادداشت');
    pp_task_create((int)$pro['id'], $proProject, ['title' => 'کار اول', 'priority' => 'high', 'due_at' => gmdate('Y-m-d', time() - 86400)]);

    ob_start(); pp_project_page($pro, pp_project_row((int)$pro['id'], $proProject)); $html = ob_get_clean();
    ok(!preg_match('/(Warning|Notice|Fatal error|Deprecated|Undefined)/', $html), 'the hub renders without a PHP notice');
    ok(str_contains($html, 'data-pp-hub'), 'the page carries its own hook');
    ok(str_contains($html, 'productivity.js'), 'it loads the productivity script');
    ok(!str_contains($html, 'workspace.js'), 'it does not load the editor script');
    ok(str_contains($html, 'data-pp-notes'), 'the notes section is rendered');
    ok(str_contains($html, 'data-pp-notes-list'), 'with a live list');
    ok(str_contains($html, 'data-pp-note-message'), 'and one status region for save feedback');
    ok(str_contains($html, 'data-pp-save-state'), 'each note carries its own save state');
    ok(str_contains($html, 'data-pp-tasks'), 'the tasks section is rendered');
    ok(str_contains($html, 'data-pp-task-search'), 'tasks can be searched');
    ok(str_contains($html, 'data-pp-task-filter="status"'), 'tasks can be filtered by status');
    ok(str_contains($html, 'data-pp-task-filter="priority"'), 'tasks can be filtered by priority');
    ok(str_contains($html, 'is-overdue'), 'an overdue task is marked in the markup');
    ok(str_contains($html, 'pp-task__due--overdue'), 'with its own due state');
    ok(str_contains($html, 'data-confirm='), 'deleting asks for confirmation');
    ok(str_contains($html, 'action="'.url('workspace/notes').'"'), 'notes post to their own endpoint');
    ok(str_contains($html, 'action="'.url('workspace/tasks').'"'), 'tasks post to their own endpoint');
    ok(str_contains($html, 'name="csrf"'), 'every form carries a CSRF token');
    ok(substr_count($html, 'name="csrf"') >= 5, 'including each destructive form');
    ok(str_contains($html, 'name="revision"'), 'updates carry the revision they started from');
    ok(str_contains($html, 'pp-tag--gold'), 'a tag colour is rendered as a class');
    ok(!str_contains($html, 'pp-lock'), 'a pro account sees no lock panel');
    ok(str_contains($html, 'dashboard/workspace/'.$proProject), 'the hub links back into the editor');
    ok(str_contains($html, 'aria-live="polite"'), 'status regions are announced, not just drawn');
    ok(str_contains($html, 'pp-task'), 'the task component is used');
    $css = file_get_contents(ROOT.'/public/assets/panel.css');
    foreach (['.pp-hub', '.pp-note', '.pp-task', '.pp-tag', '.pp-lock', '.pn-categories__lock,', '.pp-save-state'] as $selector) {
        ok(str_contains($css, $selector), 'the stylesheet styles '.trim($selector, ' ,'));
    }
    ok(str_contains($css, 'prefers-reduced-motion'), 'the new components respect reduced motion');
}

echo "\nrendering — the same page for a free account\n";
{
    $freeRow = pp_project_row((int)$free['id'], $freeProject);
    ob_start(); pp_project_page($free, $freeRow); $html = ob_get_clean();
    ok(!preg_match('/(Warning|Notice|Fatal error|Deprecated|Undefined)/', $html), 'the free page renders without a PHP notice');
    ok(str_contains($html, 'pp-lock'), 'the organisation block is shown in its locked state');
    ok(str_contains($html, 'pp-lock__mark'), 'with a lock indicator');
    ok(str_contains($html, 'data-pp-upgrade'), 'and an upgrade call to action');
    ok(str_contains($html, 'courses#plans'), 'which points at the real plan page');
    ok(str_contains($html, 'ویژهٔ پلن پرو'), 'and says which plan unlocks it');
    ok(str_contains($html, 'data-pp-notes'), 'notes are still rendered for free');
    ok(str_contains($html, 'data-pp-tasks'), 'tasks are still rendered for free');
    ok(!str_contains($html, 'action="'.url('workspace/tags').'"'), 'no tag form is rendered for free');
    ok(!str_contains($html, url('workspace/category/assign')), 'and no category assignment form');
}

echo "\nrendering — the projects page states the gate and the tags\n";
{
    $_SESSION['uid'] = (int)$pro['id'];
    ob_start(); ws_index($pro); $proHtml = ob_get_clean();
    ok(str_contains($proHtml, 'pn-project__organize'), 'each card links to its organisation page');
    ok(str_contains($proHtml, 'pn-project__tags'), 'the card shows its tags');
    ok(str_contains($proHtml, 'pn-projects__scope--tags'), 'the tag filter is rendered');
    ok(str_contains($proHtml, '?tag='.(int)$tagId), 'the tag filter links to the real tag');
    ok(!str_contains($proHtml, 'pn-categories__lock'), 'a pro account is not locked out of categories');

    ob_start(); ws_index($free); $freeHtml = ob_get_clean();
    ok(str_contains($freeHtml, 'pn-categories__lock'), 'a free account sees the lock panel');
    ok(str_contains($freeHtml, 'data-pn-upgrade'), 'with its upgrade action');
    ok(str_contains($freeHtml, 'pn-lock__mark'), 'and the lock mark');
    ok(!str_contains($freeHtml, 'action="'.url('workspace/category/create').'"'), 'no category form is offered to free');
    ok(!str_contains($freeHtml, 'pn-link-button'), 'no edit or delete affordance is offered to free');

    // The filtered empty state names the tag rather than the generic message.
    $_GET['tag'] = (string)$tagId;
    ob_start(); ws_index($other); $otherHtml = ob_get_clean();
    unset($_GET['tag']);
    // A tag id that belongs to someone else is not a filter the account can be
    // inside, so it is ignored instead of emptying or leaking the list.
    ok(str_contains($otherHtml, 'data-project-grid'), 'another account keeps its own list when handed a foreign tag id');
    ok(!str_contains($otherHtml, 'مهم'), 'and the foreign tag is never rendered');
    ok(!str_contains($otherHtml, 'pn-project__tags'), 'and no tag chips of its own');
}

echo "\noutput — labels and states\n";
{
    $task = q('SELECT * FROM project_tasks WHERE owner_id=? AND project_id=? ORDER BY id LIMIT 1', [(int)$pro['id'], $proProject])->fetch();
    $task['status'] = 'open';
    $task['due_at'] = gmdate('Y-m-d', time() - 86400);
    $label = pp_task_due_label($task);
    ok(str_starts_with($label, 'مهلت گذشته:'), 'an overdue deadline is worded as overdue');
    ok(preg_match('/^مهلت گذشته: [۰-۹]{4}\/[۰-۹]{2}\/[۰-۹]{2}$/u', $label) === 1, 'and carries a Jalali date, not a Gregorian one');
    $task['status'] = 'done';
    ok(str_starts_with(pp_task_due_label($task), 'انجام‌شده'), 'a finished task says so instead of overdue');
    $task['due_at'] = null;
    same(pp_task_due_label($task), '', 'a task with no deadline has no label');
}

echo "\n----------------------------------------\n";
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
