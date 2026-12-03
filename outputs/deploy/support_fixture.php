<?php
// Renders the support pages into static fixtures for the DOM-double test.
// Not part of the deployed application: run it on the server when the views
// change, then commit the two HTML files it writes.
declare(strict_types=1);

define('ROOT',getenv('APP_ROOT') ?: '/tmp/noventix-support-test');
putenv('DB_DSN=sqlite:'.(getenv('SUPPORT_FIXTURE_DB') ?: '/tmp/nv-fixture/db.sqlite'));
$_SESSION=[];
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';
require ROOT.'/src/support_views.php';

$owner=(int)q('INSERT INTO users(name,phone) VALUES (?,?)',['مریم احمدی','09996000001'])->fetchColumn();
$owner=(int)db()->lastInsertId();
$agent=(int)q('INSERT INTO users(name,phone,role) VALUES (?,?,?)',['پشتیبانی','09996000002','admin'])->fetchColumn();
$agent=(int)db()->lastInsertId();

$ticket=ticket_create(['id'=>$owner,'role'=>'student'],[
    'subject'=>'خطا در ذخیره‌سازی پروژه',
    'message'=>"وقتی فایل main.py را ذخیره می‌کنم پیام «خطا در ارتباط با سرور» می‌گیرم.\nنسخهٔ پروژه هم به‌روز نمی‌شود.",
    'category'=>'workspace','priority'=>'high',
]);
$publicId=(string)$ticket['ticket']['public_id'];
// Seeded directly: the service's rate limit is a product rule, not a fixture tool.
$ticketRow=q('SELECT id FROM tickets WHERE public_id=?',[$publicId])->fetch();
for ($i=1;$i<=58;$i++) {
    $at=gmdate('Y-m-d H:i:s',time()-6000+$i*60);
    q('INSERT INTO ticket_replies(ticket_id,user_id,sender_type,body,created_at,updated_at) VALUES (?,?,?,?,?,?)',[(int)$ticketRow['id'],$owner,'student','پیام پیگیری شمارهٔ '.$i.' از دانش‌آموز.',$at,$at]);
}
q('UPDATE tickets SET last_message_at=? WHERE id=?',[gmdate('Y-m-d H:i:s',time()),$ticketRow['id']]);
ticket_message_add(['id'=>$agent,'role'=>'admin'],$publicId,'سلام، این خطا را بررسی کردیم؛ نسخهٔ تازه را ذخیره کنید و نتیجه را بگویید.',null);

q('INSERT INTO users(name,phone) VALUES (?,?)',['کاربر تازه','09996000003']);
$fresh=(int)db()->lastInsertId();

$ownerRow=q('SELECT * FROM users WHERE id=?',[$owner])->fetch();
$freshRow=q('SELECT * FROM users WHERE id=?',[$fresh])->fetch();

$dir=ROOT.'/tools/tests';
$_GET=[];
ob_start(); support_conversation_page($ownerRow,$publicId); file_put_contents($dir.'/support-conversation-fixture.html',(string)ob_get_clean());
ob_start(); support_new_page($freshRow); file_put_contents($dir.'/support-new-fixture.html',(string)ob_get_clean());
ob_start(); support_center_page($freshRow); file_put_contents($dir.'/support-empty-fixture.html',(string)ob_get_clean());

$closed=ticket_create(['id'=>$owner,'role'=>'student'],['subject'=>'تیکت بسته','message'=>'متن کوتاه ولی کافی برای تست.','category'=>'other','priority'=>'normal']);
ticket_close(['id'=>$owner,'role'=>'student'],$closed['ticket']['public_id']);
ob_start(); support_conversation_page($ownerRow,(string)$closed['ticket']['public_id']); file_put_contents($dir.'/support-closed-fixture.html',(string)ob_get_clean());
echo "fixtures written for ".$publicId."\n";
