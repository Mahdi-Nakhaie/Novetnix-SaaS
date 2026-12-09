<?php
declare(strict_types=1);

// Central entitlement layer. Every capability check goes through here so a
// plan's limits live in exactly one place (PLANS in src/data.php) and cannot
// drift between the pricing pages and the server-side guards.

function entitlement_plan(?array $user): string {
    if (!$user || empty($user['id'])) return 'free';
    return plan_for($user);
}
function entitlement_rank(string $plan): int {
    return (int)(PLANS[$plan]['rank'] ?? 0);
}
function entitlement_at_least(string $plan, string $required): bool {
    return entitlement_rank($plan) >= entitlement_rank($required);
}
// Quotas are plan-scoped and read straight from configuration.
function entitlement_quota(string $plan, string $key): int {
    return (int)(PLANS[$plan]['quotas'][$key] ?? 0);
}
function entitlement_workspace(string $plan, string $capability): mixed {
    return PLANS[$plan]['workspace'][$capability] ?? false;
}
function entitlement_sla_hours(string $plan): int {
    return (int)(PLANS[$plan]['sla_hours'] ?? 0);
}
// The paid period every new subscription gets, in days. One definition feeds
// both the expiry writer and the plan API.
function entitlement_period_days(?string $plan=null): int {
    return $plan!==null && $plan==='free' ? 0 : BILLING_PERIOD_DAYS;
}
// UTC timestamp a subscription bought now would expire at.
function entitlement_period_end(int $fromTimestamp): string {
    return gmdate('Y-m-d H:i:s',$fromTimestamp+BILLING_PERIOD_DAYS*86400);
}

// --- Public plan catalogue ------------------------------------------------
// The shape the storefront and any client reads: only the plans that are for
// sale, with price, currency and period coming from the backend constants, so
// no frontend has to hardcode a figure or a duration.
function entitlement_plan_catalogue(): array {
    $out=[];
    foreach (['free','pro'] as $id) {
        if (!isset(PLANS[$id])) continue;
        $plan=PLANS[$id];
        $out[]=[
            'id'=>$id,
            'name'=>$plan['name'],
            'price'=>['amount'=>(int)$plan['price'],'currency'=>'IRR','display_unit'=>'toman'],
            'period_days'=>entitlement_period_days($id),
            'purchasable'=>function_exists('plan_is_purchasable') ? plan_is_purchasable($id) : false,
            'summary'=>$plan['summary'],
            'features'=>array_values(plan_features($id)),
            'quotas'=>$plan['quotas'],
        ];
    }
    return $out;
}
// The signed-in account's own state; never carries another user's data.
function entitlement_account_summary(?array $user): array {
    $current=entitlement_current($user);
    return [
        'plan'=>$current['plan'],
        'subscription'=>$current['subscription'],
        'grant'=>$current['grant'],
        'period_days'=>entitlement_period_days($current['plan']),
    ];
}
// The full picture a subscription screen needs: the effective plan, the stored
// subscription row (plan, status, start and end) when one exists, and an
// explicit state the UI can branch on. `expires_at` is only present when a real
// subscription row exists, so the panel never shows an invented date.
function entitlement_subscription_state(?array $user): array {
    $plan=entitlement_effective_plan($user);
    $row=null;
    if ($user && !empty($user['id'])) {
        $row=q('SELECT plan,status,starts_at,expires_at FROM subscriptions WHERE user_id=? ORDER BY expires_at DESC, id DESC LIMIT 1',[(int)$user['id']])->fetch() ?: null;
    }
    if ($row && !isset(PLANS[$row['plan']])) { $row['plan_known']=false; } elseif ($row) { $row['plan_known']=true; }
    $activeRow=null; $expiredRow=null;
    if ($row && ($row['status']??'')==='active') {
        if ((string)$row['expires_at']>gmdate('Y-m-d H:i:s')) $activeRow=$row; else $expiredRow=$row;
    } elseif ($row) { $expiredRow=$row; }
    $state = $activeRow ? ($plan==='pro' ? 'pro_active' : 'free_active')
        : ($expiredRow ? 'expired' : 'none');
    $expiry=$activeRow['expires_at'] ?? null;
    return [
        'plan'=>$plan,
        'state'=>$state,
        'subscription'=>$activeRow ? ['plan'=>$activeRow['plan'],'status'=>$activeRow['status'],'starts_at'=>$activeRow['starts_at'],'expires_at'=>$activeRow['expires_at']] : null,
        'expired'=>$expiredRow ? ['plan'=>$expiredRow['plan'],'status'=>$expiredRow['status'],'expires_at'=>$expiredRow['expires_at']] : null,
        'expires_at'=>($expiry!==null && $expiry>gmdate('Y-m-d H:i:s')) ? $expiry : null,
        'period_days'=>entitlement_period_days($plan),
        'grant'=>entitlement_grant($user),
    ];
}

