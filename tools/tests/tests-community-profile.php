<?php
declare(strict_types=1);

/* Acceptance checks for profiles, the follow relationship and the two lists.
 *
 * The checks run against the real services and the real renderers on a
 * throwaway database: the relationship rules, the counters, the two lists, the
 * profile's activity tabs, the discovery list, the privacy boundary and the
 * markup a visitor receives.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('PROFILE_DB') ?: '/tmp/nv-pf/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/community_shared.php';
require_once ROOT.'/src/community_feed.php';
require_once ROOT.'/src/community_feed_views.php';
require_once ROOT.'/src/community_post.php';
require_once ROOT.'/src/community_post_views.php';
require_once ROOT.'/src/community_follow.php';
require_once ROOT.'/src/community_profile.php';
require_once ROOT.'/src/community_profile_views.php';
require_once ROOT.'/src/profile_views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function throws_follow(callable $fn,int $status,string $label): void {
    try { $fn(); ok(false,$label.' (no error raised)'); }
    catch (FollowError $e) { ok($e->status===$status,$label); }
    catch (Throwable $e) { ok(false,$label.' ('.$e->getMessage().')'); }
}

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

$phoneSeq=0;
function make_user(string $name,string $status='active',string $role='student'): int {
    global $phoneSeq;
    $phoneSeq++;
    q('INSERT INTO users(name,phone,role,status) VALUES (?,?,?,?)',[$name,'09994'.str_pad((string)$phoneSeq,6,'0',STR_PAD_LEFT),$role,$status]);
    return (int)db()->lastInsertId();
}
function make_post(int $author,string $title,string $status='published',string $kind='discussion'): int {
    q("INSERT INTO community_posts(user_id,title,body,kind,category,status) VALUES (?,?,?,?,'general',?)",[$author,$title,'متن پست برای آزمون پروفایل.',$kind,$status]);
    return (int)db()->lastInsertId();
}
function v(int $id): array { return ['id'=>$id,'role'=>'student','name'=>'کاربر']; }

$sara=make_user('سارا');
$amir=make_user('امیر');
$negar=make_user('نگار');
$suspended=make_user('تعلیق‌شده','suspended');
$admin=make_user('مدیر','active','admin');

echo "the follow table is the one the product already had\n";
{
    $columns=array_column(db()->query('PRAGMA table_info(user_follows)')->fetchAll(),'name');
    ok($columns===['follower_id','followed_id','created_at'],'no parallel table and no extra column was added');
    ok((bool)db()->query("SELECT name FROM sqlite_master WHERE type='index' AND name='idx_follows_followed'")->fetchColumn(),'the followed column keeps its index');
}

echo "\nfollowing a member creates one real row\n";
{
    $state=follow_add($sara,$amir);
    ok($state['following']===true,'the relationship reports itself as created');
    ok((int)q('SELECT COUNT(*) FROM user_follows WHERE follower_id=? AND followed_id=?',[$sara,$amir])->fetchColumn()===1,'exactly one row exists');
    ok(follow_is($sara,$amir)===true,'the state reads back');
    ok(follow_counts($amir)['followers']===1,'the follower count is one');
    ok(follow_counts($sara)['following']===1,'the following count is one');

    follow_add($sara,$amir);
    ok((int)q('SELECT COUNT(*) FROM user_follows WHERE follower_id=? AND followed_id=?',[$sara,$amir])->fetchColumn()===1,'a second follow is a no-op, never a duplicate');
    ok(follow_counts($amir)['followers']===1,'the count did not move');
}

echo "\na member cannot follow themselves or a member who is not there\n";
{
    throws_follow(static fn()=>follow_add($sara,$sara),422,'following yourself is refused');
    throws_follow(static fn()=>follow_add($sara,999999),404,'following an unknown id is refused');
    throws_follow(static fn()=>follow_add($sara,$suspended),404,'following a suspended account is refused');
    throws_follow(static fn()=>follow_add($sara,$admin),404,'following the owner account is refused');
    ok((int)q('SELECT COUNT(*) FROM user_follows WHERE followed_id=?',[$suspended])->fetchColumn()===0,'no row was written for the refused targets');
}

echo "\nunfollowing removes only the follower's own row\n";
{
    follow_add($negar,$amir);
    $state=follow_remove($sara,$amir);
    ok($state['following']===false,'the relationship reports itself as removed');
    ok(follow_is($sara,$amir)===false,'the state reads back as not following');
    ok(follow_is($negar,$amir)===true,'another member\'s follow is untouched');
    ok(follow_counts($amir)['followers']===1,'the follower count fell by exactly one');
    $state=follow_remove($sara,$amir);
    ok($state['following']===false,'removing a relationship that is gone is a no-op');
}

echo "\nthe two lists are real, counted and paginated\n";
{
    $fanCount=0;
    $fans=[];
    for ($i=1;$i<=24;$i++) { $fan=make_user('طرفدار '.$i); $fans[]=$fan; follow_add($fan,$negar); $fanCount++; }
    // The rate limit is a per-minute guard; a test that follows two dozen
    // accounts in one go stands where a real user's next minute would.
    $_SESSION['follow_rate']=[];
    follow_add($negar,$sara);
    $counts=follow_counts($negar);
    ok($counts['followers']===$fanCount,'the follower count is the real number of rows');
    ok($counts['following']===2,'the following count is the real number of rows');

    $first=follow_members($negar,'followers',v($sara),1);
    ok(count($first['members'])===FOLLOW_LIST_PAGE_SIZE,'the first page is one page long');
    ok($first['total']===$fanCount,'the total matches the rows');
    ok($first['pages']===2,'two pages for twenty-four followers');
    $second=follow_members($negar,'followers',v($sara),2);
    ok(count($second['members'])===$fanCount-FOLLOW_LIST_PAGE_SIZE,'the second page holds the rest');
    $ids=array_merge(array_column($first['members'],'id'),array_column($second['members'],'id'));
    ok(count($ids)===count(array_unique($ids)),'no member appears on two pages');

    $following=follow_members($negar,'following',v($sara),1);
    ok(count($following['members'])===2,'the following list holds exactly who this member follows');
    ok(array_column($following['members'],'id')===[$sara,$amir],'newest follow first');
    ok($following['members'][0]['is_self']===true,'the viewer\'s own row is marked as theirs');
    ok(array_key_exists('following',$following['members'][1]),'every row carries the viewer\'s relationship to it');

    $_SESSION['follow_rate']=[];
    $search=follow_members($negar,'followers',v($sara),1,'طرفدار 3');
    ok($search['total']===1,'search narrows the list to the real match');
    $none=follow_members($negar,'followers',v($sara),1,'نامی که نیست');
    ok($none['total']===0 && $none['members']===[],'a search with no match is an empty list, not a stale one');
}

echo "\nsuspended members stay out of the lists and the directory\n";
{
    // The row is written directly: a suspended account cannot create a new
    // follow through the service, and this case is about the lists hiding an
    // existing relationship, not about the write gate.
    q('INSERT OR IGNORE INTO user_follows(follower_id,followed_id) VALUES (?,?)',[$suspended,$negar]);
    $list=follow_members($negar,'followers',v($sara),1,'');
    ok(!in_array($suspended,array_column($list['members'],'id'),true),'a suspended follower is not listed');
    ok($list['total']===$fanCount,'and the total does not count them');

    $directory=learner_directory('',1);
    ok(!in_array($suspended,array_column($directory['learners'],'id'),true),'the directory leaves suspended accounts out');
    ok(!in_array($admin,array_column($directory['learners'],'id'),true),'the directory leaves the owner account out');
}

echo "\ndiscovery offers real members from real activity\n";
{
    q("INSERT INTO xp_transactions(user_id,source,source_key,amount,label) VALUES (?,?,?,?,?)",[$amir,'project','pf-1',900,'project_completion']);
    // A reader who follows nobody yet: the list has to be about them, not
    // about the members another test already followed.
    $scout=make_user('کاوشگر');
    $suggestions=follow_suggestions(v($scout),6);
    $ids=array_column($suggestions,'id');
    ok(!in_array($scout,$ids,true),'the viewer is never suggested to themselves');
    ok(!in_array($suspended,$ids,true),'a suspended account is not suggested');
    ok(!in_array($admin,$ids,true),'the owner account is not suggested');
    follow_add($scout,$negar);
    $afterFollow=array_column(follow_suggestions(v($scout),6),'id');
    ok(!in_array($negar,$afterFollow,true),'a member already followed is not suggested');
    ok($suggestions[0]['id']===$amir,'the member with the most earned XP leads the list');
    ok($suggestions[0]['xp']===900,'the XP shown is the stored XP');
    ok($suggestions[0]['following']===false,'a suggestion is not yet followed');
}

echo "\nthe profile page states the real identity and counters\n";
{
    $post=make_post($amir,'پست آزمون پروفایل');
    $hidden=make_post($amir,'پست مخفی پروفایل','hidden');
    $profile=member_public_profile($amir);
    ok($profile!==null,'a real member has a public profile');
    ok($profile['name']==='امیر','the name is the stored one');
    ok(profile_community_counts($amir)['posts']===1,'only the published post is counted');

    $html=community_profile_page_html($profile,false,true);
    ok(str_contains($html,'<h1>امیر</h1>'),'the profile heading is the member name');
    ok(str_contains($html,'data-follow-count-for="'.$amir.'"'),'the follower count is marked for the follow control');
    ok(str_contains($html,'href="/member/'.$amir.'/followers"'),'the follower count links to the real list');
    ok(str_contains($html,'href="/member/'.$amir.'/following"'),'the following count links to the real list');
    ok(!str_contains($html,'09994'),'no phone number is printed');
    ok(!str_contains($html,'@'),'no email is printed');
}

echo "\nthe owner gets management, not a follow button\n";
{
    $own=community_profile_page_html(member_public_profile($amir),true,true);
    ok(!str_contains($own,'data-follow-form'),'the owner is not offered to follow themselves');
    ok(str_contains($own,'ویرایش پروفایل'),'the owner gets the manage link instead');
}

echo "\na guest is sent to sign in before following\n";
{
    $guest=community_profile_page_html(member_public_profile($amir),false,false);
    ok(str_contains($guest,'follow-btn--guest'),'the guest sees the follow invitation');
    ok(str_contains($guest,'href="/login?next='),'and it leads to the sign-in page with a return path');
    ok(!str_contains($guest,'data-follow-form'),'no signed-in follow form is rendered for a guest');
}

echo "\nthe profile activity tabs read real rows\n";
{
    $author=make_user('نویسندهٔ فعال');
    $p1=make_post($author,'اولین پست نویسنده');
    $p2=make_post($author,'دومین پست نویسنده');
    make_post($author,'پست مخفی نویسنده','hidden');
    q('INSERT INTO community_replies(post_id,user_id,body) VALUES (?,?,?)',[$p1,$author,'پاسخ نویسنده به پست خودش']);
    q('INSERT INTO community_replies(post_id,user_id,body) VALUES (?,?,?)',[$p1,$negar,'پاسخ نگار']);
    q("INSERT INTO community_replies(post_id,user_id,body,deleted_at) VALUES (?,?,?,?)",[$p1,$author,'پاسخ حذف‌شده','2026-01-01 00:00:00']);

    $posts=profile_posts($author,1);
    ok($posts['total']===2,'only published posts are counted');
    ok(array_column($posts['posts'],'id')===[$p2,$p1],'posts are newest first');
    $replies=profile_replies($author,1);
    ok($replies['total']===1,'a deleted reply is not counted');
    ok($replies['replies'][0]['post_id']===$p1,'a reply carries the post it belongs to');
    ok($replies['replies'][0]['post_title']==='اولین پست نویسنده','and that post\'s real title');

    $tabs=profile_activity_tabs($author,'posts',1,false);
    ok(str_contains($tabs,'class="pf-tab is-active"'),'the open tab is marked');
    ok(str_contains($tabs,'pf-post__title'),'the posts tab renders the real posts');
    ok(!str_contains($tabs,'پست مخفی نویسنده'),'the hidden post never reaches the tab');

    $replyTab=profile_activity_tabs($author,'replies',1,false);
    ok(str_contains($replyTab,'pf-reply__context'),'a reply is shown with its conversation');
    ok(str_contains($replyTab,'دیدن در گفت‌وگو'),'and links back into that conversation');

    $emptyTab=profile_activity_tabs($make=make_user('بی‌فعالیت'),'posts',1,false);
    ok(str_contains($emptyTab,'هنوز پستی منتشر نکرده است'),'a member with no posts gets an empty state');
}

echo "\nthe followers page is a real screen\n";
{
    $profile=member_public_profile($negar);
    $list=follow_members($negar,'followers',v($sara),1);
    $html=profile_follow_list_view($profile,$list,v($sara),'');
    ok(str_contains($html,'<h1>دنبال‌کنندگان نگار</h1>'),'the heading names the list and the member');
    ok(str_contains($html,'pf-member__name'),'the rows are real members');
    ok(str_contains($html,'pf-member__avatar'),'a row links to the real profile through its avatar');
    ok(str_contains($html,'data-follow-form') || str_contains($html,'pf-member__self'),'each row offers a follow control or says it is the viewer');
    ok(str_contains($html,'pf-search'),'the list can be searched');
    ok(str_contains($html,'pf-pager'),'a long list is paginated');

    $emptyList=follow_members($make=make_user('بی‌دنباله'),'followers',v($sara),1);
    $emptyHtml=profile_follow_list_view(member_public_profile($make),$emptyList,v($sara),'');
    ok(str_contains($emptyHtml,'هنوز دنبال‌کننده‌ای ندارد'),'a member with no followers gets a real empty state');
}

echo "\nthe following feed follows the real relationship\n";
{
    $reader=make_user('خواننده');
    $writer=make_user('نویسندهٔ دنبال‌شده');
    $other=make_user('نویسندهٔ دیگر');
    $kept=make_post($writer,'پست نویسندهٔ دنبال‌شده');
    $notKept=make_post($other,'پست نویسندهٔ دیگر');
    $hiddenPost=make_post($writer,'پست مخفی نویسندهٔ دنبال‌شده','hidden');

    $before=community_feed_page('following',$reader,null,null,time(),10);
    ok($before['state']==='following-empty','before any follow the feed is empty');
    ok($before['posts']===[],'and it shows no fabricated post');

    $_SESSION['follow_rate']=[];
    follow_add($reader,$writer);
    $after=community_feed_page('following',$reader,null,null,time(),10);
    $ids=array_column($after['posts'],'id');
    ok(in_array($kept,$ids,true),'a followed author\'s post appears');
    ok(!in_array($notKept,$ids,true),'an unfollowed author\'s post does not');
    ok(!in_array($hiddenPost,$ids,true),'a hidden post never appears');

    follow_remove($reader,$writer);
    $removed=community_feed_page('following',$reader,null,null,time(),10);
    ok(!in_array($kept,array_column($removed['posts'],'id'),true),'after unfollowing the post is gone from the feed');
    ok($removed['state']==='following-empty','and the feed is empty again');
}

echo "\nthe markup escapes what members write and hides what they must not show\n";
{
    $evil=make_user('<script>alert(1)</script>');
    $profile=member_public_profile($evil);
    $html=community_profile_page_html($profile,false,false);
    ok(!str_contains($html,'<script>alert(1)</script>'),'a member name containing markup is escaped');
    ok(str_contains($html,'&lt;script&gt;'),'it is escaped, not dropped');
}

echo "\nthe profile highlights only the strongest completed projects\n";
{
    $achiever=make_user('پروژه‌ساز');
    // Seven real completions with different awards: the card keeps the best
    // four, the tab the best six, and the weakest one is not printed at all.
    $awards=[120,80,300,40,200,160,60];
    $keyForXp=[];
    foreach ($awards as $index=>$xp) {
        $project=PROJECTS[$index];
        // A completion points at a real project and a real assessed run, so the
        // fixture creates them the way the product does instead of inventing ids.
        q('INSERT INTO projects(user_id,catalog_index) VALUES (?,?)',[$achiever,$index]);
        $projectId=(int)db()->lastInsertId();
        q("INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state) VALUES (?,?,1,'main.py','{}','recorded')",[$projectId,'pf-'.$index]);
        $runId=(int)db()->lastInsertId();
        q('INSERT INTO project_completions(user_id,learning_key,project_id,run_id,revision,snapshot_hash,assessment_version,xp,completed_at) VALUES (?,?,?,?,1,?,?,?,?)',
            [$achiever,$project['key'],$projectId,$runId,str_repeat('c',64),'v1',$xp,'2026-01-0'.($index+1).' 10:00:00']);
        $keyForXp[$xp]=$project['key'];
    }

    $top=profile_top_projects(skill_profile_for($achiever)['completions'],PROFILE_PROJECTS_CARD);
    ok(count($top)===PROFILE_PROJECTS_CARD,'the card keeps only the top four projects');
    ok(array_map('intval',array_column($top,'xp'))===[300,200,160,120],'they are the four highest awards, best first');
    ok(!in_array($keyForXp[40],array_column($top,'learning_key'),true),'a low-scoring completion stays out of the card');

    $profile=member_public_profile($achiever);
    ob_start(); profile_projects_section($profile); $card=(string)ob_get_clean();
    ok(str_contains($card,'profile-projects'),'the profile has its own completed-projects card');
    ok(str_contains($card,'پروژه‌های تکمیل‌شده'),'the card is titled with what it shows');
    ok(substr_count($card,'class="pf-project"')===PROFILE_PROJECTS_CARD,'the card renders exactly the top projects');
    ok(str_contains($card,'همهٔ پروژه‌های تکمیل‌شده'),'and links to the full list');

    $tab=profile_activity_tabs($achiever,'projects',1,false);
    ok(substr_count($tab,'class="pf-project"')===PROFILE_PROJECTS_TAB,'the tab lists only the top six');
    ok(str_contains($tab,'پروژهٔ برتر از'),'the tab says it is a top list, not the whole history');
    ok(!str_contains($tab,$keyForXp[40]),'the weakest completion is not printed');

    $empty=make_user('بی‌پروژه');
    ob_start(); profile_projects_section(member_public_profile($empty)); $emptyCard=(string)ob_get_clean();
    ok(str_contains($emptyCard,'هنوز پروژهٔ تأییدشده‌ای ثبت نشده است'),'a member without completions gets an empty state');
}

echo "\nthe follow control is styled wherever it is rendered\n";
{
    $views=(string)file_get_contents(ROOT.'/src/views.php');
    ok(str_contains($views,"\$path==='community/feed' || str_starts_with(\$path,'member/')"),'the feed loads the same follow stylesheet as the profile');
    ok(str_contains($views,"str_starts_with(\$path,'community/post/')) echo '<link rel=\"stylesheet\" href=\"/assets/community-profile.css"),'and so does a post page, where the control sits under the author');
    $css=(string)file_get_contents(ROOT.'/public/assets/community-profile.css');
    ok(preg_match('~\.pf-page,\s*\.profile-page,\s*\.cf-page,\s*\.cp-page\s*\{[^}]*--pf-border~',$css)===1,'the control\'s tokens are defined on every surface that shows it');
    $js=(string)file_get_contents(ROOT.'/public/assets/community-profile.js');
    ok(str_contains($js,'.cf-page'),'the in-place follow script also runs on the feed');
    ok(str_contains($js,'.cp-page'),'and on the post page');
}

echo "\nthe stylesheet and the script cover every state\n";
{
    $css=(string)file_get_contents(ROOT.'/public/assets/community-profile.css');
    ok(str_contains($css,'.follow-btn.is-following'),'the followed state has its own look');
    ok(str_contains($css,'.pf-tab.is-active'),'the open tab has its own look');
    ok(str_contains($css,'@media (max-width: 720px)'),'the lists collapse for small screens');
    ok(str_contains($css,'prefers-reduced-motion: reduce'),'motion can be turned off');
    ok(str_contains($css,'overflow-x: clip'),'the page cannot scroll sideways');
    $js=(string)file_get_contents(ROOT.'/public/assets/community-profile.js');
    ok(str_contains($js,'X-Requested-With'),'the follow request names itself');
    ok(str_contains($js,'button.disabled = true'),'the control cannot be pressed twice');
    ok(str_contains($js,'wasFollowing'),'a failed request restores the previous state');
}

echo "\n".($fail===0 ? 'ALL PASS' : 'FAILURES: '.$fail)." ($pass passed)\n";
exit($fail===0 ? 0 : 1);

/** Renders the profile page body for the checks above. */
function community_profile_page_html(array $profile,bool $own,bool $signedIn): string {
    $previous=$_GET;
    $_GET=[];
    ob_start();
    page_skill_profile($profile,$own,$signedIn);
    $html=(string)ob_get_clean();
    $_GET=$previous;
    return $html;
}
