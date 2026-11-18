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

// --- Courses -------------------------------------------------------------
// A paid course purchase is independent of a subscription: the purchase row is
// the entitlement and is never removed when a subscription lapses.
function entitlement_course_tier(string $slug): string {
    return COURSE_TIERS[$slug] ?? 'titanium';
}
function entitlement_course_purchased(?array $user, string $slug): bool {
    if (!$user || empty($user['id'])) return false;
    return (bool)q('SELECT 1 FROM course_purchases WHERE user_id=? AND course_slug=?',[(int)$user['id'],$slug])->fetchColumn();
}
function entitlement_can_course(?array $user, string $slug): bool {
    if (!$user || empty($user['id'])) return false;
    if (entitlement_course_purchased($user,$slug)) return true;
    if (!COMMERCE_ENABLED) return false;
    return entitlement_at_least(entitlement_plan($user), entitlement_course_tier($slug));
}

// --- Projects ------------------------------------------------------------
// The required tier is stored per project by the administrator; the mapping in
// data.php is only the default used when publishing a project.
function entitlement_project_tier(int $catalogIndex): ?string {
    static $cache=[];
    if (array_key_exists($catalogIndex,$cache)) return $cache[$catalogIndex];
    $tier=q('SELECT min_plan FROM project_access WHERE catalog_index=?',[$catalogIndex])->fetchColumn();
    if (!$tier) $tier=PROJECT_TIERS[$catalogIndex] ?? 'titanium';
    return $cache[$catalogIndex]=is_string($tier) && isset(PLANS[$tier]) ? $tier : 'titanium';
}
function entitlement_can_project(?array $user, int $catalogIndex): bool {
    $tier=entitlement_project_tier($catalogIndex);
    if ($tier==='free') return true;
    if (!$user || empty($user['id'])) return false;
    return entitlement_at_least(entitlement_plan($user), $tier);
}

// --- Workspace capabilities ---------------------------------------------
// A feature is only reported as available when both the plan grants it and the
// runtime actually supports it; never advertise an unimplemented capability.
// Multi-file execution: Free has none, Silver and above have it in full, and
// Bronze's ceiling is an operator setting. A null ceiling means "no limit
// beyond the project's own file count", never a guessed number.
function entitlement_multi_file_limit(?array $user): ?int {
    $plan=entitlement_plan($user);
    if (entitlement_at_least($plan,'silver')) return null;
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
    $plan=entitlement_plan($user);
    return [
        'editor'=>entitlement_workspace($plan,'editor'),
        'terminal'=>(bool)entitlement_workspace($plan,'terminal') && ws_runner_ready(),
        'execution'=>(bool)entitlement_workspace($plan,'execution') && ws_runner_ready(),
        'history'=>(bool)entitlement_workspace($plan,'history'),
        'projects'=>entitlement_quota($plan,'projects'),
        'multi_file'=>(bool)entitlement_workspace($plan,'multi_file'),
        'versions'=>entitlement_versions_enabled($user),
    ];
}

