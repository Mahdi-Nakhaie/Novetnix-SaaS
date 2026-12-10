<?php
declare(strict_types=1);

/* ‏جلسه‌های هفتم و هشتم دورهٔ «ورود به دنیای هوش مصنوعی» و رفتار آزمون نیمه‌کاره.
 *
 * The course is seeded from AI_FOUNDATIONS_LESSONS, so this suite seeds a
 * throwaway database with the real function and then reads back what a learner
 * receives: eight published sessions in order, each with its own quiz, the
 * session-7 attachments on disk, the lesson text split into paragraphs, the
 * lock chain, and the purple "you left this exam part-way" card.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('AI_CURRICULUM_DB') ?: '/tmp/nv-ai-curriculum/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/workspace_views.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/exam.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));
seed_ai_foundations();

$lessons=q("SELECT l.id,l.position,l.title,l.content,l.duration_minutes,l.video_url,l.status,
                   (SELECT COUNT(*) FROM lesson_quizzes z WHERE z.lesson_id=l.id) AS quiz
            FROM lessons l JOIN courses c ON c.id=l.course_id
            WHERE c.slug='ai-foundations' ORDER BY l.position")->fetchAll();

echo "the course now has eight sessions\n";
{
    ok(count($lessons)===8,'the outline holds '.count($lessons).' sessions');
    ok(array_column($lessons,'status')===array_fill(0,8,'published'),'every session is published');
    ok(array_column($lessons,'position')===range(1,8),'positions are 1 to 8 with no gap');
    foreach ($lessons as $row) ok((int)$row['quiz']===1,'session '.$row['position'].' has its own quiz');
    $minutes=sum_curriculum_minutes();
    $stored=(int)q("SELECT estimated_duration_minutes FROM courses WHERE slug='ai-foundations'")->fetchColumn();
    ok($stored===$minutes,'the course duration is the sum of its sessions ('.$stored.' min)');
    ok(str_contains((string)q("SELECT description FROM courses WHERE slug='ai-foundations'")->fetchColumn(),'هشت جلسه'),'the course blurb says eight sessions');
}

echo "\nsession seven is the deep-learning project\n";
{
    $s7=$lessons[6];
    ok($s7['video_url']==='onq7d3r','it plays the embed the owner supplied');
    ok(str_contains($s7['title'],'یادگیری عمیق'),'its title names deep learning');
    foreach (['وزن','بایاس','epoch','Forward Propagation','Back Propagation','Loss','Optimizer','لایه'] as $term) {
        ok(str_contains($s7['content'],$term),'the lesson text explains '.$term);
    }
    ok(str_contains($s7['content'],'میزان تأثیر هر ورودی روی محاسبات نورون'),'the weight definition is the owner\'s own');
    ok(str_contains($s7['content'],'انعطاف بیشتری داشته باشد'),'so is the bias definition');
    ok(str_contains($s7['content'],'یک بار کامل همهٔ نمونه‌های مجموعهٔ داده را پردازش کند'),'and the epoch definition');
    ok(str_contains($s7['content'],'مقدار خطای پیش‌بینی نسبت به مقدار واقعی'),'and the loss definition');
    ok(str_contains($s7['content'],'مسئول به‌روزرسانی وزن‌ها و بایاس‌های شبکه'),'and the optimizer definition');
    ok(str_contains($s7['content'],'`train_model.history'),'the notebook code is referenced in the text');
}

echo "\nsession eight is the advanced vocabulary\n";
{
    $s8=$lessons[7];
    ok($s8['video_url']==='olh4u8x','it plays the embed the owner supplied');
    foreach (['Generative AI','LLM','Tokenization','Multimodal','Transfer Learning','Fine-tuning','Inference','RAG','AI Agent','Explainable AI'] as $term) {
        ok(str_contains($s8['content'],$term),'the text covers '.$term);
    }
    ok(str_contains($s8['content'],'Context Window'),'and the context window');
    ok(str_contains($s8['content'],'RAG پارامترهای مدل را آموزش مجدد نمی‌دهد'),'and the RAG/fine-tuning distinction');
}

echo "\nlesson text is split into paragraphs\n";
{
    $literal=0;
    foreach ($lessons as $row) if (str_contains($row['content'],'\\n')) $literal++;
    ok($literal===0,'no session stores a literal backslash-n');
    ok(substr_count($lessons[6]['content'],"\n")>=20,'session seven has real line breaks');
}

echo "\nsession seven carries its files\n";
{
    $attachments=AI_FOUNDATIONS_ATTACHMENTS[7] ?? [];
    ok(count($attachments)===3,'three files are attached');
    $names=array_column($attachments,0);
    ok(in_array('session7_c3f7a2e1.ipynb',$names,true),'the notebook is attached');
    ok(in_array('co2.csv',$names,true) && in_array('diabetes.csv',$names,true),'both datasets are attached');
    $missing=[];
    foreach ($attachments as [$file]) if (!is_file(ROOT.'/public/assets/course/'.$file)) $missing[]=$file;
    ok($missing===[],'every attached file exists'.($missing?' ('.implode(', ',$missing).')':''));
    ok((AI_FOUNDATIONS_ATTACHMENTS[8] ?? null)===[],'session eight attaches nothing it does not have');
}

echo "\nthe quizzes cover the owner's questions\n";
{
    foreach ([7,8] as $n) {
        $quiz=json_decode((string)file_get_contents(ROOT.'/curriculum/ai-foundations-session'.$n.'-quiz.json'),true,512,JSON_THROW_ON_ERROR);
        ok(($quiz['pass_percent'] ?? 0)===80,'session '.$n.' passes at 80 percent');
        ok(count($quiz['questions'])>=20,'session '.$n.' asks '.count($quiz['questions']).' questions');
        $bad=[];
        foreach ($quiz['questions'] as $i=>$q) {
            if (count($q['options'])!==4) $bad[]=$i.' options';
            if (!isset($q['options'][$q['correct']])) $bad[]=$i.' correct';
            if (count(array_unique($q['options']))!==4) $bad[]=$i.' duplicate';
        }
        ok($bad===[],'session '.$n.' questions are four distinct options with one answer'.($bad?' ('.implode(', ',$bad).')':''));
        $prompts=implode("\n",array_column($quiz['questions'],'prompt'));
        if ($n===7) {
            ok(str_contains($prompts,'Forward Propagation'),'the first-step question offers the other stages as options');
            $first=null;
            foreach ($quiz['questions'] as $q) if (str_contains($q['prompt'],'اولین مرحله')) $first=$q;
            ok($first!==null,'the first-step question exists');
            $text=implode(' | ',$first['options'] ?? []);
            foreach (['Back Propagation','Weight Update','Loss Calculation','Forward Propagation'] as $stage) ok(str_contains($text,$stage),'its options include '.$stage);
            ok(($first['options'][$first['correct']] ?? '')==='Forward Propagation','the answer is Forward Propagation');
            $code=array_filter($quiz['questions'],static fn(array $q): bool=>str_contains($q['prompt'],'Dense')||str_contains($q['prompt'],'train_test_split')||str_contains($q['prompt'],'history[')||str_contains($q['prompt'],'epochs=100'));
            ok(count($code)>=3,'session seven asks '.count($code).' questions about the notebook code');
        } else {
            ok(str_contains($prompts,'RAG') && str_contains($prompts,'AI Agent'),'session eight asks about RAG and agents');
            ok(str_contains($prompts,'Fine-tuning'),'and about fine-tuning');
        }
    }
}

echo "\nthe lock chain reaches the new sessions\n";
{
    q('INSERT INTO users(name,phone) VALUES (?,?)',['curriculum-test','09120000077']);
    $uid=(int)db()->lastInsertId();
    q('INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,?,?,?)',[$uid,'pro','active',gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    q('INSERT INTO enrollments(user_id,course_slug) VALUES (?,?)',[$uid,'ai-foundations']);
    q('INSERT INTO course_purchases(user_id,course_slug) VALUES (?,?)',[$uid,'ai-foundations']);
    $course=course_workspace($uid,'ai-foundations');
    ok($course!==null,'the learner can open the course');
    ok(count($course['lessons'])===8,'the workspace lists eight sessions');
    $locked=array_map(static fn(array $l): bool=>!empty($l['locked']),$course['lessons']);
    ok($locked[0]===false,'the first session is open');
    ok(!in_array(false,array_slice($locked,1),true),'every later session waits for the one before it');

    // An exam left part-way is a place, not a failure: the page says how far the
    // learner got and draws the bar in the brand colour.
    $lessonId=(int)$course['lessons'][0]['id'];
    $attempt=exam_start_attempt($uid,$lessonId,false);
    $state=exam_state_payload($uid,(int)$attempt['id']);
    $question=$state['attempt']['question'];
    exam_submit_answer($uid,(int)$attempt['id'],(int)$state['attempt']['position'],$question['id'],$question['options'][0]['id']);
    $state=exam_state_payload($uid,(int)$attempt['id']);
    $question=$state['attempt']['question'];
    exam_submit_answer($uid,(int)$attempt['id'],(int)$state['attempt']['position'],$question['id'],$question['options'][0]['id']);

    $GLOBALS['me']=q('SELECT * FROM users WHERE id=?',[$uid])->fetch();
    $_SESSION['uid']=$uid;
    $fresh=course_workspace($uid,'ai-foundations');
    ok($fresh['exam']['open']===true,'the half-finished attempt is reported as open');
    ok(($fresh['exam']['progress']['answered'] ?? null)===2,'its answered count is read from the answers');
    ok(($fresh['exam']['progress']['total'] ?? 0)>0,'its total is the exam length');

    $html=render(static fn()=>page_course_workspace($fresh,''));
    ok(str_contains($html,'quiz-result is-progress'),'the page shows the in-progress card');
    ok(str_contains($html,'exam-progress-bar'),'with a progress bar');
    ok(str_contains($html,'۲ پرسش از'),'stating how far the learner got');
    ok(str_contains($html,'data-exam-resume'),'and offering to continue, not to restart');
}

echo "\nthe exam states speak in the brand colour, not red\n";
{
    $css=(string)file_get_contents(ROOT.'/public/assets/style.css');
    ok(preg_match('~\.quiz-result\.is-progress\{[^}]*var\(--brand-soft\)~',$css)===1,'the in-progress card is brand-toned');
    ok(preg_match('~\.quiz-result\.is-progress\{[^}]*var\(--brand-2\)~',$css)===1,'and its text is the dark brand shade');
    ok(preg_match('~\.quiz-result\.is-failed\{[^}]*var\(--brand-soft\)~',$css)===1,'a failed attempt is brand-toned too, not alarm red');
    ok(!preg_match('~\.quiz-result\.is-(failed|progress)\{[^}]*#b3261e~',$css),'no red ink on either state');
    ok(preg_match('~\.quiz-result \.exam-progress-bar \.nv-progress__bar\{[^}]*var\(--brand\)~',$css)===1,'the bar itself is brand purple');
    $views=(string)file_get_contents(ROOT.'/src/views.php');
    ok(str_contains($views,'style.css?v=54'),'the stylesheet version was bumped for the change');
}

printf("\n%d passed, %d failed\n",$pass,$fail);
exit($fail===0 ? 0 : 1);
