<?php

// Gamification UI integration (task 04-C).
//
// Renders the real gamification views against a throwaway database built from
// the deployed schema and migrations, and checks the contract the stylesheet,
// scripts and the brief rely on: earned-only badge artwork, no tier fields, a
// real medal (or an honest empty state), the NEXA ledger, the preserved
// achievement claim surface, the asset files and the route wiring.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$work = getenv('GMUI_WORK') ?: '/tmp/nt-gmui';
if (!is_dir($work) && !mkdir($work, 0775, true) && !is_dir($work)) { fwrite(STDERR, "cannot create $work\n"); exit(1); }
putenv('DB_DSN=sqlite:'.(getenv('GMUI_DB') ?: $work.'/db.sqlite'));
putenv('LOG_DIR='.$work.'/logs');
putenv('LOG_LEVEL=debug');
putenv('APP_ENV=test');
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';

$pass=0; $fail=0;
function ok(bool $condition,string $label): void {
    global $pass,$fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}
function same($got,$want,string $label): void {
    ok($got===$want,$label.(($got===$want) ? '' : ' — got '.var_export($got,true).', expected '.var_export($want,true)));
}
function between(string $html,string $start,string $end): string {
    $a=strpos($html,$start);
    if ($a===false) return '';
    $b=strpos($html,$end,$a+1);
    return $b===false ? substr($html,$a) : substr($html,$a,$b-$a);
}
function render(callable $view): string {
    ob_start();
    try { $view(); } finally { $html=ob_get_clean(); }
    return (string)$html;
}
function user_account(string $phone,string $name): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',[$name,$phone]);
    return (int)db()->lastInsertId();
}

if ((int)q('SELECT COUNT(*) FROM badge_definitions')->fetchColumn()>0) {
    fwrite(STDERR,"FAIL: this suite needs a fresh database (run it through tools/tests/run.sh)\n");
    exit(1);
}

// ------------------------------------------------------------- A. artwork

echo "\nA. Approved artwork files\n";
same(count(GAMIFICATION_SPECIALIST_ARTWORK),7,'exactly seven specialist badge artworks are mapped');
same(count(GAMIFICATION_MEDAL_ARTWORK),7,'exactly seven medal rank artworks are mapped');
$catalog=require ROOT.'/database/seeds/gamification/catalog.php';
foreach ($catalog['badges'] as $badge) {
    $key=(string)$badge['badge_key'];
    $relative=GAMIFICATION_SPECIALIST_ARTWORK[$key] ?? '';
    ok($relative!=='', 'badge slug '.$key.' has an artwork mapping');
    ok(gamification_artwork_url($relative)!==null, 'badge artwork exists: '.$relative);
}
$rankOrder=array_column($catalog['ranks'],'rank_key');
$artKeys=array_keys(GAMIFICATION_MEDAL_ARTWORK);
same($artKeys,$rankOrder,'medal artwork keys follow the approved rank order');
foreach ($rankOrder as $key) {
    $relative=GAMIFICATION_MEDAL_ARTWORK[$key];
    ok(gamification_artwork_url($relative)!==null, 'medal artwork exists: '.$relative);
}
ok(gamification_artwork_url(GAMIFICATION_NEXA_ARTWORK)!==null,'the NEXA coin artwork exists');
foreach (array_merge(array_values(GAMIFICATION_SPECIALIST_ARTWORK),array_values(GAMIFICATION_MEDAL_ARTWORK),[GAMIFICATION_NEXA_ARTWORK]) as $relative) {
    $file=ROOT.'/public/assets/gamification/'.$relative;
    $head=is_file($file) ? (string)file_get_contents($file,false,null,0,12) : '';
    ok(substr($head,0,4)==='RIFF' && substr($head,8,4)==='WEBP','artwork is a real WebP container: '.$relative);
}
ok(gamification_artwork_url('badges/does_not_exist.webp')===null,'a missing artwork resolves to null, not a broken URL');
same(glob(ROOT.'/public/assets/gamification/*/*.png') ?: [], [], 'no substituted PNG artwork exists');

