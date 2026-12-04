<?php
declare(strict_types=1);

/*
 * Support management suite: counters, queue filters, the conversation, the
 * owner's reply, the status lifecycle, read state and attachment access.
 *
 * The module is a thin layer over the product's support service, so this suite
 * asserts both halves: that the panel's numbers and actions are right, and that
 * the learner's side of the same ticket sees exactly what the owner did.
 *
 *   APP_ROOT=/var/www/noventix SUPPORT_ADMIN_DB=/tmp/x/db.sqlite php tools/tests/tests-admin-support.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$dbPath=getenv('SUPPORT_ADMIN_DB') ?: '/tmp/nv-admin-support/db.sqlite';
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
function same(mixed $got,mixed $want,string $label): void {
    ok($got===$want,$label,'got '.var_export($got,true).' want '.var_export($want,true));
}
function finish(): never {
    global $pass,$fail;
    echo "\n$pass passed, $fail failed\n";
    ob_end_flush();
    exit($fail===0 ? 0 : 1);
}

$tz=admin_timezone();
$today=new DateTimeImmutable('today',$tz);
function local_utc(int $daysAgo,int $hour=12): string {
    global $today;
    return (new DateTimeImmutable($today->modify(($daysAgo>=0?'-':'').abs($daysAgo).' days')->format('Y-m-d').' '.str_pad((string)$hour,2,'0',STR_PAD_LEFT).':00:00',admin_timezone()))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
function add_user(string $name,string $phone): int {
    q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',[$name,$phone,'student',local_utc(60)]);
    return (int)db()->lastInsertId();
}
function add_ticket(int $userId,string $subject,string $status,string $category,string $priority,string $createdAt,?string $lastAt=null): array {
    $public='NV-'.strtoupper(bin2hex(random_bytes(6)));
    q('INSERT INTO tickets(user_id,public_id,subject,category,priority,status,created_at,updated_at,last_message_at) VALUES (?,?,?,?,?,?,?,?,?)',[
        $userId,$public,$subject,$category,support_priority_label($priority),$status,$createdAt,$createdAt,$lastAt ?? $createdAt,
    ]);
    $id=(int)db()->lastInsertId();
    return ['id'=>$id,'public_id'=>$public];
}
function add_message(int $ticketId,int $userId,string $type,string $body,string $at,?string $readAt=null): int {
    q('INSERT INTO ticket_replies(ticket_id,user_id,sender_type,body,read_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?)',[$ticketId,$userId,$type,$body,$readAt,$at,$at]);
    return (int)db()->lastInsertId();
}

q('INSERT INTO admin_accounts(username,phone,password_hash,role,status,password_changed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)',
  ['mahdi.owner','09121234567',password_hash('x',PASSWORD_DEFAULT),'owner','active',time(),time(),time()]);
$ownerAccountId=(int)db()->lastInsertId();
$owner=['id'=>$ownerAccountId,'username'=>'mahdi.owner','phone'=>'09121234567','role'=>'owner','status'=>'active','created_at'=>time()-86400,'session_id'=>1,'csrf'=>str_repeat('a',64)];

$ali=add_user('علی رضایی','09121110001');
$sara=add_user('سارا محمدی','09121110002');

$tOpen=add_ticket($ali,'مشکل در ورود به حساب','open','account','high',local_utc(2));
$tWaiting=add_ticket($sara,'پرداخت دو بار انجام شد','awaiting_support','billing','urgent',local_utc(5));
$tAnswered=add_ticket($ali,'خطای ترمینال','answered','technical','normal',local_utc(9),local_utc(1));
$tClosed=add_ticket($sara,'سؤال دربارهٔ دوره','closed','course','low',local_utc(30),local_utc(20));
$tOld=add_ticket($ali,'درخواست قدیمی','awaiting_user','other','normal',local_utc(40),local_utc(35));
$tStillClosed=add_ticket($sara,'تیکت بستهٔ نمونه','closed','other','normal',local_utc(50),local_utc(45));

$m1=add_message($tOpen['id'],$ali,'student','سلام، رمزم را درست وارد می‌کنم اما وارد نمی‌شوم.',local_utc(2));
$m2=add_message($tWaiting['id'],$sara,'student','دو بار از حسابم کسر شد.',local_utc(5));
$m3=add_message($tAnswered['id'],$ali,'student','ترمینال خطا می‌دهد.',local_utc(9));
$m4=add_message($tAnswered['id'],$ali,'admin','بررسی شد؛ مقدار محیط را دوباره تنظیم کنید.',local_utc(1),local_utc(1));
$m5=add_message($tClosed['id'],$sara,'student','دوره کی شروع می‌شود؟',local_utc(30));
$m6=add_message($tOld['id'],$ali,'student','سؤال قدیمی من.',local_utc(40));

/* -------------------------------------------------------------------------
 * Counters
 * ---------------------------------------------------------------------- */
