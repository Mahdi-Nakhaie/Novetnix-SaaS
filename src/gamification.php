<?php
declare(strict_types=1);

/* Gamification: the learner's XP, its permanent ledger, the achievement
   catalogue and the progress figures the panel shows.

   Two rules shape this file:

   1. The ledger is the only source of a total. A project completion is still
      stored in project_completions as the assessment receipt, but every award
      also writes one xp_transactions row, and a level is read from the sum of
      those rows. Migration 029 backfilled the receipts that already existed, so
      a learner's total did not change when the ledger arrived.
   2. The backend decides whether an achievement is complete. The request only
      names an achievement key; the reward is read from this catalogue, and a
      claim writes the achievement and its XP inside one transaction under the
      learner's own lock. A second claim, a replayed request or two parallel
      tabs cannot add XP twice. */

const GAMIFICATION_NIGHT_HOURS = [0, 6];
const GAMIFICATION_COMEBACK_DAYS = 7;

// The catalogue. Every metric is a figure this platform already stores; an
// achievement whose condition cannot be measured from real data is not listed
// here at all rather than being shown as a permanently locked card.
// A goal greater than one is a multi-step card with its own progress bar.
const ACHIEVEMENTS = [
    ['key'=>'first-spark','title'=>'اولین جرقه','description'=>'هر مسیر بزرگ با یک قدم شروع می‌شود؛ اولین قدمت را همین حالا بردار.','criteria'=>'تکمیل موفق ۱ درس','icon'=>'spark','xp'=>30,'metric'=>'lessons','goal'=>1,'tone'=>'purple'],
    ['key'=>'knowledge-hunter','title'=>'شکارچی دانش','description'=>'پنج درس آموزشی را پشت سر بگذار و مهارتت را ارتقا بده.','criteria'=>'تکمیل موفق ۵ درس','icon'=>'route','xp'=>60,'metric'=>'lessons','goal'=>5,'tone'=>'purple'],
    ['key'=>'night-coder','title'=>'شب‌زنده‌دار کدها','description'=>'وقتی شهر خواب است، تو در حال ساختن آینده‌ات هستی.','criteria'=>'یک فعالیت آموزشی معتبر بین ۰۰:۰۰ تا ۰۶:۰۰','icon'=>'snippets','xp'=>30,'metric'=>'night_owl','goal'=>1,'tone'=>'purple'],
    ['key'=>'little-architect','title'=>'معمار کوچک','description'=>'ایده‌هایت را از ذهنت بیرون بیاور و اولین سازهٔ کدیت را بساز.','criteria'=>'ساخت ۱ پروژه در میزکار','icon'=>'folder','xp'=>70,'metric'=>'projects_created','goal'=>1,'tone'=>'purple'],
    ['key'=>'real-builder','title'=>'سازندهٔ واقعی','description'=>'نوشتن کد یک چیز است؛ به کار انداختنش چیز دیگری.','criteria'=>'۱ پروژه با اجرای موفق در سرور','icon'=>'terminal','xp'=>100,'metric'=>'projects_ran','goal'=>1,'tone'=>'gold'],
    ['key'=>'pro-builder','title'=>'پروژه‌ساز حرفه‌ای','description'=>'از ساختن یک پروژه به ساختن یک نمونه‌کار برس.','criteria'=>'۵ پروژه با اجرای موفق در سرور','icon'=>'layers','xp'=>200,'metric'=>'projects_ran','goal'=>5,'tone'=>'gold'],
    ['key'=>'challenge-hunter','title'=>'شکارچی چالش','description'=>'اولین چالش را پشت سر بگذار و طعم پیروزی را بچش.','criteria'=>'پاس‌کردن ۱ چالش در ارزیابی خودکار','icon'=>'flag','xp'=>50,'metric'=>'challenges','goal'=>1,'tone'=>'purple'],
    ['key'=>'unbreakable-mind','title'=>'ذهن شکست‌ناپذیر','description'=>'هر چالش سخت یک پله بالاتر است؛ ده پله را بالا برو.','criteria'=>'پاس‌کردن ۱۰ چالش در ارزیابی خودکار','icon'=>'shield','xp'=>180,'metric'=>'challenges','goal'=>10,'tone'=>'gold'],
    ['key'=>'diligent-coder','title'=>'کدنویس پرتلاش','description'=>'مهارت از تکرار ساخته می‌شود، نه از استعداد.','criteria'=>'۵۰ اجرای موفق کد در میزکار','icon'=>'play','xp'=>100,'metric'=>'successful_runs','goal'=>50,'tone'=>'purple'],
    ['key'=>'seven-streak','title'=>'هفت روز متوالی','description'=>'ثبات، کوتاه‌ترین راه رسیدن به مهارت است.','criteria'=>'فعالیت آموزشی در ۷ روز پشت سر هم','icon'=>'flame','xp'=>120,'metric'=>'streak_max','goal'=>7,'tone'=>'gold'],
    ['key'=>'strong-return','title'=>'بازگشت قدرتمند','description'=>'فاصله مهم نیست؛ برگشتن مهم است.','criteria'=>'بازگشت به یادگیری پس از ۷ روز وقفه یا بیشتر','icon'=>'refresh','xp'=>50,'metric'=>'comeback','goal'=>1,'tone'=>'purple'],
    ['key'=>'curious-mind','title'=>'ذهن کنجکاو','description'=>'یک دورهٔ کامل، تصویر بزرگ‌تری از مهارت به تو می‌دهد.','criteria'=>'تکمیل ۱ دورهٔ آموزشی','icon'=>'book','xp'=>100,'metric'=>'courses_completed','goal'=>1,'tone'=>'purple'],
    ['key'=>'learning-master','title'=>'استاد یادگیری','description'=>'سه دوره، سه دنیای تازه از دانش.','criteria'=>'تکمیل ۳ دورهٔ آموزشی','icon'=>'award','xp'=>250,'metric'=>'courses_completed','goal'=>3,'tone'=>'gold'],
    ['key'=>'line-breaker','title'=>'خط‌شکن','description'=>'بار اول درست انجامش بده؛ این نشان برای همین ساخته شده.','criteria'=>'پاس‌کردن ۱ چالش در اولین ارزیابی','icon'=>'target','xp'=>70,'metric'=>'first_try','goal'=>1,'tone'=>'purple'],
    ['key'=>'ai-path','title'=>'مسیر هوش مصنوعی','description'=>'اولین قدم را در دنیای هوش مصنوعی بردار.','criteria'=>'تکمیل ۱ پروژهٔ یادگیری ماشین با ارزیابی موفق','icon'=>'spark','xp'=>120,'metric'=>'ai_projects','goal'=>1,'tone'=>'purple'],
    ['key'=>'data-engineer','title'=>'مهندس داده','description'=>'دادهٔ خام را به بینش تبدیل کن.','criteria'=>'تکمیل ۱ پروژهٔ تحلیل داده با ارزیابی موفق','icon'=>'database','xp'=>120,'metric'=>'data_projects','goal'=>1,'tone'=>'purple'],
    ['key'=>'data-explorer','title'=>'کاوشگر داده','description'=>'داده‌ها وقتی حرف می‌زنند که کسی به آن‌ها گوش بدهد.','criteria'=>'ورود ۱ دیتاست به پروژه و اجرای موفق','icon'=>'chart','xp'=>80,'metric'=>'datasets_imported','goal'=>1,'tone'=>'purple'],
    ['key'=>'community-voice','title'=>'هم‌صدای انجمن','description'=>'دانش وقتی بخشیده شود، بیشتر می‌شود.','criteria'=>'نوشتن ۱ پاسخ برای پرسش یک عضو دیگر','icon'=>'users','xp'=>40,'metric'=>'community_replies','goal'=>1,'tone'=>'purple'],
    ['key'=>'first-story','title'=>'اولین روایت','description'=>'تجربه‌ات ارزش نوشتن دارد؛ اولین پستت را منتشر کن.','criteria'=>'انتشار ۱ پست در انجمن','icon'=>'note','xp'=>40,'metric'=>'community_posts','goal'=>1,'tone'=>'purple'],
    ['key'=>'noventix-legend','title'=>'افسانهٔ Noventix','description'=>'مسیری که با اولین جرقه شروع شد، حالا به افسانه می‌رسد.','criteria'=>'رسیدن مجموع XP به ۵٬۰۰۰','icon'=>'badge','xp'=>300,'metric'=>'xp','goal'=>5000,'tone'=>'gold'],
];

