<?php
declare(strict_types=1);

/**
 * The community feed's presentation: the page shell, the tabs, the category
 * filter, the post card and every empty/error state.
 *
 * Nothing here writes SQL. The data it renders is the array returned by
 * community_feed_page(), so a change to the card can never change an order and
 * a change to the ranking can never change the markup.
 */

/** A feed URL that keeps the tab and the topic, and optionally a cursor. */
function community_feed_url(string $tab, ?string $category=null, ?string $cursor=null, ?int $asOf=null): string {
    $query=['tab'=>$tab];
    if ($category!==null) $query['category']=$category;
    if ($cursor!==null) $query['cursor']=$cursor;
    if ($asOf!==null && $tab==='popular') $query['as_of']=$asOf;
    return url('community/feed').'?'.http_build_query($query);
}

/** «۲ ساعت پیش» for recent posts, the full date once a week has passed. */
function community_feed_relative_time(string $utc): string {
    $ts=strtotime($utc.' UTC');
    if (!$ts) return '—';
    $diff=max(0, time()-$ts);
    if ($diff<60) return 'همین حالا';
    if ($diff<3600) return fa(intdiv($diff,60)).' دقیقه پیش';
    if ($diff<86400) return fa(intdiv($diff,3600)).' ساعت پیش';
    if ($diff<604800) return fa(intdiv($diff,86400)).' روز پیش';
    return jdate($utc);
}

/** The stored avatar, only when the filename is exactly what the uploader writes. */
function community_feed_avatar_url(string $image): ?string {
    return preg_match('~^[a-f0-9]{32}\.(?:jpg|jpeg|png|webp)$~D', $image)===1 ? url('uploads/profiles/'.$image) : null;
}

/** The post body as a preview; the full text opens from the card's own link. */
function community_feed_preview(string $body): string {
    $plain=trim(preg_replace('/\s+/u', ' ', $body) ?? '');
    return mb_strlen($plain)>420 ? mb_substr($plain, 0, 420).'…' : $plain;
}

