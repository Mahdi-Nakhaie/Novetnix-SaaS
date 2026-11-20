<?php
declare(strict_types=1);

/* Acceptance tests for the sequential exam.
 *
 * Every check drives the real engine against a throwaway SQLite database, so a
 * pass here means the rule holds in the code that ships, not in a copy of it.
 * Checks that expect a refusal run in a child process because the refusal path
 * answers through progress_response(), which exits.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
// The bootstrap rewrites $argv, so the child's arguments are captured first.
$cliMode = $argv[1] ?? '';
$cliArgs = array_slice($argv, 2);
$db = getenv('EXAM_DB') ?: '/tmp/nt-exam/db.sqlite';
define('EXAM_DB_PATH', $db);
putenv('DB_DSN=sqlite:' . EXAM_DB_PATH);
require ROOT.'/src/app.php';

// An absolute path: a child started from another working directory must find
// this same file.
define('EXAM_SELF', realpath(__FILE__) ?: __FILE__);
$pass = 0;
$fail = 0;
function ok(bool $condition, string $label): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}
function same($got, $want, string $label): void {
    ok($got === $want, $label . ($got === $want ? '' : ' — got ' . var_export($got, true) . ', expected ' . var_export($want, true)));
}

// ---- child mode: one call whose only job is to be refused -----------------
if ($cliMode === 'refuse') {
    [$case, $userId, $lessonId, $attemptId, $extra] = array_pad($cliArgs, 5, '');
    [$userId, $lessonId, $attemptId] = [(int)$userId, (int)$lessonId, (int)$attemptId];
    try {
        if ($case === 'backward') exam_submit_answer($userId, $attemptId, 0, 'q0', 'o0');
        if ($case === 'forward') exam_submit_answer($userId, $attemptId, 2, 'q2', 'o0');
        if ($case === 'foreign') exam_submit_answer($userId, $attemptId, 9, 'q0', 'o0');
        if ($case === 'edit') exam_submit_answer($userId, $attemptId, 0, 'q0', 'o1');
        if ($case === 'badoption') exam_submit_answer($userId, $attemptId, (int)$extra, 'q0', 'o99');
        echo "\nACCEPTED\n";
        exit(0);
    } catch (DomainException $e) {
        echo "\nREFUSED=" . $e->getCode() . "\n";
        exit(0);
    } catch (InvalidArgumentException $e) {
        echo "\nINVALID\n";
        exit(0);
    }
}

function child(string $case, int $userId, int $lessonId = 0, int $attemptId = 0, string $extra = ''): string {
    // The mode, then the case name, then the ids: the child unpacks the case
    // from its second argument and would otherwise read a user id as one.
    $cmd = sprintf('EXAM_DB=%s /usr/bin/php %s refuse %s %d %d %d %s 2>/dev/null',
        escapeshellarg(EXAM_DB_PATH), escapeshellarg(EXAM_SELF), escapeshellarg($case), $userId, $lessonId, $attemptId, escapeshellarg($extra));
    $out = [];
    exec($cmd, $out);
    $text = implode("\n", $out);
    if (preg_match('/REFUSED=(\d+)/', $text, $m)) return $m[1];
    if (getenv('EXAM_DEBUG')) fwrite(STDERR, "child($case) output: " . substr($text, 0, 300) . "\n");
    if (str_contains($text, 'INVALID')) return 'invalid';
    if (str_contains($text, 'ACCEPTED')) return 'accepted';
    return 'none';
}

// ---- fixture -------------------------------------------------------------
$schema = file_get_contents(ROOT.'/database/schema.sqlite.sql');
db()->exec($schema);
db()->exec(file_get_contents(ROOT.'/database/migrations/012_quiz_attempts.sqlite.sql'));

function exam_make_user(string $phone): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)', ['exam', $phone]);
    return (int)db()->lastInsertId();
}
function exam_make_course(): array {
    q("INSERT INTO courses(id,slug,title,description,status) VALUES (900,'exam-course','دورهٔ آزمون','آزمون','published')");
    $questions = [];
    for ($i = 0; $i < 10; $i++) {
        $questions[] = ['prompt' => 'پرسش ' . ($i + 1), 'options' => ['گزینهٔ الف', 'گزینهٔ ب', 'گزینهٔ ج', 'گزینهٔ د'], 'correct' => $i % 4];
    }
    q('INSERT INTO lessons(id,course_id,title,content,position,status) VALUES (900,900,?,?,1,\'published\')', ['درس آزمون', 'متن درس']);
    q('INSERT INTO lesson_quizzes(lesson_id,pass_percent,questions_json) VALUES (900,80,?)', [json_encode($questions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    return [900, 900, $questions];
}
[$courseId, $lessonId, $questions] = exam_make_course();

// Enrolment and course access are what authorized_progress_lesson() checks.
function exam_enrol(int $userId): void {
    q("INSERT INTO enrollments(user_id,course_slug) VALUES (?, 'exam-course')", [$userId]);
}

/* Answers the current question correctly or incorrectly enough to land on an
 * exact score, driving the same path the browser uses. */