function achievement_by_key(string $key): ?array {
    foreach (ACHIEVEMENTS as $achievement) if ($achievement['key']===$key) return $achievement;
    return null;
}

// ----------------------------------------------------------------- XP ledger

function learner_xp(int $userId): int {
    return (int)q('SELECT COALESCE(SUM(amount),0) FROM xp_transactions WHERE user_id=?',[$userId])->fetchColumn();
}

// Idempotent on (user, source, source_key): the unique key is what makes a
// replayed award — a double click, a retried request, two open tabs — write
// nothing the second time. Callers keep it inside their own transaction so the
// ledger row and the receipt it describes commit or roll back together.
//
// Task 03 moved the write itself into the XP domain (src/xp.php), which also
// records the event, the rule version and the formula version on the row. The
// signature is unchanged because the project and achievement paths were already
// correct and are not being rewritten.
function learner_xp_award(int $userId,string $source,string $sourceKey,int $amount,string $label=''): bool {
    return xp_ledger_award($userId,$source,$sourceKey,$amount,['label'=>$label]);
}

function learner_achievement_count(int $userId): int {
    return (int)q('SELECT COUNT(*) FROM user_achievements WHERE user_id=?',[$userId])->fetchColumn();
}

// The XP a learner can still earn by claiming every completed achievement.
function learner_claimable_achievements(int $userId): array {
    $claimable=[];
    foreach (learner_achievements($userId) as $achievement) if ($achievement['status']==='claimable') $claimable[]=$achievement;
    return $claimable;
}

