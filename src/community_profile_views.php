<?php
declare(strict_types=1);

/**
 * The community side of a member's profile: the follow control, the activity
 * tabs, the followers and following lists, and the discovery strip.
 *
 * Every permission is already decided by community_follow.php and
 * community_profile.php before a template sees the data, so nothing here has
 * to guess whether the viewer may follow, unfollow or edit.
 */

/** One avatar: the stored picture, or the first letter of the display name. */
function profile_member_avatar(array $member, int $size, string $class): string {
    $url=community_feed_avatar_url((string)($member['profile_image'] ?? ''));
    $name=(string)($member['name'] ?? 'عضو Noventix');
    return $url!==null
        ? '<img class="'.$class.'__img" src="'.h($url).'" alt="" width="'.$size.'" height="'.$size.'" loading="lazy" decoding="async">'
        : '<span class="'.$class.'__initial" aria-hidden="true">'.h(mb_substr($name,0,1)).'</span>';
}

/**
 * The follow control.
 *
 * A signed-in visitor gets one button that states the real relationship and
 * posts the opposite of it; a guest gets a link to sign in and come back to
 * this page. The owner of the profile never sees it — the caller shows the
 * manage links instead.
 */
function follow_button(array $member, ?array $viewer, string $returnTo, string $size=''): string {
    $targetId=(int)$member['id'];
    $sizeClass=$size==='sm' ? ' follow-btn--sm' : '';
    if ($viewer===null) {
        return '<a class="follow-btn follow-btn--guest'.$sizeClass.'" href="'.h(url('login?next='.rawurlencode($returnTo))).'">'
            .'<span aria-hidden="true">＋</span><span>دنبال کردن</span></a>';
    }
    if ((int)$viewer['id']===$targetId) return '';
    $following=!empty($member['following']);
    return '<form class="follow-form" action="'.h(url('community/follow')).'" method="post" data-follow-form>'
        .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
        .'<input type="hidden" name="user_id" value="'.$targetId.'">'
        .'<input type="hidden" name="active" value="'.($following ? '0' : '1').'">'
        .'<input type="hidden" name="return_to" value="'.h($returnTo).'">'
        .'<button type="submit" class="follow-btn'.($following ? ' is-following' : '').$sizeClass.'"'
        .' aria-pressed="'.($following ? 'true' : 'false').'"'
        .' aria-label="'.($following ? 'لغو دنبال کردن '.h($member['name']) : 'دنبال کردن '.h($member['name'])).'"'
        .' data-follow-button>'
        .'<span data-follow-label>'.($following ? 'دنبال می‌کنید' : 'دنبال کردن').'</span>'
        .'</button></form>';
}

/** One post on a profile: a compact row that opens the real post page. */
function profile_post_card(array $post): string {
    $id=(int)$post['id'];
    $kindLabel=COMMUNITY_POST_KINDS[$post['kind']] ?? COMMUNITY_POST_KINDS['discussion'];
    $categoryLabel=COMMUNITY_POST_CATEGORIES[$post['category']] ?? COMMUNITY_POST_CATEGORIES['general'];
    $imageUrl=community_post_image_url((string)($post['image'] ?? ''));
    return '<article class="pf-post">'
        .'<header class="pf-post__meta">'
        .'<time datetime="'.h(str_replace(' ','T',$post['created_at']).'Z').'">'.h(community_feed_relative_time($post['created_at'])).'</time>'
        .(!empty($post['updated_at']) ? '<span class="pf-post__edited">ویرایش‌شده</span>' : '')
        .'<span class="pf-post__kind'.($post['kind']==='question' ? ' is-question' : '').'">'.h($kindLabel).'</span>'
        .'<span class="pf-post__category">'.h($categoryLabel).'</span>'
        .'</header>'
        .'<h3 class="pf-post__title"><a href="'.h(url('community/post/'.$id)).'">'.h($post['title']).'</a></h3>'
        .'<p class="pf-post__body">'.h(community_feed_preview($post['body'])).'</p>'
        .($imageUrl!==null ? '<a class="pf-post__figure" href="'.h(url('community/post/'.$id)).'"><img src="'.h($imageUrl).'" alt="تصویر پست" loading="lazy" decoding="async"></a>' : '')
        .'<footer class="pf-post__foot">'
        .'<span class="pf-post__stat">'.fa($post['likes']).' پسند</span>'
        .'<span class="pf-post__stat">'.fa($post['comments']).' نظر</span>'
        .'<a class="pf-post__open" href="'.h(url('community/post/'.$id)).'">مشاهدهٔ پست ←</a>'
        .'</footer></article>';
}