// --- Capability levels ----------------------------------------------------
// The pricing table describes features as levels (پایه/کامل/محدود/ندارد). The
// server compares against the same levels so it never enforces something other
// than what the plan advertises.
const ENTITLEMENT_LEVELS = ['none'=>0,'basic'=>1,'limited'=>2,'full'=>3];
function entitlement_level(string $level): int {
    return ENTITLEMENT_LEVELS[$level] ?? 0;
}
function entitlement_workspace_level(string $plan,string $feature): string {
    $level=PLANS[$plan]['levels'][$feature] ?? 'none';
    return isset(ENTITLEMENT_LEVELS[$level]) ? $level : 'none';
}
function entitlement_feature(?array $user,string $feature): string {
    return entitlement_workspace_level(entitlement_effective_plan($user),$feature);
}
function entitlement_has(?array $user,string $feature,string $min='basic'): bool {
    return entitlement_level(entitlement_feature($user,$feature))>=entitlement_level($min);
}
// The whole plan table as levels, for a page that renders capabilities.
function entitlement_workspace_matrix(string $plan): array {
    return PLANS[$plan]['levels'] ?? [];
}

// --- Courses -------------------------------------------------------------
// A paid course purchase is independent of a subscription: the purchase row is
// the entitlement and is never removed when a subscription lapses. Buying a
// plan must never unlock a paid course, so only the purchase row (or a free
// course) grants access here.
function entitlement_course_tier(string $slug): string {
    return COURSE_TIERS[$slug] ?? 'pro';
}
function entitlement_course_purchased(?array $user, string $slug): bool {
    if (!$user || empty($user['id'])) return false;
    return (bool)q('SELECT 1 FROM course_purchases WHERE user_id=? AND course_slug=?',[(int)$user['id'],$slug])->fetchColumn();
}
function entitlement_can_course(?array $user, string $slug): bool {
    if (entitlement_course_tier($slug)==='free') return true;
    if (!$user || empty($user['id'])) return false;
    return entitlement_course_purchased($user,$slug);
}
// Holding a course is the rule the cards and the workspace already use: an
// enrolment or a purchase. A learner who was enrolled without buying has the
// lessons, so the course page must not tell them to buy it and the review form
// must not refuse them.
function entitlement_holds_course(?array $user, string $slug): bool {
    if (entitlement_can_course($user,$slug)) return true;
    if (!$user || empty($user['id'])) return false;
    return (bool)q('SELECT 1 FROM enrollments WHERE user_id=? AND course_slug=?',[(int)$user['id'],$slug])->fetchColumn();
}

// The policy table: the from-zero and beginner levels are open to every
// account; intermediate, applied, advanced and specialised ones need Pro. This
// is the same boundary the plan table advertises, so a project is never free on
// one page and Pro on another.
function entitlement_tier_for_level(string $level): ?string {
    return match($level) {
        'از صفر', 'مقدماتی' => 'free',
        'متوسط', 'کاربردی', 'پیشرفته', 'تخصصی' => 'pro',
        default => null,
    };
}
// --- Projects ------------------------------------------------------------
// The required tier is stored per project by the administrator. When no row
// exists the catalogue decides: the per-index table first, so the projects that
// already had a policy keep it, then the catalogue's own `access_plan`, then the
// project's level. A project can never be advertised as free while the server
// asks for Pro.
function entitlement_project_tier(int $catalogIndex): ?string {
    static $cache=[];
    if (array_key_exists($catalogIndex,$cache)) return $cache[$catalogIndex];
    $tier=q('SELECT min_plan FROM project_access WHERE catalog_index=?',[$catalogIndex])->fetchColumn();
    if (!$tier) $tier=PROJECT_TIERS[$catalogIndex] ?? null;
    if (!$tier) $tier=PROJECTS[$catalogIndex]['access_plan'] ?? null;
    if (!$tier) $tier=entitlement_tier_for_level((string)(PROJECTS[$catalogIndex]['level'] ?? ''));
    if (!$tier) $tier='pro';
    return $cache[$catalogIndex]=is_string($tier) && isset(PLANS[$tier]) ? $tier : 'pro';
}
// A locked project is one the account cannot open yet; the card names the plan
// it needs instead of hiding the work behind a button that would only fail.
function entitlement_project_locked(?array $user,int $catalogIndex): bool {
    return !entitlement_can_project($user,$catalogIndex);
}
function entitlement_can_project(?array $user, int $catalogIndex): bool {
    $tier=entitlement_project_tier($catalogIndex);
    if ($tier==='free') return true;
    if (!$user || empty($user['id'])) return false;
    return entitlement_at_least(entitlement_effective_plan($user), $tier);
}

