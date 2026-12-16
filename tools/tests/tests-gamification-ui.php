<?php

// Gamification UI integration (task 04 final).
//
// Renders the real views against a throwaway database built from the deployed
// schema and migrations and checks the contract the stylesheet, scripts and
// the brief rely on: the realm page with the medal progression path and
// earned-only badge artwork, the independent NEXA wallet page, the public
// profile header/featured badges and the community card medals.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$work = getenv('GMUI_WORK') ?: '/tmp/nt-gmui';
if (!is_dir($work) && !mkdir($work, 0775, true) && !is_dir($work)) { fwrite(STDERR, "cannot create $work\n"); exit(1); }
putenv('DB_DSN=sqlite:'.(getenv('GMUI_DB') ?: $work.'/db.sqlite'));
putenv('LOG_DIR='.$work.'/logs');
putenv('LOG_LEVEL=debug');
putenv('APP_ENV=test');
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';
require_once ROOT.'/src/community_feed.php';
require_once ROOT.'/src/community_feed_views.php';
require_once ROOT.'/src/community_follow.php';
require_once ROOT.'/src/community_profile.php';
require_once ROOT.'/src/community_profile_views.php';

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
function render_get(array $get,callable $view): string {
    $previous=$_GET;
    $_GET=$get;
    try { return render($view); } finally { $_GET=$previous; }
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
same(array_keys(GAMIFICATION_MEDAL_ARTWORK),$rankOrder,'medal artwork keys follow the approved rank order');
foreach ($rankOrder as $key) {
    $relative=GAMIFICATION_MEDAL_ARTWORK[$key];
    ok(gamification_artwork_url($relative)!==null, 'medal artwork exists: '.$relative);
}
ok(gamification_artwork_url(GAMIFICATION_NEXA_ARTWORK)!==null,'the NEXA coin artwork exists');
ok(nexa_wallet_artwork_url()!==null,'the NEXA wallet 3D artwork exists');
foreach (array_merge(array_values(GAMIFICATION_SPECIALIST_ARTWORK),array_values(GAMIFICATION_MEDAL_ARTWORK),[GAMIFICATION_NEXA_ARTWORK]) as $relative) {
    $file=ROOT.'/public/assets/gamification/'.$relative;
    $head=is_file($file) ? (string)file_get_contents($file,false,null,0,12) : '';
    ok(substr($head,0,4)==='RIFF' && substr($head,8,4)==='WEBP','artwork is a real WebP container: '.$relative);
}
$walletFile=ROOT.'/public/assets/gamification/'.NEXA_WALLET_ARTWORK;
$walletHead=is_file($walletFile) ? (string)file_get_contents($walletFile,false,null,0,3) : '';
ok(substr($walletHead,0,3)==="\xFF\xD8\xFF",'the wallet artwork is the original JPEG');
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
$pagedUser=user_account('09160000003','کاربر صفحه‌بندی');

// -------------------------------------------- B. an empty learner's realm

echo "\nB. Realm page of a learner with no progress yet\n";
$htmlEmpty=render(static fn()=>gamification_overview_page($empty));
ok(str_contains($htmlEmpty,'data-gmv-page'),'the realm root carries its motion hook');
ok(str_contains($htmlEmpty,'data-three-scene'),'the hero carries the home page 3D canvas');
ok(str_contains($htmlEmpty,'gmv-hero'),'the dark hero section is present');
ok(str_contains($htmlEmpty,'<h1 class="gmv-hero__title" id="gmv-hero-title">کاربر تازه</h1>'),'the hero shows the learner name');
ok(str_contains($htmlEmpty,'مسیر رشد در یک نگاه'),'the growth overview section is present');
ok(str_contains($htmlEmpty,url('dashboard/gamification/nexa')),'the realm links to the NEXA wallet');
ok(str_contains($htmlEmpty,url('dashboard/gamification/progress')),'the realm links to the progress page');
ok(str_contains($htmlEmpty,'data-gm-bar'),'progress bars use the panel paint hook');
ok(str_contains($htmlEmpty,'هنوز نشان تخصصی به دست نیاورده‌ای'),'an empty badge section shows an honest empty state');
ok(str_contains($htmlEmpty,'رتبهٔ مهارتی هنوز برای این حساب ثبت نشده است'),'a learner row without a medal sees the neutral fallback state, never a default rank');
ok(!str_contains($htmlEmpty,'تیم نوونتیکس') && !str_contains($htmlEmpty,'تیم Noventix'),'no manual awarding by the Noventix team is mentioned on the realm page');
ok(!str_contains($htmlEmpty,'/assets/gamification/medals/'),'no medal artwork is rendered when no rank is held');
ok(!str_contains($htmlEmpty,'/assets/gamification/badges/'),'no badge artwork is rendered when no badge is earned');
ok(str_contains($htmlEmpty,'هنوز تراکنشی در کیف پول NEXA ثبت نشده است.'),'an empty NEXA wallet shows an honest empty state');
ok(str_contains($htmlEmpty,'/assets/gamification/currency/nexa_coin.webp'),'the NEXA coin artwork is shown');
ok(!str_contains($htmlEmpty,'<form'),'the realm has no action form (no unapproved spend or purchase)');
ok(preg_match('~<img[^>]+src=""~',$htmlEmpty)!==1,'no image is rendered with an empty source');
ok(!str_contains($htmlEmpty,'gmv-card--achievements') && !str_contains($htmlEmpty,'دستاوردهای دریافت‌شده'),'achievements are not displayed on the realm page');
$ladder=['copper','bronze','silver','gold','platinum','diamond','titanium'];
$last=-1; $inOrder=true;
foreach ($ladder as $slug) {
    $at=strpos($htmlEmpty,'data-gmp-stage="'.$slug.'"');
    if ($at===false || $at<=$last) $inOrder=false;
    if ($at!==false) $last=$at;
}
ok($inOrder,'the seven medal stages appear in approved order');
same(substr_count($htmlEmpty,'data-state="locked"'),7,'all seven stages are locked for a learner with no medal');
same(substr_count($htmlEmpty,'data-state="current"'),0,'no stage is marked current for a learner with no medal');
same(substr_count($htmlEmpty,'gmp__art--lock'),7,'every future stage uses the chain-lock visual');

// ------------------------------------------- C. a learner with real data

echo "\nC. Realm page of a learner with XP, badges, a medal and NEXA\n";
learner_xp_award($active,'lesson','lesson:1',600,'learning.lesson_completed');
q("INSERT INTO badge_definitions(badge_key,title,title_en,description,description_en,kind,category,criteria_json,rules_version,active,catalog_active,rule_approved,sort_order) VALUES ('legacy-badge','نشان قدیمی','Legacy Badge','','','badge','general','{}',1,1,1,0,99)");
q("INSERT INTO user_badges(user_id,badge_key,awarded_at,rule_version,awarded_by) VALUES (?,?,?,1,'admin')",[$active,'python-alchemist',gmdate('Y-m-d H:i:s')]);
q("INSERT INTO user_badges(user_id,badge_key,awarded_at,rule_version,awarded_by) VALUES (?,?,?,1,'admin')",[$active,'data-explorer',gmdate('Y-m-d H:i:s')]);
q("INSERT INTO user_badges(user_id,badge_key,awarded_at,rule_version,awarded_by) VALUES (?,?,?,1,'admin')",[$active,'legacy-badge',gmdate('Y-m-d H:i:s')]);
$medalResult=medal_assign($active,'silver','ارزیابی آزمایشی استیجینگ','test','admin',$adminId);
ok($medalResult['ok'],'the fixture medal is assigned through the medal service');
// The seeded scoring policy is proposed and inactive by default. Activating
// it inside this throwaway fixture is what exercises the configured-policy
// rendering path; activation never enables automatic promotion here.
same(medal_policy_active(),null,'the seeded scoring policy stays inactive until product approval');
q('UPDATE medal_evaluation_policies SET active=1 WHERE policy_version=1');
ok(medal_policy_active()!==null,'the fixture activates policy version 1 for the rendering test');
$credit=nexa_credit($active,120,'اعتبار آزمایشی','test','credit-1');
$debit=nexa_debit($active,20,'برداشت آزمایشی','test','debit-1');
ok($credit['ok'] && $debit['ok'],'the fixture NEXA movements are recorded');

$htmlActive=render(static fn()=>gamification_overview_page($active));
$hero=between($htmlActive,'<section class="gmv-hero"','مسیر رشد در یک نگاه');
$growth=between($htmlActive,'<section class="gmr"','gmv-card--xp');
$xpCard=between($htmlActive,'gmv-card--xp','gmv-card--nexa');
$nexaCard=between($htmlActive,'gmv-card--nexa','<section class="gmp"');
$medalSection=between($htmlActive,'<section class="gmp"','gmv-card--badges');
$badgeCard=substr($htmlActive,(int)strpos($htmlActive,'gmv-card--badges'));

ok(str_contains($hero,'<h1 class="gmv-hero__title" id="gmv-hero-title">کاربر فعال</h1>'),'the hero shows the learner name');
ok(str_contains($hero,'سطح فعلی') && str_contains($hero,fa(2)),'the hero shows the current level');
ok(str_contains($hero,gamification_number(600)),'the hero shows the current XP');
ok(str_contains($hero,'تا سطح'),'the hero shows the progress to the next level');
ok(str_contains($hero,'medals/silver_medal.webp') && str_contains($hero,'توانمند'),'the hero shows the current global medal');
ok(str_contains($hero,'از '.fa(7)),'the hero shows the earned specialist badge count');
ok(str_contains($hero,fa(100)) && str_contains($hero,'NEXA'),'the hero shows the current NEXA balance');
ok(substr_count($growth,'class="gmr__node')===5,'the growth overview has five connected items');
ok(str_contains($growth,'رتبهٔ مهارت') && str_contains($growth,'کیف پول NEXA'),'the growth overview summarises rank and wallet');

ok(str_contains($xpCard,'تکمیل درس'),'recent XP activity is labelled for people');
ok(str_contains($xpCard,'+'.fa(600)),'recent XP activity shows the ledger amount');
ok(str_contains($xpCard,'data-gm-bar'),'the XP progress bar is rendered');

ok(str_contains($nexaCard,'/assets/gamification/currency/nexa_coin.webp'),'the NEXA coin artwork is shown');
ok(str_contains($nexaCard,fa(100)),'the wallet summary shows the authoritative balance');
ok(str_contains($nexaCard,'+'.fa(120)) && str_contains($nexaCard,'−'.fa(20)),'signed NEXA amounts come from the ledger rows');
ok(str_contains($nexaCard,'اعتبار آزمایشی') && str_contains($nexaCard,'برداشت آزمایشی'),'the wallet summary lists ledger movements');
ok(str_contains($nexaCard,url('dashboard/gamification/nexa')),'the wallet summary navigates to the independent wallet page');
ok(!str_contains($nexaCard,'<form'),'the wallet summary exposes no mutation form');

ok(str_contains($medalSection,'medals/copper_medal.webp') && str_contains($medalSection,'medals/bronze_medal.webp'),'earned previous ranks keep their original coloured artwork');
ok(str_contains($medalSection,'gmp__stage is-earned'),'a previous rank is marked as earned');
$currentStage=between($medalSection,'<li class="gmp__stage is-current"','</li>');
ok(str_contains($currentStage,'data-gmp-stage="silver"') && str_contains($currentStage,'data-state="current"'),'the current rank stage is marked current');
ok(str_contains($currentStage,'medals/silver_medal.webp'),'the current medal shows its exact rank artwork');
ok(!str_contains($currentStage,'gmp__art--lock'),'the current stage has no lock');
ok(str_contains($medalSection,'توانمند') && str_contains($medalSection,'Silver'),'the current medal shows its Persian and English rank names');
foreach (['gold','platinum','diamond','titanium'] as $futureRank) {
    $stage=between($medalSection,'data-gmp-stage="'.$futureRank.'"','</li>');
    ok(str_contains($stage,'data-state="locked"') && str_contains($stage,'gmp__art--lock'),'a future rank uses the chain-lock treatment: '.$futureRank);
    ok(!str_contains($stage,'<img'),'a future rank does not show the full-colour medal: '.$futureRank);
}
ok(!str_contains($medalSection,'medals/gold_medal.webp'),'no future-rank medal artwork is rendered as earned');
ok(str_contains($medalSection,'تاریخچهٔ رتبه‌ها'),'medal history is rendered when the backend returns it');
ok(!str_contains($medalSection,'gmp__empty'),'a medal holder does not see the empty state');
ok(str_contains($medalSection,'data-gmp-summary'),'the automatic evaluation summary is rendered from backend data');
ok(str_contains($medalSection,'data-gmp-current="silver"'),'the summary names the current rank from medal_read()');
ok(str_contains($medalSection,'data-gmp-score="0.0"'),'the summary prints the server Skill Score, not a hardcoded number');
ok(str_contains($medalSection,'رتبه مهارتی شما بر اساس کیفیت پروژه‌ها، نتایج ارزیابی‌های فنی و عملکرد شما در چالش‌ها به‌صورت خودکار تعیین می‌شود.'),'the page explains automatic evaluation with the approved wording');
ok(!str_contains($medalSection,'تیم نوونتیکس') && !str_contains($medalSection,'تیم Noventix'),'the medal section never mentions manual awarding by the team');
ok(str_contains($medalSection,'data-gmp-next="gold"') && str_contains($medalSection,'پیشرفت تا رتبهٔ حرفه‌ای'),'progress toward the next rank is shown from medal_progress()');
ok(str_contains($medalSection,'data-gmp-req="project"') && str_contains($medalSection,'۰ از ۳'),'next-rank project requirements come from the active policy');
ok(str_contains($medalSection,'data-gmp-req="assessment"') && str_contains($medalSection,'data-gmp-req="challenge"') && str_contains($medalSection,'data-gmp-req="score"'),'assessment, challenge and score requirements are rendered');
ok(str_contains($medalSection,'data-gmp-req="challenge"') && str_contains(between($medalSection,'data-gmp-req="challenge"','</li>'),'۰ از ۲'),'challenge requirement count uses the approved policy');
ok(str_contains($medalSection,'data-gmp-awaiting="1"'),'a learner with no verified evidence is told the score is awaiting evidence');
ok(str_contains($medalSection,'gmp__independence'),'the page states that XP, NEXA and badges do not affect the medal');

ok(str_contains($badgeCard,'نشان‌های تخصصی من'),'the badge section carries the approved title');
ok(str_contains($badgeCard,'badges/python_alchemist.webp') && str_contains($badgeCard,'badges/data_explorer.webp'),'earned badges show their original artwork');
ok(str_contains($badgeCard,'افسونگر پایتون') && str_contains($badgeCard,'Python Alchemist'),'an earned badge shows both titles');
ok(str_contains($badgeCard,'کاوشگر داده') && str_contains($badgeCard,'Data Explorer'),'a second earned badge shows both titles');
ok(str_contains($badgeCard,'کسب‌شده در'),'an earned badge shows its earned date from the API');
foreach (['bug_hunter','analytical_mind','future_builder','challenge_conqueror','neural_architect'] as $unearnedFile) {
    ok(!str_contains($badgeCard,'badges/'.$unearnedFile.'.webp'),'an unearned badge has no artwork: '.$unearnedFile);
}
ok(!str_contains($badgeCard,'legacy-badge') && !str_contains($badgeCard,'نشان قدیمی'),'a badge outside the seven approved identities is not part of the specialist section');
ok(str_contains($badgeCard,'از '.fa(7).' نشان تخصصی'),'the badge count is measured against the seven approved identities');
foreach (['Initiate','Apprentice','Grandmaster','Adept','Expert','Master','جوینده','اسطوره','سطح نشان','tier'] as $tierWord) {
    ok(stripos($htmlActive,$tierWord)===false,'no tier wording leaks into the UI: '.$tierWord);
}
$specialist=gamification_specialist_badges($active);
same(array_keys($specialist['items'][0]),['key','title','title_en','description','earned','awarded_at','artwork'],'a specialist badge carries no tier field');
same($specialist['earned'],2,'the specialist badge counter counts only the earned approved badges');
ok(!str_contains($htmlActive,'gmv-card--achievements'),'achievements are not displayed on the realm page');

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
ok(str_contains($views,"nexa-wallet.css") && str_contains($views,"nexa-wallet.js"),'the wallet stylesheet and script are wired for the wallet route');
ok(str_contains($views,"three-scene.js"),'the 3D scene script is wired in for the realm and wallet');
ok(preg_match("~PANEL_SPA_SECTIONS = \[[^\]]*'gamification~",$views)!==1,'gamification pages are full page loads, not partial swaps');
ok(str_contains($views,"'dashboard/gamification'=>'قلمرو من'"),'the navigation names the realm page');
ok(str_contains($views,"'dashboard/gamification/nexa'=>'کیف پول NEXA'"),'the navigation lists the independent NEXA wallet');
ok(str_contains($views,"'dashboard/gamification/achievements'=>'دستاوردهای من'"),'the navigation keeps the achievements destination');
ok(str_contains($views,"'dashboard/gamification/progress'=>'پیشرفت من'"),'the progress page keeps its name');
ok(str_contains($router,"'gamification/nexa'"),'the router allows the wallet path');
ok(str_contains($router,"'gamification/achievements'"),'the router allows the achievements path');
ok(str_contains($notifications,"'href'=>'dashboard/gamification/achievements'"),'an achievement notification leads to the claim page');
ok(preg_match("~['\"]gamification/nexa['\"]~",$router)===1,'the NEXA read route is registered');
ok(str_contains($router,'gamification/nexa/transaction/'),'the NEXA transaction detail route is registered');
ok(str_contains((string)file_get_contents(ROOT.'/src/app.php'),"'badges/selected'"),'the featured-badge save route is handled on POST');

$css=(string)file_get_contents(ROOT.'/public/assets/gamification.css');
$js=(string)file_get_contents(ROOT.'/public/assets/gamification.js');
ok(str_contains($css,'object-fit: contain'),'artwork uses object-fit: contain');
ok(substr_count($css,'object-fit: contain')>=5,'every artwork surface preserves its aspect ratio');
ok(str_contains($css,'@media (max-width: 720px)') && str_contains($css,'@media (max-width: 430px)'),'the stylesheet has tablet and mobile breakpoints');
ok(str_contains($css,'prefers-reduced-motion: reduce'),'motion is disabled for reduced-motion users');
ok(!str_contains($css,'grayscale'),'no grayscale locked-artwork rule exists');
ok(str_contains($js,'[data-gmv-reveal]') && str_contains($js,'prefers-reduced-motion'),'the motion script reveals cards and respects reduced motion');
ok(!str_contains($js,'innerHTML'),'the motion script never injects markup');
$walletCss=(string)file_get_contents(ROOT.'/public/assets/nexa-wallet.css');
$walletJs=(string)file_get_contents(ROOT.'/public/assets/nexa-wallet.js');
ok(str_contains($walletCss,'object-fit: contain'),'the wallet artwork uses object-fit: contain');
ok(str_contains($walletCss,'@media (max-width: 900px)') && str_contains($walletCss,'@media (max-width: 720px)') && str_contains($walletCss,'@media (max-width: 430px)'),'the wallet stylesheet has tablet and mobile breakpoints');
ok(str_contains($walletCss,'prefers-reduced-motion: reduce'),'wallet motion respects reduced motion');
ok(str_contains($walletCss,'position: fixed') && str_contains($walletCss,'inset-block-end: 0'),'the mobile details panel is a bottom drawer');
ok(!str_contains($walletJs,'innerHTML'),'the wallet script never injects markup');
ok(str_contains($walletJs,'data-nexa-detail-loading') && str_contains($walletJs,'data-nexa-detail-error'),'the wallet script drives the loading and error states');

// ------------------------------------------------------- F. wallet page

echo "\nF. Independent NEXA wallet page\n";
$walletDefault=render_get([],static fn()=>nexa_wallet_page($active));
$walletHero=between($walletDefault,'<section class="nxw-hero"','class="nxw-stats"');
ok(str_contains($walletDefault,'data-nexa-wallet'),'the wallet page carries its root hook');
ok(str_contains($walletDefault,'کیف پول نکسا') && str_contains($walletDefault,'دارایی دیجیتال شما در اکوسیستم نوونتیکس'),'the wallet header carries the approved title and description');
ok(str_contains($walletHero,'currency/nexa_wallet.jpg'),'the hero uses the generated 3D wallet artwork');
ok(str_contains($walletHero,'NOVENTIX') && str_contains($walletHero,'NEXA'),'the hero carries the NOVENTIX and NEXA identity');
ok(str_contains($walletHero,'موجودی قابل استفاده'),'the hero labels the available balance');
ok(str_contains($walletHero,fa(100)) && str_contains($walletHero,'NEXA'),'the hero balance is the real backend balance');
ok(str_contains($walletHero,'کیف پول فعال'),'the hero carries a wallet status label');
ok(str_contains($walletHero,'data-three-scene'),'the wallet hero carries the 3D scene canvas');
$walletStats=between($walletDefault,'class="nxw-stats"','class="nxw-workspace');
ok(str_contains($walletStats,'موجودی فعلی') && str_contains($walletStats,'مجموع دریافتی') && str_contains($walletStats,'مجموع مصرف‌شده'),'the three wallet statistics carry the approved titles');
ok(str_contains($walletStats,fa(100)) && str_contains($walletStats,fa(120)) && str_contains($walletStats,fa(20)),'the three statistics come from the ledger');
ok(str_contains($walletDefault,'تاریخچه تراکنش‌ها'),'the transaction history section is present');
foreach (['همه تراکنش‌ها','دریافتی‌ها','مصرف‌شده‌ها'] as $filterLabel) ok(str_contains($walletDefault,$filterLabel),'the filter control exists: '.$filterLabel);
ok(str_contains($walletDefault,'name="filter" value="all"') && str_contains($walletDefault,'nxw-filter is-active" href="'.h(nexa_wallet_url(['filter'=>'all'])).'"'),'the active filter is marked');
ok(str_contains($walletDefault,'اعتبار آزمایشی') && str_contains($walletDefault,'برداشت آزمایشی'),'both ledger movements are listed');
ok(str_contains($walletDefault,'دریافتی') && str_contains($walletDefault,'مصرف‌شده'),'incoming and outgoing indicators are shown');
ok(str_contains($walletDefault,'+'.fa(120)) && str_contains($walletDefault,'−'.fa(20)),'signed amounts come from the ledger rows');
ok(str_contains($walletDefault,'nxw-row__status'),'each row carries the backend status');
ok(str_contains($walletDefault,'موفق'),'the status label reflects the backend status');
ok(str_contains($walletDefault,'data-nexa-entry="'.$credit['entry_id'].'"'),'each row carries its entry hook');
ok(str_contains($walletDefault,'data-nexa-detail') && preg_match('~<aside class="nxw-detail[^"]*"[^>]* hidden>~',$walletDefault)===1,'the details panel is closed by default');
ok(str_contains($walletDefault,'data-nexa-endpoint="/gamification/nexa/transaction"'),'the details endpoint is wired to the script');
ok(!str_contains($walletDefault,'<form') || substr_count($walletDefault,'<form')===1,'the wallet has only the read-only filter form');

$walletSelected=render_get(['entry'=>(string)$credit['entry_id']],static fn()=>nexa_wallet_page($active));
ok(str_contains($walletSelected,'class="nxw-detail is-open"'),'selecting a transaction opens the details panel');
ok(str_contains($walletSelected,'nxw-row is-incoming is-selected'),'the selected transaction is highlighted in the list');
ok(str_contains($walletSelected,'NEXA-'.str_pad((string)$credit['entry_id'],6,'0',STR_PAD_LEFT)),'the details panel shows the transaction reference');
ok(str_contains($walletSelected,'جزئیات تراکنش') && str_contains($walletSelected,'عنوان تراکنش') && str_contains($walletSelected,'دسته‌بندی'),'the details panel shows its fields');
ok(str_contains($walletSelected,'اعتبار آزمایشی') && str_contains($walletSelected,'test'),'the details panel shows the reason and source');
ok(str_contains($walletSelected,'data-nexa-close'),'the details panel has a close action');
$walletMissing=render_get(['entry'=>'999999'],static fn()=>nexa_wallet_page($active));
ok(str_contains($walletMissing,'data-nexa-detail-missing>'),'a foreign or unknown transaction shows the not-found message');
ok(!str_contains($walletMissing,'NEXA-999999'),'a foreign transaction is never rendered');

$walletIncoming=render_get(['filter'=>'incoming'],static fn()=>nexa_wallet_page($active));
ok(str_contains($walletIncoming,'اعتبار آزمایشی') && !str_contains($walletIncoming,'برداشت آزمایشی'),'the incoming filter shows only positive movements');
ok(str_contains($walletIncoming,'nxw-filter is-active" href="'.h(nexa_wallet_url(['filter'=>'incoming'])).'"'),'the incoming filter is marked active');
$walletOutgoing=render_get(['filter'=>'outgoing'],static fn()=>nexa_wallet_page($active));
ok(str_contains($walletOutgoing,'برداشت آزمایشی') && !str_contains($walletOutgoing,'اعتبار آزمایشی'),'the outgoing filter shows only negative movements');
$walletBadFilter=render_get(['filter'=>'nonsense'],static fn()=>nexa_wallet_page($active));
ok(str_contains($walletBadFilter,'nxw-notice') && str_contains($walletBadFilter,'اعتبار آزمایشی'),'an invalid filter falls back to all with a notice');

q("UPDATE nexa_transactions SET created_at='2026-01-10 10:00:00' WHERE id=?",[$credit['entry_id']]);
$walletRange=render_get(['from'=>'2026-01-10','to'=>'2026-01-10'],static fn()=>nexa_wallet_page($active));
ok(str_contains($walletRange,'اعتبار آزمایشی') && !str_contains($walletRange,'برداشت آزمایشی'),'the date range filters the history');
ok(str_contains($walletRange,'حذف تاریخ'),'an active date range offers a reset');
q("UPDATE nexa_transactions SET created_at=? WHERE id=?",[gmdate('Y-m-d H:i:s'),$credit['entry_id']]);

for ($i=1;$i<=12;$i++) nexa_credit($pagedUser,10,'اعتبار صفحه '.$i,'test','page-'.$i);
$walletPager=render_get([],static fn()=>nexa_wallet_page($pagedUser));
ok(str_contains($walletPager,'nxw-pager') && str_contains($walletPager,'صفحهٔ '.fa(1).' از '.fa(2)),'history pagination is shown when there is more than one page');
ok(str_contains($walletPager,'page=2'),'the pager links to the next page');
$walletPageTwo=render_get(['page'=>'2'],static fn()=>nexa_wallet_page($pagedUser));
ok(str_contains($walletPageTwo,'صفحهٔ '.fa(2).' از '.fa(2)) && str_contains($walletPageTwo,'اعتبار صفحه 1') && !str_contains($walletPageTwo,'اعتبار صفحه 12'),'page two carries the rest of the ledger');
$walletPageFar=render_get(['page'=>'99'],static fn()=>nexa_wallet_page($pagedUser));
ok(str_contains($walletPageFar,'اعتبار صفحه 1'),'an out-of-range page is clamped to the last page');

$walletEmpty=render_get([],static fn()=>nexa_wallet_page($empty));
ok(str_contains($walletEmpty,'هنوز تراکنشی در کیف پول نکسا ثبت نشده است.'),'an empty wallet shows the approved empty text');
ok(str_contains($walletEmpty,'موجودی قابل استفاده') && str_contains($walletEmpty,'nxw-hero'),'a zero-balance wallet still renders the premium hero');

db()->exec('ALTER TABLE nexa_transactions RENAME TO nexa_transactions_offline');
try {
    $walletError=render_get([],static fn()=>nexa_wallet_page($active));
} finally {
    db()->exec('ALTER TABLE nexa_transactions_offline RENAME TO nexa_transactions');
}
ok(str_contains($walletError,'کیف پول در دسترس نیست') && str_contains($walletError,'role="alert"'),'a ledger failure shows the error state');
ok(!str_contains($walletError,'موجودی قابل استفاده'),'a ledger failure never shows zero balance as a substitute');

// --------------------------- G. profile, selected badges, community cards

echo "\nG. Public profile, featured badges and community cards\n";
$profile=skill_profile_for($active);
ok(is_array($profile) && ($profile['medal']['key'] ?? null)==='silver','the profile data carries the current global medal');
ok(is_array($profile) && array_key_exists('selected_badges',$profile),'the profile data carries the featured badges');

$save=badge_selection_save($active,['data-explorer','python-alchemist']);
ok($save['ok'],'the learner can select earned specialist badges');
same(array_column(badge_featured_list($active),'key'),['data-explorer','python-alchemist'],'the selection order is persisted');
same(array_map('intval',array_column(q('SELECT badge_key,featured_order FROM user_badges WHERE user_id=? AND featured_order IS NOT NULL ORDER BY featured_order',[$active])->fetchAll(),'featured_order')),[1,2],'featured_order is stored in the database');
$resave=badge_selection_save($active,['python-alchemist','data-explorer']);
ok($resave['ok'],'the order can be changed');
same(array_column(badge_featured_list($active),'key'),['python-alchemist','data-explorer'],'the new order replaces the old one');
$unearned=badge_selection_save($active,['bug-hunter']);
ok(!$unearned['ok'] && $unearned['reason']==='not_earned','an unearned badge cannot be selected');
$unknown=badge_selection_save($active,['legacy-badge']);
ok(!$unknown['ok'] && $unknown['reason']==='not_selectable','a badge outside the specialist catalog is not selectable');
$duplicate=badge_selection_save($active,['python-alchemist','python-alchemist']);
ok(!$duplicate['ok'] && $duplicate['reason']==='duplicate_key','a duplicate selection is refused');
$foreign=badge_selection_save($empty,['python-alchemist']);
ok(!$foreign['ok'] && $foreign['reason']==='not_earned','another learner cannot select a badge they do not hold');
same(array_column(badge_featured_list($active),'key'),['python-alchemist','data-explorer'],'refused saves leave the stored selection unchanged');
$cleared=badge_selection_save($active,[]);
ok($cleared['ok'],'clearing the selection is accepted');
same(badge_featured_list($active),[],'clearing removes every featured badge');
same(count(badge_featured_candidates($active)),2,'the candidate list lists only earned specialist badges');

$saveAgain=badge_selection_save($active,['python-alchemist','data-explorer']);
ok($saveAgain['ok'],'the selection is saved again for the profile checks');
$profile=skill_profile_for($active);
$ownHtml=render(static fn()=>page_skill_profile($profile,true,true));
ok(str_contains($ownHtml,'<h1>کاربر فعال</h1>'),'the profile header keeps the full name');
ok(str_contains($ownHtml,'class="profile-medal"') && str_contains($ownHtml,'medals/silver_medal.webp'),'the profile header shows the current global medal');
ok(str_contains($ownHtml,'توانمند') && str_contains($ownHtml,'Silver'),'the profile medal names the rank in both languages');
$medalBlock=between($ownHtml,'class="profile-medal"','class="profile-actions"');
$heroBlock=between($ownHtml,'<section class="profile-hero"','<div class="profile-grid">');
ok(strpos($heroBlock,'<h1>کاربر فعال</h1>') < strpos($heroBlock,'class="profile-medal"'),'the name comes before the medal in the header markup (name right, medal left)');
ok(str_contains($ownHtml,'نشان‌های منتخب'),'the profile carries the featured badges section');
ok(str_contains($ownHtml,'action="/badges/selected"'),'the owner gets the selection form');
ok(str_contains($ownHtml,'name="csrf"'),'the selection form carries a CSRF token');
ok(str_contains($ownHtml,'name="selected[]" value="python-alchemist" checked'),'an already selected badge is checked');
ok(str_contains($ownHtml,'name="order[python-alchemist]"'),'the order input is present for each candidate');
ok(!str_contains($ownHtml,'value="bug-hunter"'),'an unearned badge is not offered in the form');
ok(!str_contains($ownHtml,'value="legacy-badge"'),'a legacy badge is not offered in the form');
ok(substr_count($ownHtml,'data-featured-badge=')===2,'the featured list shows the selected badges in order');
ok(str_contains(between($ownHtml,'profile-featured__list','profile-featured__manage'),'badges/python_alchemist.webp'),'a featured badge shows its original artwork');
ok(!str_contains($ownHtml,'gmv-card--achievements'),'no achievements block is added to the profile');

$visitorHtml=render(static fn()=>page_skill_profile($profile,false,true));
ok(str_contains($visitorHtml,'class="profile-medal"'),'the visitor sees the medal in the public header');
ok(!str_contains($visitorHtml,'action="/badges/selected"'),'a visitor cannot change the badge selection');
ok(substr_count($visitorHtml,'data-featured-badge=')===2,'the public profile shows the selected badges');
ok(str_contains($visitorHtml,'نشان‌های منتخب'),'the public profile has the featured badges section');
ok(str_contains($visitorHtml,'کاوشگر داده'),'the public profile names each selected badge');

$emptyProfile=skill_profile_for($empty);
$emptyHtml=render(static fn()=>page_skill_profile($emptyProfile,false,true));
ok(!str_contains($emptyHtml,'class="profile-medal"'),'a learner without a medal has no medal block');
ok(!str_contains(between($emptyHtml,'<section class="profile-hero"','<div class="profile-grid">'),'/assets/gamification/medals/'),'no default medal artwork is fabricated in the profile header');
ok(!str_contains($emptyHtml,'نشان‌های منتخب'),'a visitor sees no featured section when nothing is selected');

$directory=learner_directory('',1);
$byId=[];
foreach ($directory['learners'] as $learner) $byId[(int)$learner['id']]=$learner;
ok(isset($byId[$active]) && ($byId[$active]['medal']['key'] ?? null)==='silver','the directory card data carries the learner medal');
ok(isset($byId[$empty]) && $byId[$empty]['medal']===null,'a learner without a medal carries no medal in the card data');
$learnersHtml=render(static fn()=>page_learners($directory,'',false));
ok(str_contains($learnersHtml,'lv-card__medal') && str_contains($learnersHtml,'medals/silver_medal.webp'),'the medal appears on the community user card');
same(substr_count($learnersHtml,'class="lv-card__medal"'),1,'only the learner with a medal gets a card medal');
$activeCard=between($learnersHtml,'href="/member/'.$active.'"','</a></li>');
ok(strpos($activeCard,'lv-card__medal') < strpos($activeCard,'lv-card__avatar'),'the medal sits above the card content');
ok(!str_contains($learnersHtml,'medals/copper_medal.webp'),'no Copper medal appears for learners without one');

$hydrated=community_feed_hydrate([['id'=>1,'user_id'=>$active,'name'=>'کاربر فعال','title'=>'پست آزمایشی','body'=>'متن آزمایشی','created_at'=>'2026-12-15 10:00:00','kind'=>'discussion','category'=>'general','image'=>'']],0);
ok(($hydrated[0]['author_medal']['key'] ?? null)==='silver','a feed post carries its author medal from backend data');
$feedCard=community_feed_card($hydrated[0],null,'community/feed');
ok(str_contains($feedCard,'cf-post__medal') && str_contains($feedCard,'medals/silver_medal.webp'),'the feed card shows the author medal');
$suggestionHtml=suggestions_view([['id'=>$active,'name'=>'کاربر فعال','bio'=>'','profile_image'=>'','xp'=>600,'completed'=>0,'posts'=>0,'level'=>skill_level(600),'medal'=>['key'=>'silver','title'=>'توانمند','title_en'=>'Silver','order'=>3],'following'=>false,'is_self'=>false]],null,'learners');
ok(str_contains($suggestionHtml,'pf-medal') && str_contains($suggestionHtml,'medals/silver_medal.webp'),'the member suggestion rows show the medal');
ok(str_contains((string)file_get_contents(ROOT.'/src/community_feed_views.php'),'cf-post__medal'),'the feed view wires the author medal');

echo "\n".$pass." passed, ".$fail." failed\n";
exit($fail>0 ? 1 : 0);