/**
 * One reply on a profile, always with the conversation it belongs to: the post
 * it was written under, and — for a reply to a comment — the comment it
 * answers. A reply is never shown as a remark without its context.
 */
function profile_reply_card(array $reply): string {
    $postUrl=url('community/post/'.(int)$reply['post_id']);
    $html='<article class="pf-reply">'
        .'<p class="pf-reply__context"><span class="pf-reply__context-label">'.($reply['parent_id']!==null ? 'در پاسخ به' : 'زیر پست').'</span>'
        .'<a class="pf-reply__post" href="'.h($postUrl).'">'.h($reply['post_title']).'</a></p>';
    if ($reply['parent_body']!==null && $reply['parent_body']!=='') {
        $html.='<blockquote class="pf-reply__parent">'.h($reply['parent_name']!==null ? $reply['parent_name'].': ' : '').h($reply['parent_body']).'</blockquote>';
    }
    $html.='<p class="pf-reply__body">'.nl2br(h($reply['body'])).'</p>'
        .'<footer class="pf-reply__foot"><time datetime="'.h(str_replace(' ','T',$reply['created_at']).'Z').'">'.h(community_feed_relative_time($reply['created_at'])).'</time>'
        .($reply['updated_at']!==null ? '<span class="pf-reply__edited">ویرایش‌شده</span>' : '')
        .'<a class="pf-reply__open" href="'.h($postUrl.'#cp-reply-'.(int)$reply['id']).'">دیدن در گفت‌وگو ←</a>'
        .'</footer></article>';
    return $html;
}

/** The pager shared by the activity tabs and the member lists. */
function profile_pager(int $page, int $pages, callable $urlFor): string {
    if ($pages<2) return '';
    $html='<nav class="pf-pager" aria-label="صفحه‌بندی"><div class="pf-pager__links">';
    $html.=$page>1
        ? '<a class="pf-pager__step" href="'.h($urlFor($page-1)).'" rel="prev"><span aria-hidden="true">→</span><span>قبلی</span></a>'
        : '<span class="pf-pager__step is-disabled" aria-disabled="true"><span aria-hidden="true">→</span><span>قبلی</span></span>';
    foreach (pager_numbers($page,$pages) as $number) {
        if ($number===0) { $html.='<span class="pf-pager__gap" aria-hidden="true">…</span>'; continue; }
        $html.=$number===$page
            ? '<span class="pf-pager__num is-current" aria-current="page">'.fa($number).'</span>'
            : '<a class="pf-pager__num" href="'.h($urlFor($number)).'" aria-label="صفحهٔ '.fa($number).'">'.fa($number).'</a>';
    }
    $html.=$page<$pages
        ? '<a class="pf-pager__step" href="'.h($urlFor($page+1)).'" rel="next"><span>بعدی</span><span aria-hidden="true">←</span></a>'
        : '<span class="pf-pager__step is-disabled" aria-disabled="true"><span>بعدی</span><span aria-hidden="true">←</span></span>';
    return $html.'</div></nav>';
}

/**
 * The activity area of a profile: three real tabs over stored rows.
 *
 * Each tab is a server-rendered page of its own, so a link can be shared and
 * the back button works; the counts in the tab labels are the same numbers
 * the lists are paginated by.
 */
