<?php

// Featured specialist badges on the public profile (task 04 final).
//
// Fresh SQLite database from the deployed schema and migrations. Covers the
// additive column, the domain service (earned-only selection, ordering,
// replacement, clearing, isolation) and the request layer boundary.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$work = getenv('BADSEL_WORK') ?: '/tmp/nt-badsel';
if (!is_dir($work) && !mkdir($work,0775,true) && !is_dir($work)) { fwrite(STDERR,"cannot create $work\n"); exit(1); }
putenv('DB_DSN=sqlite:'.(getenv('BADSEL_DB') ?: $work.'/db.sqlite'));
putenv('LOG_DIR='.$work.'/logs');
putenv('LOG_LEVEL=debug');
putenv('APP_ENV=test');
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad("$what: got ".var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function truthy($got,string $what): void { if (!$got) bad("$what: expected a truthy value, got ".var_export($got,true)); ok($what); }
function falsy($got,string $what): void { if ($got) bad("$what: expected a falsy value, got ".var_export($got,true)); ok($what); }
function throws(callable $fn,string $what): void { try { $fn(); } catch (Throwable $e) { ok($what); return; } bad($what.': nothing was thrown'); }
function bs_count(string $sql,array $params=[]): int { return (int)q($sql,$params)->fetchColumn(); }

db()->exec('PRAGMA busy_timeout=15000');
if (bs_count('SELECT COUNT(*) FROM badge_definitions')>0) {
    fwrite(STDERR,"FAIL: this suite needs a fresh database (run it through tools/tests/run.sh)\n");
    exit(1);
}
function bs_user(string $phone,string $name): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',[$name,$phone]);
    return (int)db()->lastInsertId();
}
function bs_award(int $userId,string $badgeKey,string $at='2026-12-01 10:00:00',?int $featured=null): void {
    q('INSERT INTO user_badges(user_id,badge_key,awarded_at,rule_version,featured_order,awarded_by) VALUES (?,?,?,1,?,?)',[$userId,$badgeKey,$at,$featured,'admin']);
}

echo "\nA. Schema and migration\n";
same(bs_count("SELECT COUNT(*) FROM pragma_table_info('user_badges') WHERE name='featured_order'"),1,'user_badges carries the featured_order column');
$migration=(string)file_get_contents(ROOT.'/database/migrations/042_badge_selection.sqlite.sql');
try {
    foreach (preg_split('/;\s*\n/',$migration) as $statement) {
        $statement=trim($statement);
        if ($statement==='' || str_starts_with($statement,'--')) continue;
        db()->exec($statement);
    }
    ok('re-applying migration 042 is a safe no-op');
} catch (Throwable $e) { bad('re-applying migration 042 failed: '.$e->getMessage()); }

$seed=gamification_catalog_seed(true);
same(count($seed['failed']),0,'the approved catalog seeds cleanly');
$userA=bs_user('09170000001','کاربر اول');
$userB=bs_user('09170000002','کاربر دوم');
$userC=bs_user('09170000003','کاربر سوم');
q("INSERT INTO badge_definitions(badge_key,title,title_en,description,description_en,kind,category,criteria_json,rules_version,active,catalog_active,rule_approved,sort_order) VALUES ('legacy-badge','نشان قدیمی','Legacy Badge','','','badge','general','{}',1,1,1,0,99)");
q("INSERT INTO badge_definitions(badge_key,title,title_en,description,description_en,kind,category,criteria_json,rules_version,active,catalog_active,rule_approved,sort_order) VALUES ('former-medal','مدال قدیمی','Former Medal','','','medal','general','{}',1,1,1,0,98)");

throws(fn()=>bs_award($userA,'python-alchemist','2026-12-01 10:00:00',0),'the schema refuses featured_order zero');
throws(fn()=>bs_award($userA,'python-alchemist','2026-12-01 10:00:00',8),'the schema refuses featured_order above seven');

echo "\nB. Candidates are earned specialist badges only\n";
same(badge_featured_candidates($userA),[],'a learner with no badges has no candidates');
same(badge_featured_list($userA),[],'a learner with no badges has no featured badges');
bs_award($userA,'python-alchemist','2026-12-01 10:00:00');
bs_award($userA,'data-explorer','2026-12-02 10:00:00');
bs_award($userA,'legacy-badge','2026-12-03 10:00:00');
bs_award($userA,'former-medal','2026-12-04 10:00:00');
$candidatesA=badge_featured_candidates($userA);
same(array_column($candidatesA,'key'),['data-explorer','python-alchemist'],'only earned approved specialist badges are candidates');
same(array_column($candidatesA,'featured_order'),[null,null],'a badge starts unfeatured');
same(array_column($candidatesA,'featured'),[false,false],'the featured flag starts false');
same(array_keys($candidatesA[0]),['key','title','title_en','awarded_at','featured_order','featured'],'a candidate carries no tier field');

