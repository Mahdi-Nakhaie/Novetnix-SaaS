<?php
declare(strict_types=1);

/*
 * Community moderation: the one place that decides what a report means, what
 * the detection rules are, and how a warning or a suspension is written.
 *
 * The service is shared by the public surfaces (a member filing a report) and
 * the panel (the owner deciding it), so the same category list, the same
 * limits and the same account rule apply on both sides. It never renders HTML
 * and never reads a session; the caller names the acting account.
 *
 * Two principles are structural, not comments:
 *  - detection only queues content for a human. Nothing here hides, deletes or
 *    suspends; the panel's own actions do that after a review.
 *  - a rejected report is not a violation. Only a confirmed report or a
 *    confirmed detection writes a community_violations row.
 */

class CommunityModerationError extends RuntimeException {
    public int $status;
    public array $fields;
    public function __construct(string $message,int $status=422,array $fields=[]) {
        parent::__construct($message);
        $this->status=$status;
        $this->fields=$fields;
    }
}

const COMMUNITY_REPORT_NOTE_MAX = 500;
const COMMUNITY_REPORT_HOURLY = 6;
const COMMUNITY_REPORT_DAILY = 20;
const COMMUNITY_WARNING_REASON_MIN = 10;
const COMMUNITY_WARNING_REASON_MAX = 500;
const COMMUNITY_SUSPENSION_REASON_MIN = 10;
const COMMUNITY_SUSPENSION_REASON_MAX = 500;
const COMMUNITY_SUSPENSION_MAX_DAYS = 365;
const COMMUNITY_DETECTION_VERSION = 'rules-v1';

/**
 * The one report taxonomy. `rule` names the official community rule the
 * category enforces, so a report, a warning and a violation all point at the
 * same policy line the member can read.
 */
function community_report_reasons(): array {
    return [
        'abuse'=>['label'=>'توهین و ناسزا','rule'=>2],
        'harassment'=>['label'=>'آزار و تهدید','rule'=>2],
        'spam'=>['label'=>'اسپم و تبلیغات نامرتبط','rule'=>3],
        'irrelevant'=>['label'=>'محتوای نامرتبط','rule'=>1],
        'privacy'=>['label'=>'انتشار اطلاعات شخصی','rule'=>4],
        'impersonation'=>['label'=>'جعل هویت','rule'=>6],
        'misleading'=>['label'=>'محتوای گمراه‌کننده','rule'=>8],
        'other'=>['label'=>'سایر موارد','rule'=>1],
    ];
}

function community_report_reason_label(string $code): string {
    return community_report_reasons()[$code]['label'] ?? 'سایر موارد';
}

/** The rule number a category enforces, or null for the catch-all. */
function community_report_reason_rule(string $code): ?int {
    $rule=community_report_reasons()[$code]['rule'] ?? null;
    return $code==='other' ? null : $rule;
}

/** The official rule text, read from the single rules source. */
function community_rule_text(int $number): ?string {
    $rules=community_rules();
    return $rules[$number-1] ?? null;
}

/** Report categories a detection rule can raise; every one is also reportable. */
function community_detection_categories(): array {
    return ['abuse','harassment','spam','irrelevant','privacy'];
}

/**
 * The configurable rule set. Each category holds weighted patterns; a match
 * adds its weight and the strongest category is queued. Patterns are phrases,
 * not topic words, so "این پست اسپم است" (a respectful complaint) does not
 * match, while an actual advertisement does.
 */
