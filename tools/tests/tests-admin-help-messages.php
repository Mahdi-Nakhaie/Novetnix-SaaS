<?php
declare(strict_types=1);

/*
 * The messages viewer, the help center, and the presentation pass that came
 * with them.
 *
 * It seeds two learners and a short conversation, reads the module through its
 * own functions, renders every page the owner can reach and checks three things
 * the owner asked for by name: the last two cards on a page are no longer
 * glued together (balanced markup), the date inputs lost their labels, and the
 * new controls are actually shipped in the stylesheet and the script.
 *
 *   APP_ROOT=/var/www/noventix ADMIN_HELP_DB=/tmp/x/db.sqlite php tools/tests/tests-admin-help-messages.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$dbPath=getenv('ADMIN_HELP_DB') ?: '/tmp/nv-admin-help/db.sqlite';
@mkdir(dirname($dbPath),0770,true);
if (!is_file($dbPath)) {
    $pdo=new PDO('sqlite:'.$dbPath);
    $pdo->exec((string)file_get_contents(ROOT.'/database/schema.sqlite.sql'));
    foreach (glob(ROOT.'/database/migrations/*.sqlite.sql') ?: [] as $migration) {
        try { $pdo->exec((string)file_get_contents($migration)); } catch (Throwable $e) { }
    }
    $pdo=null;
}
putenv('DB_DSN=sqlite:'.$dbPath);
ob_start();
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';

$pass=0; $fail=0;
function ok(bool $condition,string $label,mixed $detail=''): void {
    global $pass,$fail;
    $detail=(string)$detail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label".($detail!==''?' — '.$detail:'')."\n"; }
}
function render(callable $page): string {
    ob_start();
    $page();
    return (string)ob_get_clean();
}
function balanced(string $html,string $tag): bool {
    return substr_count($html,'<'.$tag)===substr_count($html,'</'.$tag.'>');
}

$owner=['id'=>1,'name'=>'mahdi.owner','username'=>'mahdi.owner','phone'=>'09121234567','role'=>'owner','status'=>'active','created_at'=>time()-86400];

q('INSERT INTO users(name,phone,role,created_at,status) VALUES (?,?,?,?,?)',['علی رضایی','09121110001','student',gmdate('Y-m-d H:i:s',time()-86400*20),'active']);
$ali=(int)db()->lastInsertId();
q('INSERT INTO users(name,phone,role,created_at,status) VALUES (?,?,?,?,?)',['سارا محمدی','09121110002','student',gmdate('Y-m-d H:i:s',time()-86400*15),'active']);
$sara=(int)db()->lastInsertId();
q('INSERT INTO users(name,phone,role,created_at,status,suspended_at,suspended_reason) VALUES (?,?,?,?,?,?,?)',
  ['رضا کریمی','09121110003','student',gmdate('Y-m-d H:i:s',time()-86400*10),'suspended',gmdate('Y-m-d H:i:s',time()-86400),'نقض شرایط استفاده']);
$reza=(int)db()->lastInsertId();

q('INSERT INTO direct_messages(sender_id,recipient_id,entity_hash,body,created_at,read_at) VALUES (?,?,?,?,?,?)',
  [$ali,$sara,hash('sha256','a1'),'سلام، تمرین فصل دوم را دیدی؟',gmdate('Y-m-d H:i:s',time()-7200),null]);
q('INSERT INTO direct_messages(sender_id,recipient_id,entity_hash,body,created_at,read_at) VALUES (?,?,?,?,?,?)',
  [$sara,$ali,hash('sha256','a2'),'بله، تا نصفه رفتم.',gmdate('Y-m-d H:i:s',time()-3600),gmdate('Y-m-d H:i:s',time()-3000)]);
q('INSERT INTO direct_messages(sender_id,recipient_id,entity_hash,body,created_at,read_at) VALUES (?,?,?,?,?,?)',
  [$ali,$sara,hash('sha256','a3'),'=SUM(A1:A9)',gmdate('Y-m-d H:i:s',time()-1800),null]);
q('INSERT INTO direct_messages(sender_id,recipient_id,entity_hash,body,created_at,read_at) VALUES (?,?,?,?,?,?)',
  [$reza,$ali,hash('sha256','a4'),'پیام نامناسب نمونه',gmdate('Y-m-d H:i:s',time()-900),null]);

/* -------------------------------------------------------------------------
 * The data layer
 * ---------------------------------------------------------------------- */

