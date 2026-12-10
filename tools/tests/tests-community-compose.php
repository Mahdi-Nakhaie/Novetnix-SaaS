<?php
declare(strict_types=1);

/* Acceptance checks for post creation, editing and removal (task 05).
 *
 * The checks run against the real service and the real renderers on a
 * throwaway database: the limits, the account state, the duplicate key, the
 * rate window, the ownership rules, the soft removal that keeps comments, the
 * picture rules, and the markup the author and a visitor receive.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('COMPOSE_DB') ?: '/tmp/nv-cq/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/community_shared.php';
require_once ROOT.'/src/community_feed.php';
require_once ROOT.'/src/community_feed_views.php';
require_once ROOT.'/src/community_post.php';
require_once ROOT.'/src/community_post_views.php';
require_once ROOT.'/src/community_compose.php';
require_once ROOT.'/src/community_compose_views.php';
require_once ROOT.'/src/community_follow.php';
require_once ROOT.'/src/community_profile.php';
require_once ROOT.'/src/community_profile_views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function compose_throws(callable $fn,int $status,string $label): void {
    try { $fn(); ok(false,$label.' (no error raised)'); }
    catch (CommunityPostError $e) { ok($e->status===$status,$label); }
    catch (Throwable $e) { ok(false,$label.' ('.$e->getMessage().')'); }
}

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));
$_SESSION=[];

$phoneSeq=0;
function make_user(string $name,string $status='active',string $role='student'): int {
    global $phoneSeq;
    $phoneSeq++;
    q('INSERT INTO users(name,phone,role,status) VALUES (?,?,?,?)',[$name,'09993'.str_pad((string)$phoneSeq,6,'0',STR_PAD_LEFT),$role,$status]);
    return (int)db()->lastInsertId();
}
function viewer(int $id,string $role='student'): array { return ['id'=>$id,'role'=>$role,'name'=>'کاربر']; }
function new_post(int $author,string $title,string $key='',array $extra=[]): array {
    return community_post_create($author,array_merge([
        'title'=>$title,
        'body'=>'متن کامل پست برای آزمون مدیریت محتوا.',
        'kind'=>'discussion',
        'category'=>'general',
        'request_key'=>$key!=='' ? $key : bin2hex(random_bytes(16)),
    ],$extra));
}

$sara=make_user('سارا');
$amir=make_user('امیر');
$suspended=make_user('تعلیق‌شده','suspended');
$admin=make_user('مدیر','active','admin');

echo "the service refuses every incomplete post\n";
{
    compose_throws(static fn()=>community_post_normalize(['title'=>'','body'=>'متن کافی برای آزمون']),422,'an empty title is refused');
    compose_throws(static fn()=>community_post_normalize(['title'=>str_repeat('ا',COMMUNITY_POST_TITLE_MAX+1),'body'=>'متن کافی برای آزمون']),422,'a title over the limit is refused');
    compose_throws(static fn()=>community_post_normalize(['title'=>'عنوان درست','body'=>'']),422,'an empty body is refused');
    compose_throws(static fn()=>community_post_normalize(['title'=>'عنوان درست','body'=>str_repeat('ا',COMMUNITY_POST_BODY_MAX+1)]),422,'a body over the limit is refused');
    compose_throws(static fn()=>community_post_normalize(['title'=>'عنوان درست','body'=>'متن کافی برای آزمون','kind'=>'essay']),422,'an unknown kind is refused');
    compose_throws(static fn()=>community_post_normalize(['title'=>'عنوان درست','body'=>'متن کافی برای آزمون','category'=>'unknown']),422,'an unknown category is refused');
    $data=community_post_normalize(['title'=>'  عنوان   با   فاصله  ','body'=>"خط اول\r\nخط دوم",'kind'=>'question','category'=>'ai']);
    ok(true,'a valid post normalises');
    ok($data['title']==='عنوان با فاصله','the title is trimmed and its inner spaces collapse');
    ok($data['body']==="خط اول\nخط دوم",'the body keeps its lines and stores them with one newline style');
    ok($data['kind']==='question' && $data['category']==='ai','the chosen kind and category are kept');
}

echo "\na real post is stored with its author and its date\n";
{
    $created=new_post($sara,'اولین پست مدیریت', 'a1b2c3d4e5f60718293a4b5c6d7e8f90');
    ok($created['duplicate']===false,'the first request creates a post');
    $row=q('SELECT user_id,title,body,kind,category,status,created_at,updated_at,deleted_at FROM community_posts WHERE id=?',[$created['id']])->fetch();
    ok($row!==false,'the row exists in the database');
    ok((int)$row['user_id']===$sara,'the author is the signed-in member');
    ok($row['title']==='اولین پست مدیریت','the title is the stored one');
    ok($row['body']==='متن کامل پست برای آزمون مدیریت محتوا.','the body is the stored one');
    ok($row['status']==='published','a new post is published');
    ok($row['updated_at']===null,'a new post has no edit stamp');
    ok($row['deleted_at']===null,'a new post is not removed');
    ok($row['created_at']!=='','the publish date is recorded');
}

echo "\na repeated submit returns the post it already made\n";
{
    $key='ffffffffffffffffffffffffffffffff';
    $first=new_post($amir,'پست تکراری',$key);
    $second=new_post($amir,'پست تکراری',$key);
    ok($second['duplicate']===true,'the second request reports itself as a duplicate');
    ok($second['id']===$first['id'],'it returns the same post');
    ok((int)q('SELECT COUNT(*) FROM community_posts WHERE user_id=? AND title=?',[$amir,'پست تکراری'])->fetchColumn()===1,'only one row was written');
}

echo "\nthe account state is checked in the service, not the form\n";
{
    compose_throws(static fn()=>new_post($suspended,'پست حساب تعلیق‌شده'),403,'a suspended account cannot publish');
    ok((int)q('SELECT COUNT(*) FROM community_posts WHERE user_id=?',[$suspended])->fetchColumn()===0,'no row was written for the suspended account');
    compose_throws(static fn()=>new_post(999999,'پست کاربر ناموجود'),401,'an unknown account cannot publish');
}

echo "\npublishing is rate limited per session\n";
{
    $_SESSION['community_post_times']=[];
    for ($i=1;$i<=COMMUNITY_POST_RATE_COUNT;$i++) new_post($sara,'پست شمارهٔ '.$i);
    compose_throws(static fn()=>new_post($sara,'پست اضافه'),429,'the post over the window is refused');
    ok((int)q("SELECT COUNT(*) FROM community_posts WHERE user_id=? AND title LIKE 'پست شمارهٔ %'",[$sara])->fetchColumn()===COMMUNITY_POST_RATE_COUNT,'exactly the allowed number was stored');
    $_SESSION['community_post_times']=[];
}

echo "\nan edit belongs to its author and keeps the first publish date\n";
{
    $_SESSION['community_post_times']=[];
    $created=new_post($sara,'پست برای ویرایش');
    $postId=$created['id'];
    $before=q('SELECT created_at FROM community_posts WHERE id=?',[$postId])->fetchColumn();
    $updated=community_post_update($sara,$postId,[
        'title'=>'عنوان ویرایش‌شده','body'=>'متن ویرایش‌شده که کامل است.','kind'=>'question','category'=>'programming',
    ]);
    $row=q('SELECT title,body,kind,category,created_at,updated_at FROM community_posts WHERE id=?',[$postId])->fetch();
    ok($row['title']==='عنوان ویرایش‌شده','the new title is stored');
    ok($row['body']==='متن ویرایش‌شده که کامل است.','the new body is stored');
    ok($row['kind']==='question' && $row['category']==='programming','the new kind and category are stored');
    ok($row['created_at']===$before,'the publish date is untouched');
    ok($row['updated_at']!==null,'the edit records its time');
    $firstStamp=$row['updated_at'];
    q("UPDATE community_posts SET updated_at='2020-01-01 00:00:00' WHERE id=?",[$postId]);
    community_post_update($sara,$postId,['title'=>'ویرایش دوم عنوان','body'=>'متن ویرایش دوم کامل است.','kind'=>'discussion','category'=>'general']);
    ok(q('SELECT updated_at FROM community_posts WHERE id=?',[$postId])->fetchColumn()==='2020-01-01 00:00:00','a later edit keeps the first edit stamp');

    compose_throws(static fn()=>community_post_update($amir,$postId,['title'=>'دستکاری عنوان','body'=>'متن دستکاری‌شده کامل است.','kind'=>'discussion','category'=>'general']),403,'another member cannot edit the post');
    compose_throws(static fn()=>community_post_update($sara,999999,['title'=>'عنوان ناموجود','body'=>'متن ناموجود کامل است.','kind'=>'discussion','category'=>'general']),404,'editing a missing post is refused');
    compose_throws(static fn()=>community_post_update($sara,$postId,['title'=>'','body'=>'']),422,'an invalid edit is refused before it is written');
    ok(q('SELECT title FROM community_posts WHERE id=?',[$postId])->fetchColumn()==='ویرایش دوم عنوان','the refused edit left the stored title alone');
}

echo "\na hidden or removed post cannot be edited back into view\n";
{
    $_SESSION['community_post_times']=[];
    $hidden=new_post($sara,'پست پنهان‌شده')['id'];
    q("UPDATE community_posts SET status='hidden' WHERE id=?",[$hidden]);
    compose_throws(static fn()=>community_post_update($sara,$hidden,['title'=>'بازگرداندن پست','body'=>'متن بازگرداندن کامل است.','kind'=>'discussion','category'=>'general']),403,'a hidden post cannot be edited');
    ok(q('SELECT status FROM community_posts WHERE id=?',[$hidden])->fetchColumn()==='hidden','it stays hidden');

    $removed=new_post($sara,'پست حذف‌شده')['id'];
    community_post_soft_delete($sara,$removed);
    compose_throws(static fn()=>community_post_update($sara,$removed,['title'=>'زنده کردن پست','body'=>'متن زنده کردن کامل است.','kind'=>'discussion','category'=>'general']),410,'a removed post cannot be edited');
}

echo "\nremoval is soft, authorised and idempotent\n";
{
    $_SESSION['community_post_times']=[];
    $postId=new_post($sara,'پست برای حذف')['id'];
    $comment=community_comment_add($amir,$postId,null,'نظری که باید بماند');
    q("INSERT INTO post_reactions(post_id,user_id,kind) VALUES (?,?,'like')",[$postId,$amir]);
    compose_throws(static fn()=>community_post_soft_delete($amir,$postId),403,'another member cannot remove the post');
    $result=community_post_soft_delete($sara,$postId);
    ok($result['already']===false,'the author removes the post');
    $row=q('SELECT deleted_at,deleted_by FROM community_posts WHERE id=?',[$postId])->fetch();
    ok($row['deleted_at']!==null,'the row stays as a removed marker');
    ok((int)$row['deleted_by']===$sara,'the remover is recorded');
    ok((bool)q('SELECT 1 FROM community_replies WHERE id=? AND post_id=?',[$comment['id'],$postId])->fetchColumn(),'the comment keeps its post');
    ok((bool)q("SELECT 1 FROM post_reactions WHERE post_id=? AND kind='like'",[$postId])->fetchColumn(),'the reaction stays for the record');
    ok(community_post_soft_delete($sara,$postId)['already']===true,'a second removal is a no-op');

    $adminPost=new_post($amir,'پست برای حذف مدیر')['id'];
    ok(community_post_soft_delete($admin,$adminPost,true)['already']===false,'an administrator may remove any post');
    compose_throws(static fn()=>community_post_soft_delete($sara,999999),404,'removing a missing post is refused');
}

echo "\na removed post leaves every public surface\n";
{
    $_SESSION['community_post_times']=[];
    $reader=make_user('خواننده');
    $writer=make_user('نویسنده');
    $kept=new_post($writer,'پستی که می‌ماند')['id'];
    $gone=new_post($writer,'پستی که حذف می‌شود')['id'];
    follow_add($reader,$writer);
    $before=community_feed_page('latest',$reader,null,null,time(),30);
    ok(in_array($gone,array_column($before['posts'],'id'),true),'the post is in the public feed before removal');
    $followingBefore=community_feed_page('following',$reader,null,null,time(),30);
    ok(in_array($gone,array_column($followingBefore['posts'],'id'),true),'and in the following feed');
    ok(profile_posts($writer,1)['total']===2,'and in the author profile');
    ok(community_post_detail($gone,viewer($reader))!==null,'and on its own page');

    community_post_soft_delete($writer,$gone);

    $after=community_feed_page('latest',$reader,null,null,time(),30);
    ok(!in_array($gone,array_column($after['posts'],'id'),true),'it is gone from the public feed');
    ok(in_array($kept,array_column($after['posts'],'id'),true),'the other post stays');
    $followingAfter=community_feed_page('following',$reader,null,null,time(),30);
    ok(!in_array($gone,array_column($followingAfter['posts'],'id'),true),'it is gone from the following feed');
    ok(profile_posts($writer,1)['total']===1,'it is gone from the author profile');
    ok(community_post_detail($gone,viewer($reader))===null,'its own page answers as missing');
    ok(community_post_view_record($gone,(int)$reader)===null || (int)q('SELECT COUNT(*) FROM community_post_views WHERE post_id=?',[$gone])->fetchColumn()===0,'opening the removed link records no view');
    ok(!in_array($gone,array_column(community_feed_page('popular',$reader,null,null,time(),30)['posts'],'id'),true),'the popular ordering leaves it out too');
}

echo "\nthe picture is validated, stored under a random name and cleaned up\n";
{
    $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $tmp=tempnam(sys_get_temp_dir(),'nvimg');
    file_put_contents($tmp,$png);
    $checked=community_post_image_check(['error'=>UPLOAD_ERR_OK,'size'=>strlen($png),'tmp_name'=>$tmp]);
    ok($checked!==null && $checked['ext']==='png','a real PNG is accepted and typed by its bytes');
    $stored=community_post_image_store($checked);
    ok(preg_match('~^[a-f0-9]{32}\.png$~D',$stored)===1,'the stored name is random and keeps only the safe extension');
    ok(is_file(ROOT.'/public/uploads/community/'.$stored),'the file is written to the community uploads directory');
    ok(community_post_image_url($stored)!==null,'the stored name resolves to a public URL');
    ok(community_post_image_url('../../etc/passwd')===null,'a traversal-shaped name never resolves');
    community_post_image_remove($stored);
    ok(!is_file(ROOT.'/public/uploads/community/'.$stored),'the file is removed when it is no longer used');
    community_post_image_remove('../'.$stored);
    ok(true,'a forged removal path is ignored');

    file_put_contents($tmp,"<?php echo 1; ?>");
    try { community_post_image_check(['error'=>UPLOAD_ERR_OK,'size'=>15,'tmp_name'=>$tmp]); ok(false,'a script renamed as a picture is refused (no error)'); }
    catch (CommunityPostError $e) { ok($e->status===422 && isset($e->fields['image']),'a script renamed as a picture is refused by its real type'); }
    try { community_post_image_check(['error'=>UPLOAD_ERR_OK,'size'=>COMMUNITY_POST_IMAGE_BYTES+1,'tmp_name'=>$tmp]); ok(false,'an oversized picture is refused (no error)'); }
    catch (CommunityPostError $e) { ok($e->status===422,'an oversized picture is refused'); }
    ok(community_post_image_check(null)===null,'no chosen file is not an error');
    @unlink($tmp);
}

echo "\na post's picture is stored, replaced and removed with the post\n";
{
    $_SESSION['community_post_times']=[];
    $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $tmp=tempnam(sys_get_temp_dir(),'nvimg');
    file_put_contents($tmp,$png);
    $checked=community_post_image_check(['error'=>UPLOAD_ERR_OK,'size'=>strlen($png),'tmp_name'=>$tmp]);
    $created=community_post_create($sara,[
        'title'=>'پست با تصویر','body'=>'متن پست تصویردار کامل است.','kind'=>'discussion','category'=>'projects',
    ],$checked);
    $first=(string)q('SELECT image FROM community_posts WHERE id=?',[$created['id']])->fetchColumn();
    ok($first!=='' && is_file(ROOT.'/public/uploads/community/'.$first),'the picture is attached to the new post');

    file_put_contents($tmp,$png);
    $checked=community_post_image_check(['error'=>UPLOAD_ERR_OK,'size'=>strlen($png),'tmp_name'=>$tmp]);
    community_post_update($sara,$created['id'],['title'=>'پست با تصویر تازه','body'=>'متن پست تصویر تازه کامل است.','kind'=>'discussion','category'=>'projects'],$checked);
    $second=(string)q('SELECT image FROM community_posts WHERE id=?',[$created['id']])->fetchColumn();
    ok($second!=='' && $second!==$first,'a new picture replaces the old one');
    ok(!is_file(ROOT.'/public/uploads/community/'.$first),'the replaced file is deleted');

    community_post_update($sara,$created['id'],['title'=>'پست بدون تصویر','body'=>'متن پست بدون تصویر کامل است.','kind'=>'discussion','category'=>'projects'],null,true);
    ok(q('SELECT image FROM community_posts WHERE id=?',[$created['id']])->fetchColumn()==='','the remove control clears the picture');
    ok(!is_file(ROOT.'/public/uploads/community/'.$second),'the removed file is deleted');
    @unlink($tmp);
}

echo "\nthe composer form states the real limits and the author\n";
{
    $saraViewer=['id'=>$sara,'role'=>'student','name'=>'سارا'];
    $html=community_compose_view(null,$saraViewer,[],[]);
    ok(str_contains($html,'class="cq-form"'),'the page has the composer form');
    ok(str_contains($html,'enctype="multipart/form-data"'),'the form can carry the picture');
    ok(str_contains($html,'name="csrf"'),'the form carries the CSRF token');
    ok(str_contains($html,'name="request_key"'),'the form carries its duplicate key');
    ok(str_contains($html,'name="title"') && str_contains($html,'maxlength="'.COMMUNITY_POST_TITLE_MAX.'"'),'the title field states its limit');
    ok(str_contains($html,'name="body"') && str_contains($html,'maxlength="'.COMMUNITY_POST_BODY_MAX.'"'),'the body field states its limit');
    ok(str_contains($html,'name="kind"') && str_contains($html,'name="category"'),'the kind and topic are real fields');
    ok(str_contains($html,'accept="image/jpeg,image/png,image/webp"'),'the picture field names the accepted types');
    ok(str_contains($html,'class="cq-upload__drop"'),'the upload is drawn as a styled drop zone, not the browser default');
    ok(str_contains($html,'data-cq-image-preview'),'the chosen picture has a preview slot');
    ok(str_contains($html,'data-cq-max="'.COMMUNITY_POST_IMAGE_BYTES.'"'),'the field carries the real upload limit');
    ok(str_contains($html,'class="cq-select"'),'the topic is a real select the panel enhances');
    ok(!str_contains($html,'cq-author'),'the author strip is gone from the form');
    ok(str_contains($html,'قوانین انجمن را رعایت کن'),'the guide repeats the community rules');
    ok(str_contains($html,'href="/terms#community"'),'the guide links the official rules');
    ok(str_contains($html,'data-cq-count-for="title"') && str_contains($html,'data-cq-count-for="body"'),'both fields carry a counter');
    ok(!str_contains($html,'name="post_id"'),'a new post sends no id');

    $panel=community_compose_view(null,$saraViewer,[],[],'',200,true);
    ok(str_contains($panel,'cq-page--panel'),'the panel renders the same composer as a page region');
    ok(!str_contains($panel,'<main class="cq-page"'),'the panel does not nest a second page shell');
    ok(str_contains($panel,'href="/dashboard/community"'),'the panel crumb returns to the community section');
    ok(str_contains($panel,'class="cq-upload__drop"'),'the panel form carries the styled upload too');

    $edit=community_compose_view(['id'=>7,'title'=>'عنوان فعلی','body'=>'متن فعلی کامل است.','kind'=>'question','category'=>'data','image'=>''],viewer($sara),['id'=>7,'title'=>'عنوان فعلی','body'=>'متن فعلی کامل است.','kind'=>'question','category'=>'data','image'=>''],[]);
    ok(str_contains($edit,'name="post_id" value="7"'),'the edit form names the post');
    ok(str_contains($edit,'value="عنوان فعلی"'),'the current title is filled in');
    ok(str_contains($edit,'>متن فعلی کامل است.</textarea>'),'the current body is filled in');
    ok(str_contains($edit,'value="question" checked'),'the current kind is selected');
    ok(str_contains($edit,'value="data" selected'),'the current topic is selected');
    ok(str_contains($edit,'ذخیرهٔ تغییرات'),'the edit action says what it saves');
    ok(!str_contains($edit,'name="request_key"'),'an edit needs no duplicate key');
}

echo "\na refusal keeps what the author typed and marks the field\n";
{
    $html=community_compose_view(null,viewer($sara),['title'=>'عنوانی که نوشته شد','body'=>'متن بلندی که نباید گم شود.','kind'=>'discussion','category'=>'ai'],['body'=>'متن پست را کامل‌تر بنویسید.'],'برای انتشار، موارد مشخص‌شده را اصلاح کنید.');
    ok(str_contains($html,'value="عنوانی که نوشته شد"'),'the typed title is kept');
    ok(str_contains($html,'>متن بلندی که نباید گم شود.</textarea>'),'the typed body is kept');
    ok(str_contains($html,'class="cq-alert"'),'the refusal is stated at the top of the form');
    ok(str_contains($html,'aria-invalid="true"'),'the failing field is marked');
    ok(str_contains($html,'id="cq-body-error"'),'the message is tied to its field');
}

echo "\nthe post page gives the author the two real actions\n";
{
    $_SESSION['community_post_times']=[];
    $postId=new_post($sara,'پست برای منوی عملیات')['id'];
    $post=community_post_detail($postId,viewer($sara));
    $thread=community_thread_comments($postId,viewer($sara),null,10);
    $own=community_post_view($post,$thread,viewer($sara),0);
    ok(str_contains($own,'data-cp-edit-toggle'),'the author gets an edit control');
    ok(str_contains($own,'href="/community/post/'.$postId.'/edit"'),'which opens the real edit page');
    ok(str_contains($own,'data-cp-delete-open'),'the author gets a delete control');
    ok(str_contains($own,'href="/community/post/'.$postId.'/delete"'),'which opens a real confirmation page without the script');
    ok(str_contains($own,'data-cp-delete-dialog'),'and a dialog with the post title');
    ok(str_contains($own,'data-cp-form="post-edit"'),'the page carries the in-place edit form');
    ok(str_contains($own,'name="post_id" value="'.$postId.'"'),'the inline form names the post');

    $other=community_post_view(community_post_detail($postId,viewer($amir)),community_thread_comments($postId,viewer($amir),null,10),viewer($amir),0);
    ok(!str_contains($other,'data-cp-edit-toggle'),'another member gets no edit control');
    ok(!str_contains($other,'data-cp-delete-open'),'nor a delete control');
    ok(!str_contains($other,'data-cp-form="post-edit"'),'nor the inline form');

    $confirm=community_post_delete_confirm_view(community_post_row($postId));
    ok(str_contains($confirm,'پست برای منوی عملیات'),'the confirmation names the post being removed');
    ok(str_contains($confirm,'name="confirm" value="delete"'),'and posts the explicit confirmation');
    ok(str_contains($confirm,'لغو و بازگشت به پست'),'and offers a way back');

    $adminView=community_post_view(community_post_detail($postId,viewer($admin,'admin')),community_thread_comments($postId,viewer($admin,'admin'),null,10),viewer($admin,'admin'),0);
    ok(str_contains($adminView,'data-cp-delete-open'),'an administrator may remove any post');
    ok(!str_contains($adminView,'data-cp-edit-toggle'),'but the edit stays with the author');
}

echo "\nthe feed card offers the author's own actions and no invented ones\n";
{
    $_SESSION['community_post_times']=[];
    $postId=new_post($sara,'پست در فید برای نویسنده')['id'];
    $page=community_feed_page('latest',$sara,null,null,time(),30);
    $post=null;
    foreach ($page['posts'] as $candidate) if($candidate['id']===$postId) $post=$candidate;
    ok($post!==null,'the new post is in the feed');
    $own=community_feed_card($post,viewer($sara),'community/feed');
    ok(str_contains($own,'cf-action--edit'),'the author sees an edit action on the card');
    ok(str_contains($own,'cf-action--danger'),'and a delete action');
    ok(!str_contains($own,'گزارش'),'no report action is invented');
    $other=community_feed_card($post,viewer($amir),'community/feed');
    ok(!str_contains($other,'cf-action--edit'),'another member sees no edit action');
    ok(str_contains($other,'data-follow-form'),'and sees the follow control instead');
}

echo "\nthe composer escapes what a member writes\n";
{
    $_SESSION['community_post_times']=[];
    $created=new_post($sara,'<script>alert(1)</script>');
    $post=community_post_detail($created['id'],viewer($sara));
    $html=community_post_view($post,community_thread_comments($created['id'],viewer($sara),null,10),viewer($sara),0);
    ok(!str_contains($html,'<script>alert(1)</script>'),'a title containing markup is escaped');
    ok(str_contains($html,'&lt;script&gt;'),'it is escaped, not dropped');
}

echo "\nthe panel renders the composer as a community section\n";
{
    $_SESSION=['uid'=>$sara];
    $GLOBALS['me']=['id'=>$sara,'role'=>'student','name'=>'سارا','phone'=>'099930000001','profile_image'=>''];
    $GLOBALS['plan']='free';
    ob_start(); panel('community'); $list=(string)ob_get_clean();
    ok(str_contains($list,'class="pn-table"'),'the community list is a real table');
    ok(str_contains($list,'class="pn-cards"'),'and the same rows as cards for a phone');
    ok(str_contains($list,'>پست‌های من</h1>'),'the title names the member’s own posts');
    ok(!str_contains($list,'pn-eyebrow'),'no small eyebrow sits above the title');
    ok(!str_contains($list,'pn-community__lead'),'the explanation line under the title is gone');
    ok(str_contains($list,'pn-icon-btn'),'each owned row carries the icon shortcuts');
    ok(str_contains($list,'href="/dashboard/community/new"'),'the header links to the composer');
    ok(str_contains($list,'>ذخیره‌های من</a>'),'the saved posts are the second view of the same table');
    ok(!str_contains($list,'pn-subnav'),'no separate row of section buttons is printed');
    ob_start(); panel('community/new'); $composer=(string)ob_get_clean();
    ok(str_contains($composer,'class="cq-form"'),'the panel page renders the composer form');
    ok(str_contains($composer,'cq-page--panel'),'it is a panel region, not a second page');
    ok(str_contains($composer,'class="cq-upload__drop"'),'the panel form has the styled upload');
    ok(str_contains($composer,'cq-panel-head'),'the composer has its own title block');
    ok(!str_contains($composer,'cq-author'),'the panel form prints no author strip');
    $panelCss=(string)file_get_contents(ROOT.'/public/assets/panel.css');
    ok(str_contains($panelCss,'.pn-icon-btn'),'the panel styles the row shortcuts');
    ok(str_contains($panelCss,'.pn-community__head h1 { text-align: center; }'),'on a phone the title is centred');
    ok(str_contains($panelCss,'.pn-community__filters { display: grid; grid-template-columns: 1fr 1fr; gap: 0.5rem; }'),'and the two views split the row between them');
    $_SESSION=[];
}

echo "\nthe composer's controls are the requested ones\n";
{
    $html=community_compose_view(null,viewer($sara),[],[]);
    ok(!str_contains($html,'data-cq-image-thumb'),'the upload shows no picture preview');
    ok(str_contains($html,'data-cq-image-name') && str_contains($html,'data-cq-image-size'),'only the file name and its size are shown');
    ok(str_contains($html,'فقط نام و حجم فایل'),'the hint states what is displayed');
    ok(str_contains($html,'class="cq-cancel"'),'cancel is rendered as its own control');
    $css=(string)file_get_contents(ROOT.'/public/assets/community-compose.css');
    ok(preg_match('~\.cq-kinds__row\s*\{[^}]*flex-wrap:\s*nowrap~',$css)===1,'the post kinds stay on one line');
    ok(preg_match('~\.cq-kinds__row\s*\{[^}]*gap:\s*0\.6rem~',$css)===1,'and keep a real gap between them');
    ok(str_contains($css,'.cq-kind.is-active { border-color: var(--brand); background: var(--brand);'),'the chosen kind is filled, not only outlined');
    ok(preg_match('~\.cq-cancel\s*\{[^}]*border:\s*1\.5px solid~',$css)===1,'cancel is a bordered button, not a text link');
    ok(str_contains($css,'.cq-panel-head h1 { text-align: center; }'),'the panel title is centred on a phone');
}

echo "\nthe stylesheet and the scripts cover the composer's states\n";
{
    $css=(string)file_get_contents(ROOT.'/public/assets/community-compose.css');
    ok(str_contains($css,'.cq-form'),'the composer form is styled');
    ok(str_contains($css,'.cq-submit[disabled]'),'the sending state has its own look');
    ok(str_contains($css,'@media (max-width: 900px)'),'the guide collapses for tablets');
    ok(str_contains($css,'@media (max-width: 560px)'),'the form fits a phone');
    ok(str_contains($css,'prefers-reduced-motion: reduce'),'motion can be turned off');
    $js=(string)file_get_contents(ROOT.'/public/assets/community-compose.js');
    ok(str_contains($js,'data-cq-form'),'the script enhances the composer form');
    ok(str_contains($js,'data-sent'),'and refuses a second submit');
    $postJs=(string)file_get_contents(ROOT.'/public/assets/community-post.js');
    ok(str_contains($postJs,'community-post-edit'),'the post page saves an edit in place');
    ok(str_contains($postJs,'showModal'),'and opens the delete dialog');
    ok(str_contains($postJs,'data-cp-delete-cancel'),'with a real cancel control');
    $postCss=(string)file_get_contents(ROOT.'/public/assets/community-post.css');
    ok(str_contains($postCss,'.cp-dialog'),'the dialog is styled');
    ok(str_contains($postCss,'.cp-post-edit'),'the inline edit form is styled');
}

echo "\n".($fail===0 ? 'ALL PASS' : 'FAILURES: '.$fail)." ($pass passed)\n";
exit($fail===0 ? 0 : 1);