function community_moderation_rules(): array {
    return [
        'abuse'=>[
            'label'=>'توهین و ناسزا',
            'patterns'=>[
                ['key'=>'insult_common','pattern'=>'(احمق|ابله|خنگ|کودن|بی‌شعور|بیشعور|نادان|کثافت|آشغال|چرندگو)','weight'=>3],
                ['key'=>'insult_family','pattern'=>'(مادرت|پدرت|خانواده‌ات)\s+(رو|را)','weight'=>3],
                ['key'=>'curse','pattern'=>'(لعنت\s+به|مرگ\s+بر)','weight'=>2],
            ],
        ],
        'harassment'=>[
            'label'=>'آزار و تهدید',
            'patterns'=>[
                ['key'=>'threat_kill','pattern'=>'(می‌کشمت|میکشمت|خفه‌ات\s+می\s*کنم|بهت\s+حمله\s+می\s*کنم|پیدات\s+می\s*کنم)','weight'=>3],
                ['key'=>'threat_harm','pattern'=>'(تهدیدت\s+می\s*کنم|می\s*زنمت|آبرویت\s+را\s+می\s*برم|بیرونت\s+می\s*کنم)','weight'=>2],
            ],
        ],
        'spam'=>[
            'label'=>'اسپم و تبلیغات نامرتبط',
            'patterns'=>[
                ['key'=>'promo_link','pattern'=>'(کلیک\s+کنید|لینک\s+زیر|روی\s+لینک|به\s+کانال\s+ما|کانال\s+تلگرام|join\s+our\s+channel)','weight'=>2],
                ['key'=>'promo_code','pattern'=>'(کد\s+تخفیف|تخفیف\s+ویژه|فرصت\s+محدود|همین\s+حالا\s+ثبت\s*نام|همین\s+حالا\s+خرید)','weight'=>2],
                ['key'=>'short_link','pattern'=>'(t\.me/|bit\.ly/|tinyurl\.com/|cutt\.ly/|is\.gd/)','weight'=>3],
                ['key'=>'bulk_link','pattern'=>'(https?://\S+\s*){4,}','weight'=>3],
            ],
        ],
        'privacy'=>[
            'label'=>'انتشار اطلاعات شخصی',
            'patterns'=>[
                ['key'=>'iran_mobile','pattern'=>'(?<![0-9])09[0-9]{9}(?![0-9])','weight'=>3],
                ['key'=>'email','pattern'=>'[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}','weight'=>3],
                ['key'=>'iban','pattern'=>'IR[0-9]{24}','weight'=>3],
                ['key'=>'national_id','pattern'=>'(?<![0-9])[0-9]{10}(?![0-9])','weight'=>1],
            ],
        ],
    ];
}

/**
 * Scans one piece of text. Returns the strongest category with the keys that
 * matched, or null when nothing did. A score is a sum of rule weights, not a
 * model confidence, and the panel labels it that way.
 */
function community_moderation_scan_text(string $text): ?array {
    $text=trim($text);
    if ($text==='') return null;
    $best=null;
    foreach (community_moderation_rules() as $category=>$rule) {
        $matches=[];
        $score=0;
        foreach ($rule['patterns'] as $pattern) {
            if (@preg_match('~'.$pattern['pattern'].'~iu',$text)===1) {
                $matches[]=$pattern['key'];
                $score+=(int)$pattern['weight'];
            }
        }
        if ($matches && ($best===null || $score>$best['score'])) {
            $best=['category'=>$category,'matches'=>$matches,'score'=>$score];
        }
    }
    return $best;
}

/**
 * Queues one post or comment for review when a rule matches. It is called
 * after the content is already stored, and every failure is logged rather than
 * thrown: a broken detector must never stop a member from publishing.
 */
function community_moderation_flag_content(string $contentType,int $contentId): ?int {
    try {
        if ($contentType==='post') {
            $row=q('SELECT p.id,p.user_id,p.admin_account_id,p.title,p.body,p.created_at FROM community_posts p WHERE p.id=?',[$contentId])->fetch();
            if (!$row) return null;
            $postId=(int)$row['id'];
            $authorId=$row['user_id']!==null ? (int)$row['user_id'] : null;
            $text=(string)$row['title']."\n".(string)$row['body'];
            $authorAdmin=$row['admin_account_id']!==null;
        } else {
            $row=q('SELECT r.id,r.post_id,r.user_id,r.admin_account_id,r.body,r.created_at FROM community_replies r WHERE r.id=?',[$contentId])->fetch();
            if (!$row) return null;
            $postId=(int)$row['post_id'];
            $authorId=$row['user_id']!==null ? (int)$row['user_id'] : null;
            $text=(string)$row['body'];
            $authorAdmin=$row['admin_account_id']!==null;
        }
        // Management content is not scanned: the owner is the reviewer.
        if ($authorAdmin || $authorId===null) return null;
        // An already-reviewed record is never re-queued; a cleared flag means a
        // human already looked at this exact content.
        $existing=q('SELECT id FROM community_moderation_flags WHERE content_type=? AND content_id=?',[$contentType,$contentId])->fetchColumn();
        if ($existing) return (int)$existing;

        $scan=community_moderation_scan_text($text);
        if ($scan===null && $contentType==='post') {
            // A repeated body from the same author is spam even when every
            // phrase is ordinary. Three identical posts in a day is the signal.
            $repeats=(int)q('SELECT COUNT(*) FROM community_posts WHERE user_id=? AND body=? AND created_at>=?',[$authorId,(string)$row['body'],gmdate('Y-m-d H:i:s',time()-86400)])->fetchColumn();
            if ($repeats>=3) $scan=['category'=>'spam','matches'=>['duplicate_body'],'score'=>3];
        }
        if ($scan===null) return null;

        q('INSERT INTO community_moderation_flags(content_type,content_id,post_id,author_id,category,matches,score,method,method_version,state,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',[
            $contentType,$contentId,$postId,$authorId,$scan['category'],
            json_encode($scan['matches'],JSON_UNESCAPED_UNICODE),$scan['score'],
            'rules',COMMUNITY_DETECTION_VERSION,'queued',gmdate('Y-m-d H:i:s'),
        ]);
        $flagId=(int)db()->lastInsertId();
        community_moderation_audit(null,'community.flag.created','success',[
            'flag_id'=>$flagId,'content_type'=>$contentType,'content_id'=>$contentId,'category'=>$scan['category'],
        ]);
        return $flagId;
    } catch (Throwable $e) {
        error_log('Community detection failed: '.get_class($e));
        return null;
    }
}