// ------------------------------------------------------- progress from data

/* Every timestamp the platform records for a completed learning action. A
   login, a page view or a started-but-abandoned lesson is deliberately absent:
   those say the account exists, not that the learner practised. Everything is
   stored as UTC, the site's standard time, and every figure below is computed
   from these rows in the backend. */
function learner_learning_times(int $userId): array {
    $times=[];
    foreach (q('SELECT completed_at AS at FROM lesson_progress WHERE user_id=? AND completed=1 AND completed_at IS NOT NULL',[$userId])->fetchAll() as $row) $times[]=(string)$row['at'];
    foreach (q('SELECT completed_at AS at FROM project_completions WHERE user_id=?',[$userId])->fetchAll() as $row) $times[]=(string)$row['at'];
    foreach (q("SELECT r.created_at AS at FROM workspace_runs r INNER JOIN projects p ON p.id=r.project_id WHERE p.user_id=? AND r.state='succeeded'",[$userId])->fetchAll() as $row) $times[]=(string)$row['at'];
    return $times;
}

function learner_activity_days(array $times): array {
    $days=[];
    foreach ($times as $at) {
        $stamp=strtotime($at.' UTC');
        if ($stamp===false) continue;
        $days[gmdate('Y-m-d',$stamp)]=true;
    }
    $days=array_keys($days);
    sort($days);
    return $days;
}

// The longest run of consecutive active days, and the run that ends today or
// yesterday (a day that has not been practised yet does not break yesterday's).
function learner_streaks(array $days): array {
    $best=0; $run=0; $previous=null;
    foreach ($days as $day) {
        $stamp=strtotime($day.' UTC');
        if ($stamp===false) continue;
        $run=($previous!==null && $stamp-$previous===86400) ? $run+1 : 1;
        $best=max($best,$run);
        $previous=$stamp;
    }
    $current=0;
    if ($days) {
        $cursor=strtotime(gmdate('Y-m-d').' UTC');
        $lookup=array_flip($days);
        if (!isset($lookup[gmdate('Y-m-d',$cursor)])) $cursor-=86400;
        while (isset($lookup[gmdate('Y-m-d',$cursor)])) { $current++; $cursor-=86400; }
    }
    return ['best'=>$best,'current'=>$current];
}