function profile_activity_tabs(int $userId, string $tab, int $page, bool $own): string {
    if (!in_array($tab,['posts','replies','projects'],true)) $tab='posts';
    $counts=profile_community_counts($userId);
    $projectsTotal=count(skill_profile_for($userId)['completions'] ?? []);
    $tabs=[
        'posts'=>['label'=>'پست‌ها','count'=>$counts['posts']],
        'replies'=>['label'=>'پاسخ‌ها','count'=>$counts['replies']],
        'projects'=>['label'=>'پروژه‌های تکمیل‌شده','count'=>$projectsTotal],
    ];
    $html='<section class="pf-activity" id="profile-activity" aria-label="فعالیت‌های '.($own?'من':'این عضو').'">'
        .'<nav class="pf-tabs" aria-label="بخش‌های فعالیت">';
    foreach ($tabs as $key=>$meta) {
        $active=$key===$tab;
        $html.='<a class="pf-tab'.($active ? ' is-active' : '').'" href="'.h(profile_activity_url($userId,$key)).'"'.($active ? ' aria-current="page"' : '').'>'
            .'<span>'.h($meta['label']).'</span><span class="pf-tab__count">'.fa($meta['count']).'</span></a>';
    }
    $html.='</nav><div class="pf-panel">';

    if ($tab==='posts') {
        $posts=profile_posts($userId,$page);
        if (!$posts['posts']) {
            $html.='<div class="pf-empty"><span class="pf-empty__mark" aria-hidden="true">◇</span><h3>'
                .($own ? 'هنوز پستی منتشر نکرده‌اید' : 'این عضو هنوز پستی منتشر نکرده است')
                .'</h3><p>'.($own ? 'اولین پرسش یا تجربه‌تان را در فید انجمن منتشر کنید.' : 'وقتی اولین پست منتشر شود، همین‌جا نمایش داده می‌شود.').'</p>'
                .($own ? '<a class="pf-empty__btn" href="'.h(url('dashboard/community/new')).'">نوشتن پست ←</a>' : '<a class="pf-empty__btn" href="'.h(url('community/feed')).'">دیدن فید انجمن ←</a>')
                .'</div>';
        } else {
            $html.='<div class="pf-list">';
            foreach ($posts['posts'] as $post) $html.=profile_post_card($post);
            $html.='</div>';
            $html.=profile_pager($posts['page'],$posts['pages'],static fn(int $p): string=>profile_activity_url($userId,'posts',$p));
        }
    } elseif ($tab==='replies') {
        $replies=profile_replies($userId,$page);
        if (!$replies['replies']) {
            $html.='<div class="pf-empty"><span class="pf-empty__mark" aria-hidden="true">◇</span><h3>'
                .($own ? 'هنوز پاسخی ننوشته‌اید' : 'این عضو هنوز پاسخی ننوشته است')
                .'</h3><p>پاسخ‌ها همیشه همراه گفت‌وگویی که در آن نوشته شده‌اند نمایش داده می‌شوند.</p>'
                .'<a class="pf-empty__btn" href="'.h(url('community/feed')).'">دیدن گفت‌وگوها ←</a></div>';
        } else {
            $html.='<div class="pf-list">';
            foreach ($replies['replies'] as $reply) $html.=profile_reply_card($reply);
            $html.='</div>';
            $html.=profile_pager($replies['page'],$replies['pages'],static fn(int $p): string=>profile_activity_url($userId,'replies',$p));
        }
    } else {
        // Only the strongest completed projects are listed: a profile shows
        // what the member earned, not a full export of every completion.
        $profile=skill_profile_for($userId);
        $all=$profile['completions'] ?? [];
        $completions=profile_top_projects($all,PROFILE_PROJECTS_TAB);
        if (!$completions) {
            $html.='<div class="pf-empty"><span class="pf-empty__mark" aria-hidden="true">◇</span><h3>هنوز پروژهٔ تأییدشده‌ای ثبت نشده است</h3>'
                .'<p>'.($own ? 'با تکمیل و ارزیابی موفق یک پروژه، اولین نتیجه اینجا ثبت می‌شود.' : 'نتیجهٔ ارزیابی پروژه‌ها پس از تأیید همین‌جا نمایش داده می‌شود.').'</p>'
                .($own ? '<a class="pf-empty__btn" href="'.h(url('projects')).'">دیدن پروژه‌ها ←</a>' : '').'</div>';
        } else {
            $html.='<ul class="pf-projects">';
            foreach ($completions as $completion) $html.=profile_project_item($completion);
            $html.='</ul>';
            if (count($all)>count($completions)) {
                $html.='<p class="pf-projects-note">'.fa(count($completions)).' پروژهٔ برتر از '.fa(count($all)).' پروژهٔ تکمیل‌شده نمایش داده شده است.</p>';
            }
        }
    }
    return $html.'</div></section>';
}