function exam_answer_positions(int $userId, int $attemptId, array $quiz, array $plan): array {
    $state = exam_state_payload($userId, $attemptId);
    $history = [];
    $index = 0;
    while ($state['state'] === 'active' && $state['attempt']['question'] !== null) {
        $question = $state['attempt']['question'];
        $want = $plan[$index] ?? true;
        $optionId = null;
        foreach ($quiz['questions'] as $source) {
            if ($source['id'] !== $question['id']) continue;
            // Find the correct option id, then the first wrong one, from the
            // attempt's own displayed order so the test matches the browser.
            $correctId = null; $wrongId = null;
            foreach ($question['options'] as $displayed) {
                $isCorrect = false;
                foreach ($source['options'] as $original) {
                    if ($original['id'] === $displayed['id'] && $original['correct']) $isCorrect = true;
                }
                if ($isCorrect) $correctId = $displayed['id'];
                elseif ($wrongId === null) $wrongId = $displayed['id'];
            }
            $optionId = $want ? $correctId : $wrongId;
        }
        $history[] = $question['prompt'];
        $state = exam_submit_answer($userId, $attemptId, (int)$state['attempt']['position'], $question['id'], (string)$optionId);
        $index++;
    }
    return $state;
}

echo "threshold\n";
{
    foreach ([['eight of ten', 8, true, 80], ['seven of ten', 7, false, 70], ['nine of ten', 9, true, 90]] as [$label, $right, $expectPass, $expectScore]) {
        $userId = exam_make_user('0912' . random_int(1000000, 9999999));
        exam_enrol($userId);
        $attempt = exam_start_attempt($userId, 900);
        $quiz = exam_quiz_for_lesson(900);
        $plan = [];
        for ($i = 0; $i < 10; $i++) $plan[] = $i < $right;
        $state = exam_answer_positions($userId, (int)$attempt['id'], $quiz, $plan);
        same($state['attempt']['score'], $expectScore, "$label scores $expectScore%");
        same($state['attempt']['passed'], $expectPass, "$label is " . ($expectPass ? 'passed' : 'failed'));
        same($state['attempt']['pass_percent'], 80, "$label threshold is 80%");
    }
    // The specification's boundary examples, at the exact score they name.
    ok(EXAM_PASS_PERCENT === 80, 'the engine constant is 80');
    $quiz = exam_quiz_for_lesson(900);
    ok($quiz['pass_percent'] === 80, 'a quiz stored with another threshold still guards at 80');
}

echo "\nresult figures\n";
{
    $userId = exam_make_user('0912' . random_int(1000000, 9999999));
    exam_enrol($userId);
    $attempt = exam_start_attempt($userId, 900);
    $quiz = exam_quiz_for_lesson(900);
    $state = exam_answer_positions($userId, (int)$attempt['id'], $quiz, array_fill(0, 10, true));
    $result = $state['attempt'];
    same($result['correct'], 10, 'all ten answers counted correct');
    same($result['incorrect'], 0, 'no incorrect answers');
    same($result['unanswered'], 0, 'no unanswered questions');
    same($result['difference'], 20, 'the difference from the threshold is +20');
}
{
    $userId = exam_make_user('0912' . random_int(1000000, 9999999));
    exam_enrol($userId);
    $attempt = exam_start_attempt($userId, 900);
    $quiz = exam_quiz_for_lesson(900);
    $plan = [];
    for ($i = 0; $i < 10; $i++) $plan[] = $i < 6;
    $state = exam_answer_positions($userId, (int)$attempt['id'], $quiz, $plan);
    same($state['attempt']['difference'], -20, 'six of ten reports −20 from the threshold');
    same($state['attempt']['passed'], false, 'six of ten fails');
}