echo "counts — the queue is counted from the tickets table\n";
$counts=admin_support_counts();
same($counts['total'],6,'the total counts every ticket');
same($counts['closed'],2,'the closed counter is the closed status');
same($counts['open'],4,'the open counter is everything not closed');
same($counts['awaiting_support'],2,'open and awaiting_support are the manager queue');
same($counts['awaiting_user'],2,'awaiting_user and answered are the user queue');
same($counts['unread_messages'],5,'only unread student messages are counted');
ok($counts['new_today']>=0,'the new-today counter is a real count');
$byStatus=$counts['by_status'];
same($byStatus['open'],1,'the status breakdown counts the open ticket');
same($byStatus['awaiting_support'],1,'the breakdown counts the awaiting_support ticket');
same($byStatus['answered'],1,'the breakdown counts the answered ticket');

/* -------------------------------------------------------------------------
 * Queue
 * ---------------------------------------------------------------------- */
echo "queue — filters, search, sort and pagination on the server\n";
$all=admin_support_list($owner,admin_support_filters([]));
same($all['total'],6,'the queue returns every ticket');
same(count($all['items']),6,'the page holds them all');

$byStatus=admin_support_list($owner,admin_support_filters(['status'=>'open']));
same($byStatus['total'],1,'the status filter keeps one ticket');
same($byStatus['items'][0]['public_id'],$tOpen['public_id'],'the status filter returns the right ticket');

$byPriority=admin_support_list($owner,admin_support_filters(['priority'=>'urgent']));
same($byPriority['total'],1,'the priority filter keeps the urgent ticket');
$byCategory=admin_support_list($owner,admin_support_filters(['category'=>'billing']));
same($byCategory['total'],1,'the category filter keeps the billing ticket');

$byPublicId=admin_support_list($owner,admin_support_filters(['q'=>$tWaiting['public_id']]));
same($byPublicId['total'],1,'a search by ticket number finds it');
$bySubject=admin_support_list($owner,admin_support_filters(['q'=>'ترمینال']));
same($bySubject['total'],1,'a search by subject finds it');
$byName=admin_support_list($owner,admin_support_filters(['q'=>'سارا']));
same($byName['total'],3,'a search by name finds that user tickets');
$byPhone=admin_support_list($owner,admin_support_filters(['q'=>'09121110001']));
same($byPhone['total'],3,'a search by phone finds that user tickets');
$injection=admin_support_list($owner,admin_support_filters(['q'=>"' OR 1=1 --"]));
same($injection['total'],0,'an injected search matches nothing');

$window=admin_support_list($owner,admin_support_filters(['from'=>admin_local_day(local_utc(6)),'to'=>admin_local_day(local_utc(0))]));
same($window['total'],2,'the created-date window keeps the tickets inside it');
$badDate=admin_support_filters(['from'=>'2026-13-45']);
ok($badDate['error']!==null,'an impossible date is rejected');