// --- Workspace capabilities ---------------------------------------------
// A feature is only reported as available when both the plan grants it and the
// runtime actually supports it; never advertise an unimplemented capability.
// Multi-file execution: Free has none, Silver and above have it in full, and
// Bronze's ceiling is an operator setting. A null ceiling means "no limit
// beyond the project's own file count", never a guessed number.
function entitlement_multi_file_limit(?array $user): ?int {
    $plan=entitlement_effective_plan($user);
    if (entitlement_at_least($plan,'pro')) return null;
    if (!entitlement_workspace($plan,'multi_file')) return 0;
    $raw=trim((string)q("SELECT svalue FROM settings WHERE skey='workspace_multi_file_limit'")->fetchColumn());
    return preg_match('/^[0-9]{1,3}$/D',$raw) && (int)$raw>0 ? (int)$raw : null;
}
// A run needs a second file to be considered multi-file at all.
function entitlement_multi_file_detail(?array $user,int $files): array {
    $limit=entitlement_multi_file_limit($user);
    return ['granted'=>$limit!==0,'limit'=>$limit,'files'=>$files,'multi_file'=>$files>1,'blocked'=>$files>1 && $limit!==null && $files>$limit];
}
function entitlement_workspace_capabilities(?array $user): array {
    $plan=entitlement_effective_plan($user);
    return [
        'editor'=>entitlement_feature($user,'editor'),
        'terminal'=>entitlement_has($user,'terminal') && ws_runner_ready(),
        'execution'=>entitlement_has($user,'execution') && ws_runner_ready(),
        'history'=>entitlement_has($user,'run_history'),
        'projects'=>entitlement_quota($plan,'projects'),
        'multi_file'=>entitlement_has($user,'multi_file','limited'),
        'versions'=>entitlement_versions_enabled($user),
        'concurrency'=>entitlement_quota($plan,'concurrent_runs'),
        'run_per_5h'=>entitlement_quota($plan,'run_per_5h'),
    ];
}