// --- Version history -----------------------------------------------------
// Free and Bronze keep no version history at all. Silver is limited and Gold
// and Titanium are full. Neither limit for Silver has been decided, so both
// live in the central settings table and an unset key means "not set yet":
// no version is recorded for Silver until an operator configures it, rather
// than falling back to a number this code invented.
const VERSION_LIMITED_PLAN = 'silver';
const VERSION_FULL_PLAN = 'gold';
function entitlement_version_setting(string $key): ?string {
    $raw=trim((string)q("SELECT svalue FROM settings WHERE skey=?",[$key])->fetchColumn());
    return $raw==='' ? null : $raw;
}
function entitlement_version_max(?array $user): ?int {
    $plan=entitlement_plan($user);
    if (entitlement_at_least($plan,VERSION_FULL_PLAN)) return null;
    if (!entitlement_at_least($plan,VERSION_LIMITED_PLAN)) return 0;
    $raw=entitlement_version_setting('workspace_version_limit');
    return ($raw!==null && preg_match('/^[0-9]{1,6}$/D',$raw) && (int)$raw>0) ? (int)$raw : null;
}
// Retention is a day count per project; null means keep everything.
function entitlement_version_days(?array $user): ?int {
    $plan=entitlement_plan($user);
    if (entitlement_at_least($plan,VERSION_FULL_PLAN)) return null;
    if (!entitlement_at_least($plan,VERSION_LIMITED_PLAN)) return 0;
    $raw=entitlement_version_setting('workspace_version_retention_days');
    return ($raw!==null && preg_match('/^[0-9]{1,5}$/D',$raw) && (int)$raw>0) ? (int)$raw : null;
}
// Recording needs both a count ceiling and a retention window to be meaningful;
// a Silver account with either setting unset gets no history instead of a cap
// nobody approved.
function entitlement_versions_enabled(?array $user): bool {
    $plan=entitlement_plan($user);
    if (entitlement_at_least($plan,VERSION_FULL_PLAN)) return true;
    if (!entitlement_at_least($plan,VERSION_LIMITED_PLAN)) return false;
    return entitlement_version_max($user)!==null && entitlement_version_days($user)!==null;
}
function entitlement_versions_detail(?array $user): array {
    return ['plan'=>entitlement_plan($user),'enabled'=>entitlement_versions_enabled($user),'limit'=>entitlement_version_max($user),'days'=>entitlement_version_days($user)];
}

// Restore follows the same tiers as recording: Free and Bronze never restore,
// Gold and Titanium restore in full, and Silver restores only while the central
// settings grant it a history at all. A separate switch lets an operator turn
// Silver's restore off without stopping version recording.
function entitlement_restore_enabled(?array $user): bool {
    $plan=entitlement_plan($user);
    if (entitlement_at_least($plan,VERSION_FULL_PLAN)) return true;
    if (!entitlement_at_least($plan,VERSION_LIMITED_PLAN)) return false;
    if (!entitlement_versions_enabled($user)) return false;
    $raw=entitlement_version_setting('workspace_version_restore');
    return $raw==='1';
}

// --- Terminal sessions ----------------------------------------------------
// Free and Bronze have no terminal. Silver is limited and Gold/Titanium are
// full. "Limited" has no approved numbers yet, so every Silver ceiling is a
// central setting: an unset key means the limit is not configured, and a
// Silver account without it is shown the terminal as unavailable rather than
// getting a value this code invented.
const TERMINAL_LIMITED_PLAN = 'silver';
const TERMINAL_FULL_PLAN = 'gold';
function entitlement_terminal_enabled(?array $user): bool {
    $plan=entitlement_plan($user);
    return entitlement_at_least($plan,TERMINAL_LIMITED_PLAN) && (bool)entitlement_workspace($plan,'terminal');
}
function entitlement_terminal_full(?array $user): bool {
    return entitlement_at_least(entitlement_plan($user),TERMINAL_FULL_PLAN);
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
    return ['plan'=>entitlement_plan($user),'enabled'=>$enabled && ($full || $commands>0),'full'=>$full,'commands'=>$commands,'seconds'=>$seconds,'sessions'=>$sessions];
}

// --- Project categories --------------------------------------------------
// Basic categories (create, view, delete) are open to Free. Renaming and
// assigning a project to a category need Bronze or above. The numeric cap is a
// central setting, not a plan value, so it is never invented here.
const PROJECT_CATEGORY_FULL_PLAN = 'bronze';
function entitlement_can_customize_categories(?array $user): bool {
    if (!$user || empty($user['id'])) return false;
    return entitlement_at_least(entitlement_plan($user),PROJECT_CATEGORY_FULL_PLAN);
}

// --- Glossary ------------------------------------------------------------
function entitlement_can_glossary_specialized(?array $user): bool {
    return entitlement_at_least(entitlement_plan($user),'bronze');
}

// --- The دریچه feature ---------------------------------------------------
// Silver and above; the threshold is configuration, not a hardcoded name.
const DARYCHEH_MIN_PLAN = 'silver';
function entitlement_can_darycheh(?array $user): bool {
    if (!$user || empty($user['id'])) return false;
    return entitlement_at_least(entitlement_plan($user),DARYCHEH_MIN_PLAN);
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