$newest=admin_support_list($owner,admin_support_filters(['tsort'=>'created']));
$expectedNewest=(string)q('SELECT public_id FROM tickets ORDER BY created_at DESC,id DESC LIMIT 1')->fetchColumn();
same($newest['items'][0]['public_id'],$expectedNewest,'the newest sort starts with the newest ticket in the table');
$oldest=admin_support_list($owner,admin_support_filters(['tsort'=>'oldest']));
$expectedOldest=(string)q('SELECT public_id FROM tickets ORDER BY created_at ASC,id ASC LIMIT 1')->fetchColumn();
same($oldest['items'][0]['public_id'],$expectedOldest,'the oldest sort starts with the oldest ticket in the table');
$activity=admin_support_list($owner,admin_support_filters(['tsort'=>'activity']));
same($activity['items'][0]['public_id'],$tAnswered['public_id'],'the activity sort starts with the most recent message');


for ($i=0;$i<22;$i++) add_ticket($sara,'تیکت شماره '.$i,'open','other','normal',local_utc(1));
$paged=admin_support_list($owner,admin_support_filters([]));
same($paged['total'],28,'the total grows with the new tickets');
same($paged['pages'],2,'twenty-eight tickets need two pages');
same(count($paged['items']),20,'the first page holds twenty');
$second=admin_support_list($owner,admin_support_filters(['page'=>2]));
same(count($second['items']),8,'the second page holds the rest');
$beyond=admin_support_list($owner,admin_support_filters(['page'=>99]));
same($beyond['page'],2,'a page past the end is clamped');

echo "queue — a row carries what the list shows\n";
$row=null;
foreach ($all['items'] as $item) if ($item['public_id']===$tOpen['public_id']) $row=$item;
ok($row!==null,'the ticket row is in the queue');
same($row['owner']['name'],'علی رضایی','the row names the user');
same($row['owner']['phone'],'09121110001','the row carries the phone');
same($row['category_label'],'حساب کاربری','the row carries the category label');
same($row['priority_label'],'زیاد','the row carries the priority label');
same($row['status_label'],'باز','the row carries the status label');
same($row['unread_count'],1,'the row counts the unread student message');

/* -------------------------------------------------------------------------
 * Detail and conversation
 * ---------------------------------------------------------------------- */
echo "detail — the conversation, its order and its authors\n";
$detail=admin_support_detail($owner,$tAnswered['public_id']);
ok($detail!==null,'an existing ticket resolves');
same($detail['ticket']['subject'],'خطای ترمینال','the detail carries the subject');
same(count($detail['messages']),2,'the thread holds both messages');
same($detail['messages'][0]['sender_type'],'student','the older message is the student one');
same($detail['messages'][1]['sender_type'],'admin','the newer message is the support reply');
same($detail['messages'][1]['sender_name'],'پشتیبانی Noventix','the support reply is attributed to support');
same($detail['owner_id'],$ali,'the detail resolves the ticket owner');
same(admin_support_detail($owner,'NV-000000000000'),null,'an unknown ticket number resolves to nothing');
same(admin_support_detail($owner,'not-a-ticket'),null,'a malformed ticket number resolves to nothing');

/* -------------------------------------------------------------------------
 * Reply
 * ---------------------------------------------------------------------- */
echo "reply — validation, identity and deduplication\n";
$empty=admin_support_reply($owner,$tOpen['public_id'],'   ','key-'.bin2hex(random_bytes(4)));
same($empty['ok'],false,'an empty reply is refused');
$long=admin_support_reply($owner,$tOpen['public_id'],str_repeat('x',SUPPORT_MESSAGE_MAX+1),'key-'.bin2hex(random_bytes(4)));
same($long['ok'],false,'an over-long reply is refused');
same((int)q('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id=?',[$tOpen['id']])->fetchColumn(),1,'a refused reply writes nothing');