// True once the learner has returned after a break of at least seven days.
function learner_comeback(array $days): bool {
    $previous=null;
    foreach ($days as $day) {
        $stamp=strtotime($day.' UTC');
        if ($stamp===false) continue;
        if ($previous!==null && ($stamp-$previous)/86400>=GAMIFICATION_COMEBACK_DAYS) return true;
        $previous=$stamp;
    }
    return false;
}

/* The lesson has to be verified the same way the course path verifies it: the
   stored quiz hash must match the quiz that is published now. A lesson whose
   quiz changed after the learner passed it is no longer a completed lesson. */
function learner_verified_lesson_count(int $userId): int {
    $count=0;
    foreach (q("SELECT p.lesson_id,p.completed,p.status,p.completed_at,p.quiz_version FROM lesson_progress p INNER JOIN lessons l ON l.id=p.lesson_id WHERE p.user_id=? AND p.completed=1 AND l.status='published'",[$userId])->fetchAll() as $row) {
        if (verified_lesson_completion($row,lesson_quiz_for_lesson((int)$row['lesson_id']))) $count++;
    }
    return $count;
}

// A course counts as completed only when every published lesson in it is
// verified, which is exactly what the course page shows as "completed".
function learner_completed_course_count(int $userId): int {
    $count=0;
    foreach (q("SELECT c.id FROM courses c INNER JOIN enrollments e ON e.course_slug=c.slug AND e.user_id=? WHERE c.status='published'",[$userId])->fetchAll() as $course) {
        $progress=dashboard_course_progress_for_course($userId,(int)$course['id']);
        if ($progress!==null && $progress['total']>0 && $progress['status']==='completed') $count++;
    }
    return $count;
}

/* Challenges that passed on the very first assessment of their project: the
   first assessment run for that project is the run that earned the completion.
   A failed attempt before it disqualifies the challenge, which is why the
   comparison is by run id and not by a count. */
function learner_first_try_count(int $userId): int {
    $firstRuns=[];
    foreach (q("SELECT r.project_id,r.id FROM workspace_runs r INNER JOIN projects p ON p.id=r.project_id WHERE p.user_id=? AND r.assessment_key IS NOT NULL ORDER BY r.id ASC",[$userId])->fetchAll() as $row) {
        $firstRuns[(int)$row['project_id']]??=(int)$row['id'];
    }
    if (!$firstRuns) return 0;
    $count=0;
    foreach (q('SELECT project_id,run_id FROM project_completions WHERE user_id=?',[$userId])->fetchAll() as $row) {
        if (($firstRuns[(int)$row['project_id']] ?? 0)===(int)$row['run_id']) $count++;
    }
    return $count;
}

/* Completions grouped by the catalogue topic of the challenge. The topic comes
   from the same catalogue the challenge page and its grading read, so a
   completion can never be counted under a subject it does not belong to. */
function learner_completion_topics(int $userId): array {
    $topics=['ai'=>0,'data'=>0,'other'=>0];
    foreach (q('SELECT learning_key FROM project_completions WHERE user_id=?',[$userId])->fetchAll() as $row) {
        $definition=null;
        foreach (PROJECTS as $project) if (($project['key'] ?? '')===(string)$row['learning_key']) { $definition=$project; break; }
        $topic=(string)($definition['topic'] ?? '');
        if ($topic==='Machine Learning' || $topic==='Deep Learning' || $topic==='NLP' || $topic==='AI') $topics['ai']++;
        elseif ($topic==='Data Analysis' || $topic==='Data Science') $topics['data']++;
        else $topics['other']++;
    }
    return $topics;
}

/* Every number the achievements and the progress cards read. The header, the
   feed and the page ask for the same figures in one request, so the result is
   memoised; a claim passes $fresh=true after taking the learner's lock, because
   it must judge the condition from the rows as they are now. */