// --- Temporary grants ------------------------------------------------------
// An administrator may lift an account to a higher plan until a deadline.
// The grant is stored in the existing entitlement_settings table as
// `grant:<user id>` = `<plan>|<expires at UTC>`, so no parallel subscription
// row is created and the regular subscriptions table stays authoritative.
const ENTITLEMENT_GRANT_ROW_TABLE = 'entitlement_settings';
function entitlement_grant_key(int $userId): string {
    return 'grant:'.$userId;
}
// The cache lives for one request only; a write through grant_set/clear
// bumps the generation so the same request sees the change immediately.
function entitlement_grant(?array $user): ?array {
    if (!$user || empty($user['id'])) return null;
    static $cache=[], $generation=-1;
    $current=(int)($GLOBALS['entitlement_grant_generation'] ?? 0);
    if ($generation!==$current) { $cache=[]; $generation=$current; }
    $id=(int)$user['id'];
    if (array_key_exists($id,$cache)) return $cache[$id];
    $raw=trim((string)q('SELECT svalue FROM '.ENTITLEMENT_GRANT_ROW_TABLE.' WHERE skey=?',[entitlement_grant_key($id)])->fetchColumn());
    $grant=null;
    if ($raw!=='' && preg_match('/^([a-z]+)\|([0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2})$/D',$raw,$m) && isset(PLANS[$m[1]]) && $m[2]>gmdate('Y-m-d H:i:s')) {
        $grant=['plan'=>$m[1],'expires_at'=>$m[2]];
    }
    return $cache[$id]=$grant;
}
// The plan that actually applies: the subscription plan, or the higher of it
// and an unexpired temporary grant. A grant only ever raises a plan.
function entitlement_effective_plan(?array $user): string {
    $plan=entitlement_plan($user);
    $grant=entitlement_grant($user);
    if ($grant!==null && entitlement_at_least($grant['plan'],$plan)) return $grant['plan'];
    return $plan;
}
function entitlement_current(?array $user): array {
    $subscription=entitlement_plan($user);
    $grant=entitlement_grant($user);
    return ['plan'=>entitlement_effective_plan($user),'subscription'=>$subscription,'grant'=>$grant];
}
// Only the CLIs/admin path calls this; the plan must already be validated.
function entitlement_grant_set(int $userId,string $plan,string $expiresAtUtc): void {
    if (!isset(PLANS[$plan]) || $plan==='free') throw new InvalidArgumentException('پلن اعطا معتبر نیست.');
    if ($expiresAtUtc<=gmdate('Y-m-d H:i:s')) throw new InvalidArgumentException('تاریخ پایان اعطا باید در آینده باشد.');
    $sql=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ? 'INSERT INTO '.ENTITLEMENT_GRANT_ROW_TABLE.'(skey,svalue,updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE svalue=?,updated_at=?'
        : 'INSERT INTO '.ENTITLEMENT_GRANT_ROW_TABLE.'(skey,svalue,updated_at) VALUES (?,?,?) ON CONFLICT(skey) DO UPDATE SET svalue=?,updated_at=?';
    q($sql,[entitlement_grant_key($userId),$plan.'|'.$expiresAtUtc,gmdate('Y-m-d H:i:s'),$plan.'|'.$expiresAtUtc,gmdate('Y-m-d H:i:s')]);
    $GLOBALS['entitlement_grant_generation']=($GLOBALS['entitlement_grant_generation'] ?? 0)+1;
}
function entitlement_grant_clear(int $userId): void {
    q('DELETE FROM '.ENTITLEMENT_GRANT_ROW_TABLE.' WHERE skey=?',[entitlement_grant_key($userId)]);
    $GLOBALS['entitlement_grant_generation']=($GLOBALS['entitlement_grant_generation'] ?? 0)+1;
}
// The stored value is `plan|expires at`; rows whose own deadline has passed
// are removed on the next purge without touching live grants.
function entitlement_grant_purge_expired(): int {
    $cut=gmdate('Y-m-d H:i:s');
    $rows=q('SELECT skey,svalue FROM '.ENTITLEMENT_GRANT_ROW_TABLE.' WHERE skey LIKE ?',['grant:%'])->fetchAll();
    $count=0;
    foreach ($rows as $row) {
        $parts=explode('|',(string)$row['svalue'],2);
        if (count($parts)===2 && $parts[1]<$cut) $count+=q('DELETE FROM '.ENTITLEMENT_GRANT_ROW_TABLE.' WHERE skey=?',[$row['skey']])->rowCount();
    }
    return $count;
}

// --- Python command quota -------------------------------------------------
// A run is any workspace execution attempt the account records, including the
// terminal commands. The window is a rolling five hours counted from now, so
// the ceiling is the plan's `run_per_5h`. The row is counted from
// workspace_runs, the only table that already records every attempt, so no
// second counter can drift from reality.
function entitlement_run_quota(?array $user): int {
    return (int)entitlement_quota(entitlement_effective_plan($user),'run_per_5h');
}
function entitlement_run_used(int $userId,int $windowSeconds=WORKSPACE_WINDOW_SECONDS): int {
    $since=gmdate('Y-m-d H:i:s',time()-$windowSeconds);
    $runs=(int)q('SELECT COUNT(*) FROM workspace_runs r JOIN projects p ON p.id=r.project_id WHERE p.user_id=? AND r.created_at>=?',[$userId,$since])->fetchColumn();
    // A notebook cell is one execution too. Without this, running cells in a
    // notebook would be an unlimited way around the plan's execution quota.
    $cells=(int)q("SELECT COUNT(*) FROM workspace_usage WHERE owner_id=? AND operation='notebook' AND created_at>=?",[$userId,$since])->fetchColumn();
    return $runs+$cells;
}
// Returns ['limit'=>int,'used'=>int,'remaining'=>int,'reset_at'=>utc string|'null'].
function entitlement_run_budget(?array $user,int $userId): array {
    $limit=entitlement_run_quota($user);
    $used=entitlement_run_used($userId);
    $reset=null;
    if ($limit>0) {
        $oldest=q('SELECT r.created_at FROM workspace_runs r JOIN projects p ON p.id=r.project_id WHERE p.user_id=? AND r.created_at>=? ORDER BY r.created_at ASC LIMIT 1',[$userId,gmdate('Y-m-d H:i:s',time()-WORKSPACE_WINDOW_SECONDS)])->fetchColumn();
        if ($oldest) $reset=gmdate('Y-m-d H:i:s',strtotime((string)$oldest)+WORKSPACE_WINDOW_SECONDS);
    }
    return ['limit'=>$limit,'used'=>$used,'remaining'=>$limit>0?max(0,$limit-$used):0,'reset_at'=>$reset];
}