// -------------------------------------------------------------- fixtures

$adminNow=time();
q('INSERT INTO admin_accounts(username,phone,password_hash,status,password_changed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?)',
    ['gmui-admin','09070000001',password_hash('secret-gmui',PASSWORD_DEFAULT),'active',$adminNow,$adminNow,$adminNow]);
$adminId=(int)db()->lastInsertId();
$seed=gamification_catalog_seed(true);
same(count($seed['failed']),0,'the approved catalog seeds cleanly');
$empty=user_account('09160000001','کاربر تازه');
$active=user_account('09160000002','کاربر فعال');

// -------------------------------------------- B. an empty learner's overview

echo "\nB. Overview of a learner with no progress yet\n";
$htmlEmpty=render(static fn()=>gamification_overview_page($empty));
ok(str_contains($htmlEmpty,'data-gmv-page'),'the overview root carries its motion hook');
ok(str_contains($htmlEmpty,'data-three-scene'),'the hero carries the home page 3D canvas');
ok(str_contains($htmlEmpty,'gmv-hero'),'the dark hero section is present');
ok(str_contains($htmlEmpty,url('dashboard/gamification/achievements')),'the overview links to the achievements page');
ok(str_contains($htmlEmpty,url('dashboard/gamification/progress')),'the overview links to the progress page');
ok(str_contains($htmlEmpty,'data-gm-bar'),'progress bars use the panel paint hook');
ok(str_contains($htmlEmpty,'هنوز نشان تخصصی به دست نیاورده‌ای'),'an empty badge section shows an honest empty state');
ok(str_contains($htmlEmpty,'هنوز رتبه‌ای برای تو ثبت نشده است'),'a learner without a medal sees the empty state, never a default rank');
ok(!str_contains($htmlEmpty,'/assets/gamification/medals/'),'no medal artwork is rendered when no rank is held');
ok(!str_contains($htmlEmpty,'/assets/gamification/badges/'),'no badge artwork is rendered when no badge is earned');
ok(str_contains($htmlEmpty,'هنوز تراکنشی در کیف پول تو ثبت نشده است'),'an empty NEXA wallet shows an honest empty state');
ok(str_contains($htmlEmpty,'/assets/gamification/currency/nexa_coin.webp'),'the NEXA coin artwork is shown');
ok(!str_contains($htmlEmpty,'<form'),'the overview has no action form (no unapproved spend or purchase)');
ok(preg_match('~<img[^>]+src=""~',$htmlEmpty)!==1,'no image is rendered with an empty source');
$ladder=['کارآموز','در حال رشد','توانمند','حرفه‌ای','پیشرفته','نخبه','استثنایی'];
$last=-1; $inOrder=true;
foreach ($ladder as $rankTitle) {
    $at=strpos($htmlEmpty,'gmv-ladder__name">'.$rankTitle);
    if ($at===false || $at<=$last) $inOrder=false;
    if ($at!==false) $last=$at;
}
ok($inOrder,'the seven medal ranks appear in approved order');

// ------------------------------------------- C. a learner with real data

echo "\nC. Overview of a learner with XP, a badge, a medal and NEXA\n";
learner_xp_award($active,'lesson','lesson:1',600,'learning.lesson_completed');
// A legacy badge outside the seven approved identities, plus one approved badge.
q("INSERT INTO badge_definitions(badge_key,title,title_en,description,description_en,kind,category,criteria_json,rules_version,active,catalog_active,rule_approved,sort_order) VALUES ('legacy-badge','نشان قدیمی','Legacy Badge','','','badge','general','{}',1,1,1,0,99)");
q("INSERT INTO user_badges(user_id,badge_key,awarded_at,rule_version,awarded_by) VALUES (?,?,?,1,'admin')",[$active,'python-alchemist',gmdate('Y-m-d H:i:s')]);
q("INSERT INTO user_badges(user_id,badge_key,awarded_at,rule_version,awarded_by) VALUES (?,?,?,1,'admin')",[$active,'legacy-badge',gmdate('Y-m-d H:i:s')]);
$medalResult=medal_assign($active,'silver','ارزیابی آزمایشی استیجینگ','test','admin',$adminId);
ok($medalResult['ok'],'the fixture medal is assigned through the medal service');
$credit=nexa_credit($active,120,'اعتبار آزمایشی','test','credit-1');
$debit=nexa_debit($active,20,'برداشت آزمایشی','test','debit-1');
ok($credit['ok'] && $debit['ok'],'the fixture NEXA movements are recorded');

