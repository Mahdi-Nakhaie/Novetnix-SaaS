<?php
declare(strict_types=1);

// Behaviour when an account's plan changes: upgrade, downgrade or expiry.
//
// Nothing here deletes data. A downgrade only lowers the ceilings the existing
// guards read, so:
//  - stored data (projects, files, versions, run history) stays exactly where it
//    was and is still readable, even above the new ceiling;
//  - new work that would grow the account past a ceiling is refused with a
//    message that says what to free, because the same ws_quota() guard now
//    measures the smaller plan;
//  - features the new plan does not allow (terminal, restore, history,
//    multi-file, execution) are refused in the backend, which is where it counts.
// The account is recovered by deleting or archiving its own data, never by a
// background job that removes something the user did not choose to remove.

// A stored total above the current ceiling means the account is over quota. It
// is a state to explain and recover from, not an error to punish: reads and
// edits that shrink the total keep working.
function ws_over_quota(int $userId): array {
    $limits=ws_limits(ws_user_limits($userId));
    $storage=ws_usage_storage($userId)['used'];
    $projects=ws_usage_projects($userId)['active'];
    $versions=(int)q('SELECT COUNT(*) FROM workspace_versions WHERE owner_id=?',[$userId])->fetchColumn();
    $versionLimit=entitlement_version_max(['id'=>$userId]);
    $versionsOver=$versionLimit===null ? ($versions>0 && !entitlement_versions_enabled(['id'=>$userId])) : $versions>$versionLimit;
    return [
        'storage'=>['used'=>$storage,'limit'=>$limits['storage'],'over'=>$storage>$limits['storage']],
        'projects'=>['active'=>$projects,'limit'=>$limits['projects'],'over'=>$projects>$limits['projects']],
        'versions'=>['count'=>$versions,'limit'=>$versionLimit,'over'=>$versionsOver],
    ];
}

// Everything the account loses or has to resolve after the change. Options the
// new plan does not include are returned as disabled, so the frontend can show
// the reason rather than a button that appears to work.
function ws_plan_status(?array $user,int $userId): array {
    $current=entitlement_current($user);
    $plan=$current['plan'];
    $quota=ws_over_quota($userId);
    $blocked=[];
    if ($quota['projects']['over']) $blocked[]='projects';
    if ($quota['storage']['over']) $blocked[]='storage';
    if ($quota['versions']['over']) $blocked[]='versions';
    $disabled=[
        // Terminal counts as available only when the plan grants it and the
        // runtime is configured — the same pair the capabilities payload and
        // ws_terminal_open() use. A grant without a runtime is not access.
        'terminal'=>!entitlement_terminal_enabled($user) || !ws_runner_ready(),
        'restore'=>!entitlement_restore_enabled($user),
        'history'=>!entitlement_versions_enabled($user),
        'execution'=>!entitlement_has($user,'execution'),
        'multi_file'=>entitlement_multi_file_detail($user,2)['blocked'],
    ];
    return [
        'plan'=>$plan,
        'subscription'=>$current['subscription'],
        'grant'=>$current['grant'],
        'over_quota'=>$quota,
        'must_reduce'=>$blocked,
        'disabled'=>$disabled,
        'read_only'=>$blocked!==[],
    ];
}

// One sentence the user can act on, chosen by the largest thing to resolve.
// The wording mirrors the guard messages so the reason is recognisable.
function ws_plan_notice(?array $user,int $userId): string {
    $status=ws_plan_status($user,$userId);
    $parts=[];
    $q=$status['over_quota'];
    if ($q['storage']['over']) $parts[]='حجم فایل‌های شما ('.number_format(intdiv($q['storage']['used'],1048576)).' مگابایت) از سهمیهٔ پلن فعلی ('.number_format(intdiv($q['storage']['limit'],1048576)).' مگابایت) بیشتر است. پروژه‌ها و فایل‌هایتان دست‌نخورده و قابل بازکردن‌اند، اما ذخیره‌ای که حجم حساب را بیشتر کند رد می‌شود؛ با حذف پروژه یا فایل، همین تغییرات دوباره ذخیره می‌شوند.';
    if ($q['projects']['over']) $parts[]='شما '.$q['projects']['active'].' پروژهٔ فعال دارید و پلن فعلی '.$q['projects']['limit'].' پروژه را پشتیبانی می‌کند؛ پروژه‌های اضافه خواندنی می‌مانند و برای ساخت پروژهٔ جدید یکی را آرشیو یا حذف کنید.';
    if ($q['versions']['over']) $parts[]='تاریخچهٔ نسخه‌های شما بیش از سهمیهٔ پلن فعلی است؛ نسخهٔ جدیدی ثبت نمی‌شود تا از پلن بالاتر استفاده کنید.';
    if (!$status['disabled']['terminal'] && !$status['disabled']['restore']) return implode(' ',$parts);
    // A granted terminal with no configured runtime is an operational state,
    // not a missing plan feature, so it is never advertised as a plan limit.
    if ($status['disabled']['terminal'] && entitlement_terminal_enabled($user)) {
        if ($status['disabled']['restore']) $parts[]='بازیابی نسخه در پلن فعلی فعال نیست.';
    } elseif ($status['disabled']['restore']) $parts[]='ترمینال و بازیابی نسخه در پلن فعلی فعال نیست.';
    else $parts[]='ترمینال در پلن فعلی فعال نیست.';
    return implode(' ',$parts);
}

// Every plan change funnels through here, so the new access is applied the
// moment the subscription row is written and the account is told what changed.
// A failure while describing the change must never undo the payment that
// already succeeded, so the report is best-effort and the subscription stays.
function ws_subscription_changed(int $userId,string $fromPlan,string $toPlan): array {
    $GLOBALS['entitlement_grant_generation']=($GLOBALS['entitlement_grant_generation'] ?? 0)+1;
    $direction=entitlement_rank($toPlan)>entitlement_rank($fromPlan) ? 'upgrade'
        : (entitlement_rank($toPlan)<entitlement_rank($fromPlan) ? 'downgrade' : 'renew');
    try {
        $user=['id'=>$userId];
        return ['from'=>$fromPlan,'to'=>$toPlan,'direction'=>$direction,'notice'=>ws_plan_notice($user,$userId),'status'=>ws_plan_status($user,$userId)];
    } catch (Throwable $e) {
        return ['from'=>$fromPlan,'to'=>$toPlan,'direction'=>$direction,'notice'=>'','status'=>null];
    }
}