// --- Version history -----------------------------------------------------
// Free keeps no version history at all and Pro has it in full. The limited
// tier constants are kept so any operator-configured ceiling still resolves,
// but no active plan sits between Free and Pro today.
const VERSION_LIMITED_PLAN = 'pro';
const VERSION_FULL_PLAN = 'pro';
function entitlement_version_setting(string $key): ?string {
    $raw=trim((string)q("SELECT svalue FROM settings WHERE skey=?",[$key])->fetchColumn());
    return $raw==='' ? null : $raw;
}
function entitlement_version_max(?array $user): ?int {
    $plan=entitlement_effective_plan($user);
    if (entitlement_at_least($plan,VERSION_FULL_PLAN)) return null;
    if (!entitlement_at_least($plan,VERSION_LIMITED_PLAN)) return 0;
    $raw=entitlement_version_setting('workspace_version_limit');
    return ($raw!==null && preg_match('/^[0-9]{1,6}$/D',$raw) && (int)$raw>0) ? (int)$raw : null;
}
// Retention is a day count per project; null means keep everything.
function entitlement_version_days(?array $user): ?int {
    $plan=entitlement_effective_plan($user);
    if (entitlement_at_least($plan,VERSION_FULL_PLAN)) return null;
    if (!entitlement_at_least($plan,VERSION_LIMITED_PLAN)) return 0;
    $raw=entitlement_version_setting('workspace_version_retention_days');
    return ($raw!==null && preg_match('/^[0-9]{1,5}$/D',$raw) && (int)$raw>0) ? (int)$raw : null;
}
// Recording needs both a count ceiling and a retention window to be meaningful;
// a Silver account with either setting unset gets no history instead of a cap
// nobody approved.
function entitlement_versions_enabled(?array $user): bool {
    $plan=entitlement_effective_plan($user);
    if (entitlement_at_least($plan,VERSION_FULL_PLAN)) return true;
    if (!entitlement_at_least($plan,VERSION_LIMITED_PLAN)) return false;
    return entitlement_version_max($user)!==null && entitlement_version_days($user)!==null;
}
function entitlement_versions_detail(?array $user): array {
    return ['plan'=>entitlement_effective_plan($user),'enabled'=>entitlement_versions_enabled($user),'limit'=>entitlement_version_max($user),'days'=>entitlement_version_days($user)];
}

// Restore follows the same tiers as recording: Free and Bronze never restore,
// Gold and Titanium restore in full, and Silver restores only while the central
// settings grant it a history at all. A separate switch lets an operator turn
// Silver's restore off without stopping version recording.
function entitlement_restore_enabled(?array $user): bool {
    $plan=entitlement_effective_plan($user);
    if (entitlement_at_least($plan,VERSION_FULL_PLAN)) return true;
    if (!entitlement_at_least($plan,VERSION_LIMITED_PLAN)) return false;
    if (!entitlement_versions_enabled($user)) return false;
    $raw=entitlement_version_setting('workspace_version_restore');
    return $raw==='1';
}