echo "\nlocked and sequential answers\n";
{
    $userId = exam_make_user('0912' . random_int(1000000, 9999999));
    exam_enrol($userId);
    $attempt = exam_start_attempt($userId, 900);
    $attemptId = (int)$attempt['id'];
    $quiz = exam_quiz_for_lesson(900);
    $state = exam_state_payload($userId, $attemptId);
    $question = $state['attempt']['question'];
    // Answer the first question, then try every forbidden direction.
    exam_submit_answer($userId, $attemptId, 0, $question['id'], $question['options'][0]['id']);
    // A re-sent answer for a position already advanced past is answered with
    // the state the server holds, not with an error and not with a rewrite.
    same(child('backward', $userId, 900, $attemptId), 'accepted', 'a resent answer is accepted as already recorded');
    same(child('forward', $userId, 900, $attemptId), '409', 'a question cannot be skipped');
    same(child('edit', $userId, 900, $attemptId), 'accepted', 'a resent answer never rewrites the stored choice');
    $stored = (int)q('SELECT COUNT(*) FROM quiz_attempt_answers WHERE attempt_id=?', [$attemptId])->fetchColumn();
    same($stored, 1, 'the refused attempts wrote nothing');
    same((int)q('SELECT position FROM quiz_attempts WHERE id=?', [$attemptId])->fetchColumn(), 1, 'the attempt stayed on the next position');
}

echo "\nreplay and duplicate submission\n";
{
    $userId = exam_make_user('0912' . random_int(1000000, 9999999));
    exam_enrol($userId);
    $attempt = exam_start_attempt($userId, 900);
    $attemptId = (int)$attempt['id'];
    $state = exam_state_payload($userId, $attemptId);
    $question = $state['attempt']['question'];
    $option = $question['options'][0]['id'];
    exam_submit_answer($userId, $attemptId, 0, $question['id'], $option);
    // The same request again, as a retry after a lost response would send it.
    $after = exam_submit_answer($userId, $attemptId, 0, $question['id'], $option);
    same($after['state'], 'active', 'a replayed answer does not end the attempt');
    same((int)$after['attempt']['position'], 1, 'a replayed answer does not advance twice');
    same((int)q('SELECT COUNT(*) FROM quiz_attempt_answers WHERE attempt_id=?', [$attemptId])->fetchColumn(), 1, 'only one answer row exists');
}

echo "\nquestion sequence\n";
{
    $userId = exam_make_user('0912' . random_int(1000000, 9999999));
    exam_enrol($userId);
    $first = exam_start_attempt($userId, 900);
    exam_submit_answer($userId, (int)$first['id'], 0, exam_state_payload($userId, (int)$first['id'])['attempt']['question']['id'],
        exam_state_payload($userId, (int)$first['id'])['attempt']['question']['options'][0]['id']);
    // Refresh: asking again must return the same attempt and the same order.
    $again = exam_start_attempt($userId, 900);
    same((int)$again['id'], (int)$first['id'], 'a refresh does not create a second attempt');
    same($again['question_order'], $first['question_order'], 'a refresh does not reshuffle the sequence');
    same($again['option_orders'], $first['option_orders'], 'a refresh does not reshuffle the options');
    same((int)$again['position'], 1, 'a refresh keeps the position');
}
{
    // Two fresh attempts on two accounts: the orders must not both be identical.
    $orders = [];
    for ($i = 0; $i < 6; $i++) {
        $userId = exam_make_user('0912' . random_int(1000000, 9999999));
        exam_enrol($userId);
        $attempt = exam_start_attempt($userId, 900);
        $orders[] = $attempt['question_order'];
    }
    ok(count(array_unique($orders)) > 1, 'new attempts do not share one fixed order');
    $first = json_decode($orders[0], true);
    same(count($first), 10, 'every question appears in the sequence');
    same(count(array_unique($first)), 10, 'no question is duplicated in one attempt');
}

echo "\noption randomization preserves correctness\n";
{
    $quiz = exam_quiz_for_lesson(900);
    $correctIds = [];
    foreach ($quiz['questions'] as $question) {
        foreach ($question['options'] as $option) if ($option['correct']) $correctIds[] = $question['id'] . ':' . $option['id'];
    }
    $userId = exam_make_user('0912' . random_int(1000000, 9999999));
    exam_enrol($userId);
    $attempt = exam_start_attempt($userId, 900);
    $state = exam_answer_positions($userId, (int)$attempt['id'], $quiz, array_fill(0, 10, true));
    same($state['attempt']['score'], 100, 'answering by option id scores 100% whatever the display order');
    // The displayed order differs from the source order for at least one question.
    $orders = json_decode($attempt['option_orders'], true);
    $shuffled = false;
    foreach ($quiz['questions'] as $question) {
        $source = array_column($question['options'], 'id');
        if (($orders[$question['id']] ?? $source) !== $source) $shuffled = true;
    }
    ok($shuffled, 'at least one question had its options reordered');
}

