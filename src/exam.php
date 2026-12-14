<?php
declare(strict_types=1);

/* Sequential examination engine.
 *
 * One attempt owns one question sequence, one option sequence per question,
 * and one locked answer per position. Every rule in the exam specification is
 * enforced here rather than in the view: the browser can only ask for the
 * current question and can only send an answer for the position it is on.
 *
 * Threshold: an attempt passes at 80% or above. The value is stored on the
 * attempt when it starts, so a later change to the quiz configuration cannot
 * rewrite the verdict of an attempt already taken.
 */

const EXAM_PASS_PERCENT = 80;

// The quiz as configured, with every question carrying a stable identity. The
// admin payload keeps its existing shape (prompt/options/correct); identity is
// derived from position within that payload, which is stable because the quiz
// is versioned by a hash of the whole structure.
function exam_quiz_for_lesson(int $lessonId): ?array {
    $quiz=lesson_quiz_for_lesson($lessonId);
    if ($quiz===null) return null;
    $questions=[];
    foreach ($quiz['questions'] as $index=>$question) {
        if (count($question['options'])<2) return null;
        $options=[];
        foreach ($question['options'] as $optionIndex=>$text) {
            $options[]=['id'=>'o'.$optionIndex,'text'=>$text,'correct'=>$optionIndex===$question['correct']];
        }
        $questions[]=['id'=>'q'.$index,'prompt'=>$question['prompt'],'options'=>$options];
    }
    // The threshold is mandatory, not a quiz setting: an exam stored with a
    // different value still guards at 80%, which is what the specification
    // requires and what the result page states.
    return [
        'pass_percent'=>EXAM_PASS_PERCENT,
        'version'=>hash('sha256',json_encode($questions,JSON_THROW_ON_ERROR)),
        'questions'=>$questions,
    ];
}

function exam_answer_is_valid(array $quiz,string $questionId,string $optionId): bool {
    foreach ($quiz['questions'] as $question) {
        if ($question['id']!==$questionId) continue;
        foreach ($question['options'] as $option) if ($option['id']===$optionId) return true;
    }
    return false;
}

function exam_option_is_correct(array $quiz,string $questionId,string $optionId): bool {
    foreach ($quiz['questions'] as $question) {
        if ($question['id']!==$questionId) continue;
        foreach ($question['options'] as $option) if ($option['id']===$optionId) return (bool)$option['correct'];
    }
    return false;
}

/* A fresh sequence for a new attempt.
 *
 * The whole eligible pool is used — the specification allows either using all
 * questions or drawing from a larger bank, and every lesson quiz is currently
 * written as the complete set — but the order is shuffled, and so is each
 * question's options. `random_int` is used rather than `shuffle()` so the
 * sequence is not tied to a predictable PRNG state. */
function exam_new_sequence(array $quiz): array {
    $order=[];
    foreach ($quiz['questions'] as $question) $order[]=$question['id'];
    for ($i=count($order)-1;$i>0;$i--) {
        $j=random_int(0,$i);
        [$order[$i],$order[$j]]=[$order[$j],$order[$i]];
    }
    $optionOrders=[];
    foreach ($quiz['questions'] as $question) {
        $ids=[];
        foreach ($question['options'] as $option) $ids[]=$option['id'];
        for ($i=count($ids)-1;$i>0;$i--) {
            $j=random_int(0,$i);
            [$ids[$i],$ids[$j]]=[$ids[$j],$ids[$i]];
        }
        $optionOrders[$question['id']]=$ids;
    }
    return ['order'=>$order,'options'=>$optionOrders];
}

// The question shown at a position, in the attempt's own option order, with no
// correct answer anywhere in the payload.
function exam_question_at(array $quiz,array $attempt,int $position): ?array {
    $order=json_decode((string)$attempt['question_order'],true);
    $optionOrders=json_decode((string)$attempt['option_orders'],true);
    if (!is_array($order) || !is_array($optionOrders) || !isset($order[$position])) return null;
    $questionId=$order[$position];
    $byId=[];
    foreach ($quiz['questions'] as $question) $byId[$question['id']]=$question;
    if (!isset($byId[$questionId])) return null;
    $question=$byId[$questionId];
    $byOption=[];
    foreach ($question['options'] as $option) $byOption[$option['id']]=$option;
    $options=[];
    foreach (($optionOrders[$questionId] ?? []) as $optionId) {
        if (!isset($byOption[$optionId])) continue;
        $options[]=['id'=>$optionId,'text'=>$byOption[$optionId]['text']];
    }
    return ['id'=>$questionId,'prompt'=>$question['prompt'],'options'=>$options,'number'=>$position+1,'total'=>count($order)];
}