// --- Terminal sessions ----------------------------------------------------
// Free has no terminal and Pro has it in full. The limited tier constant is
// kept so any operator-configured ceiling still resolves; no active plan sits
// between Free and Pro today.
const TERMINAL_LIMITED_PLAN = 'pro';
const TERMINAL_FULL_PLAN = 'pro';
function entitlement_terminal_enabled(?array $user): bool {
    $plan=entitlement_effective_plan($user);
    return entitlement_at_least($plan,TERMINAL_LIMITED_PLAN) && (bool)entitlement_workspace($plan,'terminal');
}
function entitlement_terminal_full(?array $user): bool {
    return entitlement_at_least(entitlement_effective_plan($user),TERMINAL_FULL_PLAN);
}
// Null means full access; an int is the ceiling for this account.
function entitlement_terminal_limit(?array $user,string $key): ?int {
    if (entitlement_terminal_full($user)) return null;
    if (!entitlement_terminal_enabled($user)) return 0;
    $raw=entitlement_version_setting($key);
    if ($raw===null) return 0;
    return preg_match('/^[0-9]{1,6}$/D',$raw) && (int)$raw>0 ? (int)$raw : 0;
}
function entitlement_terminal_detail(?array $user): array {
    $enabled=entitlement_terminal_enabled($user);
    $full=entitlement_terminal_full($user);
    $commands=$enabled ? entitlement_terminal_limit($user,'workspace_terminal_commands') : 0;
    $seconds=$enabled ? entitlement_terminal_limit($user,'workspace_terminal_seconds') : 0;
    $sessions=$enabled ? entitlement_terminal_limit($user,'workspace_terminal_sessions') : 0;
    return ['plan'=>entitlement_effective_plan($user),'enabled'=>$enabled && ($full || $commands>0),'full'=>$full,'commands'=>$commands,'seconds'=>$seconds,'sessions'=>$sessions];
}

// --- Project categories --------------------------------------------------
// Categories and tags are a Pro feature: creating, renaming, deleting or
// filing a project into one all go through this gate. The numeric cap is a
// central setting, not a plan value, so it is never invented here.
const PROJECT_CATEGORY_FULL_PLAN = 'pro';
function entitlement_can_customize_categories(?array $user): bool {
    if (!$user || empty($user['id'])) return false;
    return entitlement_at_least(entitlement_effective_plan($user),PROJECT_CATEGORY_FULL_PLAN);
}

// --- Glossary ------------------------------------------------------------
// The published glossary is open to every account: the public glossary route
// applies no plan gate, and Free's own feature line promises the whole
// glossary. There is deliberately no Pro-only glossary capability here — a
// helper that claimed one, while nothing enforced it, made the plan table say
// something the backend did not do.

// --- The دریچه feature ---------------------------------------------------
// Pro only; the threshold is configuration, not a hardcoded name.
const DARYCHEH_MIN_PLAN = 'pro';
function entitlement_can_darycheh(?array $user): bool {
    if (!$user || empty($user['id'])) return false;
    return entitlement_at_least(entitlement_effective_plan($user),DARYCHEH_MIN_PLAN);
}

// --- Support SLA ---------------------------------------------------------
// Only a first-response target is promised; there is no resolution target.
function entitlement_sla_deadline(string $plan,string $createdAtUtc): ?string {
    $hours=entitlement_sla_hours($plan);
    if ($hours<=0) return null;
    $start=new DateTimeImmutable($createdAtUtc,new DateTimeZone('UTC'));
    $remaining=$hours;
    while ($remaining>0) {
        $start=$start->modify('+1 hour');
        $weekday=(int)$start->format('N');
        if ($weekday<=5) $remaining--;
    }
    return $start->format('Y-m-d H:i:s');
}
function entitlement_sla_state(string $plan,string $createdAtUtc,?string $firstResponseUtc): string {
    $deadline=entitlement_sla_deadline($plan,$createdAtUtc);
    if ($deadline===null) return 'none';
    if ($firstResponseUtc!==null) return $firstResponseUtc<=$deadline ? 'met' : 'breached';
    return gmdate('Y-m-d H:i:s')>$deadline ? 'breached' : 'pending';
}

// --- AI features ---------------------------------------------------------
// A feature may only be enabled once its backend exists; none are live today.
function entitlement_ai_features(): array {
    return [
        'learning-assistant'=>['available'=>false,'label'=>'دستیار یادگیری'],
        'code-review'=>['available'=>false,'label'=>'بازبینی کد'],
        'roadmap'=>['available'=>false,'label'=>'تولید نقشهٔ راه'],
        'skill-gap'=>['available'=>false,'label'=>'تحلیل شکاف مهارت'],
    ];
}
function entitlement_ai_available(string $feature): bool {
    return (bool)(entitlement_ai_features()[$feature]['available'] ?? false);
}