echo "messages — the reader\n";
$counts=admin_messages_counts();
ok($counts['total']===4,'all four messages are counted','total='.$counts['total']);
ok($counts['unread']===3,'three messages are unread','unread='.$counts['unread']);
ok($counts['threads']===2,'two distinct conversations are counted','threads='.$counts['threads']);

$list=admin_messages_list(admin_messages_filters([]));
ok(count($list['rows'])===4,'the unfiltered list returns every message','rows='.count($list['rows']));
ok((int)$list['rows'][0]['id']>(int)$list['rows'][3]['id'],'the newest message is first');

$unread=admin_messages_list(admin_messages_filters(['state'=>'unread']));
ok($unread['total']===3,'the unread filter keeps only unread rows','total='.$unread['total']);
$read=admin_messages_list(admin_messages_filters(['state'=>'read']));
ok($read['total']===1,'the read filter keeps only read rows','total='.$read['total']);

$byBody=admin_messages_list(admin_messages_filters(['q'=>'تمرین']));
ok($byBody['total']===1,'search matches the message body','total='.$byBody['total']);
$byName=admin_messages_list(admin_messages_filters(['q'=>'سارا']));
ok($byName['total']===3,'search matches a participant name','total='.$byName['total']);
$byPhone=admin_messages_list(admin_messages_filters(['q'=>'09121110001']));
ok($byPhone['total']===4,'search matches a participant phone','total='.$byPhone['total']);
$byUser=admin_messages_list(admin_messages_filters(['user'=>$reza]));
ok($byUser['total']===1,'the user filter keeps that account’s messages','total='.$byUser['total']);

$thread=admin_messages_thread($ali,$sara);
ok(count($thread['rows'])===3,'the thread returns only the pair’s messages','rows='.count($thread['rows']));
ok(!$thread['truncated'],'a short thread is not truncated');
ok((int)$thread['rows'][0]['id']<(int)$thread['rows'][2]['id'],'the thread is oldest first');
ok(admin_messages_thread($ali,$ali)['rows']===[],'a thread with itself is empty');

$export=admin_export_messages(['q'=>'تمرین']);
ok($export['filename']==='noventix-messages.csv','the export has a stable file name');
ok($export['header'][5]==='متن پیام','the export names the message column');
ok(count($export['rows'])===1,'the export applies the same filter as the list');
ok(str_starts_with(finance_csv_cell('=SUM(A1:A9)'),"\"'="),'a formula-like message is neutralised in the file');
$formula=admin_export_messages(['q'=>'=SUM']);
ok($formula['rows']!==[],'the formula-like message is exported');
ok(str_contains(finance_csv_line($formula['rows'][0]),"\"'=SUM(A1:A9)\""),'the writer neutralises the formula-like message');

/* -------------------------------------------------------------------------
 * The pages
 * ---------------------------------------------------------------------- */

echo "pages — messages and help\n";
$messagesHtml=render(static fn() => admin_page_messages($owner,[]));
ok(str_contains($messagesHtml,'data-adm-live-form="1"'),'the message filters are a live form');
ok(str_contains($messagesHtml,'data-adm-live-results'),'the message list has a live result block');
ok(str_contains($messagesHtml,'adm-msg-suspend-'.$ali),'an active sender gets a suspend dialog');
ok(str_contains($messagesHtml,'data-adm-dialog-open="adm-msg-suspend-'.$ali.'"'),'the suspend button opens its own dialog');
ok(!str_contains($messagesHtml,'adm-msg-suspend-'.$reza),'a suspended sender gets no second suspend dialog');
ok(str_contains($messagesHtml,'admin/messages/'.$ali.'/'.$sara) || str_contains($messagesHtml,'admin/messages/'.$sara.'/'.$ali),'a row links to the conversation');
ok(!str_contains($messagesHtml,'Warning:') && !str_contains($messagesHtml,'Notice:'),'the messages page renders without a PHP warning');
ok(balanced($messagesHtml,'div'),'the messages page has balanced divs');
ok(balanced($messagesHtml,'section'),'the messages page has balanced sections');