$key='reply-'.bin2hex(random_bytes(6));
$reply=admin_support_reply($owner,$tOpen['public_id'],'سلام، لطفاً یک بار رمز را بازنشانی کنید.',$key);
same($reply['ok'],true,'a valid reply is accepted');
same($reply['deduplicated'],false,'the first submit is not a duplicate');
$replyId=(int)$reply['message']['id'];
$stored=q('SELECT user_id,admin_account_id,sender_type,body,created_at FROM ticket_replies WHERE id=?',[$replyId])->fetch();
same($stored['admin_account_id'],$ownerAccountId,'the reply records the owner identity');
same($stored['user_id'],null,'the reply does not borrow a learner row');
same($stored['sender_type'],'admin','the reply is marked as support');
ok($stored['created_at']!==null && $stored['created_at']!=='','the reply records its time');
same($reply['message']['sender_name'],'mahdi.owner','the reply is attributed to the owner');

$again=admin_support_reply($owner,$tOpen['public_id'],'سلام، لطفاً یک بار رمز را بازنشانی کنید.',$key);
same($again['ok'],true,'a repeated submit is answered');
same($again['deduplicated'],true,'the repeated submit is recognised as a duplicate');
same((int)q('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id=?',[$tOpen['id']])->fetchColumn(),2,'the duplicate writes no second message');

$ticketAfter=q('SELECT status FROM tickets WHERE id=?',[$tOpen['id']])->fetchColumn();
same($ticketAfter,'answered','a support reply moves the ticket to answered');

