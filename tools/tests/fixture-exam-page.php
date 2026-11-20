<?php
/* Renders the lesson page markup for a real enrolled account, so the exam
   section can be checked against what the server actually emits. Runs against
   a throwaway copy of the schema plus a seeded course and quiz. */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$db = getenv('FIXTURE_DB') ?: '';
if ($db === '') { fwrite(STDERR, "FIXTURE_DB is required\n"); exit(2); }
putenv('DB_DSN=sqlite:' . $db);
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';
require ROOT.'/src/workspace_views.php';

$schema = file_get_contents(ROOT.'/database/schema.sqlite.sql');
db()->exec($schema);
db()->exec(file_get_contents(ROOT.'/database/migrations/012_quiz_attempts.sqlite.sql'));

$phone = '09998880001';
q('INSERT INTO users(name,phone) VALUES (?,?)', ['نمونه', $phone]);
$uid = (int)db()->lastInsertId();
q("INSERT INTO courses(id,slug,title,description,status) VALUES (700,'fixture-course','دورهٔ نمونه','توضیح دوره','published')");
q("INSERT INTO lessons(id,course_id,title,content,position,status) VALUES (700,700,'جلسهٔ نمونه','متن جلسه',1,'published')");
$questions = [];
for ($i = 0; $i < 5; $i++) {
    $questions[] = ['prompt' => 'پرسش نمونهٔ ' . ($i + 1), 'options' => ['گزینهٔ ۱', 'گزینهٔ ۲', 'گزینهٔ ۳'], 'correct' => 1];
}
q('INSERT INTO lesson_quizzes(lesson_id,pass_percent,questions_json) VALUES (700,70,?)', [json_encode($questions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
q("INSERT INTO enrollments(user_id,course_slug) VALUES (?,'fixture-course')", [$uid]);
// Course access is a purchase or a plan tier; the fixture uses the same
// purchase row a real learner would have.
q("INSERT INTO course_purchases(user_id,course_slug) VALUES (?,'fixture-course')", [$uid]);
$_SESSION['uid'] = $uid;

// MODE=fresh renders the untouched state; passed/failed submit a real attempt
// through the engine so the result markup is the one the server will emit.
$mode = getenv('MODE') ?: 'fresh';
if ($mode === 'passed' || $mode === 'failed') {
    $attempt = exam_start_attempt($uid, 700);
    $quiz = exam_quiz_for_lesson(700);
    $correct = 0;
    while (true) {
        $state = exam_state_payload($uid, (int)$attempt['id']);
        if ($state['state'] === 'submitted') break;
        $question = $state['attempt']['question'];
        $want = $mode === 'passed' ? true : ($correct < 2);
        $optionId = null;
        foreach ($quiz['questions'] as $source) {
            if ($source['id'] !== $question['id']) continue;
            foreach ($question['options'] as $displayed) {
                $isCorrect = false;
                foreach ($source['options'] as $original) if ($original['id'] === $displayed['id'] && $original['correct']) $isCorrect = true;
                if ($isCorrect === $want && $optionId === null) $optionId = $displayed['id'];
            }
        }
        $state = exam_submit_answer($uid, (int)$attempt['id'], (int)$state['attempt']['position'], $question['id'], (string)$optionId);
        if ($want) $correct++;
    }
}

$course = course_workspace($uid, 'fixture-course', 700);
if (!$course) { fwrite(STDERR, "course fixture failed\n"); exit(3); }
ob_start();
page_course_workspace($course, '700');
echo ob_get_clean();
