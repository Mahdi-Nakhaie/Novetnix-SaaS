<?php
declare(strict_types=1);

/**
 * The panel's community list: a real table of the forum's posts, the same
 * shape the support centre uses, so a member reads one list of records across
 * the panel. A row opens the post's own page, where the conversation, the
 * edit and the delete live.
 *
 * Small screens get the same rows as cards: a six-column table on a phone is
 * unreadable however it is styled.
 */

/** One row's shared facts, read once for both the table and the cards. */
function community_panel_row(array $post): array {
    $id=(int)$post['id'];
    $kind=(string)($post['kind'] ?? 'discussion');
    $category=(string)($post['category'] ?? 'general');
    return [
        'id'=>$id,
        'title'=>(string)$post['title'],
        'author_name'=>(string)($post['name'] ?? '')!=='' ? (string)$post['name'] : 'عضو Noventix',
        'author_id'=>(int)($post['user_id'] ?? 0),
        'created_at'=>(string)$post['created_at'],
        'kind'=>$kind,
        'kind_label'=>COMMUNITY_POST_KINDS[$kind] ?? COMMUNITY_POST_KINDS['discussion'],
        'category'=>$category,
        'category_label'=>COMMUNITY_POST_CATEGORIES[$category] ?? COMMUNITY_POST_CATEGORIES['general'],
        'replies'=>(int)($post['replies'] ?? 0),
        'href'=>url('community/post/'.$id),
    ];
}

/**
 * The list page.
 *
 * `$filter` is the tab that is open (`all` or `saved`), `$page` the current
 * page and `$pages` the real number of pages, so the pager never promises a
 * page that has no rows.
 */