/** The post id a comment lives in, for a report or a flag. */
function community_content_post_id(string $contentType,int $contentId): ?int {
    if ($contentType==='post') return $contentId>0 ? $contentId : null;
    $postId=q('SELECT post_id FROM community_replies WHERE id=?',[$contentId])->fetchColumn();
    return $postId!==false ? (int)$postId : null;
}

/**
 * The content a report points at, resolved against what a member may actually
 * see. A hidden, removed or missing target answers the same 404, so a guessed
 * id cannot be used to confirm that a hidden post exists.
 */
function community_report_target(string $contentType,int $contentId): array {
    if (!in_array($contentType,['post','comment'],true) || $contentId<=0) {
        throw new CommunityModerationError('محتوای انتخاب‌شده معتبر نیست.',404);
    }
    if ($contentType==='post') {
        $row=q("SELECT p.id,p.user_id,p.admin_account_id,p.title,p.body FROM community_posts p WHERE p.id=? AND p.status='published' AND p.deleted_at IS NULL",[$contentId])->fetch();
        if (!$row) throw new CommunityModerationError('این محتوا پیدا نشد یا دیگر در دسترس نیست.',404);
        return ['content_type'=>'post','content_id'=>(int)$row['id'],'post_id'=>(int)$row['id'],
            'author_id'=>$row['user_id']!==null ? (int)$row['user_id'] : null,
            'author_is_admin'=>$row['admin_account_id']!==null,
            'title'=>(string)$row['title'],'body'=>(string)$row['body']];
    }
    $row=q("SELECT r.id,r.post_id,r.user_id,r.admin_account_id,r.body,p.title FROM community_replies r INNER JOIN community_posts p ON p.id=r.post_id WHERE r.id=? AND r.deleted_at IS NULL AND p.status='published' AND p.deleted_at IS NULL",[$contentId])->fetch();
    if (!$row) throw new CommunityModerationError('این محتوا پیدا نشد یا دیگر در دسترس نیست.',404);
    return ['content_type'=>'comment','content_id'=>(int)$row['id'],'post_id'=>(int)$row['post_id'],
        'author_id'=>$row['user_id']!==null ? (int)$row['user_id'] : null,
        'author_is_admin'=>$row['admin_account_id']!==null,
        'title'=>(string)$row['title'],'body'=>(string)$row['body']];
}

/**
 * Files one report. Duplicate, rate limit, own content and a guessed id are all
 * refused here, so the form and a hand-crafted POST meet the same rules.
 */
function community_report_create(int $reporterId,string $contentType,int $contentId,string $reason,string $note): array {
    $reasons=community_report_reasons();
    if (!isset($reasons[$reason])) throw new CommunityModerationError('دلیل گزارش را انتخاب کنید.',422,['reason'=>'دلیل گزارش را انتخاب کنید.']);
    $note=trim($note);
    if (mb_strlen($note)>COMMUNITY_REPORT_NOTE_MAX) throw new CommunityModerationError('توضیحات حداکثر '.fa(COMMUNITY_REPORT_NOTE_MAX).' نویسه است.',422,['note'=>'توضیحات بیش از حد بلند است.']);

    $target=community_report_target($contentType,$contentId);
    if ($target['author_id']!==null && $target['author_id']===$reporterId) {
        throw new CommunityModerationError('گزارش محتوای خودتان معنا ندارد.',422);
    }

    $existing=q('SELECT id,status FROM community_reports WHERE reporter_id=? AND content_type=? AND content_id=?',[$reporterId,$contentType,$contentId])->fetch();
    if ($existing) {
        return ['ok'=>true,'duplicate'=>true,'report_id'=>(int)$existing['id'],'status'=>(string)$existing['status']];
    }

    $now=time();
    $hourly=(int)q('SELECT COUNT(*) FROM community_reports WHERE reporter_id=? AND created_at>=?',[$reporterId,gmdate('Y-m-d H:i:s',$now-3600)])->fetchColumn();
    $daily=(int)q('SELECT COUNT(*) FROM community_reports WHERE reporter_id=? AND created_at>=?',[$reporterId,gmdate('Y-m-d H:i:s',$now-86400)])->fetchColumn();
    if ($hourly>=COMMUNITY_REPORT_HOURLY || $daily>=COMMUNITY_REPORT_DAILY) {
        throw new CommunityModerationError('در بازهٔ کوتاه گزارش‌های زیادی ثبت کرده‌اید؛ کمی بعد دوباره تلاش کنید.',429);
    }

    $created=gmdate('Y-m-d H:i:s',$now);
    q('INSERT INTO community_reports(content_type,content_id,post_id,reporter_id,author_id,reason,note,status,created_at) VALUES (?,?,?,?,?,?,?,?,?)',[
        $contentType,$contentId,$target['post_id'],$reporterId,$target['author_id'],$reason,$note,'new',$created,
    ]);
    $reportId=(int)db()->lastInsertId();
    community_moderation_audit(null,'community.report.created','success',[
        'report_id'=>$reportId,'content_type'=>$contentType,'content_id'=>$contentId,'reporter_id'=>$reporterId,'reason'=>$reason,
    ]);
    return ['ok'=>true,'duplicate'=>false,'report_id'=>$reportId,'status'=>'new'];
}