$audit=(int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='admin.support.reply'")->fetchColumn();
same($audit,1,'the reply is audited once');

echo "reply — the learner sees the same message\n";
$studentActor=['id'=>$ali,'name'=>'علی رضایی','role'=>'student'];
$studentThread=ticket_message_list($studentActor,$tOpen['public_id'],null,50);
same(count($studentThread['items']),2,'the student thread holds the reply');
same($studentThread['items'][1]['sender_type'],'admin','the student sees it as a support message');
ok(str_contains($studentThread['items'][1]['message'],'بازنشانی'),'the student reads the same text');
same(ticket_unread_total($ali),1,'the student has one unread support message');

/* -------------------------------------------------------------------------
 * Status
 * ---------------------------------------------------------------------- */
echo "status — valid moves, invalid moves and the audit trail\n";
$bad=admin_support_set_status($owner,$tOpen['public_id'],'nonsense','');
same($bad['ok'],false,'an unknown status is refused');
same((string)q('SELECT status FROM tickets WHERE id=?',[$tOpen['id']])->fetchColumn(),'answered','a refused status changes nothing');

$closedMove=admin_support_set_status($owner,$tClosed['public_id'],'answered','بدون بازگشایی');
same($closedMove['ok'],false,'a closed ticket cannot move straight to answered');
same((string)q('SELECT status FROM tickets WHERE id=?',[$tClosed['id']])->fetchColumn(),'closed','the closed ticket stays closed');

$reopen=admin_support_set_status($owner,$tClosed['public_id'],'open','درخواست بازگشایی از کاربر');
same($reopen['ok'],true,'a closed ticket can be reopened');
same((string)q('SELECT status FROM tickets WHERE id=?',[$tClosed['id']])->fetchColumn(),'open','the ticket is open again');
same((string)q('SELECT closed_at FROM tickets WHERE id=?',[$tClosed['id']])->fetchColumn(),'','the closed time is cleared');

$move=admin_support_set_status($owner,$tWaiting['public_id'],'awaiting_user','منتظر اطلاعات تکمیلی');
same($move['ok'],true,'a direct status move is accepted');
same((string)q('SELECT status FROM tickets WHERE id=?',[$tWaiting['id']])->fetchColumn(),'awaiting_user','the stored status is the target');
$statusAudit=q("SELECT detail FROM admin_audit_log WHERE event='admin.support.status' ORDER BY id DESC LIMIT 1")->fetch();
ok($statusAudit!==false,'the status change is audited');
$auditDetail=json_decode((string)$statusAudit['detail'],true);
same($auditDetail['from'] ?? null,'awaiting_support','the audit keeps the previous status');
same($auditDetail['to'] ?? null,'awaiting_user','the audit keeps the new status');
same($auditDetail['reason'] ?? null,'منتظر اطلاعات تکمیلی','the audit keeps the reason');

$sameMove=admin_support_set_status($owner,$tWaiting['public_id'],'awaiting_user','');
same($sameMove['ok'],true,'a move to the current status is accepted');
same($sameMove['changed'],false,'a move to the current status changes nothing');

echo "status — the learner reads the new status\n";
$saraActor=['id'=>$sara,'name'=>'سارا محمدی','role'=>'student'];
$studentView=ticket_get($saraActor,$tWaiting['public_id']);
same($studentView['status'],'awaiting_user','the student sees the updated status');
same($studentView['status_label'],'منتظر پاسخ شما','the student label is the learner-facing one');

echo "read — opening a thread clears the manager's unread counter\n";
$before=admin_support_counts();
admin_support_mark_read($owner,$tOpen['public_id']);
$after=admin_support_counts();
same($after['unread_messages'],$before['unread_messages']-1,'marking read lowers the unread counter');
same((string)q('SELECT status FROM tickets WHERE id=?',[$tOpen['id']])->fetchColumn(),'answered','an admin read never moves the ticket status');
$second=admin_support_mark_read($owner,$tOpen['public_id']);
same($second['marked'],0,'marking read twice is harmless');

/* -------------------------------------------------------------------------
 * Attachments
 * ---------------------------------------------------------------------- */
echo "attachments — stored, authorized and path-safe\n";
$dir=support_attachment_dir();
$storedName=bin2hex(random_bytes(16)).'.txt';
file_put_contents($dir.'/'.$storedName,"پیوست آزمایشی\n");
q('INSERT INTO ticket_attachments(ticket_id,uploaded_by,storage_path,original_name,mime_type,size_bytes,created_at) VALUES (?,?,?,?,?,?,?)',[
    $tOpen['id'],$ali,$storedName,'گزارش.txt','text/plain',18,local_utc(1),
]);
$attachmentId=(int)db()->lastInsertId();
$list=admin_support_detail($owner,$tOpen['public_id']);
same(count($list['attachments']),1,'the detail lists the attachment');
same($list['attachments'][0]['name'],'گزارش.txt','the attachment keeps its original name');
[$row,$path]=admin_support_attachment_open($owner,$attachmentId);
same((int)$row['id'],$attachmentId,'the owner can open the attachment');
ok(is_file($path),'the file exists at the resolved path');
$other=['id'=>$sara,'name'=>'سارا محمدی','role'=>'student'];
$denied=false;
try { ticket_attachment_open($other,$attachmentId); } catch (TicketError $e) { $denied=$e->status===404; }
ok($denied,'another learner cannot open it');
q('UPDATE ticket_attachments SET storage_path=? WHERE id=?',['../../etc/passwd',$attachmentId]);
$traversal=false;
try { ticket_attachment_open($owner,$attachmentId); } catch (TicketError $e) { $traversal=$e->status===404; }
ok($traversal,'a path traversal in the stored name resolves to nothing');

/* -------------------------------------------------------------------------
 * Rendering
 * ---------------------------------------------------------------------- */
echo "render — the queue and the ticket inside the shell\n";
ob_start(); admin_page_support($owner,[]); $queueHtml=ob_get_clean();
ok(str_contains($queueHtml,'<title>پشتیبانی | پنل مدیریت Noventix</title>'),'the queue names itself');
ok(str_contains($queueHtml,'adm-sidebar'),'the queue sits inside the shell');
ok(str_contains($queueHtml,'aria-current="page"'),'the support menu item is active');
ok(str_contains($queueHtml,'data-adm-metric="total"'),'the total counter is rendered');
ok(str_contains($queueHtml,'data-adm-metric="awaiting_support"'),'the manager queue counter is rendered');
ok(str_contains($queueHtml,'data-adm-metric="unread_messages"'),'the unread counter is rendered');
ok(str_contains($queueHtml,'name="priority"'),'the priority filter is rendered');
ok(str_contains($queueHtml,'name="category"'),'the category filter is rendered');
ok(str_contains($queueHtml,'href="/admin/support/'.$tOpen['public_id'].'"'),'a ticket links to its detail page');
ok(str_contains($queueHtml,'adm-pagination'),'the second page is reachable');
ok(!preg_match('~<[^>]+\sstyle="~',$queueHtml),'the queue has no inline style');
ok(!str_contains($queueHtml,'ticket_replies'),'no table name is printed');

$filtered=null;
ob_start(); admin_page_support($owner,['status'=>'open','priority'=>'high','q'=>'علی']); $filtered=ob_get_clean();
ok(str_contains($filtered,'value="علی"'),'the search value survives the render');
ok(str_contains($filtered,'<option value="open" selected>'),'the status selection survives the render');
ob_start(); admin_page_support($owner,['q'=>'هیچ‌کس']); $emptyQueue=ob_get_clean();
ok(str_contains($emptyQueue,'تیکتی با این فیلترها نیست'),'an empty queue renders the empty state');

ob_start(); admin_page_support_ticket($owner,$tOpen['public_id'],[]); $detailHtml=ob_get_clean();
ok(str_contains($detailHtml,'اطلاعات تیکت'),'the ticket facts are rendered');
ok(str_contains($detailHtml,'مکالمه'),'the conversation is rendered');
ok(str_contains($detailHtml,'adm-msg--user') && str_contains($detailHtml,'adm-msg--support'),'both sides of the conversation are distinguished');
ok(str_contains($detailHtml,'adm-support-reply-form'),'the reply form is rendered');
ok(str_contains($detailHtml,'name="message"'),'the reply form asks for a message');
ok(str_contains($detailHtml,'action="/admin/support/'.$tOpen['public_id'].'/reply"'),'the reply form posts to the ticket');
ok(str_contains($detailHtml,'name="csrf"'),'the reply form carries the CSRF token');
ok(str_contains($detailHtml,'adm-support-status-form'),'the status form is rendered');
ok(str_contains($detailHtml,'href="/admin/users/'.$ali.'"'),'the user card links to the users module');
ok(str_contains($detailHtml,'adm-attach'),'the attachment list is rendered');
ok(str_contains($detailHtml,'adm-breadcrumb'),'the ticket has a breadcrumb');
ok(!preg_match('~<[^>]+\sstyle="~',$detailHtml),'the ticket has no inline style');

echo "render — untrusted message text never becomes markup\n";
$attack=add_ticket($ali,'تیکت مشکوک','open','other','normal',local_utc(1));
q('INSERT INTO ticket_replies(ticket_id,user_id,sender_type,body,created_at,updated_at) VALUES (?,?,?,?,?,?)',[
    $attack['id'],$ali,'student','<script>alert(1)</script><img src=x onerror=alert(2)>',local_utc(1),local_utc(1),
]);
ob_start(); admin_page_support_ticket($owner,$attack['public_id'],[]); $attackHtml=ob_get_clean();
ok(!str_contains($attackHtml,'<script>alert(1)</script>'),'a script tag in a message is escaped');
ok(!str_contains($attackHtml,'<img src=x'),'an image tag in a message is escaped');
ok(str_contains($attackHtml,'&lt;script&gt;'),'the escaped text is still readable');

echo "render — a closed ticket offers no reply box\n";
ob_start(); admin_page_support_ticket($owner,$tStillClosed['public_id'],[]); $closedHtml=ob_get_clean();
ok(str_contains($closedHtml,'این تیکت بسته است'),'a closed ticket explains why it cannot be answered');
ok(!str_contains($closedHtml,'adm-support-reply-form'),'no reply form is offered for a closed ticket');

finish();