$htmlActive=render(static fn()=>gamification_overview_page($active));
$xpCard=between($htmlActive,'gmv-card--xp','gmv-card--medal');
$medalCard=between($htmlActive,'gmv-card--medal','gmv-card--badges');
$badgeCard=between($htmlActive,'gmv-card--badges','gmv-card--nexa');
$nexaCard=between($htmlActive,'gmv-card--nexa','gmv-card--achievements');
$achievementCard=substr($htmlActive,(int)strpos($htmlActive,'gmv-card--achievements'));

ok(str_contains($badgeCard,'badges/python_alchemist.webp'),'the earned badge shows its original artwork');
ok(str_contains($badgeCard,'افسونگر پایتون'),'the earned badge shows its Persian title');
ok(str_contains($badgeCard,'Python Alchemist'),'the earned badge shows its English title');
ok(str_contains($badgeCard,'کسب‌شده در'),'the earned badge shows its earned date from the API');
foreach (['data_explorer','bug_hunter','analytical_mind','future_builder','challenge_conqueror','neural_architect'] as $unearnedFile) {
    ok(!str_contains($badgeCard,'badges/'.$unearnedFile.'.webp'),'an unearned badge has no artwork: '.$unearnedFile);
}
ok(!str_contains($badgeCard,'legacy-badge') && !str_contains($badgeCard,'نشان قدیمی'),'a badge outside the seven approved identities is not part of the specialist section');
ok(!str_contains($badgeCard,'legacy'),'no legacy badge marker reaches the specialist section');
ok(str_contains($badgeCard,'از '.fa(7).' نشان تخصصی'),'the badge count is measured against the seven approved identities');
foreach (['Initiate','Apprentice','Grandmaster','Adept','Expert','Master','جوینده','اسطوره','سطح نشان','tier'] as $tierWord) {
    ok(stripos($htmlActive,$tierWord)===false,'no tier wording leaks into the UI: '.$tierWord);
}
$specialist=gamification_specialist_badges($active);
$itemKeys=array_keys($specialist['items'][0]);
same($itemKeys,['key','title','title_en','description','earned','awarded_at','artwork'],'a specialist badge carries no tier field');
same($specialist['earned'],1,'the specialist badge counter counts only the earned approved badge');

ok(str_contains($medalCard,'medals/silver_medal.webp'),'the current medal shows its exact rank artwork');
ok(str_contains($medalCard,'توانمند') && str_contains($medalCard,'Silver'),'the current medal shows its Persian and English rank names');
ok(!str_contains($medalCard,'medals/copper_medal.webp'),'no Copper artwork appears for a Silver holder');
ok(str_contains($medalCard,'تاریخچهٔ رتبه‌ها'),'medal history is rendered when the backend returns it');
ok(str_contains($medalCard,'gmv-ladder__item is-current'),'the current rank is marked in the seven-rank ladder');
ok(!str_contains($medalCard,'gmv-empty--medal'),'a medal holder does not see the empty state');

ok(str_contains($nexaCard,'/assets/gamification/currency/nexa_coin.webp'),'the NEXA coin artwork is shown');
ok(str_contains($nexaCard,fa(100)),'the wallet shows the authoritative balance');
ok(str_contains($nexaCard,'کسب‌شده') && str_contains($nexaCard,'خرج‌شده'),'earned and spent NEXA movements are distinguished from ledger data');
ok(str_contains($nexaCard,'+'.fa(120)) && str_contains($nexaCard,'−'.fa(20)),'signed NEXA amounts come from the ledger rows');
ok(!str_contains($nexaCard,'<form'),'the wallet exposes no mutation form');

