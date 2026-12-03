<?php

// Integration suite for the support ticketing backend.
//
// Everything runs against a real SQLite database built from the deployed schema
// plus migrations; the service functions, the authorization rules and the JSON
// contract are exercised through their real code paths. A second throwaway
// database is built with the pre-ticketing table shape to prove the upgrade and
// backfill path that a live installation will take.

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('SUPPORT_DB') ?: '/tmp/nt-support/db.sqlite'));
$adminPhone='09990000001';
putenv('ADMIN_PHONE='.$adminPhone);
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad($what.': got '.var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function truthy($got,string $what): void { if (!$got) bad($what.': expected a truthy value'); ok($what); }
function falsy($got,string $what): void { if ($got) bad($what.': expected a falsy value'); ok($what); }

function account(string $phone,string $role='student',string $name='کاربر تست'): int {
    q('INSERT INTO users(name,phone,role) VALUES (?,?,?)',[$name,$phone,$role]);
    return (int)db()->lastInsertId();
}

function expect_ticket_error(callable $fn,int $status,string $code,string $what): void {
    try { $fn(); } catch (TicketError $e) {
        same($e->status,$status,$what.' (status)');
        same($e->errorCode,$code,$what.' (code)');
        return;
    }
    bad($what.': no TicketError was thrown');
}

function expect_pdo(callable $fn,string $what): void {
    try { $fn(); } catch (PDOException $e) { ok($what); return; }
    bad($what.': the database accepted it');
}

function table_columns(PDO $db,string $table): array {
    $names=[];
    foreach ($db->query('PRAGMA table_info('.$table.')') as $column) $names[(string)$column['name']]=true;
    return $names;
}

function ticket_count_for(string $publicId): int {
    return (int)q('SELECT COUNT(*) FROM ticket_replies r INNER JOIN tickets t ON t.id=r.ticket_id WHERE t.public_id=?',[$publicId])->fetchColumn();
}

echo "schema parity — SQLite and MySQL describe the same support tables\n";
$schemaTable=function(string $sql,string $table): string {
    return preg_match('~CREATE TABLE IF NOT EXISTS '.$table.' \((.*?)\);~s',$sql,$m) ? $m[1] : '';
};
$sqliteSchema=(string)file_get_contents(ROOT.'/database/schema.sqlite.sql');
$mysqlSchema=(string)file_get_contents(ROOT.'/database/schema.mysql.sql');
$expectedColumns=[
    'tickets'=>['public_id','user_id','subject','category','priority','status','request_key','created_at','updated_at','last_message_at','closed_at'],
    'ticket_replies'=>['ticket_id','user_id','sender_type','body','request_key','read_at','created_at','updated_at'],
    'ticket_attachments'=>['ticket_id','message_id','uploaded_by','storage_path','original_name','mime_type','size_bytes'],
];
foreach ($expectedColumns as $table=>$columns) {
    $sqliteTable=$schemaTable($sqliteSchema,$table);
    $mysqlTable=$schemaTable($mysqlSchema,$table);
    truthy($sqliteTable!=='','SQLite schema defines '.$table);
    truthy($mysqlTable!=='','MySQL schema defines '.$table);
    foreach ($columns as $column) {
        truthy((bool)preg_match('~\b'.$column.'\b~',$sqliteTable),'SQLite '.$table.'.'.$column.' is declared');
        truthy((bool)preg_match('~\b'.$column.'\b~',$mysqlTable),'MySQL '.$table.'.'.$column.' is declared');
    }
}
truthy(is_file(ROOT.'/database/migrations/023_support_tickets.sqlite.sql'),'the SQLite migration exists');
truthy(is_file(ROOT.'/database/migrations/023_support_tickets.mysql.sql'),'the MySQL migration exists');

echo "schema — the support tables carry the lifecycle columns\n";$ticketColumns=table_columns(db(),'tickets');
foreach (['public_id','category','status','priority','request_key','updated_at','last_message_at','closed_at'] as $column) truthy(isset($ticketColumns[$column]),'tickets.'.$column.' exists');
$replyColumns=table_columns(db(),'ticket_replies');
foreach (['sender_type','read_at','request_key','updated_at'] as $column) truthy(isset($replyColumns[$column]),'ticket_replies.'.$column.' exists');
truthy(isset(table_columns(db(),'ticket_attachments')['storage_path']),'ticket_attachments exists');
foreach (['uniq_tickets_public','idx_tickets_user_last','idx_tickets_queue','idx_ticket_replies_unread','uniq_ticket_replies_request'] as $index) {
    truthy((bool)q("SELECT 1 FROM sqlite_master WHERE type='index' AND name=?",[$index])->fetchColumn(),'index '.$index.' exists');
}

echo "migration — a legacy database gains columns, numbers and sender types\n";
$legacyPath=sys_get_temp_dir().'/nv-support-legacy-'.bin2hex(random_bytes(4)).'.sqlite';
$legacy=new PDO('sqlite:'.$legacyPath,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$legacy->exec('PRAGMA foreign_keys=ON');
$legacy->exec('CREATE TABLE users(id INTEGER PRIMARY KEY AUTOINCREMENT, phone TEXT NOT NULL UNIQUE, name TEXT NOT NULL DEFAULT \'\', role TEXT NOT NULL DEFAULT \'student\')');
$legacy->exec('CREATE TABLE tickets(id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, subject TEXT NOT NULL, priority TEXT NOT NULL DEFAULT \'متوسط\', status TEXT NOT NULL DEFAULT \'open\', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
$legacy->exec('CREATE TABLE ticket_replies(id INTEGER PRIMARY KEY AUTOINCREMENT, ticket_id INTEGER NOT NULL, user_id INTEGER NOT NULL, body TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
$legacy->exec('CREATE TABLE settings(skey TEXT PRIMARY KEY, svalue TEXT NOT NULL)');
$legacy->exec("INSERT INTO users(name,phone,role) VALUES ('دانش‌آموز','09120000001','student'),('پشتیبان','09120000002','admin')");
$legacy->exec("INSERT INTO tickets(user_id,subject,priority,status,created_at) VALUES (1,'تیکت قدیمی','زیاد','closed','2026-01-01 08:00:00'),(1,'تیکت باز قدیمی','کم','open','2026-01-02 08:00:00')");
$legacy->exec("INSERT INTO ticket_replies(ticket_id,user_id,body,created_at) VALUES (1,1,'سلام','2026-01-01 08:05:00'),(1,2,'پاسخ پشتیبانی','2026-01-01 09:00:00'),(2,1,'پیام تازه','2026-01-02 08:10:00')");
db_upgrade_support_tickets($legacy,'sqlite');
$legacyColumns=table_columns($legacy,'tickets');
foreach (['public_id','category','updated_at','last_message_at','closed_at','request_key'] as $column) truthy(isset($legacyColumns[$column]),'legacy tickets.'.$column.' added');
$legacyReplyColumns=table_columns($legacy,'ticket_replies');
foreach (['sender_type','read_at','updated_at','request_key'] as $column) truthy(isset($legacyReplyColumns[$column]),'legacy ticket_replies.'.$column.' added');
$legacyTickets=$legacy->query('SELECT * FROM tickets ORDER BY id')->fetchAll();
truthy((bool)preg_match('/^NV-[A-F0-9]{12}$/D',(string)$legacyTickets[0]['public_id']),'legacy ticket gained an opaque number');
same($legacyTickets[0]['last_message_at'],'2026-01-01 09:00:00','legacy last_message_at follows the newest reply');
same($legacyTickets[0]['closed_at'],'2026-01-01 09:00:00','legacy closed_at backfilled from its last activity');
same($legacyTickets[1]['category'],'other','legacy category defaults to other');
$legacyTypes=$legacy->query('SELECT id,sender_type FROM ticket_replies ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
same($legacyTypes[1],'student','legacy student reply stays student');
same($legacyTypes[2],'admin','legacy admin reply becomes the support side');
truthy(isset(table_columns($legacy,'ticket_attachments')['size_bytes']),'legacy database gained the attachments table');
db_upgrade_support_tickets($legacy,'sqlite');
$again=$legacy->query('SELECT public_id FROM tickets ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
same($again[0],$legacyTickets[0]['public_id'],'the upgrade is idempotent');
try {
    $legacy->exec("INSERT INTO tickets(user_id,public_id,subject) VALUES (1,'".$legacyTickets[0]['public_id']."','تکراری')");
    bad('the unique public id index was not created');
} catch (PDOException $e) { ok('the unique public id index rejects a duplicate'); }
@unlink($legacyPath);

echo "authorization — admin, owner and stranger are distinct\n";
$owner=account('09990000002','student','مالک تیکت');
$stranger=account('09990000003','student','کاربر غریبه');
$admin=account($adminPhone,'admin','مدیر پشتیبانی');
q('INSERT INTO admin_credentials(user_id,password_hash,password_version) VALUES (?,NULL,0)',[$admin]);
$ownerUser=['id'=>$owner,'role'=>'student','name'=>'مالک تیکت'];
$strangerUser=['id'=>$stranger,'role'=>'student','name'=>'کاربر غریبه'];
$adminUser=['id'=>$admin,'role'=>'admin','name'=>'مدیر پشتیبانی'];
same(ticket_is_admin($adminUser),true,'admin role is recognised');
same(ticket_is_admin($ownerUser),false,'student role is not admin');
$_SESSION=[];
expect_ticket_error(fn()=>support_api_require_user(),401,'auth_required','anonymous API access is refused');
expect_ticket_error(fn()=>ticket_set_status($ownerUser,'NV-000000000000','closed'),403,'forbidden','a student cannot use the admin status operation');

echo "create — an authenticated owner creates a ticket and its first message\n";
$created=ticket_create($ownerUser,['subject'=>'ورود به حساب ممکن نیست','message'=>'سلام، بعد از تغییر رمز نمی‌توانم وارد حساب شوم.','category'=>'account','priority'=>'high']);
$publicId=$created['ticket']['public_id'];
truthy((bool)preg_match('/^NV-[A-F0-9]{12}$/D',$publicId),'the ticket has an opaque public number');
same($created['ticket']['status'],'open','a new ticket starts open');
same($created['ticket']['category'],'account','the category is stored as a code');
same($created['ticket']['priority'],'high','the priority is exposed as a code');
same($created['ticket']['priority_label'],'زیاد','the stored priority keeps the Persian label');
same(ticket_count_for($publicId),1,'the opening message is stored in the same transaction');
same(ticket_get($ownerUser,$publicId)['message_count'],1,'the ticket detail counts its message');

expect_ticket_error(fn()=>ticket_create($ownerUser,['subject'=>'کم','message'=>'متن کافی برای تیکت','category'=>'other','priority'=>'normal']),422,'validation_error','a short subject is refused');
expect_ticket_error(fn()=>ticket_create($ownerUser,['subject'=>'موضوع معتبر کافی','message'=>'کوتاه','category'=>'other','priority'=>'normal']),422,'validation_error','a short opening message is refused');
expect_ticket_error(fn()=>ticket_create($ownerUser,['subject'=>'موضوع معتبر کافی','message'=>'متن کافی برای تیکت','category'=>'unknown','priority'=>'normal']),422,'validation_error','an unknown category is refused');
expect_ticket_error(fn()=>ticket_create($ownerUser,['subject'=>[],'message'=>[],'category'=>'other','priority'=>'normal']),422,'validation_error','non-string fields are refused');
$before=(int)q('SELECT COUNT(*) FROM tickets')->fetchColumn();
try { ticket_create($ownerUser,['subject'=>'کم','message'=>'متن کافی برای تیکت','category'=>'other','priority'=>'normal']); } catch (TicketError $e) {}
same((int)q('SELECT COUNT(*) FROM tickets')->fetchColumn(),$before,'a rejected create writes no ticket');

echo "isolation — a ticket belongs to its owner\n";
expect_ticket_error(fn()=>ticket_get($strangerUser,$publicId),404,'not_found','a stranger cannot read the ticket');
expect_ticket_error(fn()=>ticket_message_add($strangerUser,$publicId,'سلام، پیام غیرمجاز',null),404,'not_found','a stranger cannot write to the ticket');
expect_ticket_error(fn()=>ticket_close($strangerUser,$publicId),404,'not_found','a stranger cannot close the ticket');
same(ticket_list($strangerUser,[],1,20)['total'],0,'a stranger sees none of the owner tickets');
same(ticket_list($ownerUser,[],1,20)['items'][0]['public_id'],$publicId,'the owner sees the ticket');
$adminView=ticket_get($adminUser,$publicId);
same($adminView['owner']['id'],$owner,'an admin sees the owner of any ticket');
truthy(isset($adminView['owner']['phone']),'the admin detail carries the owner contact');

echo "status — events, not client input, move the lifecycle\n";
$r=ticket_message_add($ownerUser,$publicId,'یک پیام پیگیری از دانش‌آموز','followup-key-0001');
same($r['ticket']['status'],'awaiting_support','a student message moves the ticket to awaiting_support');
$r=ticket_message_add($adminUser,$publicId,'پاسخ پشتیبانی برای شما','support-key-0001');
same($r['ticket']['status'],'answered','a support reply marks the ticket answered');
same(ticket_unread_total($owner),1,'the owner has one unread support message');
$r=ticket_message_mark_read($ownerUser,$publicId);
same($r['marked'],1,'marking the thread read marks one message');
same($r['status'],'awaiting_user','reading the support answer moves the ticket to awaiting_user');
same(ticket_unread_total($owner),0,'the unread count drops to zero');
$r=ticket_close($ownerUser,$publicId);
same($r['ticket']['status'],'closed','the owner can close the ticket');
truthy($r['ticket']['closed_at']!==null,'closing records closed_at');
$r=ticket_message_add($ownerUser,$publicId,'پیام تازه پس از بسته شدن',null);
same($r['ticket']['status'],'awaiting_support','a reply inside the reopen window reopens the ticket');
ticket_close($ownerUser,$publicId);
expect_ticket_error(fn()=>ticket_set_status($adminUser,$publicId,'answered'),409,'invalid_transition','a closed ticket cannot jump straight to answered');
$r=ticket_set_status($adminUser,$publicId,'awaiting_support');
same($r['ticket']['status'],'awaiting_support','an admin may reopen a closed ticket');
$r=ticket_set_status($adminUser,$publicId,'closed');
same($r['ticket']['status'],'closed','an admin may close a ticket directly');
q('UPDATE tickets SET closed_at=? WHERE public_id=?',[gmdate('Y-m-d H:i:s',time()-30*86400),$publicId]);
expect_ticket_error(fn()=>ticket_reopen($ownerUser,$publicId),409,'reopen_expired','the owner cannot reopen after the window');
truthy(ticket_reopen($adminUser,$publicId)['ticket']['status']==='awaiting_support','an admin may reopen outside the student window');
$counts=ticket_counts($owner);
same($counts['total'],1,'the owner counts one ticket');
same($counts['open'],1,'the reopened ticket counts as open');
same($counts['closed'],0,'the owner counts no closed ticket');
same($counts['by_status']['awaiting_support'],1,'the status breakdown names the current state');

echo "messages — validation, ordering and idempotency\n";
$dedupeUser=account('09990000004');
$dedupeUserRow=['id'=>$dedupeUser,'role'=>'student','name'=>'تست تکرار'];
$dedupeTicket=ticket_create($dedupeUserRow,['subject'=>'موضوع تکراری برای تست','message'=>'متن اولیهٔ کافی برای تست','category'=>'other','priority'=>'normal']);
$dedupeId=$dedupeTicket['ticket']['public_id'];
$first=ticket_message_add($dedupeUserRow,$dedupeId,'یک پیام یکتا','dedupe-key-0001');
$second=ticket_message_add($dedupeUserRow,$dedupeId,'یک پیام یکتا','dedupe-key-0001');
same($second['deduplicated'],true,'a repeated request key is recognised');
same($second['message']['id'],$first['message']['id'],'the repeated request returns the first message');
same(ticket_count_for($dedupeId),2,'the repeated request does not add a message');
$other=ticket_create($dedupeUserRow,['subject'=>'تیکت دوم برای تست','message'=>'متن اولیهٔ کافی برای تست','category'=>'other','priority'=>'normal']);
expect_ticket_error(fn()=>ticket_message_add($dedupeUserRow,$other['ticket']['public_id'],'پیام با کلید تکراری','dedupe-key-0001'),409,'duplicate_request','a request key cannot be reused on another ticket');
expect_ticket_error(fn()=>ticket_message_add($dedupeUserRow,$dedupeId,'',null),422,'validation_error','an empty message is refused');
expect_ticket_error(fn()=>ticket_message_add($dedupeUserRow,$dedupeId,str_repeat('x',5001),null),422,'validation_error','an oversized message is refused');

$pageUser=account('09990000005');
$pageUserRow=['id'=>$pageUser,'role'=>'student','name'=>'تست صفحه‌بندی'];
$pageTicket=ticket_create($pageUserRow,['subject'=>'موضوع صفحه‌بندی پیام','message'=>'متن اولیهٔ کافی برای تست','category'=>'other','priority'=>'normal']);
$pageId=$pageTicket['ticket']['public_id'];
for ($i=1;$i<=12;$i++) ticket_message_add($pageUserRow,$pageId,'پیام شمارهٔ '.$i,null);
$firstPage=ticket_message_list($pageUserRow,$pageId,null,5);
same(count($firstPage['items']),5,'the first message page holds five messages');
same($firstPage['has_more'],true,'the first message page reports more');
$next=$firstPage['next_before_id'];
$secondPage=ticket_message_list($pageUserRow,$pageId,$next,5);
same(count($secondPage['items']),5,'the second message page holds five messages');
$lastPage=ticket_message_list($pageUserRow,$pageId,$secondPage['next_before_id'],5);
same(count($lastPage['items']),3,'the final message page holds the remainder');
same($lastPage['has_more'],false,'the final message page reports no more');
$ascending=array_column($firstPage['items'],'id');
same($ascending===array_values(array_unique($ascending)),true,'message ids are unique within a page');
same($ascending[0]<$ascending[4],true,'messages are returned oldest to newest');

echo "pagination — ticket lists are stable and bounded\n";
$pager=account('09990000006');
for ($i=0;$i<25;$i++) {
    q('INSERT INTO tickets(user_id,public_id,subject,category,priority,status,created_at,updated_at,last_message_at) VALUES (?,?,?,?,?,?,?,?,?)',[
        $pager,'NV-'.strtoupper(bin2hex(random_bytes(6))),'تیکت صفحه‌بندی '.$i,'other','متوسط','open',
        gmdate('Y-m-d H:i:s',time()-$i*60),gmdate('Y-m-d H:i:s',time()-$i*60),gmdate('Y-m-d H:i:s',time()-$i*60),
    ]);
}
$pagerUser=['id'=>$pager,'role'=>'student','name'=>'تست صفحه‌بندی'];
$p1=ticket_list($pagerUser,[],1,10);
same($p1['total'],25,'the total counts every owned ticket');
same($p1['pages'],3,'the page count follows the page size');
same(count($p1['items']),10,'the first ticket page is full');
$p3=ticket_list($pagerUser,[],3,10);
same(count($p3['items']),5,'the last ticket page holds the remainder');
same(ticket_list($pagerUser,[],1,10)['items'][0]['public_id'],$p1['items'][0]['public_id'],'the sort is stable across calls');

echo "filters — admin status, category and unread filters\n";
$all=ticket_list($adminUser,[],1,50);
truthy($all['total']>0,'the admin list spans all owners');
$unread=ticket_list($adminUser,['unread'=>true],1,50);
$unreadOk=true;
foreach ($unread['items'] as $item) if ($item['unread_count']<1) $unreadOk=false;
same($unreadOk,true,'the unread filter returns only tickets with unread student messages');
$accountOnly=ticket_list($adminUser,['category'=>'account'],1,50);
$categoryOk=true;
foreach ($accountOnly['items'] as $item) if ($item['category']!=='account') $categoryOk=false;
same($categoryOk,true,'the category filter is applied');
$closedOnly=ticket_list($adminUser,['status'=>'closed'],1,50);
$closedOk=true;
foreach ($closedOnly['items'] as $item) if ($item['status']!=='closed') $closedOk=false;
same($closedOk,true,'the status filter is applied');

echo "rate limits — creation and messaging are bounded\n";
$rateCreate=account('09990000007');
$rateCreateRow=['id'=>$rateCreate,'role'=>'student','name'=>'تست محدودیت'];
for ($i=0;$i<SUPPORT_CREATE_LIMIT;$i++) ticket_create($rateCreateRow,['subject'=>'تیکت محدودیت '.$i,'message'=>'متن کافی برای تیکت محدودیت','category'=>'other','priority'=>'normal']);
expect_ticket_error(fn()=>ticket_create($rateCreateRow,['subject'=>'تیکت اضافه','message'=>'متن کافی برای تیکت محدودیت','category'=>'other','priority'=>'normal']),429,'rate_limited','the sixth ticket in the window is refused');
$rateMsg=account('09990000008');
$rateMsgRow=['id'=>$rateMsg,'role'=>'student','name'=>'تست محدودیت پیام'];
$rateTicket=ticket_create($rateMsgRow,['subject'=>'تیکت محدودیت پیام','message'=>'متن اولیهٔ کافی برای تست','category'=>'other','priority'=>'normal']);
$rateId=$rateTicket['ticket']['public_id'];
for ($i=1;$i<SUPPORT_MESSAGE_LIMIT;$i++) ticket_message_add($rateMsgRow,$rateId,'پیام محدودیت '.$i,null);
expect_ticket_error(fn()=>ticket_message_add($rateMsgRow,$rateId,'پیام اضافه',null),429,'rate_limited','the message after the limit is refused');

echo "csrf — the session token guards form and JSON writes\n";
same(csrf_valid(csrf()),true,'the session token validates');
same(csrf_valid('not-the-token'),false,'a wrong token is refused');
same(csrf_valid(null),false,'a missing token is refused');
$_POST=[];
$_SERVER['HTTP_X_CSRF_TOKEN']=csrf();
same(csrf_request_token(),csrf(),'the X-CSRF-Token header is accepted');
$_POST=['csrf'=>'body-token'];
same(csrf_request_token(),'body-token','a form body token takes precedence');
$_POST=[];

// The guard itself exits, so it is exercised in a child process: a wrong header
// must produce the JSON refusal, a correct one must let the request through.
$csrfProbe=function(string $header) : array {
    $script='require getenv("APP_ROOT")."/src/app.php"; $_SESSION=["csrf"=>"csrf-probe-token"]; $_POST=[]; $_SERVER["HTTP_X_CSRF_TOKEN"]='.var_export($header,true).'; $_SERVER["REQUEST_URI"]="/api/support/tickets"; validate_csrf(); echo "ACCEPTED";';
    putenv('APP_ROOT='.ROOT);
    $lines=[];
    exec(escapeshellarg(PHP_BINARY).' -d display_errors=1 -r '.escapeshellarg($script).' 2>&1',$lines,$code);
    return [implode("\n",$lines),$code];
};
[$probeOut,$probeCode]=$csrfProbe('wrong-token');
same(str_contains($probeOut,'csrf_invalid'),true,'a wrong CSRF header is refused with the JSON error');
same(str_contains($probeOut,'ACCEPTED'),false,'a wrong CSRF header does not reach the handler');
same($probeCode,0,'the CSRF refusal exits through the guarded path');
[$probeOut,$probeCode]=$csrfProbe('csrf-probe-token');
same(trim($probeOut),'ACCEPTED','the matching CSRF header passes the guard');

echo "injection — input stays data and output cannot break a script tag\n";
$injectUser=account('09990000009');
$injectRow=['id'=>$injectUser,'role'=>'student','name'=>'تست تزریق'];
$injectSubject="موضوع ' OR 1=1 -- <script>alert(1)</script>";
$injectTicket=ticket_create($injectRow,['subject'=>$injectSubject,'message'=>'متن امن برای تست تزریق <b>x</b>','category'=>'other','priority'=>'normal']);
$stored=q('SELECT subject FROM tickets WHERE public_id=?',[$injectTicket['ticket']['public_id']])->fetchColumn();
same($stored,$injectSubject,'an injection-shaped subject is stored as plain data');
same(ticket_list($injectRow,[],1,20)['total'],1,'the injection-shaped subject does not widen the list');
expect_ticket_error(fn()=>ticket_get($injectRow,"NV-000000000000' OR 1=1 --"),404,'not_found','an injection-shaped public id is rejected before the query');
$json=support_api_encode(['message'=>'</script><script>alert(1)</script>']);
same(str_contains($json,'</script>'),false,'JSON output cannot close a script tag');
same(str_contains($json,'<'),false,'JSON output hex-escapes the angle brackets');
same(str_contains($json,'\\u003C'),true,'the escaped form is present');
same(h('<script>alert(1)</script>'),'&lt;script&gt;alert(1)&lt;/script&gt;','the HTML helper escapes markup');

echo "foreign keys — a message or attachment cannot dangle\n";
expect_pdo(fn()=>q('INSERT INTO ticket_replies(ticket_id,user_id,body) VALUES (999999,?,?)',[$owner,'یتیم']),'a reply without a ticket is refused');
$attachTicket=ticket_create($ownerUser,['subject'=>'تیکت پیوست برای تست','message'=>'متن کافی برای تیکت پیوست','category'=>'other','priority'=>'normal']);
$attachPublic=$attachTicket['ticket']['public_id'];
$attachRow=q('SELECT id FROM tickets WHERE public_id=?',[$attachPublic])->fetch();
q('INSERT INTO ticket_attachments(ticket_id,message_id,uploaded_by,storage_path,original_name,size_bytes) VALUES (?,?,?,?,?,?)',[(int)$attachRow['id'],null,$owner,'support/1/a.png','a.png',12]);
$attachmentId=(int)db()->lastInsertId();
q('DELETE FROM ticket_replies WHERE ticket_id=?',[(int)$attachRow['id']]);
q('DELETE FROM tickets WHERE id=?',[(int)$attachRow['id']]);
same((int)q('SELECT COUNT(*) FROM ticket_attachments WHERE id=?',[$attachmentId])->fetchColumn(),0,'deleting a ticket removes its attachments');
expect_pdo(fn()=>q('INSERT INTO ticket_attachments(ticket_id,storage_path,original_name,size_bytes) VALUES (999999,?,?,?)',['x','x',1]),'an attachment without a ticket is refused');

echo "json contract — dispatch enforces auth and returns the documented shape\n";
$_GET=[];
$_POST=[];
$_SESSION=['uid'=>$owner];
[$status,$body]=support_api_dispatch('api/support/bootstrap','GET');
same($status,200,'the bootstrap endpoint answers 200');
same($body['ok'],true,'the bootstrap answer is a success envelope');
truthy(isset($body['data']['csrf']) && is_string($body['data']['csrf']),'the bootstrap carries the CSRF token');
truthy(isset($body['data']['counts']['total']),'the bootstrap carries the ticket counts');
truthy(is_array($body['data']['categories']),'the bootstrap carries the categories');
[$status,$body]=support_api_dispatch('api/support/tickets','GET');
same($status,200,'the student list answers 200');
same($body['data']['items'][0]['public_id'],$publicId,'the student list returns the owner ticket');
[$status,$body]=support_api_dispatch('api/support/tickets/'.$publicId,'GET');
same($status,200,'the ticket detail answers 200');
same($body['data']['public_id'],$publicId,'the detail names the requested ticket');
expect_ticket_error(fn()=>support_api_dispatch('api/support/tickets/NV-000000000000','GET'),404,'not_found','an unknown ticket is a 404');
expect_ticket_error(fn()=>support_api_dispatch('api/support/nope','GET'),404,'not_found','an unknown support path is a 404');
expect_ticket_error(fn()=>support_api_dispatch('api/support/tickets','DELETE'),405,'method_not_allowed','an unsupported method is refused');

$apiUser=account('09990000010');
$_SESSION=['uid'=>$apiUser];
$_POST=['subject'=>'تیکت از مسیر API','message'=>'متن کافی برای تیکت API','category'=>'technical','priority'=>'urgent'];
[$status,$body]=support_api_dispatch('api/support/tickets','POST');
same($status,201,'a JSON create answers 201');
same($body['data']['ticket']['status'],'open','the API create follows the same lifecycle');
$apiPublicId=$body['data']['ticket']['public_id'];
$_POST=['message'=>['not-a-string']];
expect_ticket_error(fn()=>support_api_dispatch('api/support/tickets/'.$apiPublicId.'/messages','POST'),422,'validation_error','a non-string message is refused by the API');
$_POST=[];
$_POST=[];
$_SESSION=[];
expect_ticket_error(fn()=>support_api_dispatch('api/support/counts','GET'),401,'auth_required','the API refuses an anonymous read');

echo "admin API — the admin surface is explicit and separate\n";
$_SESSION=['uid'=>$admin,'admin_verified_uid'=>$admin,'admin_password_version'=>0];
$adminSession=user();
same($adminSession['role'] ?? '', 'admin','the admin session resolves as admin');
$_SESSION=['uid'=>$owner];
expect_ticket_error(fn()=>support_api_dispatch('api/support/admin/tickets','GET'),403,'forbidden','a student cannot read the admin list');
$_SESSION=['uid'=>$admin,'admin_verified_uid'=>$admin,'admin_password_version'=>0];
[$status,$body]=support_api_dispatch('api/support/admin/tickets','GET');
same($status,200,'the admin list answers 200 for an admin');
truthy($body['data']['total']>0,'the admin list spans tickets');
$_SESSION=[];

echo "\nSUPPORT SUITE PASSED\n";