function learner_achievement_metrics(int $userId,bool $fresh=false): array {
    static $cache=[];
    if (!$fresh && isset($cache[$userId])) return $cache[$userId];
    $times=learner_learning_times($userId);
    $days=learner_activity_days($times);
    $streaks=learner_streaks($days);
    $topics=learner_completion_topics($userId);
    $completions=(int)q('SELECT COUNT(*) FROM project_completions WHERE user_id=?',[$userId])->fetchColumn();
    $nightOwl=0;
    foreach ($times as $at) {
        $stamp=strtotime($at.' UTC');
        if ($stamp===false) continue;
        $hour=(int)gmdate('G',$stamp);
        if ($hour>=GAMIFICATION_NIGHT_HOURS[0] && $hour<GAMIFICATION_NIGHT_HOURS[1]) { $nightOwl=1; break; }
    }
    return $cache[$userId]=[
        'lessons'=>learner_verified_lesson_count($userId),
        'challenges'=>$completions,
        'projects_created'=>(int)q('SELECT COUNT(*) FROM projects WHERE user_id=?',[$userId])->fetchColumn(),
        'projects_ran'=>(int)q("SELECT COUNT(DISTINCT r.project_id) FROM workspace_runs r INNER JOIN projects p ON p.id=r.project_id WHERE p.user_id=? AND r.state='succeeded'",[$userId])->fetchColumn(),
        'successful_runs'=>(int)q("SELECT COUNT(*) FROM workspace_runs r INNER JOIN projects p ON p.id=r.project_id WHERE p.user_id=? AND r.state='succeeded'",[$userId])->fetchColumn(),
        'datasets_imported'=>(int)q("SELECT COUNT(DISTINCT project_id) FROM workspace_dataset_imports WHERE owner=? AND state='succeeded'",[$userId])->fetchColumn(),
        'courses_completed'=>learner_completed_course_count($userId),
        'first_try'=>learner_first_try_count($userId),
        'ai_projects'=>$topics['ai'],
        'data_projects'=>$topics['data'],
        'community_posts'=>(int)q("SELECT COUNT(*) FROM community_posts WHERE user_id=? AND status='published' AND deleted_at IS NULL",[$userId])->fetchColumn(),
        'community_replies'=>(int)q('SELECT COUNT(*) FROM community_replies r INNER JOIN community_posts p ON p.id=r.post_id WHERE r.user_id=? AND r.deleted_at IS NULL AND p.status=? AND p.deleted_at IS NULL',[$userId,'published'])->fetchColumn(),
        'streak_current'=>$streaks['current'],
        'streak_max'=>$streaks['best'],
        'comeback'=>learner_comeback($days)?1:0,
        'night_owl'=>$nightOwl,
        'active_days'=>count($days),
        'last_active_day'=>$days ? $days[count($days)-1] : null,
        'xp'=>learner_xp($userId),
    ];
}

// The state of one achievement card from the metrics. `complete` is a separate
// fact from `claimed`: a completed card waits for its reward.
function achievement_state(array $definition,int $current): array {
    $goal=max(1,(int)$definition['goal']);
    $progress=max(0,min($current,$goal));
    $complete=$current>=$goal;
    return [
        'value'=>$current,
        'goal'=>$goal,
        'percent'=>$goal>1 ? (int)round($progress/$goal*100) : ($complete?100:0),
        'complete'=>$complete,
    ];
}

function learner_achievements(int $userId,?array $metrics=null): array {
    $metrics ??= learner_achievement_metrics($userId);
    $claimed=[];
    foreach (q('SELECT achievement_key,claimed_at FROM user_achievements WHERE user_id=?',[$userId])->fetchAll() as $row) $claimed[(string)$row['achievement_key']]=(string)$row['claimed_at'];
    $cards=[];
    foreach (ACHIEVEMENTS as $definition) {
        $current=(int)($metrics[(string)$definition['metric']] ?? 0);
        $state=achievement_state($definition,$current);
        $isClaimed=isset($claimed[$definition['key']]);
        // claimed wins over claimable, and a locked card is one with no progress
        // at all; a card that is partially done says so.
        $status=$isClaimed ? 'claimed' : ($state['complete'] ? 'claimable' : ($state['value']>0 ? 'in_progress' : 'locked'));
        $cards[]=array_merge($definition,$state,[
            'status'=>$status,
            'claimed_at'=>$isClaimed ? $claimed[$definition['key']] : null,
        ]);
    }
    return $cards;
}

/* Claiming is the only write in this module. The condition is re-evaluated
   inside the transaction from stored rows, never from the request; the reward
   comes from the catalogue; and the (user, achievement_key) primary key is the
   final guard against a duplicate award. */