function community_feed_card(array $post, ?array $viewer, string $returnTo): string {
    $id=(int)$post['id'];
    $authorId=(int)$post['user_id'];
    $profile=url('member/'.$authorId);
    $full=url('dashboard/community?post='.$id).'#post-'.$id;
    $avatar=community_feed_avatar_url((string)$post['author_image']);
    $initial=mb_substr((string)$post['author_name'], 0, 1);
    $level=skill_level((int)$post['author_xp']);
    $ownPost=$viewer!==null && (int)$viewer['id']===$authorId;
    $kindLabel=COMMUNITY_POST_KINDS[$post['kind']] ?? COMMUNITY_POST_KINDS['discussion'];
    $categoryLabel=COMMUNITY_POST_CATEGORIES[$post['category']] ?? COMMUNITY_POST_CATEGORIES['general'];

    $heart='<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8L12 21l8.8-8.6a5.5 5.5 0 0 0 0-7.8Z"/></svg>';
    $commentIcon='<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M20.5 12a8.5 8.5 0 0 1-12.3 7.6L3.5 20.5l1-4.4A8.5 8.5 0 1 1 20.5 12Z"/></svg>';
    $eyeIcon='<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M2.5 12S6 5.8 12 5.8 21.5 12 21.5 12 18 18.2 12 18.2 2.5 12 2.5 12Z"/><circle cx="12" cy="12" r="3"/></svg>';

    $html='<article class="cf-post" id="post-'.$id.'" data-cf-post>'
        .'<a class="cf-post__avatar" href="'.h($profile).'" aria-label="پروفایل مهارتی '.h($post['author_name']).'">'
        .($avatar!==null ? '<img src="'.h($avatar).'" alt="" width="56" height="56" loading="lazy" decoding="async">' : '<span aria-hidden="true">'.h($initial).'</span>')
        .'</a>'
        .'<div class="cf-post__bubble">'
        .'<header class="cf-post__meta">'
        .'<a class="cf-post__author" href="'.h($profile).'">'.h($post['author_name']).'</a>'
        .'<span class="cf-post__level">سطح '.fa($level['level']).'</span>'
        .'<time class="cf-post__date" datetime="'.h(str_replace(' ', 'T', $post['created_at']).'Z').'">'.h(community_feed_relative_time($post['created_at'])).'</time>'
        .'</header>'
        .'<h2 class="cf-post__title"><a href="'.h($full).'" data-no-spa>'.h($post['title']).'</a></h2>'
        .'<p class="cf-post__body">'.h(community_feed_preview($post['body'])).'</p>'
        .'<div class="cf-post__tags">'
        .'<span class="cf-post__kind'.($post['kind']==='question' ? ' is-question' : '').'">'.h($kindLabel).'</span>'
        .'<span class="cf-post__category">'.h($categoryLabel).'</span>'
        .($post['kind']==='question' ? '<span class="cf-post__answered">'.($post['comments']>0 ? 'پاسخ گرفته' : 'بدون پاسخ').'</span>' : '')
        .'</div>'
        .'<footer class="cf-post__actions">';

    if ($viewer!==null) {
        $html.='<form class="cf-like" action="'.h(url('community/react')).'" method="post">'
            .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
            .'<input type="hidden" name="post_id" value="'.$id.'">'
            .'<input type="hidden" name="kind" value="like">'
            .'<input type="hidden" name="active" value="'.($post['liked'] ? '0' : '1').'">'
            .'<input type="hidden" name="return_to" value="'.h($returnTo).'">'
            .'<button type="submit" class="cf-action cf-action--like'.($post['liked'] ? ' is-liked' : '').'" aria-pressed="'.($post['liked'] ? 'true' : 'false').'" aria-label="'.($post['liked'] ? 'برداشتن پسند از پست' : 'پسندیدن پست').'">'
            .$heart.'<span>'.fa($post['likes']).'</span></button></form>';
    } else {
        $html.='<a class="cf-action cf-action--like" href="'.h(url('login')).'" aria-label="برای پسندیدن پست وارد شوید">'.$heart.'<span>'.fa($post['likes']).'</span></a>';
    }

    $html.='<a class="cf-action cf-action--comment" href="'.h($full).'" data-no-spa aria-label="مشاهدهٔ '.fa($post['comments']).' نظر برای این پست">'.$commentIcon.'<span>'.fa($post['comments']).'</span></a>'
        .($post['views']>0 ? '<span class="cf-action cf-action--views" aria-label="'.fa($post['views']).' بازدید">'.$eyeIcon.'<span>'.fa($post['views']).'</span></span>' : '');

    if ($viewer!==null && !$ownPost && !$post['following']) {
        $html.='<form class="cf-follow" action="'.h(url('community/follow')).'" method="post">'
            .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
            .'<input type="hidden" name="user_id" value="'.$authorId.'">'
            .'<input type="hidden" name="return_to" value="'.h($returnTo).'">'
            .'<button type="submit" class="cf-action cf-action--follow">دنبال کردن</button></form>';
    }

    $html.='<a class="cf-post__open" href="'.h($full).'" data-no-spa>مشاهدهٔ کامل پست ←</a>'
        .'</footer></div></article>';
    return $html;
}