function exam_open_attempt(int $userId,int $lessonId): ?array {
    $row=q("SELECT * FROM quiz_attempts WHERE user_id=? AND lesson_id=? AND state='active' ORDER BY id DESC LIMIT 1",[$userId,$lessonId])->fetch();
    return $row ?: null;
}

function exam_attempt_for_user(int $userId,int $attemptId): ?array {
    // Ownership is part of the lookup, so an attempt id learned from elsewhere
    // resolves to nothing rather than to someone else's exam.
    $row=q('SELECT * FROM quiz_attempts WHERE id=? AND user_id=?',[$attemptId,$userId])->fetch();
    return $row ?: null;
}

/* Starts an attempt, or returns the one already in progress.
 *
 * Refusing to mint a second attempt while one is open is what makes the
 * sequence stable across refreshes: the page reloads, asks for the active
 * attempt, and gets the same shuffled order rather than a new one. */
function exam_start_attempt(int $userId,int $lessonId,bool $retake=false): array {
    $quiz=exam_quiz_for_lesson($lessonId);
    if ($quiz===null) throw new InvalidArgumentException('آزمون معتبری برای این درس منتشر نشده است.');
    $existing=exam_open_attempt($userId,$lessonId);
    if ($existing!==null) {
        // A retake is refused while one is unfinished; the caller finishes it
        // first. Without this, a retake click would silently abandon answers.
        if ($retake) throw new DomainException('یک آزمون در جریان دارید؛ ابتدا آن را کامل کنید.',409);
        return $existing;
    }
    if (!$retake) {
        // A finished attempt is returned as it is. Opening a second one here
        // would make a refresh start a new exam and would let the page skip the
        // explicit «شرکت مجدد در آزمون» step the specification requires.
        $latest=q('SELECT * FROM quiz_attempts WHERE user_id=? AND lesson_id=? ORDER BY attempt_no DESC LIMIT 1',[$userId,$lessonId])->fetch();
        if ($latest) return $latest;
    }
    $pdo=db();
    $ownsTransaction=!$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('SELECT id FROM users WHERE id=? FOR UPDATE',[$userId]);
        // A second request that raced the first finds the row it created and
        // adopts it instead of starting an attempt the user cannot see.
        $existing=exam_open_attempt($userId,$lessonId);
        if ($existing!==null) { if ($ownsTransaction) $pdo->commit(); return $existing; }
        $next=(int)q('SELECT COALESCE(MAX(attempt_no),0)+1 FROM quiz_attempts WHERE user_id=? AND lesson_id=?',[$userId,$lessonId])->fetchColumn();
        $sequence=exam_new_sequence($quiz);
        q('INSERT INTO quiz_attempts(user_id,lesson_id,quiz_version,attempt_no,question_order,option_orders,pass_percent,question_count,state,position,started_at) VALUES (?,?,?,?,?,?,?,?,\'active\',0,?)',[
            $userId,$lessonId,$quiz['version'],$next,
            json_encode($sequence['order'],JSON_THROW_ON_ERROR),
            json_encode($sequence['options'],JSON_THROW_ON_ERROR),
            $quiz['pass_percent'],count($quiz['questions']),gmdate('Y-m-d H:i:s'),
        ]);
        $attempt=exam_attempt_for_user($userId,(int)$pdo->lastInsertId());
        if ($ownsTransaction) $pdo->commit();
        return $attempt;
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/* Records one answer and moves the attempt forward by exactly one position.
 *
 * The write is guarded on the attempt's current position, so a replayed
 * submission — the same answer sent twice because the first response was lost —
 * finds the position already advanced and is answered with the state the server
 * holds instead of writing a second answer or jumping two questions ahead. */
function exam_submit_answer(int $userId,int $attemptId,int $position,string $questionId,string $optionId): array {
    $quiz=null;
    $pdo=db();
    $ownsTransaction=!$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('SELECT id FROM users WHERE id=? FOR UPDATE',[$userId]);
        $attempt=exam_attempt_for_user($userId,$attemptId);
        if ($attempt===null) throw new DomainException('آزمون پیدا نشد.',404);
        if ($attempt['state']!=='active') throw new DomainException('این آزمون قبلاً ثبت شده و قابل تغییر نیست.',409);
        $quiz=exam_quiz_for_lesson((int)$attempt['lesson_id']);
        if ($quiz===null) throw new DomainException('آزمون این درس دیگر در دسترس نیست.',409);
        $current=(int)$attempt['position'];
        // A position already advanced past is not an error to punish: it is
        // what a retried submission looks like after the first response was
        // lost. The stored answer stands and the server's own state is
        // returned, so the client continues from where it really is instead of
        // showing a failure for work that was in fact saved.
        if ($position<$current) {
            if ($ownsTransaction) $pdo->commit();
            return exam_state_payload($userId,$attemptId);
        }
        if ($position>$current) throw new DomainException('پاسخ‌ها فقط به ترتیب ثبت می‌شوند.',409);
        if (!exam_answer_is_valid($quiz,$questionId,$optionId)) throw new InvalidArgumentException('گزینهٔ انتخاب‌شده معتبر نیست.');
        $order=json_decode((string)$attempt['question_order'],true);
        if (!is_array($order) || ($order[$position] ?? null)!==$questionId) throw new InvalidArgumentException('این پرسش مربوط به جایگاه فعلی آزمون نیست.');
        $correct=exam_option_is_correct($quiz,$questionId,$optionId)?1:0;
        // A position that already holds an answer is not written again: the
        // first answer stands and the caller is told where the attempt really
        // is. This is what makes a retried submission after a lost response
        // harmless, and it is checked before the insert because the database
        // raises on a duplicate rather than reporting zero affected rows.
        $already=(int)q('SELECT COUNT(*) FROM quiz_attempt_answers WHERE attempt_id=? AND position=?',[$attemptId,$position])->fetchColumn();
        if ($already>0) {
            if ($ownsTransaction) $pdo->commit();
            return exam_state_payload($userId,$attemptId);
        }
        q('INSERT INTO quiz_attempt_answers(attempt_id,position,question_id,option_id,correct,answered_at) VALUES (?,?,?,?,?,?)',[$attemptId,$position,$questionId,$optionId,$correct,gmdate('Y-m-d H:i:s')]);
        $advanced=q('UPDATE quiz_attempts SET position=position+1 WHERE id=? AND user_id=? AND state=\'active\' AND position=?',[$attemptId,$userId,$position]);
        if ($advanced->rowCount()!==1) {
            if ($ownsTransaction) $pdo->rollBack();
            throw new DomainException('همین پاسخ قبلاً ثبت شده است؛ وضعیت از سرور بازخوانی می‌شود.',409);
        }
        if ($ownsTransaction) $pdo->commit();
    } catch (InvalidArgumentException|DomainException $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $finished=(int)exam_attempt_for_user($userId,$attemptId)['position']>=(int)$attempt['question_count'];
    if ($finished) return exam_finalize($userId,$attemptId);
    return exam_state_payload($userId,$attemptId);
}

/* Writes the result exactly once.
 *
 * The attempt moves from active to submitted under a guarded update, so two
 * requests racing to finish produce one result: the loser finds no row to
 * update and reports the result the winner wrote. */
function exam_finalize(int $userId,int $attemptId): array {
    $pdo=db();
    $ownsTransaction=!$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    // Facts to report to the event engine once the attempt has committed. They
    // are collected here and dispatched after the transaction, because an event
    // must describe a committed fact.
    $emit=[];
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('SELECT id FROM users WHERE id=? FOR UPDATE',[$userId]);
        $attempt=exam_attempt_for_user($userId,$attemptId);
        if ($attempt===null) throw new DomainException('آزمون پیدا نشد.',404);
        if ($attempt['state']==='submitted') { if ($ownsTransaction) $pdo->commit(); return exam_state_payload($userId,$attemptId); }
        $total=(int)$attempt['question_count'];
        $answers=q('SELECT position,correct FROM quiz_attempt_answers WHERE attempt_id=? ORDER BY position',[$attemptId])->fetchAll();
        $answered=count($answers);
        $correct=0;
        foreach ($answers as $answer) $correct+=(int)$answer['correct'];
        $unanswered=max(0,$total-$answered);
        $incorrect=max(0,$answered-$correct);
        $score=(int)round($correct*100/$total);
        $passed=$score>=EXAM_PASS_PERCENT?1:0;
        // An attempt that is not finished cannot be finalised: a missing answer
        // is an unanswered question, but the position must have reached the end.
        if ((int)$attempt['position']<$total) { if ($ownsTransaction) $pdo->commit(); return exam_state_payload($userId,$attemptId); }
        $updated=q('UPDATE quiz_attempts SET state=\'submitted\',submitted_at=?,score_percent=?,correct_count=?,incorrect_count=?,unanswered_count=?,passed=? WHERE id=? AND user_id=? AND state=\'active\'',[
            gmdate('Y-m-d H:i:s'),$score,$correct,$incorrect,$unanswered,$passed,$attemptId,$userId,
        ]);
        if ($updated->rowCount()===1) {
            // The lesson's own progress row records the best verified result, so
            // the course path keeps unlocking the next session as before.
            exam_record_lesson_progress($userId,(int)$attempt['lesson_id'],$score,$passed===1,$attemptId);
            if ($passed===1) {
                $lessonId=(int)$attempt['lesson_id'];
                $courseId=(int)q('SELECT course_id FROM lessons WHERE id=?',[$lessonId])->fetchColumn();
                $emit[]=['event_type'=>'learning.quiz_passed','user_id'=>$userId,'source_module'=>'quiz','source_entity_type'=>'attempt','source_entity_id'=>$attemptId,'source_event_id'=>'attempt:'.$attemptId,'payload'=>['lesson_id'=>$lessonId,'attempt_id'=>$attemptId,'score_percent'=>$score,'attempt_no'=>(int)$attempt['attempt_no']]];
                $emit[]=['event_type'=>'learning.lesson_completed','user_id'=>$userId,'source_module'=>'learning','source_entity_type'=>'lesson','source_entity_id'=>$lessonId,'source_event_id'=>'lesson:'.$lessonId.':user:'.$userId,'payload'=>['course_id'=>$courseId,'lesson_id'=>$lessonId,'quiz_score'=>$score]];
                if ($courseId>0 && course_lessons_complete($userId,$courseId)) {
                    $emit[]=['event_type'=>'learning.course_completed','user_id'=>$userId,'source_module'=>'course','source_entity_type'=>'course','source_entity_id'=>$courseId,'source_event_id'=>'course:'.$courseId.':user:'.$userId,'payload'=>['course_id'=>$courseId]];
                }
            }
            if ($ownsTransaction) $pdo->commit();
        } elseif ($ownsTransaction) $pdo->commit();
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    foreach ($emit as $spec) gamification_emit_safe($spec);
    return exam_state_payload($userId,$attemptId);
}

/* Keeps lesson_progress in step with the attempt result.
 *
 * A pass always marks the lesson complete; a later failure never un-completes
 * it, because the session was already earned. The quiz_version hash is the one
 * verified_lesson_completion() checks, so the course keeps treating the lesson
 * as verified exactly when an attempt passed. */
function exam_record_lesson_progress(int $userId,int $lessonId,int $score,bool $passed,int $attemptId): void {
    $quiz=lesson_quiz_for_lesson($lessonId);
    if ($quiz===null) return;
    $version=hash('sha256',json_encode($quiz,JSON_THROW_ON_ERROR));
    $answers=q('SELECT position,option_id FROM quiz_attempt_answers WHERE attempt_id=? ORDER BY position',[$attemptId])->fetchAll();
    $byPosition=[];
    foreach ($answers as $answer) $byPosition[(int)$answer['position']]=(string)$answer['option_id'];
    $pdo=db();
    if (!$passed) {
        // A failed attempt leaves the score for review but does not touch a
        // lesson that was already completed.
        $existing=q('SELECT completed FROM lesson_progress WHERE user_id=? AND lesson_id=?',[$userId,$lessonId])->fetchColumn();
        if ((int)$existing===1) return;
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q("INSERT INTO lesson_progress(user_id,lesson_id,completed,status,quiz_score,quiz_answers) VALUES (?,?,0,'started',?,?) ON DUPLICATE KEY UPDATE quiz_score=VALUES(quiz_score),quiz_answers=VALUES(quiz_answers),updated_at=CURRENT_TIMESTAMP",[$userId,$lessonId,$score,json_encode($byPosition,JSON_THROW_ON_ERROR)]);
        else q("INSERT INTO lesson_progress(user_id,lesson_id,completed,status,quiz_score,quiz_answers) VALUES (?,?,0,'started',?,?) ON CONFLICT(user_id,lesson_id) DO UPDATE SET quiz_score=excluded.quiz_score,quiz_answers=excluded.quiz_answers,updated_at=CURRENT_TIMESTAMP",[$userId,$lessonId,$score,json_encode($byPosition,JSON_THROW_ON_ERROR)]);
        return;
    }
    $at=gmdate('Y-m-d H:i:s');
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q("INSERT INTO lesson_progress(user_id,lesson_id,completed,status,completed_at,quiz_version,quiz_score,quiz_answers) VALUES (?,?,1,'completed',?,?,?,?) ON DUPLICATE KEY UPDATE completed_at=IF(completed=1 AND completed_at IS NOT NULL,completed_at,VALUES(completed_at)),completed=1,status='completed',quiz_version=VALUES(quiz_version),quiz_score=VALUES(quiz_score),quiz_answers=VALUES(quiz_answers),updated_at=CURRENT_TIMESTAMP",[$userId,$lessonId,$at,$version,$score,json_encode($byPosition,JSON_THROW_ON_ERROR)]);
    else q("INSERT INTO lesson_progress(user_id,lesson_id,completed,status,completed_at,quiz_version,quiz_score,quiz_answers) VALUES (?,?,1,'completed',?,?,?,?) ON CONFLICT(user_id,lesson_id) DO UPDATE SET completed_at=CASE WHEN lesson_progress.completed=1 AND lesson_progress.completed_at IS NOT NULL THEN lesson_progress.completed_at ELSE excluded.completed_at END,completed=1,status='completed',quiz_version=excluded.quiz_version,quiz_score=excluded.quiz_score,quiz_answers=excluded.quiz_answers,updated_at=CURRENT_TIMESTAMP",[$userId,$lessonId,$at,$version,$score,json_encode($byPosition,JSON_THROW_ON_ERROR)]);
}

// What the page renders: the current question, or the result once submitted.
function exam_state_payload(int $userId,int $attemptId): array {
    $attempt=exam_attempt_for_user($userId,$attemptId);
    if ($attempt===null) throw new DomainException('آزمون پیدا نشد.',404);
    $total=(int)$attempt['question_count'];
    if ($attempt['state']==='submitted') {
        $result=exam_result_payload($attempt);
        return ['state'=>'submitted','attempt'=>$result];
    }
    $quiz=exam_quiz_for_lesson((int)$attempt['lesson_id']);
    if ($quiz===null) throw new DomainException('آزمون این درس دیگر در دسترس نیست.',409);
    $position=(int)$attempt['position'];
    $answered=q('SELECT position,question_id,option_id FROM quiz_attempt_answers WHERE attempt_id=? ORDER BY position',[$attemptId])->fetchAll();
    $question=exam_question_at($quiz,$attempt,$position);
    return [
        'state'=>'active',
        'attempt'=>[
            'id'=>(int)$attempt['id'],
            'number'=>(int)$attempt['attempt_no'],
            'position'=>$position,
            'total'=>$total,
            'pass_percent'=>(int)$attempt['pass_percent'],
            'answered'=>count($answered),
            'question'=>$question,
            'started_at'=>$attempt['started_at'],
        ],
    ];
}

function exam_result_payload(array $attempt): array {
    $score=(int)$attempt['score_percent'];
    $passPercent=(int)$attempt['pass_percent'];
    return [
        'id'=>(int)$attempt['id'],
        'number'=>(int)$attempt['attempt_no'],
        'total'=>(int)$attempt['question_count'],
        'score'=>$score,
        'pass_percent'=>$passPercent,
        'passed'=>(int)$attempt['passed']===1,
        'correct'=>(int)$attempt['correct_count'],
        'incorrect'=>(int)$attempt['incorrect_count'],
        'unanswered'=>(int)$attempt['unanswered_count'],
        'difference'=>$score-$passPercent,
        'started_at'=>$attempt['started_at'],
        'submitted_at'=>$attempt['submitted_at'],
    ];
}

// The history the result page lists: every attempt, newest first.
function exam_history_for_lesson(int $userId,int $lessonId): array {
    $rows=q("SELECT id,attempt_no,score_percent,pass_percent,correct_count,incorrect_count,unanswered_count,passed,started_at,submitted_at,state FROM quiz_attempts WHERE user_id=? AND lesson_id=? ORDER BY attempt_no DESC",[$userId,$lessonId])->fetchAll();
    $history=[];
    foreach ($rows as $row) {
        $history[]=[
            'id'=>(int)$row['id'],
            'number'=>(int)$row['attempt_no'],
            'score'=>$row['score_percent']===null?null:(int)$row['score_percent'],
            'pass_percent'=>(int)$row['pass_percent'],
            'correct'=>$row['correct_count']===null?null:(int)$row['correct_count'],
            'incorrect'=>$row['incorrect_count']===null?null:(int)$row['incorrect_count'],
            'unanswered'=>$row['unanswered_count']===null?null:(int)$row['unanswered_count'],
            'passed'=>$row['passed']===null?null:(int)$row['passed']===1,
            'state'=>$row['state'],
            'started_at'=>$row['started_at'],
            'submitted_at'=>$row['submitted_at'],
        ];
    }
    return $history;
}

// How many attempts this account has used, for the retake rule.
function exam_attempt_count(int $userId,int $lessonId): int {
    return (int)q('SELECT COUNT(*) FROM quiz_attempts WHERE user_id=? AND lesson_id=?',[$userId,$lessonId])->fetchColumn();
}