function community_panel_list_view(array $posts, string $filter, int $page, int $pages, int $total): string {
    $saved=$filter==='saved';
    $base=url('dashboard/community');
    $filterUrl=static fn(string $key): string => $key==='saved' ? $base.'?saved=1' : $base;
    $pageUrl=static function (int $number) use ($saved): string {
        $query=[];
        if ($saved) $query['saved']=1;
        if ($number>1) $query['page']=$number;
        return url('dashboard/community'.($query ? '?'.http_build_query($query) : ''));
    };

    $html='<section class="pn-community" aria-labelledby="pn-community-title">';
    $html.='<header class="pn-community__head"><div class="pn-community__intro">'
        .'<span class="pn-eyebrow">انجمن</span>'
        .'<h1 id="pn-community-title">'.($saved ? 'ذخیره‌های من' : 'گفت‌وگوهای انجمن').'</h1>'
        .'<p class="pn-community__lead">'.($saved
            ? 'پست‌هایی که برای خواندن بعدی ذخیره کرده‌اید؛ هر ردیف به گفت‌وگوی اصلی می‌رود.'
            : 'همهٔ پست‌های منتشرشدهٔ انجمن؛ هر ردیف را باز کنید تا گفت‌وگو، پاسخ‌ها و عملیات پست را ببینید.').'</p>'
        .'</div><a class="pn-community__create" href="'.h(url('dashboard/community/new')).'">ایجاد پست</a></header>';

    $html.='<div class="pn-community__filters" role="group" aria-label="فهرست پست‌ها">'
        .'<a class="pn-filter'.($saved ? '' : ' is-active').'" href="'.h($filterUrl('all')).'"'.($saved ? '' : ' aria-current="page"').'>همهٔ پست‌ها</a>'
        .'<a class="pn-filter'.($saved ? ' is-active' : '').'" href="'.h($filterUrl('saved')).'"'.($saved ? ' aria-current="page"' : '').'>ذخیره‌های من</a>'
        .'</div>';

    if (!$posts) {
        $html.='<div class="pn-community__empty"><span class="pn-community__empty-mark" aria-hidden="true">◇</span>'
            .'<h2>'.($saved ? 'هنوز پستی ذخیره نکرده‌اید' : 'هنوز پستی در انجمن نیست').'</h2>'
            .'<p>'.($saved
                ? 'در فید انجمن، پست‌هایی که می‌خواهید بعداً بخوانید را ذخیره کنید تا همین‌جا فهرست شوند.'
                : 'اولین پرسش یا تجربه را منتشر کنید؛ همین‌جا و در فید انجمن دیده می‌شود.').'</p>'
            .($saved
                ? '<a class="pn-community__empty-btn" href="'.h(url('community/feed')).'">دیدن فید انجمن ←</a>'
                : '<a class="pn-community__empty-btn" href="'.h(url('dashboard/community/new')).'">نوشتن اولین پست ←</a>')
            .'</div></section>';
        return $html;
    }

    $html.='<p class="pn-community__count">'.fa($total).' پست</p>';

    // Desktop: a real table with one row per post.
    $html.='<div class="pn-table"><table><caption class="pn-table__caption">'.($saved ? 'پست‌های ذخیره‌شدهٔ شما' : 'فهرست پست‌های انجمن').'</caption>'
        .'<thead><tr><th scope="col">عنوان</th><th scope="col">نویسنده</th><th scope="col">نوع</th><th scope="col">موضوع</th><th scope="col">تاریخ</th><th scope="col">پاسخ</th><th scope="col"><span class="pn-table__action-head">عملیات</span></th></tr></thead><tbody>';
    foreach ($posts as $post) {
        $row=community_panel_row($post);
        $html.='<tr class="pn-table__row" data-href="'.h($row['href']).'">'
            .'<td><a class="pn-table__title" href="'.h($row['href']).'">'.h($row['title']).'</a></td>'
            .'<td>'.h($row['author_name']).'</td>'
            .'<td><span class="pn-chip'.($row['kind']==='question' ? ' pn-chip--question' : '').'">'.h($row['kind_label']).'</span></td>'
            .'<td><span class="pn-chip pn-chip--topic">'.h($row['category_label']).'</span></td>'
            .'<td><time datetime="'.h(str_replace(' ','T',$row['created_at']).'Z').'">'.h(jdate($row['created_at'])).'</time></td>'
            .'<td>'.fa($row['replies']).'</td>'
            .'<td><a class="pn-table__open" href="'.h($row['href']).'" aria-label="مشاهدهٔ '.h($row['title']).'">مشاهده ←</a></td>'
            .'</tr>';
    }
    $html.='</tbody></table></div>';

    // Small screens: the same rows, read as cards.
    $html.='<ul class="pn-cards" aria-label="'.($saved ? 'پست‌های ذخیره‌شدهٔ شما' : 'فهرست پست‌های انجمن').'">';
    foreach ($posts as $post) {
        $row=community_panel_row($post);
        $html.='<li class="pn-card"><a class="pn-card__title" href="'.h($row['href']).'">'.h($row['title']).'</a>'
            .'<div class="pn-card__meta"><span>'.h($row['author_name']).'</span><span class="pn-chip'.($row['kind']==='question' ? ' pn-chip--question' : '').'">'.h($row['kind_label']).'</span>'
            .'<span class="pn-chip pn-chip--topic">'.h($row['category_label']).'</span></div>'
            .'<div class="pn-card__foot"><time datetime="'.h(str_replace(' ','T',$row['created_at']).'Z').'">'.h(jdate($row['created_at'])).'</time>'
            .'<span>'.fa($row['replies']).' پاسخ</span>'
            .'<a class="pn-card__open" href="'.h($row['href']).'">مشاهده ←</a></div></li>';
    }
    $html.='</ul>';

    if ($pages>1) {
        $html.='<nav class="pn-pager" aria-label="صفحه‌بندی پست‌ها">';
        $html.=$page>1
            ? '<a class="pn-pager__step" href="'.h($pageUrl($page-1)).'" rel="prev">صفحهٔ قبل</a>'
            : '<span class="pn-pager__step is-disabled" aria-disabled="true">صفحهٔ قبل</span>';
        $html.='<span class="pn-pager__state">صفحهٔ '.fa($page).' از '.fa($pages).'</span>';
        $html.=$page<$pages
            ? '<a class="pn-pager__step" href="'.h($pageUrl($page+1)).'" rel="next">صفحهٔ بعد</a>'
            : '<span class="pn-pager__step is-disabled" aria-disabled="true">صفحهٔ بعد</span>';
        $html.='</nav>';
    }

    return $html.'</section>';
}