/** One message for every state the page can be in; none of them is a blank page. */
function community_feed_state(array $page, array $request, ?array $viewer): string {
    $tab=$request['tab'];
    switch ($page['state']) {
        case 'login':
            return '<div class="cf-state"><span class="cf-state__mark" aria-hidden="true">◇</span><h2>برای دیدن پست‌های دنبال‌شده وارد شوید</h2>'
                .'<p>این فید فقط پست‌های اعضایی را نشان می‌دهد که خودتان دنبال کرده‌اید؛ برای دیدن آن‌ها به حساب خود وارد شوید.</p>'
                .'<a class="cf-state__btn" href="'.h(url('login')).'">ورود به حساب ←</a></div>';
        case 'following-empty':
            return '<div class="cf-state"><span class="cf-state__mark" aria-hidden="true">◇</span><h2>هنوز کسی را دنبال نکرده‌اید</h2>'
                .'<p>از فهرست اعضای جامعه، یادگیرندگانی را که تجربه‌شان برایتان مفید است پیدا کنید و دنبال کنید؛ پست‌هایشان همین‌جا نمایش داده می‌شود.</p>'
                .'<a class="cf-state__btn" href="'.h(url('learners')).'">دیدن اعضای جامعه ←</a></div>';
        case 'filter-empty':
            $category=$request['category']!==null ? COMMUNITY_POST_CATEGORIES[$request['category']] : null;
            $what=$category!==null ? 'در دستهٔ «'.h($category).'»' : 'در این فید';
            return '<div class="cf-state"><span class="cf-state__mark" aria-hidden="true">◇</span><h2>هنوز پستی '.$what.' نیست</h2>'
                .'<p>می‌توانید فیلتر را بردارید یا خودتان اولین گفت‌وگو را در این موضوع شروع کنید.</p>'
                .'<div class="cf-state__actions"><a class="cf-state__btn" href="'.h(community_feed_url($tab)).'">برداشتن فیلتر</a>'
                .($viewer!==null ? '<a class="cf-state__link" href="'.h(url('dashboard/community')).'#create-post">نوشتن پست ←</a>' : '').'</div></div>';
        case 'end':
            return '<div class="cf-state cf-state--end"><h2>به انتهای فید رسیدید</h2><p>پست تازه‌ای برای نمایش نیست؛ می‌توانید به ابتدای فید برگردید.</p>'
                .'<a class="cf-state__btn" href="'.h(community_feed_url($tab, $request['category'])).'">بازگشت به ابتدا ←</a></div>';
        case 'empty':
        default:
            // The message names what is actually empty: a feed with no questions
            // is not a community with no conversations.
            if ($tab==='questions') {
                return '<div class="cf-state"><span class="cf-state__mark" aria-hidden="true">◇</span><h2>هنوز پرسشی ثبت نشده است</h2>'
                    .'<p>وقتی پرسشی با نوع «پرسش» منتشر شود، در همین فید نمایش داده می‌شود. می‌توانید اولین پرسش را خودتان بپرسید.</p>'
                    .($viewer!==null ? '<a class="cf-state__btn" href="'.h(url('dashboard/community')).'#create-post">پرسیدن اولین سؤال ←</a>' : '<a class="cf-state__btn" href="'.h(url('login')).'">ورود و پرسیدن ←</a>')
                    .'</div>';
            }
            return '<div class="cf-state"><span class="cf-state__mark" aria-hidden="true">◇</span><h2>هنوز گفت‌وگویی ثبت نشده است</h2>'
                .'<p>اولین پرسش یا تجربه را شما شروع کنید؛ هر پستی که منتشر می‌شود، مسیر یک نفر دیگر را روشن می‌کند.</p>'
                .($viewer!==null ? '<a class="cf-state__btn" href="'.h(url('dashboard/community')).'#create-post">نوشتن اولین پست ←</a>' : '<a class="cf-state__btn" href="'.h(url('login')).'">ورود و مشارکت ←</a>')
                .'</div>';
    }
}

/**
 * The whole page. `$page` is one page of results; `$counts` are the published
 * posts per topic, so a category chip states a real number.
 */