ok(str_contains($xpCard,'تکمیل درس'),'recent XP activity is labelled for people');
ok(str_contains($xpCard,'+'.fa(600)),'recent XP activity shows the ledger amount');
ok(str_contains($xpCard,'data-gm-bar'),'the XP progress bar is rendered');
ok(str_contains($achievementCard,'از '.fa(20)),'the achievement summary counts against the twenty achievements');

// ------------------------------------- D. achievements and progress pages

echo "\nD. Existing achievement and progress pages remain intact\n";
$htmlAchievements=render(static fn()=>gamification_page($active));
ok(str_contains($htmlAchievements,'data-gm-page'),'the achievements page keeps its claim page hook');
ok(str_contains($htmlAchievements,'data-gm-endpoint="'.url('achievements/claim').'"'),'the achievements page keeps its claim endpoint');
ok(str_contains($htmlAchievements,'data-gm-claim'),'claim buttons are still rendered');
same(substr_count($htmlAchievements,'data-gm-card'),20,'all twenty achievements are rendered');
ok(str_contains($htmlAchievements,url('dashboard/gamification/achievements')) && str_contains($htmlAchievements,url('dashboard/gamification/progress')),'the page switch reaches every gamification destination');
$htmlProgress=render(static fn()=>gamification_progress_page($active));
ok(str_contains($htmlProgress,'gm-summary') && str_contains($htmlProgress,'gm-figures') && str_contains($htmlProgress,'gm-charts'),'the progress page keeps its summary, figures and charts');
ok(!str_contains($htmlProgress,'medals/') && !str_contains($htmlProgress,'badges/'),'the progress page does not invent badge or medal artwork');

// ------------------------------------------------------------ E. wiring

echo "\nE. Route, navigation and asset wiring\n";
$views=(string)file_get_contents(ROOT.'/src/views.php');
$router=(string)file_get_contents(ROOT.'/src/router.php');
$notifications=(string)file_get_contents(ROOT.'/src/notifications.php');
ok(str_contains($views,"gamification.css") && str_contains($views,"gamification.js"),'the gamification stylesheet and motion script are wired into the panel head');
ok(str_contains($views,"three-scene.js"),'the 3D scene script is wired in for the overview');
ok(preg_match("~PANEL_SPA_SECTIONS = \[[^\]]*'gamification~",$views)!==1,'gamification pages are full page loads, not partial swaps');
ok(str_contains($views,"'dashboard/gamification/achievements'=>'دستاوردهای من'"),'the navigation lists the achievements destination');
ok(str_contains($router,"'gamification/achievements'"),'the router allows the achievements path');
ok(str_contains($notifications,"'href'=>'dashboard/gamification/achievements'"),'an achievement notification leads to the claim page');
ok(preg_match("~['\"]gamification/nexa['\"]~",$router)===1,'the NEXA read route is registered');

$css=(string)file_get_contents(ROOT.'/public/assets/gamification.css');
$js=(string)file_get_contents(ROOT.'/public/assets/gamification.js');
ok(str_contains($css,'object-fit: contain'),'artwork uses object-fit: contain');
ok(substr_count($css,'object-fit: contain')>=5,'every artwork surface preserves its aspect ratio');
ok(str_contains($css,'@media (max-width: 720px)') && str_contains($css,'@media (max-width: 430px)'),'the stylesheet has tablet and mobile breakpoints');
ok(str_contains($css,'prefers-reduced-motion: reduce'),'motion is disabled for reduced-motion users');
ok(!str_contains($css,'grayscale'),'no grayscale locked-artwork rule exists');
ok(str_contains($js,'[data-gmv-reveal]') && str_contains($js,'prefers-reduced-motion'),'the motion script reveals cards and respects reduced motion');
ok(!str_contains($js,'innerHTML'),'the motion script never injects markup');

echo "\n".$pass." passed, ".$fail." failed\n";
exit($fail>0 ? 1 : 0);