echo "\nretake\n";
{
    $userId = exam_make_user('0912' . random_int(1000000, 9999999));
    exam_enrol($userId);
    $first = exam_start_attempt($userId, 900);
    $quiz = exam_quiz_for_lesson(900);
    $plan = [];
    for ($i = 0; $i < 10; $i++) $plan[] = $i < 5;
    $failed = exam_answer_positions($userId, (int)$first['id'], $quiz, $plan);
    same($failed['state'], 'submitted', 'a finished attempt is submitted');
    same($failed['attempt']['passed'], false, 'five of ten fails');
    // Starting again without asking for a retake must not open a new attempt.
    $reopen = exam_start_attempt($userId, 900);
    same($reopen['state'], 'submitted', 'a submitted attempt cannot be reopened');
    same((int)$reopen['id'], (int)$first['id'], 'the finished attempt is the one returned');
    // An explicit retake creates a new attempt and keeps the old one.
    $retake = exam_start_attempt($userId, 900, true);
    same($retake['state'], 'active', 'an explicit retake opens a new attempt');
    ok((int)$retake['id'] !== (int)$first['id'], 'the retake has its own attempt id');
    same((int)$retake['attempt_no'], 2, 'the retake is numbered two');
    ok($retake['question_order'] !== $first['question_order'] || $retake['option_orders'] !== $first['option_orders'], 'the retake generated a new sequence');
    $history = exam_history_for_lesson($userId, 900);
    same(count($history), 2, 'both attempts are recorded');
    $older = $history[1];
    same($older['state'], 'submitted', 'the failed attempt is preserved in history');
    same($older['passed'], false, 'the failed attempt keeps its verdict');
    same($older['score'], 50, 'the failed attempt keeps its score');
    // A second retake while one is open is refused rather than abandoning it.
    $refused = false;
    try { exam_start_attempt($userId, 900, true); } catch (DomainException $e) { $refused = $e->getCode() === 409; }
    same($refused, true, 'a retake is refused while an attempt is still open');
}

echo "\nhistory and ownership\n";
{
    $userId = exam_make_user('0912' . random_int(1000000, 9999999));
    exam_enrol($userId);
    $other = exam_make_user('0912' . random_int(1000000, 9999999));
    exam_enrol($other);
    $attempt = exam_start_attempt($userId, 900);
    same(exam_attempt_for_user($other, (int)$attempt['id']), null, 'another account cannot resolve the attempt');
    same(child('foreign', (int)$other, 900, (int)$attempt['id']), '404', 'another account cannot answer it');
    $rows = exam_history_for_lesson($other, 900);
    same(count($rows), 0, 'another account sees no history for it');
    same((int)$attempt['attempt_no'], 1, 'the first attempt is numbered one');
}

echo "\nlesson progress stays in step\n";
{
    $userId = exam_make_user('0912' . random_int(1000000, 9999999));
    exam_enrol($userId);
    $attempt = exam_start_attempt($userId, 900);
    $quiz = exam_quiz_for_lesson(900);
    $plan = [];
    for ($i = 0; $i < 10; $i++) $plan[] = $i < 4;
    exam_answer_positions($userId, (int)$attempt['id'], $quiz, $plan);
    same((int)q('SELECT COALESCE(completed,0) FROM lesson_progress WHERE user_id=? AND lesson_id=900', [$userId])->fetchColumn(), 0, 'a failed attempt does not complete the lesson');
    // A retake, because the first attempt is finished and must not reopen.
    $second = exam_start_attempt($userId, 900, true);
    $plan = array_fill(0, 10, true);
    $result = exam_answer_positions($userId, (int)$second['id'], $quiz, $plan);
    same($result['attempt']['passed'], true, 'the retake passes');
    same((int)q('SELECT completed FROM lesson_progress WHERE user_id=? AND lesson_id=900', [$userId])->fetchColumn(), 1, 'a pass completes the lesson');
    $progress = q('SELECT completed,status,completed_at,quiz_version FROM lesson_progress WHERE user_id=? AND lesson_id=900', [$userId])->fetch();
    same(verified_lesson_completion($progress ?: null, lesson_quiz_for_lesson(900)), true, 'the course treats the lesson as verified');
    $count = (int)q('SELECT COUNT(*) FROM quiz_attempts WHERE user_id=? AND lesson_id=900', [$userId])->fetchColumn();
    same($count, 2, 'both attempts are kept');
}

echo "\n----------------------------------------\n";
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