/** How many reports one piece of content has collected, and in which states. */
function community_report_content_counts(string $contentType,int $contentId): array {
    $rows=q('SELECT status,COUNT(*) AS n FROM community_reports WHERE content_type=? AND content_id=? GROUP BY status',[$contentType,$contentId])->fetchAll();
    $counts=['new'=>0,'reviewing'=>0,'confirmed'=>0,'rejected'=>0,'total'=>0];
    foreach ($rows as $row) {
        $status=(string)$row['status'];
        $counts[$status]=(int)$row['n'];
        $counts['total']+=(int)$row['n'];
    }
    return $counts;
}

/* -------------------------------------------------------------------------
 * Account enforcement
 * ---------------------------------------------------------------------- */

/**
 * The suspension that currently applies to an account, or null.
 *
 * A dated suspension is active while ends_at is in the future; once it passes,
 * the account is treated as active on every read even if the stored status has
 * not been swept yet. An indefinite suspension (ends_at NULL) is the owner's
 * block from the users module and never expires by itself.
 */
function community_user_suspension(int $userId): ?array {
    $row=q('SELECT id,status,suspended_at,suspended_reason,suspended_until FROM users WHERE id=?',[$userId])->fetch();
    if (!$row || (string)$row['status']!=='suspended') return null;
    $until=$row['suspended_until']!==null ? (string)$row['suspended_until'] : null;
    if ($until!==null && strtotime($until.' UTC')<=time()) return null;
    return [
        'indefinite'=>$until===null,
        'reason'=>(string)($row['suspended_reason'] ?? ''),
        'starts_at'=>$row['suspended_at']!==null ? (string)$row['suspended_at'] : null,
        'ends_at'=>$until,
    ];
}

/** Throws the one refusal every write path uses while a suspension is active. */
function community_user_require_active(int $userId,string $action='ارسال محتوای جدید یا تعامل با انجمن'): void {
    $suspension=community_user_suspension($userId);
    if ($suspension===null) return;
    $when=$suspension['ends_at']!==null
        ? ' پایان تعلیق: '.jdate($suspension['ends_at']).'.'
        : '';
    throw new CommunityModerationError('حساب شما تعلیق شده است و امکان '.$action.' را ندارد.'.$when,403);
}

/** The member-facing sentence for their own suspension, with no internal detail. */
function community_suspension_notice(int $userId): ?array {
    $suspension=community_user_suspension($userId);
    if ($suspension===null) return null;
    return [
        'reason'=>$suspension['reason']!=='' ? $suspension['reason'] : 'نقض قوانین انجمن',
        'starts_at'=>$suspension['starts_at'],
        'ends_at'=>$suspension['ends_at'],
    ];
}

/**
 * Closes every dated suspension whose end has passed and whose account is still
 * marked suspended. Called when a moderation page or the users module renders,
 * so the stored status converges without anyone pressing a button. Each expiry
 * is audited once; the UPDATE guard makes a second run a no-op.
 */
function community_suspension_sweep(): int {
    try {
        $now=gmdate('Y-m-d H:i:s');
        $due=q("SELECT id,user_id FROM community_suspensions WHERE lifted_at IS NULL AND ends_at IS NOT NULL AND ends_at<=? AND id=(SELECT MAX(s2.id) FROM community_suspensions s2 WHERE s2.user_id=community_suspensions.user_id AND s2.lifted_at IS NULL)",[$now])->fetchAll();
        $closed=0;
        foreach ($due as $row) {
            $userId=(int)$row['user_id'];
            $updated=q("UPDATE users SET status='active',suspended_at=NULL,suspended_reason=NULL,suspended_by=NULL,suspended_until=NULL WHERE id=? AND status='suspended' AND suspended_until IS NOT NULL AND suspended_until<=?",[$userId,$now]);
            if ($updated->rowCount()!==1) continue;
            community_moderation_audit(null,'community.suspension.expired','success',['user_id'=>$userId,'suspension_id'=>(int)$row['id']]);
            $closed++;
        }
        return $closed;
    } catch (Throwable $e) {
        error_log('Suspension sweep failed: '.get_class($e));
        return 0;
    }
}