function achievement_claim(int $userId,string $key): array {
    $definition=achievement_by_key($key);
    if ($definition===null) throw new InvalidArgumentException('این دستاورد وجود ندارد.');
    $pdo=db();
    $pdo->beginTransaction();
    try {
        // A guarded no-op write is the lock the MySQL path gets natively; both
        // serialise this learner's claims against each other.
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('SELECT id FROM users WHERE id=? FOR UPDATE',[$userId]);
        else q('UPDATE users SET id=id WHERE id=?',[$userId]);
        $claimedBefore=learner_achievement_count($userId);
        if (q('SELECT 1 FROM user_achievements WHERE user_id=? AND achievement_key=?',[$userId,$key])->fetchColumn()) {
            $pdo->commit();
            return ['claimed'=>false,'already'=>true,'xp'=>0,'total'=>learner_xp($userId),'level'=>skill_level(learner_xp($userId)),'achievements'=>$claimedBefore,'achievements_total'=>count(ACHIEVEMENTS)];
        }
        $metrics=learner_achievement_metrics($userId,true);
        $state=achievement_state($definition,(int)($metrics[(string)$definition['metric']] ?? 0));
        if (!$state['complete']) throw new InvalidArgumentException('معیار تکمیل این دستاورد هنوز کامل نشده است؛ پس از تکمیل، دوباره تلاش کنید.');
        $amount=(int)$definition['xp'];
        $levelBefore=skill_level((int)$metrics['xp']);
        $inserted=q('INSERT INTO user_achievements(user_id,achievement_key,xp_awarded) VALUES (?,?,?)',[$userId,$key,$amount])->rowCount()===1;
        if (!$inserted) {
            $pdo->rollBack();
            return ['claimed'=>false,'already'=>true,'xp'=>0,'total'=>learner_xp($userId),'level'=>skill_level(learner_xp($userId)),'achievements'=>$claimedBefore,'achievements_total'=>count(ACHIEVEMENTS)];
        }
        learner_xp_award($userId,'achievement',$key,$amount);
        $total=learner_xp($userId);
        // The claim already knows the level before and after, so the level
        // history stays complete even though an achievement claim is not an
        // engine event.
        xp_level_history_record($userId,(int)$metrics['xp'],$total,null);
        $level=skill_level($total);
        record_activity_event($userId,'achievement_claimed',['key'=>$key,'xp'=>$amount]);
        $pdo->commit();
        return ['claimed'=>true,'already'=>false,'xp'=>$amount,'total'=>$total,'level'=>$level,'level_up'=>$level['level']>$levelBefore['level'],'previous_level'=>$levelBefore['level'],'achievements'=>$claimedBefore+1,'achievements_total'=>count(ACHIEVEMENTS)];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// -------------------------------------------------------------- progress

/* The summary the header and the progress page share: one level, one total,
   one count of collected achievements. Nothing here is typed into a view. */
function learner_progress_summary(int $userId): array {
    static $cache=[];
    if (isset($cache[$userId])) return $cache[$userId];
    $xp=learner_xp($userId);
    $achievements=learner_achievement_count($userId);
    return $cache[$userId]=[
        'xp'=>$xp,
        'level'=>skill_level($xp),
        'achievements'=>$achievements,
        'achievements_total'=>count(ACHIEVEMENTS),
        'remaining_xp'=>skill_level($xp)['next']===null ? 0 : max(0,(int)skill_level($xp)['next']-$xp),
    ];
}

/* Chart inputs. Each series is returned together with the number of points
   that actually carry data, so a view can show an empty state instead of an
   axis of zeros. */
function learner_progress_report(int $userId): array {
    $metrics=learner_achievement_metrics($userId);

    // XP collected per week for the last eight weeks, from the ledger only.
    $todayStamp=strtotime(gmdate('Y-m-d').' UTC');
    $weekStart=$todayStamp-((int)gmdate('N',$todayStamp)-1)*86400;
    $weeks=[];
    for ($i=7;$i>=0;$i--) $weeks[gmdate('Y-m-d',$weekStart-$i*604800)]=0;
    $from=gmdate('Y-m-d H:i:s',$weekStart-7*604800);
    foreach (q('SELECT amount,created_at FROM xp_transactions WHERE user_id=? AND created_at>=?',[$userId,$from])->fetchAll() as $row) {
        $stamp=strtotime((string)$row['created_at'].' UTC');
        if ($stamp===false) continue;
        $dayStamp=strtotime(gmdate('Y-m-d',$stamp).' UTC');
        $key=gmdate('Y-m-d',$dayStamp-((int)gmdate('N',$dayStamp)-1)*86400);
        if (array_key_exists($key,$weeks)) $weeks[$key]+=(int)$row['amount'];
    }
    $xpSeries=[];
    foreach ($weeks as $day=>$value) {
        [$jy,$jm,$jd]=jdate_parts($day);
        // Eight columns have to fit a phone, so the axis carries the day only;
        // the month stays in the column's title for anyone who needs it.
        $xpSeries[]=['label'=>fa($jm).'/'.fa($jd),'short'=>fa($jd),'value'=>$value];
    }

    // Learning actions per day for the last fourteen days. $dayCounts is keyed
    // by how many days ago the action happened, which is how the series below
    // reads it without a second pass.
    $dayCounts=[];
    $today=strtotime(gmdate('Y-m-d').' UTC');
    $times=learner_learning_times($userId);
    foreach ($times as $at) {
        $stamp=strtotime($at.' UTC');
        if ($stamp===false) continue;
        $delta=(int)floor(($today-$stamp)/86400);
        if ($delta>=0 && $delta<14) $dayCounts[$delta]=($dayCounts[$delta] ?? 0)+1;
    }
    $activitySeries=[];
    for ($i=13;$i>=0;$i--) {
        // A day-of-month number keeps fourteen columns readable on a phone; the
        // full date is in the column's title for anyone who needs it.
        [$jy,$jm,$jd]=jdate_parts(gmdate('Y-m-d',$today-$i*86400));
        $activitySeries[]=['label'=>fa($jd),'value'=>$dayCounts[13-$i] ?? 0];
    }

    $xpValues=array_values($weeks);
    $completion=[
        'challenges'=>$metrics['challenges'],
        'challenges_total'=>count(PROJECTS),
        'projects_ran'=>$metrics['projects_ran'],
        'projects_created'=>$metrics['projects_created'],
        'lessons'=>$metrics['lessons'],
        'courses'=>$metrics['courses_completed'],
        'runs'=>$metrics['successful_runs'],
        'datasets'=>$metrics['datasets_imported'],
    ];
    $completion['challenges_percent']=$completion['challenges_total']>0 ? (int)round($completion['challenges']/$completion['challenges_total']*100) : 0;
    $completion['projects_percent']=$completion['projects_created']>0 ? (int)round($completion['projects_ran']/$completion['projects_created']*100) : 0;

    return [
        'stats'=>[
            'projects'=>$metrics['projects_ran'],
            'challenges'=>$metrics['challenges'],
            'lessons'=>$metrics['lessons'],
            'courses'=>$metrics['courses_completed'],
            'xp'=>$metrics['xp'],
            'achievements'=>learner_achievement_count($userId),
            'streak'=>$metrics['streak_current'],
            'streak_best'=>$metrics['streak_max'],
            'runs'=>$metrics['successful_runs'],
            'datasets'=>$metrics['datasets_imported'],
        ],
        'xp_series'=>$xpSeries,
        'xp_weeks_with_data'=>count(array_filter($xpValues,static fn(int $value): bool=>$value>0)),
        'activity_series'=>$activitySeries,
        'activity_days_with_data'=>count($dayCounts),
        'completion'=>$completion,
        'metrics'=>$metrics,
    ];
}

// A compact JSON payload for the header controls, so the bell and the level
// don't each re-query the same totals.
function learner_header_payload(int $userId): array {
    $summary=learner_progress_summary($userId);
    return [
        'xp'=>$summary['xp'],
        'level'=>$summary['level']['level'],
        'percent'=>$summary['level']['progress'],
        'next'=>$summary['level']['next'],
        'remaining'=>$summary['remaining_xp'],
        'achievements'=>$summary['achievements'],
        'achievements_total'=>$summary['achievements_total'],
    ];
}
