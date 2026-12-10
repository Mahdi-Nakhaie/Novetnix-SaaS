<?php
declare(strict_types=1);

/**
 * The panel's community list: the member's own posts as a table, the same
 * shape the support centre uses, so a member reads one kind of record across
 * the panel. A row opens the post's own page, and the last column carries the
 * edit and delete shortcuts for the posts this member owns.
 *
 * Small screens get the same rows as cards: a six-column table on a phone is
 * unreadable however it is styled.
 */

/** The two icon shortcuts the actions column carries. */
function community_panel_icons(): array {
    return [
        'edit'=>'<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.6 3.6a2.1 2.1 0 0 1 3 3L7.2 19l-4 1 1-4Z"/></svg>',
        'delete'=>'<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v5M14 11v5"/></svg>',
    ];
}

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
        'edit_href'=>url('community/post/'.$id.'/edit'),
        'delete_href'=>url('community/post/'.$id.'/delete'),
    ];
}

/**
 * The shortcuts for one row. A member edits and deletes only what they wrote;
 * a saved post written by somebody else carries the plain open link instead.
 */
function community_panel_row_actions(array $row, int $viewerId): string {
    if ($row['author_id']!==$viewerId) {
        return '<a class="pn-table__open" href="'.h($row['href']).'">مشاهده ←</a>';
    }
    $icons=community_panel_icons();
    return '<span class="pn-actions">'
        .'<a class="pn-icon-btn" href="'.h($row['edit_href']).'" title="ویرایش '.h($row['title']).'" aria-label="ویرایش '.h($row['title']).'">'.$icons['edit'].'</a>'
        .'<a class="pn-icon-btn pn-icon-btn--danger" href="'.h($row['delete_href']).'" title="حذف '.h($row['title']).'" aria-label="حذف '.h($row['title']).'">'.$icons['delete'].'</a>'
        .'</span>';
}

/**
 * The list page.
 *
 * `$filter` is the tab that is open (`mine` or `saved`), `$page` the current
 * page and `$pages` the real number of pages, so the pager never promises a
 * page that has no rows. `$viewerId` decides whose rows carry the shortcuts.
 */
function community_panel_list_view(array $posts, string $filter, int $page, int $pages, int $total, int $viewerId=0): string {
    $saved=$filter==='saved';
    $base=url('dashboard/community');
    $filterUrl=static fn(string $key): string => $key==='saved' ? $base.'?saved=1' : $base;
    $pageUrl=static function (int $number) use ($saved): string {
        $query=[];
        if ($saved) $query['saved']=1;
        if ($number>1) $query['page']=$number;
        return url('dashboard/community'.($query ? '?'.http_build_query($query) : ''));
    };
    $title=$saved ? 'ذخیره‌های من' : 'پست‌های من';
    $listLabel=$saved ? 'پست‌های ذخیره‌شدهٔ شما' : 'فهرست پست‌های شما';

    $html='<section class="pn-community" aria-labelledby="pn-community-title">';
    $html.='<header class="pn-community__head">'
        .'<h1 id="pn-community-title">'.h($title).'</h1>'
        .'<div class="pn-community__tools">'
        .'<div class="pn-community__filters" role="group" aria-label="فهرست پست‌ها">'
        .'<a class="pn-filter'.($saved ? '' : ' is-active').'" href="'.h($filterUrl('mine')).'"'.($saved ? '' : ' aria-current="page"').'>پست‌های من</a>'
        .'<a class="pn-filter'.($saved ? ' is-active' : '').'" href="'.h($filterUrl('saved')).'"'.($saved ? ' aria-current="page"' : '').'>ذخیره‌های من</a>'
        .'</div>'
        .'<a class="pn-community__create" href="'.h(url('dashboard/community/new')).'">ایجاد پست</a>'
        .'</div></header>';

    if (!$posts) {
        $html.='<div class="pn-community__empty"><span class="pn-community__empty-mark" aria-hidden="true">◇</span>'
            .'<h2>'.($saved ? 'هنوز پستی ذخیره نکرده‌اید' : 'هنوز پستی منتشر نکرده‌اید').'</h2>'
            .'<p>'.($saved
                ? 'در فید انجمن، پست‌هایی که می‌خواهید بعداً بخوانید را ذخیره کنید تا همین‌جا فهرست شوند.'
                : 'اولین پرسش یا تجربهٔ خود را منتشر کنید؛ همین‌جا و در فید انجمن دیده می‌شود.').'</p>'
            .($saved
                ? '<a class="pn-community__empty-btn" href="'.h(url('community/feed')).'">دیدن فید انجمن ←</a>'
                : '<a class="pn-community__empty-btn" href="'.h(url('dashboard/community/new')).'">نوشتن اولین پست ←</a>')
            .'</div></section>';
        return $html;
    }

    $html.='<p class="pn-community__count">'.fa($total).' پست</p>';

    // Desktop: a real table with one row per post.
    $html.='<div class="pn-table"><table><caption class="pn-table__caption">'.h($listLabel).'</caption>'
        .'<thead><tr><th scope="col">عنوان</th><th scope="col">نوع</th><th scope="col">موضوع</th><th scope="col">تاریخ</th><th scope="col">پاسخ</th><th scope="col"><span class="pn-table__action-head">عملیات</span></th></tr></thead><tbody>';
    foreach ($posts as $post) {
        $row=community_panel_row($post);
        $html.='<tr class="pn-table__row" data-href="'.h($row['href']).'">'
            .'<td><a class="pn-table__title" href="'.h($row['href']).'">'.h($row['title']).'</a></td>'
            .'<td><span class="pn-chip'.($row['kind']==='question' ? ' pn-chip--question' : '').'">'.h($row['kind_label']).'</span></td>'
            .'<td><span class="pn-chip pn-chip--topic">'.h($row['category_label']).'</span></td>'
            .'<td><time datetime="'.h(str_replace(' ','T',$row['created_at']).'Z').'">'.h(jdate($row['created_at'])).'</time></td>'
            .'<td>'.fa($row['replies']).'</td>'
            .'<td>'.community_panel_row_actions($row,$viewerId).'</td>'
            .'</tr>';
    }
    $html.='</tbody></table></div>';

    // Small screens: the same rows, read as cards.
    $html.='<ul class="pn-cards" aria-label="'.h($listLabel).'">';
    foreach ($posts as $post) {
        $row=community_panel_row($post);
        $html.='<li class="pn-card"><a class="pn-card__title" href="'.h($row['href']).'">'.h($row['title']).'</a>'
            .'<div class="pn-card__meta"><span class="pn-chip'.($row['kind']==='question' ? ' pn-chip--question' : '').'">'.h($row['kind_label']).'</span>'
            .'<span class="pn-chip pn-chip--topic">'.h($row['category_label']).'</span></div>'
            .'<div class="pn-card__foot"><time datetime="'.h(str_replace(' ','T',$row['created_at']).'Z').'">'.h(jdate($row['created_at'])).'</time>'
            .'<span>'.fa($row['replies']).' پاسخ</span>'
            .'<span class="pn-card__actions">'.community_panel_row_actions($row,$viewerId).'</span></div></li>';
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