$threadHtml=render(static fn() => admin_page_message_thread($owner,$ali,$sara,[]));
ok(str_contains($threadHtml,'adm-msg--right'),'the second participant’s messages sit on the other side');
ok(str_contains($threadHtml,'data-adm-dialog-open="adm-msg-suspend-'.$ali.'"'),'the thread offers suspension for a participant');
ok(substr_count($threadHtml,'adm-msg__body')===3,'every message in the thread is rendered','bubbles='.substr_count($threadHtml,'adm-msg__body'));
ok(!str_contains($threadHtml,'Warning:') && !str_contains($threadHtml,'Notice:'),'the thread page renders without a PHP warning');
ok(balanced($threadHtml,'div'),'the thread page has balanced divs');
ok(balanced($threadHtml,'section'),'the thread page has balanced sections');

$helpHtml=render(static fn() => admin_page_help($owner,[]));
foreach ([
    'help-panel'=>'the panel structure section',
    'help-dashboard'=>'the dashboard section',
    'help-analytics'=>'the analytics section',
    'help-users'=>'the users section',
    'help-messages'=>'the messages section',
    'help-revenue'=>'the revenue section',
    'help-support'=>'the support section',
    'help-account'=>'the account and logout section',
] as $anchor=>$label) {
    ok(str_contains($helpHtml,'id="'.$anchor.'"'),$label.' is present');
}
ok(str_contains($helpHtml,'فعالیت معتبر یعنی چه؟'),'the help center answers what a valid activity is');
ok(str_contains($helpHtml,'روش محاسبه'),'the help center explains the calculation');
ok(str_contains($helpHtml,'قواعد محاسبه'),'the help center explains the revenue rules');
ok(str_contains($helpHtml,'درباره وضعیت‌ها'),'the help center explains the statuses');
ok(str_contains($helpHtml,'خروج از حساب'),'the help center explains logout');
ok(str_contains($helpHtml,'course_started'),'the active-event list comes from the live constant');
ok(str_contains($helpHtml,'adm-help-toc'),'the help center has a table of contents');
ok(!str_contains($helpHtml,'Warning:') && !str_contains($helpHtml,'Notice:'),'the help page renders without a PHP warning');
ok(balanced($helpHtml,'div'),'the help page has balanced divs');
ok(balanced($helpHtml,'section'),'the help page has balanced sections');

$routes=admin_routes();
ok(($routes['admin/messages']['handler'] ?? '')==='admin_page_messages','the messages page is in the registry');
ok(($routes['admin/help']['handler'] ?? '')==='admin_page_help','the help page is in the registry');
ok(array_key_exists('messages',admin_export_kinds()),'the messages table has a CSV kind');

// The card fix: every page that used to nest its last two cards must still
// produce balanced markup after the shared kit change.
$pages=[
    'users'=>static fn() => admin_page_users($owner,[]),
    'user detail'=>static fn() => admin_page_user_detail($owner,$ali,[]),
    'account'=>static fn() => admin_page_account($owner,[]),
    'dashboard'=>static fn() => admin_page_dashboard($owner,['range'=>'30d']),
    'analytics'=>static fn() => admin_page_analytics($owner,['range'=>'30d']),
    'cohort'=>static fn() => admin_page_cohort($owner,['granularity'=>'week']),
    'revenue'=>static fn() => admin_page_revenue($owner,['range'=>'30d']),
    'subscriptions'=>static fn() => admin_page_subscriptions($owner,['range'=>'30d']),
    'support'=>static fn() => admin_page_support($owner,[]),
];
foreach ($pages as $label=>$page) {
    $html=render($page);
    ok(balanced($html,'div'),$label.' has balanced divs');
    ok(balanced($html,'section'),$label.' has balanced sections');
}