function community_feed_view(array $request, array $page, ?array $viewer, array $counts): string {
    $tab=$request['tab'];
    $category=$request['category'];
    $signedIn=$viewer!==null;
    // The like and follow forms come back to the same tab and topic, so a
    // reaction never throws the reader back to the top of the feed.
    $returnTo=community_feed_url($tab, $category);
    $returnTo=ltrim($returnTo, '/');

    $html='<main class="cf-page">';

    // Header: what this place is, and the three real destinations around it.
    $html.='<header class="cf-header"><div class="container cf-header__inner">'
        .'<div class="cf-header__copy"><span class="cf-header__eyebrow"><span class="cf-header__dot" aria-hidden="true"></span>جامعهٔ Noventix</span>'
        .'<h1>فید انجمن</h1>'
        .'<p>گفت‌وگوهای تازه، پرسش‌های اعضا و تجربه‌های واقعی پروژه — همه در یک جا و با ترتیب روشن.</p></div>'
        .'<div class="cf-header__actions">'
        .($signedIn
            ? '<a class="cf-btn cf-btn--primary" href="'.h(url('dashboard/community')).'#create-post">ایجاد پست</a>'
            : '<a class="cf-btn cf-btn--primary" href="'.h(url('login')).'">ورود برای مشارکت</a>')
        .'<a class="cf-btn cf-btn--ghost" href="'.h(url('terms').'#community').'">قوانین انجمن</a>'
        .($signedIn
            ? '<a class="cf-btn cf-btn--ghost" href="'.h(url('member/'.(int)$viewer['id'])).'">پروفایل من</a>'
            : '<a class="cf-btn cf-btn--ghost" href="'.h(url('login')).'">ورود به حساب</a>')
        .'</div></div></header>';

    // Tabs. Each one is a real request: the server answers it with a different
    // query, not with a different class on the same list.
    $html.='<nav class="cf-tabs" aria-label="ترتیب فید"><div class="container"><div class="cf-tabs__row">';
    foreach (COMMUNITY_FEED_TABS as $key=>$label) {
        $active=$key===$tab;
        $html.='<a class="cf-tab'.($active ? ' is-active' : '').'" href="'.h(community_feed_url($key, $category)).'"'.($active ? ' aria-current="page"' : '').'>'.h($label).'</a>';
    }
    $html.='</div></div></nav>';

    // Topic filter. Only the six stored values, each with its real count.
    $html.='<div class="container"><div class="cf-filters" role="group" aria-label="فیلتر موضوع">'
        .'<a class="cf-chip'.($category===null ? ' is-active' : '').'" href="'.h(community_feed_url($tab)).'">همهٔ موضوع‌ها</a>';
    foreach (COMMUNITY_POST_CATEGORIES as $key=>$label) {
        $html.='<a class="cf-chip'.($category===$key ? ' is-active' : '').'" href="'.h(community_feed_url($tab, $key)).'">'.h($label).'<span class="cf-chip__count">'.fa($counts[$key] ?? 0).'</span></a>';
    }
    $html.='</div></div>';

    // The list. The data attributes are what the "load more" script reads.
    $html.='<div class="container cf-body"><section class="cf-feed" aria-label="پست‌های فید" data-cf-feed>'
        .'<div class="cf-feed__list" data-cf-list>';
    foreach ($page['posts'] as $post) $html.=community_feed_card($post, $viewer, $returnTo);
    $html.='</div>';

    // A page with posts and state "ok" needs no message; every other state
    // replaces the list's silence with an explanation and a next step.
    if ($page['state']!=='ok') $html.=community_feed_state($page, $request, $viewer);

    if ($page['next']!==null) {
        $nextUrl=community_feed_url($tab, $category, $page['next'], $page['as_of']);
        $html.='<div class="cf-more"><a class="cf-btn cf-btn--ghost cf-more__link" href="'.h($nextUrl).'" data-cf-more'
            .' data-tab="'.h($tab).'" data-category="'.h($category ?? '').'" data-cursor="'.h($page['next']).'" data-as-of="'.(int)$page['as_of'].'">'
            .'پست‌های بیشتر</a>'
            .'<p class="cf-more__status" data-cf-status role="status" aria-live="polite"></p></div>';
    }
    $html.='</section></div></main>';
    return $html;
}