echo "\nC. Selecting, ordering, replacing and clearing\n";
$saved=badge_selection_save($userA,['data-explorer','python-alchemist']);
truthy($saved['ok'],'the learner can select earned specialist badges');
same($saved['reason'],'saved','the result names the saved state');
same(array_column($saved['selected'],'key'),['data-explorer','python-alchemist'],'the saved order is returned');
same(array_column(badge_featured_list($userA),'key'),['data-explorer','python-alchemist'],'the first selected badge is shown first');
same(array_column(badge_featured_list($userA),'order'),[1,2],'display order starts at one');
same((int)q("SELECT featured_order FROM user_badges WHERE user_id=? AND badge_key='data-explorer'",[$userA])->fetchColumn(),1,'the first badge stores order one');
same((int)q("SELECT featured_order FROM user_badges WHERE user_id=? AND badge_key='python-alchemist'",[$userA])->fetchColumn(),2,'the second badge stores order two');
$reordered=badge_selection_save($userA,['python-alchemist','data-explorer']);
truthy($reordered['ok'],'the order can be changed');
same(array_column(badge_featured_list($userA),'key'),['python-alchemist','data-explorer'],'the new order is persisted');
$one=badge_selection_save($userA,['data-explorer']);
truthy($one['ok'],'a badge can be removed from the selection');
same(array_column(badge_featured_list($userA),'key'),['data-explorer'],'only the remaining badge is featured');
same(bs_count('SELECT COUNT(*) FROM user_badges WHERE user_id=? AND featured_order IS NOT NULL',[$userA]),1,'a removed badge has no stored order');
$cleared=badge_selection_save($userA,[]);
truthy($cleared['ok'],'the whole selection can be cleared');
same(badge_featured_list($userA),[],'clearing removes every featured badge');
same(bs_count('SELECT COUNT(*) FROM user_badges WHERE user_id=? AND featured_order IS NOT NULL',[$userA]),0,'no featured order remains after clearing');

echo "\nD. Refusals leave the stored selection untouched\n";
badge_selection_save($userA,['python-alchemist','data-explorer']);
$unearned=badge_selection_save($userA,['bug-hunter']);
falsy($unearned['ok'],'an unearned badge is refused');
same($unearned['reason'],'not_earned','the refusal names the earned rule');
same(array_column(badge_featured_list($userA),'key'),['python-alchemist','data-explorer'],'the refusal did not change the selection');
$unknown=badge_selection_save($userA,['no-such-badge']);
falsy($unknown['ok'],'an unknown slug is refused');
same($unknown['reason'],'not_selectable','the refusal names the selectable set');
$legacy=badge_selection_save($userA,['legacy-badge']);
falsy($legacy['ok'],'an earned legacy badge outside the approved catalog is refused');
same($legacy['reason'],'not_selectable','the legacy badge is not selectable');
$medal=badge_selection_save($userA,['former-medal']);
falsy($medal['ok'],'a badge-kind medal is not selectable as a specialist badge');
$duplicate=badge_selection_save($userA,['python-alchemist','python-alchemist']);
falsy($duplicate['ok'],'a duplicate key is refused');
same($duplicate['reason'],'duplicate_key','the refusal names the duplicate');
$invalid=badge_selection_save($userA,['python-alchemist',['bad']]);
falsy($invalid['ok'],'a non-string key is refused');
same($invalid['reason'],'invalid_key','the refusal names the invalid key');
$missingUser=badge_selection_save(999999,['python-alchemist']);
falsy($missingUser['ok'],'an unknown learner is refused');
same($missingUser['reason'],'user_not_found','the refusal names the learner');
same(array_column(badge_featured_list($userA),'key'),['python-alchemist','data-explorer'],'every refused save left the selection unchanged');

echo "\nE. Ownership and isolation\n";
$foreign=badge_selection_save($userC,['python-alchemist']);
falsy($foreign['ok'],'a learner without the badge cannot select it');
same($foreign['reason'],'not_earned','the foreign learner has not earned it');
bs_award($userB,'python-alchemist','2026-12-05 10:00:00');
bs_award($userB,'neural-architect','2026-12-06 10:00:00');
$savedB=badge_selection_save($userB,['neural-architect']);
truthy($savedB['ok'],'a second learner selects their own badge');
same(array_column(badge_featured_list($userB),'key'),['neural-architect'],'the second learner has an independent selection');
same(array_column(badge_featured_list($userA),'key'),['python-alchemist','data-explorer'],'the first learner is unaffected');
badge_selection_save($userB,[]);
same(array_column(badge_featured_list($userA),'key'),['python-alchemist','data-explorer'],'clearing one learner does not touch another');
same(bs_count('SELECT COUNT(*) FROM user_badges WHERE user_id=? AND featured_order IS NOT NULL',[$userA]),2,'only the first learner keeps a stored order');

echo "\nF. Request layer and logging\n";
$app=(string)file_get_contents(ROOT.'/src/app.php');
$router=(string)file_get_contents(ROOT.'/src/router.php');
truthy(str_contains($app,"if (\$path==='badges/selected')"),'the POST route exists');
$blockStart=strpos($app,"if (\$path==='badges/selected')");
$blockEnd=strpos($app,'if ($path===',$blockStart+10);
$block=$blockEnd===false ? substr($app,$blockStart) : substr($app,$blockStart,$blockEnd-$blockStart);
truthy(str_contains($block,'badge_selection_save((int)$u[\'id\'],$keys)'),'the handler always uses the signed-in account id');
falsy(str_contains($block,'$_POST[\'user_id\']') || str_contains($block,"\$_POST['uid']"),'the handler never reads a user id from the request');
truthy(str_contains($block,'redirect(\'member/\'.(int)$u[\'id\']'),'the handler returns to the learner own profile');
falsy(str_contains($router,'badges/selected'),'no GET route serves the badge selection');
$logFile=glob($work.'/logs/app-*.log') ?: [];
$logText='';
foreach ($logFile as $file) $logText.=(string)file_get_contents($file);
truthy(str_contains($logText,'"module":"badges"') && str_contains($logText,'Featured badges saved'),'the selection save is logged');

echo "\nG. Profile data\n";
$profile=skill_profile_for($userA);
same(array_column($profile['selected_badges'],'key'),['python-alchemist','data-explorer'],'the profile data carries the featured badges in order');
same($profile['medal'],null,'a learner without a medal carries null, never a default');

echo "\n".'All badge selection checks passed.'."\n";