/* -------------------------------------------------------------------------
 * The controls
 * ---------------------------------------------------------------------- */

echo "controls — dates, selects and close marks\n";
$range=adm_daterange_labeled('from',null,'to',null);
ok(!str_contains($range,'از تاریخ ثبت‌نام') && !str_contains($range,'تا تاریخ ثبت‌نام'),'the registration-date labels are gone');
ok(substr_count($range,'type="date"')===2,'both date inputs are still rendered');
ok(str_contains($range,'adm-input--date'),'the date inputs carry their own style');
ok(str_contains($range,'aria-label="از تاریخ"'),'the date inputs keep an accessible name');

$select=adm_select('status','active',[''=>'همه','active'=>'فعال'],'وضعیت حساب');
ok(str_contains($select,'data-adm-select'),'a select is marked for the custom menu');
ok(str_contains($select,'aria-label="وضعیت حساب"'),'the select keeps an accessible name');
ok(str_contains($select,'name="status"'),'the native select still submits');

$toolbar=adm_filter_toolbar(['action'=>'/admin/users','fields'=>'','live'=>true,'live_target'=>'[data-adm-live-results]']);
ok(str_contains($toolbar,'data-adm-live-form="1"'),'a live toolbar is marked for the script');
ok(str_contains($toolbar,'data-adm-live-target="[data-adm-live-results]"'),'the live toolbar names its result block');

$css=(string)file_get_contents(ROOT.'/public/assets/admin-panel.css');
ok(str_contains($css,'.adm-section{') && str_contains($css,'padding:28px 32px'),'the prose blocks have more padding');
ok(str_contains($css,'font-size:1.0625rem;line-height:2.05'),'the prose blocks have larger text');
ok(str_contains($css,'.adm-section+.adm-section{margin-block-start:24px}'),'two prose blocks keep their distance');
ok(str_contains($css,'font-size:.9375rem}') && str_contains($css,'.adm-mini-table{'),'the chart data table is larger');
ok(str_contains($css,'.adm-chart__data{margin:14px 2px 4px;font-size:.9375rem'),'the chart data block is larger');
ok(str_contains($css,'.adm-input--date{flex:1 1 168px;max-width:230px;min-height:42px'),'the date input is shorter and wider');
ok(str_contains($css,'.adm-filters__submit{min-height:48px;padding:12px 26px;font-size:1rem}'),'the filter button has more padding and larger text');
ok(str_contains($css,'.adm-filters__reset svg{color:var(--brand)}'),'the filter reset mark is purple');
ok(str_contains($css,'.adm-dialog__close button{') && str_contains($css,'color:var(--brand)'),'the dialog close mark is purple');
ok(str_contains($css,'.adm-select__menu'),'the custom select menu is styled');
ok(str_contains($css,'.adm-select__option[aria-selected="true"]'),'the selected option is marked');
ok(str_contains($css,'.adm-msg--right'),'the other side of a conversation is styled');
ok(str_contains($css,'.adm-help-layout'),'the help center has its own layout');
ok(str_contains($css,'[data-adm-live-results].is-loading'),'a live search shows a busy state');

$js=(string)file_get_contents(ROOT.'/public/assets/admin.js');
ok(str_contains($js,'function initSelects('),'the script paints custom selects');
ok(str_contains($js,'function initLiveForms('),'the script drives live filters');
ok(str_contains($js,'data-adm-live-form'),'the script looks for the live toolbar');
ok(str_contains($js,'window.history.replaceState'),'a live filter keeps the address bar honest');
ok(str_contains($js,'initSelects(content)'),'custom selects are re-bound after a page change');
ok(str_contains($js,'initLiveForms(content)'),'live filters are re-bound after a page change');
ok(str_contains($js,"charAt(0) === '#'"),'an in-page anchor is not intercepted as a page change');
ok(!str_contains($js,'eval('),'the script never evaluates strings');

echo "\n$pass passed, $fail failed\n";
ob_end_flush();
exit($fail===0 ? 0 : 1);
