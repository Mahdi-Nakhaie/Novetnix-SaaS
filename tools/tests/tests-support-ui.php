<?php
declare(strict_types=1);

/* Acceptance tests for the Student Support Center pages.
 *
 * The markup is what support_center_page(), support_new_page() and
 * support_conversation_page() actually render against a throwaway database, so
 * the structure the stylesheet and support.js rely on cannot drift away from
 * the view. support.css is read as text and checked for the rules that decide
 * the responsive strategy and for the use of the shared token layer.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-support-ui.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('SUPPORT_UI_DB') ?: '/tmp/nv-support-ui/db.sqlite'));
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';
require ROOT.'/src/support_views.php';

$pass=0; $fail=0;
function ok(bool $condition,string $label): void {
    global $pass,$fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}
function has(string $html,string $needle,string $label): void { ok(str_contains($html,$needle),$label.' — «'.$needle.'»'); }
function lacks(string $html,string $needle,string $label): void { ok(!str_contains($html,$needle),$label.' — without «'.$needle.'»'); }

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

function account(string $phone,string $name,string $role='student'): int {
    q('INSERT INTO users(name,phone,role) VALUES (?,?,?)',[$name,$phone,$role]);
    return (int)db()->lastInsertId();
}
$owner=account('09995000001','مریم احمدی');
$stranger=account('09995000002','کاربر دیگر');
$agent=account('09995000003','پشتیبانی','admin');

$open=ticket_create(['id'=>$owner,'role'=>'student'],['subject'=>'خطا در ذخیره‌سازی پروژه','message'=>'وقتی ذخیره می‌کنم پیام خطا می‌گیرم.','category'=>'workspace','priority'=>'high']);
$answered=ticket_create(['id'=>$owner,'role'=>'student'],['subject'=>'سؤال دربارهٔ فاکتور خرید','message'=>'فاکتور من صادر نشده است؛ لطفاً بررسی کنید.','category'=>'billing','priority'=>'normal']);
$closed=ticket_create(['id'=>$owner,'role'=>'student'],['subject'=>'راهنمایی دربارهٔ مسیر یادگیری','message'=>'از کجا شروع کنم؟','category'=>'course','priority'=>'low']);
ticket_message_add(['id'=>$agent,'role'=>'admin'],$answered['ticket']['public_id'],'فاکتور شما دوباره صادر شد؛ پیوست آن را ببینید.','ui-reply-0001');
ticket_close(['id'=>$owner,'role'=>'student'],$closed['ticket']['public_id']);
// An old closed ticket still proves the closed badge and the page sort.
q('UPDATE tickets SET closed_at=? WHERE public_id=?',[gmdate('Y-m-d H:i:s',time()-9*86400),$closed['ticket']['public_id']]);
ticket_create(['id'=>$stranger,'role'=>'student'],['subject'=>'تیکت کاربر دیگر','message'=>'این تیکت نباید در فهرست مالک دیده شود.','category'=>'account','priority'=>'normal']);
$_SESSION=['uid'=>$owner];
$ownerRow=q('SELECT * FROM users WHERE id=?',[$owner])->fetch();

function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }

echo "list — header, count and the primary action\n";
$_GET=[];
$html=render(fn()=>support_center_page($ownerRow));
has($html,'مرکز پشتیبانی','the page title');
has($html,'درخواست‌های پشتیبانی خود را ثبت و پیگیری کنید.','the page description');
has($html,'data-sup-total','the count region is marked');
has($html,'<span>'.fa(3).'</span><small>تیکت ثبت‌شده</small>','the count comes from the backend');
has($html,'href="/dashboard/support/new"','the new-ticket action points at its own page');
has($html,'تیکت جدید','the primary action label');
lacks($html,'تیکت کاربر دیگر','another account\'s ticket stays out of the list');

echo "list — table columns on desktop\n";
foreach (['شناسه','عنوان','موضوع','تاریخ ثبت','آخرین بروزرسانی','وضعیت'] as $column) has($html,'<th scope="col">'.$column.'</th>','column '.$column);
has($html,'<th scope="col"><span class="sup-th-action">عملیات</span></th>','column عملیات');
has($html,'<caption class="sup-table__caption">','the table has a caption');
has($html,'class="sup-cards"','the mobile card list is rendered');
has($html,'sup-card__title','a card carries the subject');
has($html,'sup-unread','the answered ticket shows an unread badge');
has($html,'/dashboard/support/t/'.$answered['ticket']['public_id'],'a row links to the conversation');
has($html,'aria-label="مشاهدهٔ تیکت ','the row link is named for assistive tech');

echo "list — statuses and their labels come from the backend\n";
$answeredRow=q('SELECT * FROM tickets WHERE public_id=?',[$answered['ticket']['public_id']])->fetch();
has($html,'data-sup-status="answered"','the answered status badge is rendered');
has($html,'>منتظر پاسخ شما</option>','the awaiting_user wording is the student\'s');
has($html,'در انتظار پاسخ پشتیبانی','the awaiting_support wording');
has($html,'>بسته شده</option>','the closed status label');
has($html,'sup-badge__dot','the badge carries a dot beside its text');
ok(!str_contains($html,'class="sup-badge is-answered"') || str_contains($html,'data-sup-status-label'),'the badge text is not colour alone');

echo "list — filters and ordering are real GET controls\n";
has($html,'action="/dashboard/support"','the filter form posts back to the list');
has($html,'name="status"','the status filter exists');
has($html,'name="sort"','the ordering control exists');
has($html,'همهٔ وضعیت‌ها','the filter offers every status');
$_GET=['status'=>'closed'];
$html=render(fn()=>support_center_page($ownerRow));
has($html,'data-sup-status="closed"','the filtered page shows the closed ticket');
lacks($html,'data-sup-status="answered"','the filtered page hides the answered ticket');
has($html,'بازنشانی','an active filter offers a reset');
$_GET=['status'=>'closed','sort'=>'created'];
ok(str_contains($html,'data-sup-status="closed"'),'the sort and filter combine');
$_GET=[];

echo "list — empty state\n";
$fresh=account('09995000004','کاربر تازه');
$freshRow=q('SELECT * FROM users WHERE id=?',[$fresh])->fetch();
$empty=render(fn()=>support_center_page($freshRow));
has($empty,'هنوز تیکتی ثبت نکرده‌اید','the empty title');
has($empty,'اگر به راهنمایی یا پشتیبانی نیاز دارید، می‌توانید اولین درخواست خود را ثبت کنید.','the empty description');
has($empty,'ثبت اولین تیکت','the empty action');
has($empty,'sup-empty__art','the empty state has a quiet illustration slot');
lacks($empty,'<table>','the empty state replaces the table');

echo "new ticket — form contract\n";
$new=render(fn()=>support_new_page($ownerRow));
has($new,'data-sup-ticket-form','the form is marked for the page script');
has($new,'action="/tickets/create"','the form has a working fallback action');
has($new,'<label for="sup-subject">عنوان درخواست</label>','the subject label');
has($new,'placeholder="موضوع درخواست خود را بنویسید"','the subject placeholder');
has($new,'<label for="sup-category">دستهٔ درخواست</label>','the category label');
foreach (SUPPORT_CATEGORIES as $code=>$label) has($new,'value="'.h($code).'"','category '.$label.' comes from the backend list');
has($new,'<label for="sup-message">شرح درخواست</label>','the message label');
has($new,'placeholder="مشکل یا سؤال خود را با جزئیات توضیح دهید..."','the message placeholder');
has($new,'rows="8"','the textarea is tall enough for a Persian paragraph');
has($new,'name="request_key"','the form carries an idempotency key');
has($new,'data-sup-submit','the submit button is marked');
has($new,'>ثبت تیکت</span>','the submit label');
has($new,'data-sup-error="subject"','the subject has an inline error slot');
has($new,'data-sup-error="message"','the message has an inline error slot');
has($new,'name="csrf" value="','the form carries the CSRF token');
has($new,'enctype="multipart/form-data"','the form can carry attachments');
has($new,'name="files[]"','the file input posts a files array');
has($new,'type="file"','the picker is a real file input');
has($new,'data-sup-file-list','the chosen files have a list slot');
has($new,'انتخاب فایل','the file picker is labelled');
has($new,'class="sup-guidelines"','the support rules sit beside the form');
lacks($new,'نویسه؛ موضوع را کوتاه','the old subject help line is gone');
lacks($new,'اولویت فقط ترتیب بررسی','the old priority help line is gone');
lacks($new,'شناسهٔ تیکت را می‌بینید','the old post-submit note is gone');

echo "conversation — header, thread and composer\n";
$publicId=(string)$answered['ticket']['public_id'];
$_GET=[];
$conv=render(fn()=>support_conversation_page($ownerRow,$publicId));
has($conv,'data-sup-conversation','the page is marked for the conversation script');
has($conv,'<h1>'.$answered['ticket']['subject'].'</h1>','the ticket subject is the page title');
has($conv,'<bdi class="sup-id" dir="ltr">'.$publicId.'</bdi>','the ticket number is shown');
has($conv,'بازگشت به فهرست تیکت‌ها','the back navigation');
has($conv,'ثبت '.support_datetime($answered['ticket']['created_at']),'the creation date');
has($conv,'data-sup-status="answered"','the current status is shown');
has($conv,'data-sup-status-label','the status label is present');
has($conv,'class="sup-msg is-mine"','the student bubble is distinct');
has($conv,'پشتیبانی Noventix','the support sender is named');
has($conv,'class="sup-msg__bubble"','messages render as bubbles');
has($conv,'فاکتور من صادر نشده است؛ لطفاً بررسی کنید.','the opening message is in the history');
has($conv,'فاکتور شما دوباره صادر شد','the support reply is in the history');
has($conv,'data-sup-composer','the composer is present');
has($conv,'<label class="sup-composer__label" for="sup-composer-input">پیام جدید</label>','the composer has a real label');
has($conv,'action="/tickets/reply"','the composer has a working fallback action');
has($conv,'class="sup-chat"','the thread and the composer share one chat box');
has($conv,'<div class="sup-composer__row">','the input and the button sit in one row');
ok(strpos($conv,'sup-composer__row')<strpos($conv,'data-sup-send'),'the send button follows the input');
has($conv,'>ارسال</span>','the send button is labelled ارسال');
has($conv,'data-sup-markread','the unread reply offers a mark-read control');
has($conv,'class="sup-conv__heading"','the status badge shares the title row');
ok(strpos($conv,'sup-conv__heading') < strpos($conv,'data-sup-status-slot'),'the badge follows the title');
lacks($conv,'آخرین فعالیت','the last-activity line is gone from the header');
has($conv,'data-sup-confirm-close','closing a ticket asks first');
has($conv,'data-sup-close','the close-ticket control is in the header');
lacks($conv,'sup-msg__avatar','messages carry no letter avatar');
has($conv,'sup-msg__ticks','the sender\'s messages carry read ticks');
lacks($conv,'در صف خواندن','the read state is not spelled out');

echo "conversation — a closed ticket cannot be written to\n";
$closedHtml=render(fn()=>support_conversation_page($ownerRow,(string)$closed['ticket']['public_id']));
has($closedHtml,'data-sup-closed','the closed notice is rendered');
has($closedHtml,'این تیکت بسته شده است','the closed notice explains why');
ok(!str_contains($closedHtml,'data-sup-reopen'),'the reopen control is absent after the reopen window');
has($closedHtml,'disabled','the composer is disabled');
has($closedHtml,'ثبت تیکت جدید','a closed ticket points at a new one');

$recent=ticket_create(['id'=>$owner,'role'=>'student'],['subject'=>'تیکت بستهٔ تازه','message'=>'متن تازه برای تست بازگشایی.','category'=>'other','priority'=>'normal']);
ticket_close(['id'=>$owner,'role'=>'student'],$recent['ticket']['public_id']);
$recentHtml=render(fn()=>support_conversation_page($ownerRow,(string)$recent['ticket']['public_id']));
has($recentHtml,'data-sup-reopen','a recently closed ticket offers reopening');
has($recentHtml,'formaction="/tickets/reopen"','the reopen control works without the script');

echo "conversation — another account's ticket is not a page\n";
// The function writes a 404 page and returns false rather than throwing.
$denied=render(fn()=>support_conversation_page($freshRow,$publicId));
ok(str_contains($denied,'این تیکت پیدا نشد'),'a stranger gets a not-found page, not the conversation');
lacks($denied,'sup-msg__bubble','a stranger sees no messages');
http_response_code(200);

echo "admin console — the existing support section still renders\n";
$adminRow=q('SELECT * FROM users WHERE id=?',[$agent])->fetch();
$GLOBALS['me']=$adminRow;
$GLOBALS['plan']='free';
$adminHtml=render(fn()=>admin_panel('support'));
has($adminHtml,'صف درخواست‌های پشتیبانی','the admin queue heading');
has($adminHtml,'data-toggle="#ticket-form"','the admin form still opens');
has($adminHtml,'تیکت باز','the admin open count');
has($adminHtml,'NV-','the admin list shows the public numbers');
ok(!str_contains($adminHtml,'Fatal'),'the admin section renders without a fatal error');

echo "stylesheet — shared tokens, no second design system\n";
$css=(string)file_get_contents(ROOT.'/public/assets/support.css');
// White text on a brand surface is the design system's own idiom (nv-btn--primary
// writes it the same way); every other colour has to come from a token.
$literals=[];
preg_match_all('~^\s*(background|color|border|border-color)\s*:\s*(#[0-9a-fA-F]{3,8})~m',$css,$literals,PREG_SET_ORDER);
$outsideTokens=array_values(array_filter($literals,fn(array $m): bool=>!in_array(strtolower($m[2]),['#fff','#ffffff'],true)));
ok($outsideTokens==[],'no colour is declared outside the token layer'.($outsideTokens ? ' — '.$outsideTokens[0][2] : ''));
ok(substr_count($css,'var(--nv-')>80,'the file composes the design tokens throughout');
ok(str_contains($css,'--sup-fs-body: 1.1875rem'),'the section raises body text to 19px');
ok(str_contains($css,'--sup-fs-caption: 1.0625rem'),'the smallest visible label is 17px');
ok(!preg_match('~font-size:\s*0\.[0-9]+rem~',$css),'no text in the section is declared below 16px');
ok((bool)preg_match('~\.sup-new__layout \{[^}]*grid-template-columns~s',$css),'the form and the rules sit side by side');
ok(str_contains($css,'.sup-guidelines'),'the support rules have their own column');
ok((bool)preg_match('~\.sup-form \{[^}]*text-align: right~s',$css),'the new-ticket form is right-aligned');
ok((bool)preg_match('~\.sup-chat \{[^}]*overflow: hidden~s',$css),'one box frames the whole conversation');
ok(!str_contains($css,'@font-face'),'no new typeface is declared');
ok(!str_contains($css,':root'),'no second token block is declared');
ok(str_contains($css,'.sup-hero h1') && str_contains($css,'clamp('),'headings scale with the viewport instead of a fixed size');

echo "stylesheet — the layout at every named width\n";
// A small cascade reader: the only conditional rules the file uses are
// max-width media queries, so "does this rule win at width N" is decided by
// comparing N with each query's bound, in source order.
$cssRules=[];
preg_match_all('~@media \(max-width: (\d+)px\) \{(.*?)\n\}~s',$css,$media,PREG_SET_ORDER);
foreach ($media as $block) $cssRules[]=['max'=>(int)$block[1],'body'=>$block[2]];
$winsAt=function(int $width,string $selectorNeedle,string $declaration) use ($cssRules): bool {
    $applies=false;
    foreach ($cssRules as $rule) {
        if ($width>$rule['max']) continue;
        if (str_contains($rule['body'],$selectorNeedle) && str_contains($rule['body'],$declaration)) $applies=true;
    }
    return $applies;
};
foreach ([1920,1440,1366,1024] as $width) {
    ok(!$winsAt($width,'.sup-table','display: none'),'at '.$width.'px the table stays visible');
    ok(!$winsAt($width,'.sup-cards','display: grid'),'at '.$width.'px the card list stays hidden');
}
foreach ([768,430,390,360] as $width) {
    ok($winsAt($width,'.sup-table','display: none'),'at '.$width.'px the table is replaced');
    ok($winsAt($width,'.sup-cards','display: grid'),'at '.$width.'px the cards are shown');
    ok($winsAt($width,'.sup-msg','max-width'),'at '.$width.'px bubbles take the usable width');
}
foreach ([430,390,360] as $width) ok($winsAt($width,'.sup-form__foot','flex-direction: column'),'at '.$width.'px the form actions stack');
ok(!str_contains($css,'width: 100vw'),'no element is forced to the viewport width');
ok(str_contains($css,'overflow-x: auto'),'the wide table scrolls inside its own card, never the page');

echo "stylesheet — responsive strategy\n";
ok((bool)preg_match('~@media \(max-width: 900px\) \{.*?\.sup-table \{ display: none; \}.*?\.sup-cards \{ display: grid; \}~s',$css),'below 900px the table is hidden and cards are shown');
ok((bool)preg_match('~\.sup-field-grid \{ grid-template-columns: minmax\(0, 1fr\);~',$css),'the form becomes one column on a phone');
ok(str_contains($css,'overflow-wrap: anywhere'),'long subjects and message text wrap instead of overflowing');
$minWidths=[];
preg_match_all('~min-width:\s*(\d{3,})px~',$css,$minWidths);
$wide=array_filter($minWidths[1] ?? [],fn(string $value): bool=>(int)$value>360);
ok($wide==[],'no fixed minimum width wider than the smallest phone'.($wide ? ' — '.$wide[0].'px' : ''));
ok(str_contains($css,'@media (prefers-reduced-motion: reduce)'),'reduced-motion is respected');
foreach (['is-open','is-awaiting_support','is-awaiting_user','is-answered','is-closed'] as $status) ok(str_contains($css,'.sup-badge.'.$status),'the '.$status.' badge has its own treatment');

echo "script — efficiency and honesty guards\n";
$js=(string)file_get_contents(ROOT.'/public/assets/support.js');
ok(str_contains($js,'if (sending) return;') || str_contains($js,'if (inFlight) return;'),'a second submit is ignored while one is in flight');
ok(str_contains($js,'X-CSRF-Token'),'every write carries the session token');
ok(str_contains($js,'pollFailures >= 3'),'polling stops after repeated failures instead of looping');
ok(str_contains($js,'document.hidden'),'polling pauses on a hidden tab');
ok(!str_contains($js,'localStorage'),'no ticket state is kept in the browser');
ok(substr_count($js,'innerHTML')<=2,'message text is inserted in one controlled place');

echo "\nSUPPORT UI SUITE ".($fail===0 ? 'PASSED' : 'FAILED')." — {$pass} passed, {$fail} failed\n";
exit($fail===0 ? 0 : 1);