/** active | expired | lifted — the three states the panel filters on. */
function community_suspension_state(array $row): string {
    if ($row['lifted_at']!==null) return 'lifted';
    if ($row['ends_at']===null) return 'active';
    return strtotime((string)$row['ends_at'].' UTC')>time() ? 'active' : 'expired';
}

function community_suspension_state_label(string $state): array {
    return match ($state) {
        'active'=>['label'=>'تعلیق فعال','tone'=>'err'],
        'expired'=>['label'=>'تعلیق منقضی‌شده','tone'=>'neutral'],
        'lifted'=>['label'=>'رفع‌شده','tone'=>'ok'],
        default=>['label'=>'نامشخص','tone'=>'neutral'],
    };
}

/* -------------------------------------------------------------------------
 * Writes
 * ---------------------------------------------------------------------- */

/**
 * The audit row for a moderation event. Admin actions name the account; a
 * member action or an automatic expiry has no admin account and is stored with
 * a NULL account_id, which the log already allows. Detail never carries a
 * password, a token or the full content text.
 */
function community_moderation_audit(?int $adminId,string $event,string $outcome,array $detail): void {
    try {
        $json=json_encode($detail,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        q('INSERT INTO admin_audit_log(account_id,event,outcome,ip_hash,user_agent_hash,detail,created_at) VALUES (?,?,?,?,?,?,?)',[
            $adminId,$event,$outcome,
            function_exists('admin_client_hash') ? admin_client_hash() : '',
            function_exists('admin_user_agent_hash') ? admin_user_agent_hash() : '',
            is_string($json) ? mb_substr($json,0,500) : null,time(),
        ]);
    } catch (Throwable $e) {
        error_log('Moderation audit write failed: '.get_class($e));
    }
}

function community_violation_record(int $adminId,int $userId,string $category,?string $contentType,?int $contentId,?int $postId,string $source,?int $reportId,?int $flagId,string $note=''): int {
    q('INSERT INTO community_violations(user_id,category,content_type,content_id,post_id,source,report_id,flag_id,note,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',[
        $userId,$category,$contentType,$contentId,$postId,$source,$reportId,$flagId,mb_substr(trim($note),0,500),$adminId,gmdate('Y-m-d H:i:s'),
    ]);
    $id=(int)db()->lastInsertId();
    community_moderation_audit($adminId,'community.violation.recorded','success',[
        'violation_id'=>$id,'user_id'=>$userId,'category'=>$category,'source'=>$source,'report_id'=>$reportId,'flag_id'=>$flagId,
    ]);
    return $id;
}

/**
 * Confirms or rejects a report. A decision needs a reason; a report already
 * decided is refused rather than overwritten, so two owners clicking at once
 * cannot leave two different outcomes. Confirming writes the violation.
 */
function community_report_decide(int $adminId,int $reportId,string $decision,string $reason): array {
    if (!in_array($decision,['reviewing','confirmed','rejected'],true)) {
        return ['ok'=>false,'code'=>'invalid','error'=>'تصمیم انتخاب‌شده معتبر نیست.'];
    }
    $reason=trim($reason);
    if ($decision!=='reviewing' && mb_strlen($reason)<5) {
        return ['ok'=>false,'code'=>'invalid','error'=>'دلیل تصمیم را بنویسید (حداقل ۵ نویسه).'];
    }
    if (mb_strlen($reason)>500) {
        return ['ok'=>false,'code'=>'invalid','error'=>'دلیل تصمیم حداکثر ۵۰۰ نویسه است.'];
    }
    $report=q('SELECT id,content_type,content_id,post_id,status,reason,reporter_id,author_id FROM community_reports WHERE id=?',[$reportId])->fetch();
    if (!$report) return ['ok'=>false,'code'=>'not_found','error'=>'گزارش پیدا نشد.'];
    if (in_array((string)$report['status'],['confirmed','rejected'],true)) {
        return ['ok'=>false,'code'=>'state','error'=>'این گزارش قبلاً بسته شده است.'];
    }

    $db=db();
    $db->beginTransaction();
    try {
        $now=gmdate('Y-m-d H:i:s');
        $decided=$decision==='reviewing' ? null : $now;
        $updated=q('UPDATE community_reports SET status=?,decision_reason=?,decided_by=?,decided_at=?,updated_at=? WHERE id=? AND status IN (?,?)',[
            $decision,$reason!=='' ? $reason : null,$decision==='reviewing' ? null : $adminId,$decided,$now,$reportId,'new','reviewing',
        ]);
        if ($updated->rowCount()!==1) {
            $db->rollBack();
            return ['ok'=>false,'code'=>'state','error'=>'وضعیت گزارش تغییر کرده بود؛ صفحه را دوباره بارگذاری کنید.'];
        }
        $violationId=null;
        if ($decision==='confirmed') {
            // The author stored with the report is used, not a fresh lookup: the
            // content may have been removed since, and the infraction still stands.
            if ($report['author_id']!==null) {
                $violationId=community_violation_record($adminId,(int)$report['author_id'],(string)$report['reason'],
                    (string)$report['content_type'],(int)$report['content_id'],(int)$report['post_id'],'report',$reportId,null,$reason);
            }
        }
        community_moderation_audit($adminId,'community.report.'.$decision,'success',[
            'report_id'=>$reportId,'content_type'=>(string)$report['content_type'],'content_id'=>(int)$report['content_id'],
            'violation_id'=>$violationId,
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Report decision failed: '.get_class($e));
        return ['ok'=>false,'code'=>'failed','error'=>'ثبت تصمیم انجام نشد. دوباره تلاش کنید.'];
    }
    return ['ok'=>true,'code'=>$decision,'violation_id'=>$violationId];
}

/** Confirms or clears a queued detection. Confirming writes the violation. */
function community_flag_decide(int $adminId,int $flagId,string $decision,string $note): array {
    if (!in_array($decision,['cleared','confirmed'],true)) {
        return ['ok'=>false,'code'=>'invalid','error'=>'تصمیم انتخاب‌شده معتبر نیست.'];
    }
    $flag=q('SELECT id,content_type,content_id,post_id,author_id,category,state FROM community_moderation_flags WHERE id=?',[$flagId])->fetch();
    if (!$flag) return ['ok'=>false,'code'=>'not_found','error'=>'مورد پیدا نشد.'];
    if ((string)$flag['state']!=='queued') return ['ok'=>false,'code'=>'state','error'=>'این مورد قبلاً بررسی شده است.'];

    $db=db();
    $db->beginTransaction();
    try {
        $updated=q('UPDATE community_moderation_flags SET state=?,reviewed_by=?,reviewed_at=?,review_note=?,updated_at=? WHERE id=? AND state=?',[
            $decision,$adminId,gmdate('Y-m-d H:i:s'),mb_substr(trim($note),0,500),gmdate('Y-m-d H:i:s'),$flagId,'queued',
        ]);
        if ($updated->rowCount()!==1) {
            $db->rollBack();
            return ['ok'=>false,'code'=>'state','error'=>'وضعیت مورد تغییر کرده بود؛ صفحه را دوباره بارگذاری کنید.'];
        }
        $violationId=null;
        if ($decision==='confirmed' && $flag['author_id']!==null) {
            $violationId=community_violation_record($adminId,(int)$flag['author_id'],(string)$flag['category'],
                (string)$flag['content_type'],(int)$flag['content_id'],(int)$flag['post_id'],'detection',null,$flagId,trim($note));
        }
        community_moderation_audit($adminId,'community.flag.'.$decision,'success',[
            'flag_id'=>$flagId,'content_type'=>(string)$flag['content_type'],'content_id'=>(int)$flag['content_id'],'violation_id'=>$violationId,
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Flag decision failed: '.get_class($e));
        return ['ok'=>false,'code'=>'failed','error'=>'ثبت تصمیم انجام نشد. دوباره تلاش کنید.'];
    }
    return ['ok'=>true,'code'=>$decision,'violation_id'=>$violationId];
}

function community_warning_issue(int $adminId,int $userId,string $category,string $reason,?int $violationId=null,?int $reportId=null): array {
    if (!isset(community_report_reasons()[$category])) return ['ok'=>false,'code'=>'invalid','error'=>'دلیل اخطار را انتخاب کنید.'];
    $reason=trim($reason);
    if (mb_strlen($reason)<COMMUNITY_WARNING_REASON_MIN) return ['ok'=>false,'code'=>'invalid','error'=>'متن اخطار را بنویسید (حداقل '.fa(COMMUNITY_WARNING_REASON_MIN).' نویسه).'];
    if (mb_strlen($reason)>COMMUNITY_WARNING_REASON_MAX) return ['ok'=>false,'code'=>'invalid','error'=>'متن اخطار حداکثر '.fa(COMMUNITY_WARNING_REASON_MAX).' نویسه است.'];
    $user=q('SELECT id,role FROM users WHERE id=?',[$userId])->fetch();
    if (!$user) return ['ok'=>false,'code'=>'not_found','error'=>'کاربر پیدا نشد.'];
    if ((string)$user['role']!=='student') return ['ok'=>false,'code'=>'forbidden','error'=>'اخطار فقط برای حساب دانشجویان ثبت می‌شود.'];

    q('INSERT INTO community_warnings(user_id,category,reason,violation_id,report_id,issued_by,created_at) VALUES (?,?,?,?,?,?,?)',[
        $userId,$category,$reason,$violationId,$reportId,$adminId,gmdate('Y-m-d H:i:s'),
    ]);
    $id=(int)db()->lastInsertId();
    community_moderation_audit($adminId,'community.warning.issued','success',['warning_id'=>$id,'user_id'=>$userId,'category'=>$category,'report_id'=>$reportId]);
    return ['ok'=>true,'code'=>'warned','warning_id'=>$id];
}

/**
 * Starts a dated suspension. The account row keeps its single status column;
 * the history row keeps the dates and the reason so lifting it later does not
 * erase what happened. An indefinite block is never started here.
 */
function community_suspension_start(int $adminId,int $userId,string $category,string $reason,string $note,int $days,?int $reportId=null,?int $violationId=null): array {
    if (!isset(community_report_reasons()[$category])) return ['ok'=>false,'code'=>'invalid','error'=>'دلیل تعلیق را انتخاب کنید.'];
    $reason=trim($reason);
    if (mb_strlen($reason)<COMMUNITY_SUSPENSION_REASON_MIN) return ['ok'=>false,'code'=>'invalid','error'=>'دلیل تعلیق را بنویسید (حداقل '.fa(COMMUNITY_SUSPENSION_REASON_MIN).' نویسه).'];
    if (mb_strlen($reason)>COMMUNITY_SUSPENSION_REASON_MAX) return ['ok'=>false,'code'=>'invalid','error'=>'دلیل تعلیق حداکثر '.fa(COMMUNITY_SUSPENSION_REASON_MAX).' نویسه است.'];
    if ($days<1 || $days>COMMUNITY_SUSPENSION_MAX_DAYS) return ['ok'=>false,'code'=>'invalid','error'=>'مدت تعلیق باید بین ۱ تا '.fa(COMMUNITY_SUSPENSION_MAX_DAYS).' روز باشد.'];
    $user=q('SELECT id,role,status FROM users WHERE id=?',[$userId])->fetch();
    if (!$user) return ['ok'=>false,'code'=>'not_found','error'=>'کاربر پیدا نشد.'];
    if ((string)$user['role']!=='student') return ['ok'=>false,'code'=>'forbidden','error'=>'تعلیق فقط برای حساب دانشجویان اعمال می‌شود.'];
    if (community_user_suspension($userId)!==null) return ['ok'=>false,'code'=>'state','error'=>'این حساب از قبل تعلیق فعال دارد.'];

    $db=db();
    $db->beginTransaction();
    try {
        $now=time();
        $starts=gmdate('Y-m-d H:i:s',$now);
        $ends=gmdate('Y-m-d H:i:s',$now+$days*86400);
        $updated=q("UPDATE users SET status='suspended',suspended_at=?,suspended_reason=?,suspended_by=?,suspended_until=? WHERE id=? AND status='active'",[
            $starts,$reason,$adminId,$ends,$userId,
        ]);
        if ($updated->rowCount()!==1) {
            $db->rollBack();
            return ['ok'=>false,'code'=>'state','error'=>'وضعیت حساب تغییر کرده بود؛ صفحه را دوباره بارگذاری کنید.'];
        }
        q('INSERT INTO community_suspensions(user_id,category,reason,note,starts_at,ends_at,created_by,report_id,violation_id,created_at) VALUES (?,?,?,?,?,?,?,?,?,?)',[
            $userId,$category,$reason,mb_substr(trim($note),0,500),$starts,$ends,$adminId,$reportId,$violationId,$starts,
        ]);
        $suspensionId=(int)db()->lastInsertId();
        community_moderation_audit($adminId,'community.suspension.started','success',[
            'suspension_id'=>$suspensionId,'user_id'=>$userId,'category'=>$category,'ends_at'=>$ends,'report_id'=>$reportId,
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Suspension start failed: '.get_class($e));
        return ['ok'=>false,'code'=>'failed','error'=>'تعلیق حساب انجام نشد. دوباره تلاش کنید.'];
    }
    return ['ok'=>true,'code'=>'suspended','suspension_id'=>$suspensionId,'ends_at'=>$ends];
}

/** Lifts one suspension. History is kept; only the account row returns to active. */
function community_suspension_lift(int $adminId,int $suspensionId,string $reason): array {
    $reason=trim($reason);
    if (mb_strlen($reason)<5) return ['ok'=>false,'code'=>'invalid','error'=>'دلیل رفع تعلیق را بنویسید (حداقل ۵ نویسه).'];
    if (mb_strlen($reason)>500) return ['ok'=>false,'code'=>'invalid','error'=>'دلیل رفع تعلیق حداکثر ۵۰۰ نویسه است.'];
    $row=q('SELECT id,user_id,ends_at,lifted_at FROM community_suspensions WHERE id=?',[$suspensionId])->fetch();
    if (!$row) return ['ok'=>false,'code'=>'not_found','error'=>'سابقهٔ تعلیق پیدا نشد.'];
    if ($row['lifted_at']!==null) return ['ok'=>false,'code'=>'state','error'=>'این تعلیق قبلاً رفع شده است.'];
    if ($row['ends_at']!==null && strtotime((string)$row['ends_at'].' UTC')<=time()) {
        return ['ok'=>false,'code'=>'state','error'=>'این تعلیق به‌طور خودکار منقضی شده است.'];
    }

    $db=db();
    $db->beginTransaction();
    try {
        $now=gmdate('Y-m-d H:i:s');
        $updated=q('UPDATE community_suspensions SET lifted_at=?,lifted_by=?,lift_reason=? WHERE id=? AND lifted_at IS NULL',[$now,$adminId,$reason,$suspensionId]);
        if ($updated->rowCount()!==1) {
            $db->rollBack();
            return ['ok'=>false,'code'=>'state','error'=>'این تعلیق هم‌زمان رفع شده بود.'];
        }
        q("UPDATE users SET status='active',suspended_at=NULL,suspended_reason=NULL,suspended_by=NULL,suspended_until=NULL WHERE id=? AND status='suspended'",[(int)$row['user_id']]);
        community_moderation_audit($adminId,'community.suspension.lifted','success',['suspension_id'=>$suspensionId,'user_id'=>(int)$row['user_id']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Suspension lift failed: '.get_class($e));
        return ['ok'=>false,'code'=>'failed','error'=>'رفع تعلیق انجام نشد. دوباره تلاش کنید.'];
    }
    return ['ok'=>true,'code'=>'lifted'];
}

/**
 * Scans recent content that has never been queued. Bounded and manual: it is
 * an owner-triggered pass over a fixed number of rows, not a crawler, and it
 * only creates queue entries — it never touches the content itself.
 */
function community_moderation_scan_recent(int $adminId,int $limit=200): array {
    $limit=max(1,min(500,$limit));
    $posts=q('SELECT p.id FROM community_posts p WHERE p.user_id IS NOT NULL AND p.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM community_moderation_flags f WHERE f.content_type=? AND f.content_id=p.id) ORDER BY p.id DESC LIMIT '.$limit,['post'])->fetchAll(PDO::FETCH_COLUMN);
    $comments=q('SELECT r.id FROM community_replies r WHERE r.user_id IS NOT NULL AND r.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM community_moderation_flags f WHERE f.content_type=? AND f.content_id=r.id) ORDER BY r.id DESC LIMIT '.$limit,['comment'])->fetchAll(PDO::FETCH_COLUMN);
    $scanned=0;
    $queued=0;
    foreach ($posts as $id) { $scanned++; if (community_moderation_flag_content('post',(int)$id)!==null) $queued++; }
    foreach ($comments as $id) { $scanned++; if (community_moderation_flag_content('comment',(int)$id)!==null) $queued++; }
    community_moderation_audit($adminId,'community.detection.run','success',['scanned'=>$scanned,'queued'=>$queued]);
    return ['scanned'=>$scanned,'queued'=>$queued];
}

/** Human labels for the rule keys stored with a detection. */
function community_moderation_match_label(string $key): string {
    $labels=[
        'insult_common'=>'توهین صریح','insult_family'=>'توهین به خانواده','curse'=>'نفرین',
        'threat_kill'=>'تهدید به آسیب','threat_harm'=>'تهدید و آزار',
        'promo_link'=>'دعوت تبلیغاتی','promo_code'=>'کد/پیشنهاد تبلیغاتی','short_link'=>'لینک کوتاه‌شده','bulk_link'=>'چند لینک پشت‌سرهم','duplicate_body'=>'تکرار غیرعادی متن',
        'iran_mobile'=>'شمارهٔ موبایل','email'=>'نشانی ایمیل','iban'=>'شمارهٔ شبا','national_id'=>'عدد شناسه‌مانند',
    ];
    return $labels[$key] ?? $key;
}
