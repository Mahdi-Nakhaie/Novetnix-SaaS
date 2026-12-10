<?php
declare(strict_types=1);

/* Acceptance checks for the community feed (task 02).
 *
 * The checks run against the real query layer and the real card renderer on a
 * throwaway database, so they cover what a reader receives: the order each tab
 * produces, the cursor that carries a page boundary, the score the popular tab
 * computes, the states, and the markup of a card — including what it must
 * escape and what it must never show.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('COMMUNITY_FEED_DB') ?: '/tmp/nv-cf/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/community_shared.php';
require_once ROOT.'/src/community_feed.php';
require_once ROOT.'/src/community_feed_views.php';
require_once ROOT.'/src/community_follow.php';
require_once ROOT.'/src/community_profile.php';
require_once ROOT.'/src/community_profile_views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

$phoneSeq=0;
function make_user(string $name): int {
    global $phoneSeq;
    $phoneSeq++;
    q('INSERT INTO users(name,phone) VALUES (?,?)',[$name,'09995'.str_pad((string)$phoneSeq,6,'0',STR_PAD_LEFT)]);
    return (int)db()->lastInsertId();
}
function make_post(int $author,string $title,string $body,string $createdAt,string $kind='discussion',string $category='general',string $status='published'): int {
    q('INSERT INTO community_posts(user_id,title,body,created_at,kind,category,status) VALUES (?,?,?,?,?,?,?)',[$author,$title,$body,$createdAt,$kind,$category,$status]);
    return (int)db()->lastInsertId();
}
function hours_ago(int $hours): string { return gmdate('Y-m-d H:i:s', time()-$hours*3600); }
function ids(array $posts): array { return array_map(static fn(array $p): int => (int)$p['id'], $posts); }
function page_of(string $tab,int $viewer,?string $category,?string $cursor,int $asOf,int $limit=2): array {
    return community_feed_page($tab,$viewer,$category,community_feed_cursor_decode($cursor),$asOf,$limit);
}

$authorA=make_user('سارا');
$authorB=make_user('امیر');
$viewer=make_user('نگار');

echo "the latest feed is ordered by publication, not by edit\n";
{
    $older=make_post($authorA,'پست قدیمی‌تر','متن قدیمی‌تر',hours_ago(30));
    $middle=make_post($authorB,'پست میانی','متن میانی',hours_ago(20));
    $newer=make_post($authorA,'پست تازه‌تر','متن تازه‌تر',hours_ago(2));
    $hidden=make_post($authorB,'پست مخفی','این پست نباید دیده شود',hours_ago(1),'discussion','general','hidden');
    $pending=make_post($authorA,'پست در انتظار','این پست نباید دیده شود',hours_ago(1),'discussion','general','pending');

    $first=page_of('latest',0,null,null,time(),2);
    ok(ids($first['posts'])===[$newer,$middle],'the two newest published posts come first');
    ok($first['next']!==null,'a full page carries a cursor');
    $second=page_of('latest',0,null,$first['next'],time(),2);
    ok(ids($second['posts'])===[$older],'the cursor continues exactly where the first page stopped');
    ok($second['next']===null,'the last page has no cursor');
    $all=array_merge(ids($first['posts']),ids($second['posts']));
    ok(count($all)===count(array_unique($all)),'no post appears twice across pages');
    ok(!in_array($hidden,$all,true),'a hidden post is never listed');
    ok(!in_array($pending,$all,true),'a post waiting for review is never listed');

    // Editing a post must not move it: nothing in the feed reads updated_at.
    q('UPDATE community_posts SET body=? WHERE id=?',['متن ویرایش‌شده و طولانی‌تر',$older]);
    $afterEdit=page_of('latest',0,null,null,time(),2);
    ok(ids($afterEdit['posts'])===[$newer,$middle],'editing an old post does not lift it');
    ok(preg_match('~ORDER\s+BY[^;]*updated_at~i',(string)file_get_contents(ROOT.'/src/community_feed.php'))!==1,'the feed never orders by updated_at');
}

echo "\na new post above the cursor does not shift the next page\n";
{
    $first=page_of('latest',0,null,null,time(),2);
    $before=ids($first['posts']);
    make_post($authorB,'پست تازه در میانه','این پست بعد از صفحهٔ اول منتشر شد',hours_ago(0));
    $second=page_of('latest',0,null,$first['next'],time(),2);
    ok(!array_intersect($before,ids($second['posts'])),'the second page repeats nothing from the first');
    ok(!in_array((int)q('SELECT MAX(id) FROM community_posts')->fetchColumn(),ids($second['posts']),true),'a post published after the first page waits for the next refresh');
}

echo "\nthe popular score is the documented formula\n";
{
    $rules=COMMUNITY_RANKING;
    $now=time();
    $created=$now-3600;
    $stat=['likes'=>10,'comments'=>4,'views'=>100,'author_likes'=>0,'author_comments'=>0];
    $engagement=$rules['like_weight']*10+$rules['comment_weight']*4+$rules['view_weight']*100;
    $engagement*=1+$rules['engagement_ratio_weight']*min(1.0,$engagement/100);
    $expected=$engagement/pow(1+$rules['time_offset_hours'],$rules['decay_factor']);
    ok(abs(community_rank_score($stat,$created,$now)-$expected)<1e-9,'the score equals engagement / (age + offset)^decay');
    ok(community_rank_score(['likes'=>0,'comments'=>0,'views'=>0,'author_likes'=>0,'author_comments'=>0],$created,$now)===0.0,'a post with no engagement scores zero');
    $selfOnly=['likes'=>1,'comments'=>1,'views'=>0,'author_likes'=>1,'author_comments'=>1];
    ok(community_rank_score($selfOnly,$created,$now)===0.0,'the author reacting to their own post adds no score');
    $older=community_rank_score($stat,$now-86400,$now);
    ok($older<community_rank_score($stat,$created,$now),'the same engagement ranks lower a day later');
    ok($rules['comment_weight']>$rules['like_weight'] && $rules['like_weight']>$rules['view_weight'],'a reply outweighs a like and a like outweighs a view');
}

echo "\nthe popular tab ranks by that score and pages without duplicates\n";
{
    $fresh=make_post($authorA,'تازه با تعامل کم','متن',hours_ago(1));
    $oldStrong=make_post($authorB,'قدیمی با تعامل زیاد','متن',hours_ago(40));
    $mid=make_post($authorA,'میانی','متن',hours_ago(8));
    foreach ([[$fresh,1],[$oldStrong,30],[$mid,5]] as [$postId,$likes]) {
        for ($i=0;$i<$likes;$i++) {
            $fan=make_user('طرفدار'.$i);
            q("INSERT INTO post_reactions(post_id,user_id,kind) VALUES (?,?,'like')",[$postId,$fan]);
        }
    }
    $asOf=time();
    $first=page_of('popular',0,null,null,$asOf,2);
    ok(count($first['posts'])===2,'the first popular page is full');
    ok($first['posts'][0]['rank']>=$first['posts'][1]['rank'],'scores descend inside the page');
    $second=page_of('popular',0,null,$first['next'],$asOf,2);
    $seen=array_merge(ids($first['posts']),ids($second['posts']));
    ok(count($seen)===count(array_unique($seen)),'popular pagination never repeats a post');
    ok(in_array($fresh,$seen,true),'a fresh post with a little engagement is visible');
    $ranks=array_merge(array_column($first['posts'],'rank'),array_column($second['posts'],'rank'));
    $descending=true;
    for ($i=1;$i<count($ranks);$i++) if ($ranks[$i]>$ranks[$i-1]+1e-9) $descending=false;
    ok($descending,'the score descends across the page boundary');
}

echo "\nviews are unique per member, and only real opens count\n";
{
    $post=make_post($authorA,'پست بازدیددار','متن',hours_ago(3));
    community_post_view_record($post,$viewer);
    community_post_view_record($post,$viewer);
    community_post_view_record($post,$viewer);
    $count=(int)q('SELECT COUNT(*) FROM community_post_views WHERE post_id=?',[$post])->fetchColumn();
    ok($count===1,'three opens by one member are one unique view');
    community_post_view_record($post,$authorB);
    $count=(int)q('SELECT COUNT(*) FROM community_post_views WHERE post_id=?',[$post])->fetchColumn();
    ok($count===2,'a second member adds a second view');

    $hidden=make_post($authorA,'مخفی','متن',hours_ago(3),'discussion','general','hidden');
    community_post_view_record($hidden,$viewer);
    ok((int)q('SELECT COUNT(*) FROM community_post_views WHERE post_id=?',[$hidden])->fetchColumn()===0,'a hidden post records no view');

    $row=q('SELECT p.id,p.user_id,p.title,p.body,p.created_at,p.kind,p.category,u.name,u.phone,u.profile_image FROM community_posts p JOIN users u ON u.id=p.user_id WHERE p.id=?',[$post])->fetch();
    $withViews=community_feed_hydrate([$row],0)[0];
    ok($withViews['views']===2,'the card is given the stored unique count');
    ok(str_contains(community_feed_card($withViews,null,'community/feed'),'cf-action--views'),'a real view count is shown');
    $noViews=make_post($authorA,'بدون بازدید','متن',hours_ago(1));
    $noViewsRow=q('SELECT p.id,p.user_id,p.title,p.body,p.created_at,p.kind,p.category,u.name,u.phone,u.profile_image FROM community_posts p JOIN users u ON u.id=p.user_id WHERE p.id=?',[$noViews])->fetch();
    ok(!str_contains(community_feed_card(community_feed_hydrate([$noViewsRow],0)[0],null,'community/feed'),'cf-action--views'),'a post with no views shows no view control');
}

echo "\nthe following feed only shows followed authors\n";
{
    $followed=make_post($authorA,'از نویسندهٔ دنبال‌شده','متن',hours_ago(4));
    $unfollowed=make_post($authorB,'از نویسندهٔ دنبال‌نشده','متن',hours_ago(3));
    q('INSERT INTO user_follows(follower_id,followed_id) VALUES (?,?)',[$viewer,$authorA]);
    $page=page_of('following',$viewer,null,null,time(),10);
    ok(in_array($followed,ids($page['posts']),true),'a followed author\'s post is listed');
    ok(!in_array($unfollowed,ids($page['posts']),true),'an unfollowed author\'s post is not');

    $stranger=make_user('بی‌دنباله');
    $empty=page_of('following',$stranger,null,null,time(),10);
    ok($empty['state']==='following-empty','a member who follows nobody gets the following empty state');

    $guest=page_of('following',0,null,null,time(),10);
    ok($guest['state']==='login','a guest is asked to sign in instead of seeing a fabricated feed');
    ok($guest['posts']===[],'a guest receives no posts from the following tab');
}

echo "\nthe questions feed reads the stored kind, never the text\n";
{
    $question=make_post($authorA,'چرا مدل روی دادهٔ جدید ضعیف می‌شود؟','متن پرسش',hours_ago(5),'question','ai');
    $discussion=make_post($authorB,'تجربهٔ من از پروژهٔ تحلیل داده','متن تجربه',hours_ago(4),'discussion','data');
    // A discussion that happens to end with a question mark is still not a question.
    $looksLikeQuestion=make_post($authorA,'آیا این تنظیم درست است؟','متن',hours_ago(3),'discussion','general');

    $page=page_of('questions',0,null,null,time(),10);
    $list=ids($page['posts']);
    ok(in_array($question,$list,true),'a stored question is listed');
    ok(!in_array($discussion,$list,true),'a discussion is not listed in the questions feed');
    ok(!in_array($looksLikeQuestion,$list,true),'a question mark in the title does not make a post a question');

    $filtered=page_of('latest',0,'data',null,time(),10);
    ok(ids($filtered['posts'])===[$discussion],'the category filter narrows to one stored topic');

    $request=community_feed_request(['tab'=>'questions','category'=>'not-a-category'],null);
    ok($request['tab']==='questions','a known tab survives validation');
    ok($request['category']===null,'an unknown category is dropped, not passed to a query');
    $bad=community_feed_request(['tab'=>'../../etc/passwd'],null);
    ok($bad['tab']==='latest','an unknown tab falls back to the default');
    $badCursor=community_feed_request(['tab'=>'latest','cursor'=>'not-a-cursor'],null);
    ok($badCursor['cursor']===null,'a cursor that was not written by the feed is ignored');
}

echo "\nthe card carries the author, the date and the real counters\n";
{
    $post=make_post($authorA,'عنوان کارت','متن کارت برای آزمون نمایش',hours_ago(2),'question','programming');
    $fan=make_user('پسندنده');
    q("INSERT INTO post_reactions(post_id,user_id,kind) VALUES (?,?,'like')",[$post,$fan]);
    q('INSERT INTO community_replies(post_id,user_id,body) VALUES (?,?,?)',[$post,$fan,'پاسخ واقعی']);

    $viewerRow=['id'=>$viewer,'role'=>'student'];
    $row=q('SELECT p.id,p.user_id,p.title,p.body,p.created_at,p.kind,p.category,u.name,u.phone,u.profile_image FROM community_posts p JOIN users u ON u.id=p.user_id WHERE p.id=?',[$post])->fetch();
    $data=community_feed_hydrate([$row],0)[0];
    $html=community_feed_card($data,null,'community/feed');
    ok(str_contains($html,'href="/member/'.$authorA.'"'),'the avatar and the name link to the real profile');
    ok(str_contains($html,'aria-label="پروفایل مهارتی سارا"'),'the avatar link is labelled');
    ok(str_contains($html,'class="cf-post__avatar"'),'the card has a circular avatar');
    ok(str_contains($html,'class="cf-post__bubble"'),'the content sits in a bubble');
    ok(str_contains($html,'<h2 class="cf-post__title">'),'the title is a heading');
    ok(str_contains($html,'مشاهدهٔ کامل پست'),'the card offers the full post');
    ok(str_contains($html,'href="/community/post/'.$post.'"'),'the comment and full-post links point at the real post page');
    ok(str_contains($html,'پرسش'),'the stored kind is shown');
    ok(str_contains($html,'برنامه‌نویسی'),'the stored topic is shown');
    ok(str_contains($html,'پاسخ گرفته'),'a question with a reply is marked answered');
    ok(str_contains($html,'<span>۱</span>'),'the like count is printed in Persian digits');
    ok(str_contains($html,'cf-action--comment'),'the card has a comment action');
    ok(str_contains($html,'datetime="'),'the publication date is machine readable');

    $likedHtml=community_feed_card(community_feed_hydrate([$row],(int)$viewer)[0],$viewerRow,'community/feed');
    ok(str_contains($likedHtml,'aria-pressed="false"'),'the like button states its current position');
    ok(str_contains($likedHtml,'value="community/feed"'),'a like returns to the feed it was pressed on');
    // The viewer already follows $authorA from the following-tab block, so the
    // follow control is checked on a third author and on the viewer's own post.
    $strangerAuthor=make_user('نویسندهٔ تازه');
    $strangerPost=make_post($strangerAuthor,'پست نویسندهٔ تازه','متن',hours_ago(1));
    $strangerRow=q('SELECT p.id,p.user_id,p.title,p.body,p.created_at,p.kind,p.category,u.name,u.phone,u.profile_image FROM community_posts p JOIN users u ON u.id=p.user_id WHERE p.id=?',[$strangerPost])->fetch();
    $strangerHtml=community_feed_card(community_feed_hydrate([$strangerRow],(int)$viewer)[0],$viewerRow,'community/feed');
    ok(str_contains($strangerHtml,'data-follow-form'),'a member can follow an author they do not follow yet');
    $ownPost=make_post($viewer,'پست خودم','متن',hours_ago(1));
    $ownRow=q('SELECT p.id,p.user_id,p.title,p.body,p.created_at,p.kind,p.category,u.name,u.phone,u.profile_image FROM community_posts p JOIN users u ON u.id=p.user_id WHERE p.id=?',[$ownPost])->fetch();
    ok(!str_contains(community_feed_card(community_feed_hydrate([$ownRow],(int)$viewer)[0],$viewerRow,'community/feed'),'data-follow-form'),'a member is never offered to follow themselves');
    ok(str_contains($likedHtml,'follow-btn is-following'),'an already followed author shows the settled state');
}

echo "\nthe card escapes what members write\n";
{
    $evil=make_post($authorB,'<script>alert(1)</script>','"><img src=x onerror=alert(2)>',hours_ago(1));
    $row=q('SELECT p.id,p.user_id,p.title,p.body,p.created_at,p.kind,p.category,u.name,u.phone,u.profile_image FROM community_posts p JOIN users u ON u.id=p.user_id WHERE p.id=?',[$evil])->fetch();
    $html=community_feed_card(community_feed_hydrate([$row],0)[0],null,'community/feed');
    ok(!str_contains($html,'<script>alert(1)</script>'),'a title containing markup is escaped');
    ok(!str_contains($html,'<img src=x onerror'),'a body containing markup is escaped');
    ok(str_contains($html,'&lt;script&gt;'),'the title is escaped, not dropped');
}

echo "\nevery state is a message, never a blank page\n";
{
    $request=['tab'=>'latest','category'=>null];
    $emptyPage=['posts'=>[],'next'=>null,'as_of'=>time(),'state'=>'empty'];
    $html=community_feed_view($request,$emptyPage,null,community_feed_category_counts());
    ok(str_contains($html,'هنوز گفت‌وگویی ثبت نشده است'),'the empty feed invites the first post');
    ok(str_contains($html,'cf-state'),'the empty state is a styled card');

    $filterPage=['posts'=>[],'next'=>null,'as_of'=>time(),'state'=>'filter-empty'];
    $filterHtml=community_feed_view(['tab'=>'latest','category'=>'ai'],$filterPage,null,community_feed_category_counts());
    ok(str_contains($filterHtml,'هنوز پستی در دستهٔ'),'a filtered empty result names the filter');
    ok(str_contains($filterHtml,'برداشتن فیلتر'),'and offers to clear it');

    $endPage=['posts'=>[],'next'=>null,'as_of'=>time(),'state'=>'end'];
    $endHtml=community_feed_view($request,$endPage,null,community_feed_category_counts());
    ok(str_contains($endHtml,'به انتهای فید رسیدید'),'the end of the feed says so');

    $questionPage=['posts'=>[],'next'=>null,'as_of'=>time(),'state'=>'empty'];
    $questionHtml=community_feed_view(['tab'=>'questions','category'=>null],$questionPage,null,community_feed_category_counts());
    ok(str_contains($questionHtml,'هنوز پرسشی ثبت نشده است'),'an empty questions feed says it has no questions, not no community');

    $loginPage=['posts'=>[],'next'=>null,'as_of'=>time(),'state'=>'login'];
    $loginHtml=community_feed_view(['tab'=>'following','category'=>null],$loginPage,null,community_feed_category_counts());
    ok(str_contains($loginHtml,'برای دیدن پست‌های دنبال‌شده وارد شوید'),'a guest on the following tab is asked to sign in');
}

echo "\nthe page shell offers four real orderings and a real filter\n";
{
    $page=community_feed_page('latest',0,null,null,time(),10);
    $request=['tab'=>'popular','category'=>'data'];
    $html=community_feed_view($request,$page,null,community_feed_category_counts());
    $signedIn=community_feed_view($request,$page,['id'=>$viewer,'role'=>'student'],community_feed_category_counts());
    ok(substr_count($html,'<a class="cf-tab')===4,'four tabs');
    ok(str_contains($html,'aria-current="page"'),'the active tab is marked');
    ok(str_contains($html,'tab=following'),'the following tab links to its own query');
    ok(str_contains($html,'tab=questions'),'the questions tab links to its own query');
    ok(str_contains($html,'href="/community/feed?tab=popular"'),'changing the topic keeps the tab');
    ok(str_contains($html,'href="/community/feed?tab=popular&amp;category=ai"'),'a topic chip keeps the tab');
    ok(str_contains($html,'cf-chip__count'),'each topic states its real count');
    ok(str_contains($html,'href="/community/rules"'),'the rules link points at the public community rules page');
    ok(str_contains($signedIn,'href="/dashboard/community/new"'),'a signed-in member can reach the real create form');
    ok(str_contains($signedIn,'href="/member/'.$viewer.'"'),'a signed-in member can open their own profile');
    ok(str_contains($html,'href="/login"'),'a guest is offered the login instead of a create form');
}

echo "\nthe header is the title alone, and the tabs are one row of buttons\n";
{
    $page=community_feed_page('latest',0,null,null,time(),10);
    $html=community_feed_view(['tab'=>'latest','category'=>null],$page,null,community_feed_category_counts());
    ok(!str_contains($html,'cf-header__eyebrow'),'the community badge above the title is gone');
    ok(!str_contains($html,'گفت‌وگوهای تازه، پرسش‌های اعضا'),'the tagline under the title is gone');
    ok(str_contains($html,'<h1>فید انجمن</h1>'),'the title itself stays');
    $css=(string)file_get_contents(ROOT.'/public/assets/community-feed.css');
    ok(preg_match('~\.cf-tabs__row\s*\{[^}]*flex-wrap:\s*nowrap~',$css)===1,'the four tabs share one line');
    ok(preg_match('~\.cf-tab\s*\{[^}]*border-radius:\s*9px~',$css)===1,'a tab has a small, button-like radius');
    ok(preg_match('~\.cf-page\s*\{[^}]*background:\s*#ffffff~',$css)===1,'the feed surface has no wash');
    ok(!str_contains($css,'.cf-page::before'),'the glow layer behind the feed is gone');
    ok(!str_contains($css,'.cf-post:nth-child(even)'),'every post sits on the same side');
    ok(preg_match('~\.cf-tabs\s*\{[^}]*margin-block-start:\s*clamp\(1\.6rem~',$css)===1,'the tabs keep their distance from the header');
    ok(preg_match('~\.cf-feed__list\s*\{[^}]*gap:\s*clamp\(1\.15rem~',$css)===1,'posts are spaced apart in the list');
}

echo "\na reaction can only return to the feed's own paths\n";
{
    ok(community_return_path('community/feed')==='community/feed','the feed itself is allowed');
    ok(community_return_path('community/feed?tab=popular')==='community/feed?tab=popular','a tab is allowed');
    ok(community_return_path('community/feed?tab=latest&category=ai')==='community/feed?tab=latest&category=ai','a tab and topic are allowed');
    ok(community_return_path('https://evil.example/steal')==='dashboard/community','an external host falls back to the panel feed');
    ok(community_return_path('community/feed?tab=latest&x=1')==='dashboard/community','an unknown parameter is refused');
    ok(community_return_path('//evil.example')==='dashboard/community','a protocol-relative URL is refused');
}

echo "\nthe card's action row is grouped the way the page needs it\n";
{
    $row=q("INSERT INTO community_posts(user_id,title,body,kind,category,status) VALUES (?,?,?,'discussion','general','published')",[$authorA,'پست چیدمان دکمه‌ها','متن کامل پست چیدمان دکمه‌ها.']);
    $id=(int)db()->lastInsertId();
    $data=community_feed_hydrate([q('SELECT p.id,p.user_id,p.title,p.body,p.created_at,p.kind,p.category,u.name,u.profile_image FROM community_posts p JOIN users u ON u.id=p.user_id WHERE p.id=?',[$id])->fetch()],0)[0];
    $html=community_feed_card($data,null,'community/feed');
    ok(str_contains($html,'cf-post__metrics'),'the counts sit in their own group');
    ok(str_contains($html,'cf-post__tail'),'and the relationship and the full-post link in another');
    ok(str_contains($html,'cf-action--save'),'a save control sits beside the comment control');
    ok(strpos($html,'cf-action--comment') < strpos($html,'cf-action--save'),'the save control follows the comment control');
    $viewerRow=['id'=>$authorA,'role'=>'student','name'=>'خواننده'];
    $signed=community_feed_card(community_feed_hydrate([q('SELECT p.id,p.user_id,p.title,p.body,p.created_at,p.kind,p.category,u.name,u.profile_image FROM community_posts p JOIN users u ON u.id=p.user_id WHERE p.id=?',[$id])->fetch()],$authorA)[0],['id'=>$authorB,'role'=>'student','name'=>'دیگری'],'community/feed');
    ok(str_contains($signed,'name="kind" value="save"'),'the save control posts the real save action');
    ok(str_contains($signed,'cr-report__toggle'),'the report control is a button that opens its dialog');
    ok(str_contains($signed,'data-cr-dialog'),'the report dialog is on the page');
    ok(str_contains($signed,'گزارش محتوا</h2>'),'and it is titled as the report card');
    ok(str_contains($signed,'<noscript><details class="cr-report">'),'the inline block is only the no-script fallback');
}

echo "\nthe feed's surface and controls match the requested design\n";
{
    $css=(string)file_get_contents(ROOT.'/public/assets/community-feed.css');
    ok(!str_contains($css,'linear-gradient(140deg, #1a0f2b'),'the feed header has no gradient background');
    ok(preg_match('~\.cf-header\s*\{[^}]*background:\s*#ffffff~',$css)===1,'it is a plain surface');
    ok(preg_match('~\.cf-header\s*\{[^}]*margin-block-start~',$css)===1,'and sits a little away from the site header');
    ok(preg_match('~\.cf-filters\s*\{[^}]*flex-wrap:\s*wrap~',$css)===1,'the topic chips wrap on a desktop instead of scrolling sideways');
    ok(preg_match('~\.cf-chip\s*\{[^}]*border-radius:\s*9px~',$css)===1,'and use the smaller button radius');
    ok(preg_match('~\.cf-chip\.is-active\s*\{[^}]*background:\s*var\(--brand\)~',$css)===1,'the open topic is a filled button');
    ok(str_contains($css,'.cf-header h1 { text-align: center; }'),'the feed title is centred on a phone');
    ok(preg_match('~\.cf-tab\s*\{[^}]*min-inline-size:\s*8\.5rem~',$css)===1,'the tabs keep their width on a phone');
    ok(preg_match('~\.cf-tab\s*\{[^}]*padding:\s*0\.5rem 1rem~',$css)===1,'with more padding');
    ok(str_contains($css,'.cf-post__avatar {') && str_contains($css,'position: absolute;'),'the phone card puts the avatar inside the bubble');
    ok(str_contains($css,'.cf-post__bubble { padding-inline-start: 3.35rem; }'),'so the content keeps the freed width');
    ok(str_contains($css,'.cf-post__open {'),'the full-post link is part of the same action row');
    ok(preg_match('~\.cf-post__tail\s*\{[^}]*margin-inline-start:\s*auto~',$css)===1,'the tail sits at the end of the row');
    ok(str_contains($css,'.cf-filters::-webkit-scrollbar { display: none; }'),'a phone still scrolls the topic row sideways');
    ok(str_contains((string)file_get_contents(ROOT.'/public/assets/style.css'),'body.is-community-surface{background:#ffffff'),'the community pages are white from header to footer');
    ok(str_contains((string)file_get_contents(ROOT.'/public/assets/style.css'),'body.is-community-surface .footer{margin-top:0}'),'and the footer joins the page without a grey band');
}

echo "\n".($fail===0 ? 'ALL PASS' : 'FAILURES: '.$fail)." ($pass passed)\n";
exit($fail===0 ? 0 : 1);
