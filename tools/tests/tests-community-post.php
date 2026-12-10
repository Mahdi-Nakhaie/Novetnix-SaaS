<?php
declare(strict_types=1);

/* Acceptance checks for the post page and its comment thread (task 03).
 *
 * The checks run against the real service and the real renderer on a
 * throwaway database, so they cover what a reader receives and what a writer
 * is allowed to do: the two-level structure, the parent validation, the soft
 * delete that keeps a branch, the permissions, the counters, the first page
 * and the controls that open and close the rest.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('COMMUNITY_THREAD_DB') ?: '/tmp/nv-cp/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/community_shared.php';
require_once ROOT.'/src/community_feed.php';
require_once ROOT.'/src/community_feed_views.php';
require_once ROOT.'/src/community_post.php';
require_once ROOT.'/src/community_post_views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function throws(callable $fn,int $status,string $label): void {
    try { $fn(); ok(false,$label.' (no error raised)'); }
    catch (CommunityThreadError $e) { ok($e->status===$status,$label); }
    catch (Throwable $e) { ok(false,$label.' ('.$e->getMessage().')'); }
}

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

$phoneSeq=0;
function make_user(string $name,string $role='student'): int {
    global $phoneSeq;
    $phoneSeq++;
    q('INSERT INTO users(name,phone,role) VALUES (?,?,?)',[$name,'09996'.str_pad((string)$phoneSeq,6,'0',STR_PAD_LEFT),$role]);
    return (int)db()->lastInsertId();
}
function make_post(int $author,string $title='پست آزمون'): int {
    q("INSERT INTO community_posts(user_id,title,body,kind,category,status) VALUES (?,?,?,'discussion','general','published')",[$author,$title,'متن کامل پست برای آزمون.']);
    return (int)db()->lastInsertId();
}
function make_comment(int $postId,int $author,string $body,?int $parentId=null): int {
    q('INSERT INTO community_replies(post_id,user_id,body,parent_id) VALUES (?,?,?,?)',[$postId,$author,$body,$parentId]);
    return (int)db()->lastInsertId();
}
function viewer(int $id,string $role='student'): array { return ['id'=>$id,'role'=>$role,'name'=>'کاربر']; }

$author=make_user('سارا');
$other=make_user('امیر');
$third=make_user('نگار');
$admin=make_user('مدیر','admin');
$postId=make_post($author);
$otherPost=make_post($other,'پست دیگر');

echo "the post page reads one published post\n";
{
    $post=community_post_detail($postId,viewer($author));
    ok($post!==null,'a published post is found');
    ok($post['title']==='پست آزمون','the title is the stored one');
    ok($post['author_name']==='سارا','the author name comes from the account');
    ok(community_post_detail($otherPost+1000,viewer($author))===null,'an unknown id resolves to nothing');
    q("UPDATE community_posts SET status='hidden' WHERE id=?",[$otherPost]);
    ok(community_post_detail($otherPost,viewer($author))===null,'a hidden post is not readable');
    q("UPDATE community_posts SET status='published' WHERE id=?",[$otherPost]);
}

echo "\na comment is stored with its author and its post\n";
{
    $c1=make_comment($postId,$other,'اولین نظر واقعی');
    $thread=community_thread_comments($postId,viewer($author),null,10);
    ok(count($thread['comments'])===1,'the comment is listed');
    ok($thread['comments'][0]['body']==='اولین نظر واقعی','its text is the stored text');
    ok($thread['comments'][0]['author_name']==='امیر','its author is the real author');
    ok($thread['comments'][0]['parent_id']===null,'it is a top-level comment');
    ok(community_thread_comment_count($postId)===1,'the counter counts it');
}

echo "\na reply is validated against the post it belongs to\n";
{
    $root=make_comment($postId,$other,'نظر ریشه');
    $reply=community_comment_add($third,$postId,$root,'پاسخ به نظر ریشه');
    ok($reply['parent_id']===$root,'a reply stores its parent');
    ok($reply['body']==='پاسخ به نظر ریشه','its text is stored');

    $foreign=make_comment($otherPost,$other,'نظر پست دیگر');
    throws(static fn()=>community_comment_add($third,$postId,$foreign,'پاسخ نامعتبر'),404,'replying to a comment of another post is refused');
    throws(static fn()=>community_comment_add($third,$postId,999999,'پاسخ نامعتبر'),404,'replying to a comment that does not exist is refused');
    throws(static fn()=>community_comment_add($third,$postId+9999,null,'نظر نامعتبر'),404,'commenting on a post that does not exist is refused');

    // A reply to a reply folds into the same root: two levels, never three.
    $second=community_comment_add($author,$postId,$reply['id'],'پاسخ به پاسخ');
    ok($second['parent_id']===$root,'a reply to a reply attaches to the same root');
    ok((int)q('SELECT COUNT(*) FROM community_replies WHERE parent_id=?',[$second['id']])->fetchColumn()===0,'no third level is created');
}

echo "\nbody limits are enforced in the service, not only the form\n";
{
    throws(static fn()=>community_comment_body('  '),422,'an empty body is refused');
    throws(static fn()=>community_comment_body(str_repeat('ا',COMMUNITY_COMMENT_MAX+1)),422,'a body over the limit is refused');
    ok(community_comment_body('  سلام  ')=== 'سلام','a valid body is trimmed and kept');
}

echo "\nonly the author may edit, and the edit keeps its first stamp\n";
{
    $mine=make_comment($postId,$third,'نظر من');
    $edited=community_comment_edit($third,$mine,'نظر ویرایش‌شده');
    ok($edited['body']==='نظر ویرایش‌شده','the author can edit their own comment');
    ok($edited['updated_at']!==null,'the first edit records its time');
    $first=$edited['updated_at'];
    q("UPDATE community_replies SET updated_at='2020-01-01 00:00:00' WHERE id=?",[$mine]);
    community_comment_edit($third,$mine,'ویرایش دوم');
    ok(q('SELECT updated_at FROM community_replies WHERE id=?',[$mine])->fetchColumn()==='2020-01-01 00:00:00','a later edit keeps the first edit stamp');
    throws(static fn()=>community_comment_edit($other,$mine,'دستکاری'),403,'another member cannot edit the comment');
    throws(static fn()=>community_comment_edit($third,999999,'دستکاری'),404,'editing a comment that does not exist is refused');
}

echo "\ndeletion keeps a branch that still has replies\n";
{
    $parent=make_comment($postId,$other,'نظر والد');
    $child=make_comment($postId,$third,'پاسخ فرزند',$parent);
    $result=community_comment_delete($other,false,$parent);
    ok($result['mode']==='placeholder','a parent with replies is soft-deleted');
    $row=q('SELECT body,deleted_at FROM community_replies WHERE id=?',[$parent])->fetch();
    ok($row['deleted_at']!==null,'the row stays as a marker');
    ok($row['body']==='','the deleted text is cleared');
    ok((bool)q('SELECT 1 FROM community_replies WHERE id=?',[$child])->fetchColumn(),'the reply keeps its parent');
    ok(community_thread_comment_count($postId)=== (int)q('SELECT COUNT(*) FROM community_replies WHERE post_id=? AND deleted_at IS NULL',[$postId])->fetchColumn(),'the counter ignores the deleted comment');

    $thread=community_thread_comments($postId,viewer($other),null,20);
    $marked=null;
    foreach ($thread['comments'] as $comment) if($comment['id']===$parent) $marked=$comment;
    ok($marked!==null,'the marker is still listed because it has replies');
    ok($marked['deleted']===true,'and it is marked as deleted');
    ok($marked['reply_count']===1,'its reply count survives');

    $lonely=make_comment($postId,$third,'نظر بدون پاسخ');
    $removed=community_comment_delete($third,false,$lonely);
    ok($removed['mode']==='removed','a comment with no replies is removed outright');
    ok(!q('SELECT 1 FROM community_replies WHERE id=?',[$lonely])->fetchColumn(),'its row is gone');

    $reply=make_comment($postId,$third,'پاسخ برای حذف',$parent);
    $replyResult=community_comment_delete($third,false,$reply);
    ok($replyResult['mode']==='removed','a reply is removed outright');
    ok(!q('SELECT 1 FROM community_replies WHERE id=?',[$reply])->fetchColumn(),'the reply row is gone');
}

echo "\ndeletion is authorised per viewer\n";
{
    $comment=make_comment($postId,$other,'نظر محافظت‌شده');
    throws(static fn()=>community_comment_delete($third,false,$comment),403,'another member cannot delete the comment');
    $adminResult=community_comment_delete($admin,true,$comment);
    ok($adminResult['mode']==='removed','an administrator may remove content');
    throws(static fn()=>community_comment_delete($other,false,999999),404,'deleting a missing comment is refused');
}

echo "\nthe first page is limited and the rest is counted\n";
{
    $bulkPost=make_post($author,'پست پرنظر');
    for ($i=1;$i<=9;$i++) make_comment($bulkPost,$other,'نظر شمارهٔ '.$i);
    $first=community_thread_comments($bulkPost,viewer($author),null,COMMUNITY_COMMENTS_INITIAL);
    ok(count($first['comments'])===COMMUNITY_COMMENTS_INITIAL,'only the initial comments are read');
    ok($first['next']!==null,'a full page carries a cursor');
    $second=community_thread_comments($bulkPost,viewer($author),$first['next'],10);
    ok(count($second['comments'])===5,'the next page holds the rest');
    $ids=array_merge(array_column($first['comments'],'id'),array_column($second['comments'],'id'));
    ok(count($ids)===9 && count(array_unique($ids))===9,'every comment appears exactly once across pages');
    ok(community_thread_comment_count($bulkPost)===9,'the counter is the real number');

    $view=community_post_view(community_post_detail($bulkPost,viewer($author)),$first,viewer($author),9);
    ok(str_contains($view,'مشاهدهٔ بقیهٔ کامنت‌ها (۵)'),'the control states the real number left');
    ok(str_contains($view,'data-cp-more-comments'),'the control is wired to the next page');
}

echo "\nreplies are paged per branch and closed per branch\n";
{
    $branchPost=make_post($author,'پست شاخه‌دار');
    $root=make_comment($branchPost,$other,'نظر با پاسخ‌های زیاد');
    $secondRoot=make_comment($branchPost,$other,'نظر با یک پاسخ');
    for ($i=1;$i<=7;$i++) make_comment($branchPost,$third,'پاسخ '.$i,$root);
    make_comment($branchPost,$third,'تنها پاسخ شاخهٔ دوم',$secondRoot);

    $thread=community_thread_comments($branchPost,viewer($author),null,10);
    $shapedRoot=null; $shapedSecond=null;
    foreach ($thread['comments'] as $comment) {
        if ($comment['id']===$root) $shapedRoot=$comment;
        if ($comment['id']===$secondRoot) $shapedSecond=$comment;
    }
    ok(count($shapedRoot['replies'])===COMMUNITY_REPLIES_INITIAL,'a branch shows its first replies only');
    ok($shapedRoot['reply_count']===7,'the branch knows its real reply count');
    ok($shapedRoot['replies_next']!==null,'a long branch carries a cursor');
    ok(count($shapedSecond['replies'])===1,'a short branch shows all its replies');

    $next=community_thread_replies($branchPost,$root,viewer($author),$shapedRoot['replies_next'],10);
    ok(count($next['replies'])===7-COMMUNITY_REPLIES_INITIAL,'the next page holds the rest of that branch');
    ok($next['next']===null,'the last page has no cursor');

    $view=community_post_view(community_post_detail($branchPost,viewer($author)),$thread,viewer($author),2);
    ok(str_contains($view,'مشاهدهٔ پاسخ‌های بیشتر (۴)'),'the branch states how many replies are left');
    ok(str_contains($view,'data-cp-replies="'.$root.'"'),'each branch owns its own reply list');
    ok(str_contains($view,'data-cp-replies="'.$secondRoot.'"'),'a second branch keeps its own state');
}

echo "\nthe renderer shows the author, the counters and the real links\n";
{
    $likePost=make_post($author,'پست با تعامل');
    $fan=make_user('پسندنده');
    q("INSERT INTO post_reactions(post_id,user_id,kind) VALUES (?,?,'like')",[$likePost,$fan]);
    $comment=make_comment($likePost,$other,'نظر برای نمایش');
    community_post_view_record($likePost,$fan);

    $post=community_post_detail($likePost,viewer($other));
    $thread=community_thread_comments($likePost,viewer($other),null,10);
    $html=community_post_view($post,$thread,viewer($other),community_thread_comment_count($likePost));

    ok(str_contains($html,'<h1 class="cp-post__title"'),'the post title is the page heading');
    ok(str_contains($html,'href="/member/'.$author.'"'),'the author links to the real profile');
    ok(str_contains($html,'class="cp-post__bubble"'),'the post sits in a bubble');
    ok(str_contains($html,'class="cp-comment__bubble"'),'a comment has its own bubble');
    ok(str_contains($html,'<span data-cp-like-count>۱</span>'),'the like count is real and in Persian digits');
    ok(str_contains($html,'aria-pressed="false"'),'the like button states the viewer\'s position');
    ok(str_contains($html,'value="community/post/'.$likePost.'"'),'a like returns to this post');
    ok(str_contains($html,'نظر خود را بنویسید...'),'the compose field carries the professional placeholder');
    ok(str_contains($html,'name="parent_id" value=""'),'a top-level comment sends no parent');
    ok(str_contains($html,'data-cp-form="comment"'),'the form is wired for in-place posting');
    ok(str_contains($html,'maxlength="'.COMMUNITY_COMMENT_MAX.'"'),'the field mirrors the server limit');
    ok(str_contains($html,'name="csrf"'),'the form carries the CSRF token');
    ok(str_contains($html,'id="cp-comments"'),'the comment section has its anchor');
}

echo "\nthe viewer only gets the actions they may use\n";
{
    $own=make_comment($postId,$third,'نظر نگار');
    $thread=community_thread_comments($postId,viewer($third),null,20);
    $mine=null;
    foreach ($thread['comments'] as $comment) {
        if ($comment['id']===$own) $mine=$comment;
    }
    ok($mine!==null && $mine['can_edit']===true,'an author can edit their own comment');
    ok($mine!==null && $mine['can_delete']===true,'and delete it');

    $otherComment=make_comment($postId,$other,'نظر امیر');
    $shaped=community_thread_hydrate([q('SELECT r.id,r.parent_id,r.user_id,r.body,r.created_at,r.updated_at,r.deleted_at,u.name,u.profile_image FROM community_replies r JOIN users u ON u.id=r.user_id WHERE r.id=?',[$otherComment])->fetch()],viewer($third),false)[0];
    ok($shaped['can_edit']===false,'another member cannot edit it');
    ok($shaped['can_delete']===false,'nor delete it');
    $asAdmin=community_thread_hydrate([q('SELECT r.id,r.parent_id,r.user_id,r.body,r.created_at,r.updated_at,r.deleted_at,u.name,u.profile_image FROM community_replies r JOIN users u ON u.id=r.user_id WHERE r.id=?',[$otherComment])->fetch()],viewer($admin,'admin'),false)[0];
    ok($asAdmin['can_delete']===true,'an administrator can delete it');
    ok($asAdmin['can_edit']===false,'but the edit stays with the author');

    $guestView=community_post_view(community_post_detail($postId,null),community_thread_comments($postId,null,null,10),null,1);
    ok(!str_contains($guestView,'data-cp-form="comment"'),'a guest is not given the comment form');
    ok(str_contains($guestView,'برای نوشتن نظر وارد حساب خود شوید'),'a guest is told to sign in');
    ok(!str_contains($guestView,'data-cp-edit-toggle'),'a guest gets no edit control');
}

echo "\nthe card escapes what members write\n";
{
    $evil=make_comment($postId,$other,'<script>alert(1)</script>');
    $thread=community_thread_comments($postId,viewer($third),null,30);
    $html=community_post_view(community_post_detail($postId,viewer($third)),$thread,viewer($third),community_thread_comment_count($postId));
    ok(!str_contains($html,'<script>alert(1)</script>'),'a comment containing markup is escaped');
    ok(str_contains($html,'&lt;script&gt;'),'it is escaped, not dropped');
}

echo "\nthe empty and missing states are real screens\n";
{
    $emptyPost=make_post($author,'پست بدون نظر');
    $post=community_post_detail($emptyPost,viewer($author));
    $html=community_post_view($post,community_thread_comments($emptyPost,viewer($author),null,10),viewer($author),0);
    ok(str_contains($html,'هنوز گفت‌وگویی برای این پست ثبت نشده است'),'an empty thread says so, with the full word');
    ok(str_contains($html,'اولین نفر باش و نظرت را بنویس'),'and invites the first comment');
    ok(!str_contains($html,'مشاهدهٔ بقیهٔ کامنت‌ها'),'no more-control appears with nothing to show');

    $missing=community_post_missing_view();
    ok(str_contains($missing,'این پست پیدا نشد'),'a missing post has its own screen');
    ok(str_contains($missing,'href="/community/feed"'),'with a way back to the feed');
}

echo "\nthe report card and the dialogs match the requested design\n";
{
    $report=community_report_control('post',5,5,'community/post/5');
    ok(str_contains($report,'data-cr-open'),'the report control is a button');
    ok(str_contains($report,'data-cr-dialog'),'that opens a dialog');
    ok(str_contains($report,'گزارش محتوا</h2>'),'the dialog is titled "report content"');
    ok(str_contains($report,'<noscript>'),'and a no-script path still reports');
    ok(str_contains($report,'cr-dialog__lead'),'the dialog carries its own lead line');

    $css=(string)file_get_contents(ROOT.'/public/assets/community-post.css');
    ok(str_contains($css,'.cr-dialog{'),'the report dialog is styled as a card');
    ok(preg_match('~\.cp-dialog\[open\],\s*\.cr-dialog\[open\]\s*\{[^}]*animation~',$css)===1,'every dialog animates in');
    ok(str_contains($css,'@keyframes cp-dialog-in'),'the entrance is a real keyframe animation');
    ok(str_contains($css,'prefers-reduced-motion: reduce') && str_contains($css,'animation: none !important;'),'and motion can be turned off');
    ok(preg_match('~\.cp-dialog__question\s*\{[^}]*font-size:\s*clamp\(1\.12rem~',$css)===1,'the delete question is larger than body text');
}

echo "\nthe content controls are the requested ones\n";
{
    $followPost=make_post($author,'پست با دنبال کردن');
    $reader=make_user('خوانندهٔ پست');
    $view=community_post_view(community_post_detail($followPost,viewer($reader)),community_thread_comments($followPost,viewer($reader),null,10),viewer($reader),0);
    ok(str_contains($view,'cp-post__follow'),'the post page offers the follow control for another account');
    ok(str_contains($view,'data-follow-form'),'and it is the real follow form');
    $ownView=community_post_view(community_post_detail($followPost,viewer($author)),community_thread_comments($followPost,viewer($author),null,10),viewer($author),0);
    ok(!str_contains($ownView,'cp-post__follow'),'the author is not offered to follow themselves');

    $comment=make_comment($followPost,$author,'نظر برای حذف از پاپ‌آپ');
    $html=community_post_view(community_post_detail($followPost,viewer($author)),community_thread_comments($followPost,viewer($author),null,10),viewer($author),community_thread_comment_count($followPost));
    ok(str_contains($html,'data-cp-delete-comment="'.$comment.'"'),'a comment delete opens the dialog instead of a page');
    ok(str_contains($html,'data-cp-comment-dialog'),'the page carries one shared confirmation dialog for comments');
    ok(str_contains($html,'>حذف محتوا</h2>'),'the dialog is titled "delete content"');
    ok(str_contains($html,'از حذف این محتوا مطمئن هستید؟'),'and asks the exact confirmation question');
    ok(str_contains($html,'cp-btn--danger cp-btn--block'),'the red action fills the dialog');
    ok(str_contains($html,'data-cp-delete-cancel'),'and a cancel control closes it');
    ok(str_contains($html,'<noscript>'),'a no-script path still posts the comment delete');

    $css=(string)file_get_contents(ROOT.'/public/assets/community-post.css');
    ok(preg_match('~\.cp-compose__foot\s*\{[^}]*flex-direction:\s*row-reverse~',$css)===1,'the character counter sits on the left');
    ok(str_contains($css,'.cp-compose__avatar { display: none; }'),'the avatar above the comment field is gone on a phone');
    ok(str_contains($css,'.cp-compose textarea { inline-size: 100%; text-align: center; }'),'the field is full width and its text centred on a phone');
    ok(preg_match('~\.cp-dialog__body\s*\{[^}]*text-align:\s*center~',$css)===1,'the dialog is centred with equal padding');
    ok(preg_match('~\.cp-dialog__body\s*\{[^}]*padding:\s*clamp\(1\.6rem, 4\.2vw, 2\.4rem\)~',$css)===1,'and its text has room on every side');
    ok(preg_match('~\.cp-dialog__actions\s*\{[^}]*display:\s*flex~',$css)===1,'the two answers share one line');
    ok(preg_match('~\.cp-dialog__actions > \.cp-btn\s*\{[^}]*flex:\s*1 1 0~',$css)===1,'and each takes half of the dialog width');
    ok(preg_match('~\.cp-action--danger\s*\{[^}]*background:\s*#b91c1c~',$css)===1,'deleting is a red button on the post and on a comment');
    ok(preg_match('~\.cr-report__field select\{[^}]*appearance:none~',$css)===1,'the report dropdown is not the browser default');
    ok(preg_match('~\.cr-report__field select\{[^}]*background-image:url~',$css)===1,'it carries its own chevron');
    ok(preg_match('~\.cr-report__toggle\{[^}]*border:1px solid var\(--cp-border-strong\)~',$css)===1,'reporting is a real button');
    ok(str_contains($report,'<svg'),'and the report button carries its flag icon');
}

echo "\nthe stylesheet keeps the bubble hierarchy and the mobile column\n";
{
    $css=(string)file_get_contents(ROOT.'/public/assets/community-post.css');
    ok(str_contains($css,'.cp-post__bubble::before'),'the post bubble has its tail');
    ok(str_contains($css,'.cp-comment__bubble::before'),'a comment bubble has its tail');
    ok(str_contains($css,'.cp-reply__bubble::before'),'a reply bubble has its tail');
    ok(preg_match('~\.cp-reply__body\s*\{[^}]*font-size:\s*0\.96rem~',$css)===1,'a reply is visually smaller than a comment');
    ok(str_contains($css,'.cp-comment:nth-child(even) { flex-direction: row-reverse; }'),'comments alternate on desktop');
    ok(str_contains($css,'@media (max-width: 760px)'),'the layout collapses for small screens');
    ok(str_contains($css,'prefers-reduced-motion: reduce'),'motion can be turned off');
    ok(str_contains($css,'overflow-x: clip'),'the page cannot scroll sideways');
}

echo "\nthe script has a working path for every action it enhances\n";
{
    $js=(string)file_get_contents(ROOT.'/public/assets/community-post.js');
    foreach (['data-cp-form=comment','data-cp-form=edit','data-cp-form=delete','data-cp-more-comments','data-cp-close-comments','data-cp-more-replies','data-cp-close-replies','data-cp-form=like'] as $hook) {
        ok(str_contains($js,$hook),'the script handles '.$hook);
    }
    ok(str_contains($js,'X-Requested-With'),'every write names itself as the page\'s request');
}

echo "\n".($fail===0 ? 'ALL PASS' : 'FAILURES: '.$fail)." ($pass passed)\n";
exit($fail===0 ? 0 : 1);