/** One completed project, the same row in the profile card and the tab. */
function profile_project_item(array $completion): string {
    $project=skill_completion_title((string)$completion['learning_key']);
    $title=$project['index']!==null
        ? '<a href="'.h(url('project/'.$project['index'])).'">'.h($project['title']).'</a>'
        : h($project['title']);
    return '<li class="pf-project"><div>'
        .($project['topic']!=='' ? '<span class="pf-project__topic">'.h($project['topic']).'</span>' : '')
        .'<h3>'.$title.'</h3></div>'
        .'<span class="pf-project__meta">'.fa((int)$completion['xp']).' XP · '.h(jdate((string)$completion['completed_at'])).'</span></li>';
}

/** One row of a followers or following list. */
function profile_member_row(array $member, ?array $viewer, string $returnTo): string {
    $id=(int)$member['id'];
    $profile=url('member/'.$id);
    $level=$member['level'];
    $bio=$member['bio']!=='' ? $member['bio'] : ($member['completed']>0 ? fa($member['completed']).' پروژهٔ تکمیل‌شده' : 'عضو جامعهٔ Noventix');
    return '<li class="pf-member">'
        .'<a class="pf-member__avatar" href="'.h($profile).'" aria-label="پروفایل مهارتی '.h($member['name']).'">'
        .profile_member_avatar($member,52,'pf-member__avatar')
        .'</a>'
        .'<div class="pf-member__body">'
        .'<a class="pf-member__name" href="'.h($profile).'">'.h($member['name']).'</a>'
        .'<span class="pf-member__meta">'.(function_exists('profile_medal_chip') ? profile_medal_chip($member['medal'] ?? null,'pf-medal') : '').'سطح '.fa($level['level']).' · '.fa($member['xp']).' XP</span>'
        .'<p class="pf-member__bio">'.h($bio).'</p>'
        .'</div>'
        .'<div class="pf-member__action">'.($member['is_self'] ? '<span class="pf-member__self">شما</span>' : follow_button($member,$viewer,$returnTo,'sm')).'</div>'
        .'</li>';
}

/**
 * The followers or following page for one member.
 *
 * The header states the real totals, the list is one page of real rows, and a
 * member with no one on either side gets a real empty state rather than an
 * empty list.
 */
function profile_follow_list_view(array $profile, array $list, ?array $viewer, string $query): string {
    $direction=$list['direction'];
    $isFollowers=$direction==='followers';
    $userId=(int)$profile['id'];
    $returnTo=follow_list_url($userId,$direction,1,$query);
    $returnTo=ltrim($returnTo,'/');
    $counts=follow_counts($userId);
    $own=$viewer!==null && (int)$viewer['id']===$userId;

    $html='<main class="pf-page"><div class="container">';
    $html.='<nav class="pf-crumb" aria-label="مسیر صفحه"><a href="'.h(url('learners')).'">جامعه یادگیرندگان</a>'
        .'<span aria-hidden="true">/</span><a href="'.h(url('member/'.$userId)).'">'.h($profile['name']).'</a>'
        .'<span aria-hidden="true">/</span><span aria-current="page">'.($isFollowers ? 'دنبال‌کنندگان' : 'دنبال‌شده‌ها').'</span></nav>';

    $html.='<header class="pf-listhead">'
        .'<div class="pf-listhead__identity"><a class="pf-listhead__avatar" href="'.h(url('member/'.$userId)).'">'
        .profile_member_avatar($profile,56,'pf-listhead__avatar').'</a>'
        .'<div><h1>'.($isFollowers ? 'دنبال‌کنندگان ' : 'دنبال‌شده‌های ').h($profile['name']).'</h1>'
        .'<p>'.($isFollowers ? fa($counts['followers']).' عضو این حساب را دنبال می‌کنند.' : 'این حساب '.fa($counts['following']).' عضو را دنبال می‌کند.').'</p></div></div>'
        .'<div class="pf-listhead__links">'
        .'<a class="pf-switch'.($isFollowers ? ' is-active' : '').'" href="'.h(follow_list_url($userId,'followers')).'">دنبال‌کنندگان <span>'.fa($counts['followers']).'</span></a>'
        .'<a class="pf-switch'.($isFollowers ? '' : ' is-active').'" href="'.h(follow_list_url($userId,'following')).'">دنبال‌شده‌ها <span>'.fa($counts['following']).'</span></a>'
        .($own ? '' : follow_button(['id'=>$userId,'name'=>$profile['name'],'following'=>follow_is((int)($viewer['id'] ?? 0),$userId)],$viewer,$returnTo))
        .'</div></header>';

    // Search is a GET on this same page: a filtered list can be linked and
    // paged without losing the term.
    $html.='<form class="pf-search" action="'.h(url('member/'.$userId.'/'.$direction)).'" method="get" role="search">'
        .'<label class="sr-only" for="pf-member-q">جست‌وجوی اعضا</label>'
        .'<input id="pf-member-q" name="q" type="search" value="'.h($query).'" maxlength="60" placeholder="جست‌وجو در این فهرست…">'
        .'<button type="submit" class="pf-search__btn">جست‌وجو</button></form>';

    if (!$list['members']) {
        $html.='<div class="pf-empty pf-empty--list"><span class="pf-empty__mark" aria-hidden="true">◇</span>';
        if ($query!=='') {
            $html.='<h3>نتیجه‌ای برای «'.h($query).'» پیدا نشد</h3><p>عبارت دیگری را امتحان کنید یا فهرست کامل را ببینید.</p>'
                .'<a class="pf-empty__btn" href="'.h(follow_list_url($userId,$direction)).'">برداشتن جست‌وجو ←</a>';
        } elseif ($isFollowers) {
            $html.='<h3>'.($own ? 'هنوز کسی شما را دنبال نمی‌کند' : 'این حساب هنوز دنبال‌کننده‌ای ندارد').'</h3>'
                .'<p>با انتشار پست و پاسخ در انجمن، اعضای بیشتری مسیر شما را پیدا می‌کنند.</p>'
                .($own ? '<a class="pf-empty__btn" href="'.h(url('community/feed')).'">رفتن به فید انجمن ←</a>' : '');
        } else {
            $html.='<h3>'.($own ? 'هنوز کسی را دنبال نمی‌کنید' : 'این حساب هنوز کسی را دنبال نمی‌کند').'</h3>'
                .'<p>اعضای جامعه را ببینید و افرادی را که تجربه‌شان برایتان مفید است دنبال کنید.</p>'
                .'<a class="pf-empty__btn" href="'.h(url('learners')).'">دیدن اعضای جامعه ←</a>';
        }
        $html.='</div>';
    } else {
        $html.='<ol class="pf-members">';
        foreach ($list['members'] as $member) $html.=profile_member_row($member,$viewer,$returnTo);
        $html.='</ol>';
        $html.=profile_pager($list['page'],$list['pages'],static fn(int $p): string=>follow_list_url($userId,$direction,$p,$query));
    }

    // Discovery sits under the list: the reader is already looking for people,
    // so this is the place a real suggestion is useful.
    $suggestions=follow_suggestions($viewer,4);
    if ($suggestions) $html.=suggestions_view($suggestions,$viewer,$returnTo,'پیشنهاد برای دنبال کردن');

    return $html.'</div></main>';
}

/** A strip of real members worth following, each with its own follow control. */
function suggestions_view(array $suggestions, ?array $viewer, string $returnTo, string $title='اعضایی که می‌توانید دنبال کنید'): string {
    if (!$suggestions) return '';
    $html='<section class="pf-suggest" aria-labelledby="pf-suggest-title">'
        .'<div class="pf-suggest__head"><h2 id="pf-suggest-title">'.h($title).'</h2>'
        .'<a class="pf-suggest__all" href="'.h(url('learners')).'">همهٔ اعضا ←</a></div><ul class="pf-suggest__list">';
    foreach ($suggestions as $member) {
        $html.='<li class="pf-suggest__item"><a class="pf-suggest__avatar" href="'.h(url('member/'.(int)$member['id'])).'" aria-label="پروفایل مهارتی '.h($member['name']).'">'
            .profile_member_avatar($member,48,'pf-suggest__avatar').'</a>'
            .'<a class="pf-suggest__name" href="'.h(url('member/'.(int)$member['id'])).'">'.h($member['name']).'</a>'
            .'<span class="pf-suggest__meta">'.(function_exists('profile_medal_chip') ? profile_medal_chip($member['medal'] ?? null,'pf-medal') : '').'سطح '.fa($member['level']['level']).' · '.fa($member['xp']).' XP</span>'
            .follow_button($member,$viewer,$returnTo,'sm').'</li>';
    }
    return $html.'</ul></section>';
}
