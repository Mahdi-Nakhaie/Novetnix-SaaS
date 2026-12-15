<?php
declare(strict_types=1);

/* The NEXA wallet page — an independent destination at dashboard/gamification/nexa.

   Read-only: every figure comes from nexa_read()/nexa_entry(), the same ledger
   functions behind GET /gamification/nexa. Nothing here computes a balance, a
   total or a status. The page renders completely on the server (filters, date
   range, pagination and the details panel all work as plain links and a GET
   form); nexa-wallet.js only adds the in-place details fetch. */

const NEXA_WALLET_ARTWORK = 'currency/nexa_wallet.jpg';

function nexa_wallet_artwork_url(): ?string {
    return gamification_artwork_url(NEXA_WALLET_ARTWORK);
}

/* A wallet URL that carries only the meaningful query parts. */
function nexa_wallet_url(array $params=[]): string {
    $clean=[];
    foreach (['filter','from','to','page','entry'] as $key) {
        if (!isset($params[$key]) || $params[$key]==='' || $params[$key]===null) continue;
        if ($key==='page' && (int)$params[$key]<=1) continue;
        $clean[$key]=$params[$key];
    }
    return url('dashboard/gamification/nexa').($clean ? '?'.http_build_query($clean) : '');
}

/* One row of the history list. The whole row is a link to the server-rendered
   details state; the script upgrades it to an in-place fetch. */
function nexa_wallet_row(array $entry,string $detailUrl,bool $selected): string {
    $amount=(int)$entry['amount'];
    $incoming=$amount>=0;
    $html='<li class="nxw-list__item">';
    $html.='<a class="nxw-row '.($incoming?'is-incoming':'is-outgoing').($selected?' is-selected':'').'" href="'.h($detailUrl).'" data-nexa-entry="'.(int)$entry['id'].'"'.($selected?' aria-current="true"':'').'>';
    $html.='<span class="nxw-row__icon" aria-hidden="true">'.panel_icon($incoming?'plus':'chevron',18).'</span>';
    $html.='<span class="nxw-row__main"><strong class="nxw-row__title">'.h((string)$entry['reason']).'</strong><span class="nxw-row__meta"><span class="nxw-row__cat">'.h((string)$entry['category_label']).'</span><span class="nxw-row__flow">'.h((string)$entry['flow_label']).'</span></span></span>';
    $html.='<time class="nxw-row__date" datetime="'.h(gamification_iso_time((string)$entry['created_at'])).'">'.h(gamification_datetime((string)$entry['created_at'])).'</time>';
    $html.='<span class="nxw-row__amount">'.gamification_nexa_amount($amount).' <small lang="en" dir="ltr">NEXA</small></span>';
    $html.='<span class="nxw-row__status">'.panel_icon('tick',14).h((string)$entry['status_label']).'</span>';
    $html.='</a></li>';
    return $html;
}

/* The details panel body. It is rendered with the selected entry, or empty
   (its fields carry their data hooks) so nexa-wallet.js can fill it in place
   without building markup. */
function nexa_wallet_detail_body(?array $entry): string {
    $amount=$entry!==null ? (int)$entry['amount'] : 0;
    $incoming=$amount>=0;
    $value=static fn(string $key): string => $entry!==null ? (string)($entry[$key] ?? '') : '';
    $html='<div class="nxw-detail__amount '.($incoming?'is-incoming':'is-outgoing').'" data-nexa-detail-amount>';
    if ($entry!==null) $html.=gamification_nexa_amount($amount).' <small lang="en" dir="ltr">NEXA</small>';
    $html.='</div>';
    $html.='<p class="nxw-detail__flow" data-nexa-detail-flow>'.h($value('flow_label')).'</p>';
    $html.='<dl class="nxw-detail__facts">';
    $rows=[
        ['عنوان تراکنش','data-nexa-detail-title',$value('reason')],
        ['دسته‌بندی','data-nexa-detail-category',$value('category_label')],
        ['وضعیت','data-nexa-detail-status',$value('status_label')],
        ['تاریخ و زمان','data-nexa-detail-date',$entry!==null ? gamification_datetime((string)$entry['created_at']) : ''],
        ['منبع','data-nexa-detail-source',$value('source')],
        ['دلیل','data-nexa-detail-reason',$value('reason')],
        ['شناسهٔ مرجع','data-nexa-detail-reference',$value('reference')],
    ];
    foreach ($rows as [$label,$attr,$valueText]) {
        $html.='<div class="nxw-detail__fact"><dt>'.h($label).'</dt><dd '.$attr.'>'.h($valueText).'</dd></div>';
    }
    return $html.'</dl>';
}

/* The wallet page: header, hero, three statistics, transaction history with
   functional filters and pagination, and the transaction details panel. */
function nexa_wallet_page(int $userId): void {
    $entryId=(int)(filter_var($_GET['entry'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0);
    $filters=['filter'=>'all','from'=>null,'to'=>null,'page'=>1,'per_page'=>10];
    $wallet=null; $selected=null; $missingEntry=false; $error=null; $filterNotice=null;
    try {
        $filters=nexa_list_filters($_GET);
        $wallet=nexa_read($userId,$filters['page'],$filters['per_page'],$filters);
        if ($wallet['page']>$wallet['pages']) {
            $filters['page']=$wallet['pages'];
            $wallet=nexa_read($userId,$filters['page'],$filters['per_page'],$filters);
        }
        if ($entryId>0) {
            $selected=nexa_entry($userId,$entryId);
            if ($selected===null) $missingEntry=true;
        }
    } catch (InvalidArgumentException $e) {
        $filterNotice='فیلتر یا تاریخ انتخاب‌شده معتبر نبود؛ همهٔ تراکنش‌ها نمایش داده می‌شود.';
        try {
            $filters=['filter'=>'all','from'=>null,'to'=>null,'page'=>1,'per_page'=>10];
            $wallet=nexa_read($userId,1,10,$filters);
        } catch (Throwable $loadError) {
            log_exception($loadError,'nexa','wallet_page',['detail'=>'NEXA wallet page failed to load']);
            $error='اطلاعات کیف پول در حال حاضر در دسترس نیست. لطفاً کمی بعد دوباره تلاش کن.';
        }
    } catch (Throwable $e) {
        log_exception($e,'nexa','wallet_page',['detail'=>'NEXA wallet page failed to load']);
        $error='اطلاعات کیف پول در حال حاضر در دسترس نیست. لطفاً کمی بعد دوباره تلاش کن.';
    }

    panel_head('کیف پول نکسا','دارایی دیجیتال شما در اکوسیستم نوونتیکس','panel-heading--gm');
    echo '<div class="nxw'.($selected!==null || $missingEntry?' has-detail':'').'" data-nexa-wallet data-nexa-endpoint="'.h(url('gamification/nexa/transaction')).'" data-gmv-page>';
    gamification_switch('nexa');

    if ($error!==null) {
        echo '<section class="nxw-error" role="alert"><span class="nxw-error__icon" aria-hidden="true">'.panel_icon('alert',28).'</span><div><h2>کیف پول در دسترس نیست</h2><p>'.h($error).'</p><a class="nxw-retry" href="'.h(url('dashboard/gamification/nexa')).'">تلاش دوباره</a></div></section></div>';
        return;
    }

    $artwork=nexa_wallet_artwork_url();
    $balance=(int)$wallet['balance'];
    $filter=(string)$filters['filter'];
    $from=$filters['from'];
    $to=$filters['to'];
    $page=(int)$filters['page'];
    $hasNarrowing=$filter!=='all' || $from!==null || $to!==null;

    // 1 — Hero: the 3D wallet artwork beside the real available balance.
    echo '<section class="nxw-hero" data-gmv-hero aria-labelledby="nxw-balance-title">';
    echo '<div class="nxw-hero__scene" aria-hidden="true"><canvas class="nxw-hero__canvas" data-three-scene></canvas><span class="nxw-hero__glow"></span></div>';
    echo '<div class="nxw-hero__art">'.($artwork!==null
        ? '<img src="'.h($artwork).'" alt="کیف پول سه‌بعدی NEXA نوونتیکس" width="1193" height="853" decoding="async">'
        : '<span class="nxw-hero__art-fallback" aria-hidden="true">'.panel_icon('card',64).'</span>').'</div>';
    echo '<div class="nxw-hero__copy">';
    echo '<div class="nxw-hero__brand"><span class="nxw-hero__logo" aria-hidden="true">N</span><span lang="en" dir="ltr">NOVENTIX</span></div>';
    echo '<span class="nxw-hero__currency" lang="en" dir="ltr">NEXA</span>';
    echo '<span class="nxw-hero__label">موجودی قابل استفاده</span>';
    echo '<p class="nxw-hero__balance" id="nxw-balance-title"><strong>'.gamification_number($balance).'</strong><span lang="en" dir="ltr">NEXA</span></p>';
    echo '<span class="nxw-hero__status"><i aria-hidden="true"></i>کیف پول فعال</span>';
    echo '</div></section>';

    // 2 — Three statistics: current balance, total received, total spent.
    echo '<section class="nxw-stats" aria-label="آمار کیف پول">';
    echo '<article class="nxw-stat" data-gmv-reveal><span class="nxw-stat__icon" aria-hidden="true">'.panel_icon('card',22).'</span><div><h2>موجودی فعلی</h2><p><strong>'.gamification_number($balance).'</strong><small lang="en" dir="ltr">NEXA</small></p></div></article>';
    echo '<article class="nxw-stat" data-gmv-reveal><span class="nxw-stat__icon" aria-hidden="true">'.panel_icon('spark',22).'</span><div><h2>مجموع دریافتی</h2><p><strong>'.gamification_number((int)$wallet['earned_total']).'</strong><small lang="en" dir="ltr">NEXA</small></p></div></article>';
    echo '<article class="nxw-stat" data-gmv-reveal><span class="nxw-stat__icon" aria-hidden="true">'.panel_icon('send',22).'</span><div><h2>مجموع مصرف‌شده</h2><p><strong>'.gamification_number((int)$wallet['spent_total']).'</strong><small lang="en" dir="ltr">NEXA</small></p></div></article>';
    echo '</section>';

    if ($filterNotice!==null) echo '<p class="nxw-notice" role="status">'.h($filterNotice).'</p>';

    echo '<div class="nxw-workspace'.($selected!==null || $missingEntry?' has-detail':'').'">';

    // 3 — Transaction history and its functional filters.
    echo '<section class="nxw-history" aria-labelledby="nxw-history-title">';
    echo '<header class="nxw-history__head"><h2 id="nxw-history-title">'.panel_icon('clock',22).'<span>تاریخچه تراکنش‌ها</span></h2>';
    echo '<nav class="nxw-filters" aria-label="فیلتر تراکنش‌ها">';
    foreach ([['all','همه تراکنش‌ها'],['incoming','دریافتی‌ها'],['outgoing','مصرف‌شده‌ها']] as [$value,$label]) {
        $isActive=$filter===$value;
        echo '<a class="nxw-filter'.($isActive?' is-active':'').'" href="'.h(nexa_wallet_url(['filter'=>$value,'from'=>$from,'to'=>$to])).'"'.($isActive?' aria-current="true"':'').'>'.h($label).'</a>';
    }
    echo '</nav></header>';

    echo '<form class="nxw-daterange" action="'.h(url('dashboard/gamification/nexa')).'" method="get" role="search" aria-label="فیلتر بر اساس بازهٔ تاریخ">';
    echo '<input type="hidden" name="filter" value="'.h($filter).'">';
    echo '<label>از تاریخ<input type="date" name="from" value="'.h((string)$from).'" dir="ltr"></label>';
    echo '<label>تا تاریخ<input type="date" name="to" value="'.h((string)$to).'" dir="ltr"></label>';
    echo '<button type="submit" class="nxw-daterange__apply">اعمال تاریخ</button>';
    if ($from!==null || $to!==null) echo '<a class="nxw-daterange__reset" href="'.h(nexa_wallet_url(['filter'=>$filter])).'">حذف تاریخ</a>';
    echo '</form>';

    if (!$wallet['transactions']) {
        echo '<div class="nxw-empty">';
        echo '<span class="nxw-empty__mark" aria-hidden="true">'.panel_icon('inbox',26).'</span>';
        if ($hasNarrowing) {
            echo '<strong>تراکنشی با این فیلتر پیدا نشد</strong><p>فیلتر یا بازهٔ تاریخ را پاک کن تا همهٔ تراکنش‌های کیف پول را ببینی.</p><a class="nxw-empty__link" href="'.h(url('dashboard/gamification/nexa')).'">نمایش همهٔ تراکنش‌ها</a>';
        } else {
            echo '<strong>هنوز تراکنشی در کیف پول نکسا ثبت نشده است.</strong><p>هر اعتبار یا برداشتی که در دفتر NEXA ثبت شود، اینجا با تاریخ، دسته و وضعیت نمایش داده می‌شود.</p>';
        }
        echo '</div>';
    } else {
        echo '<ul class="nxw-list" data-nexa-list>';
        foreach ($wallet['transactions'] as $entry) {
            $isSelected=$selected!==null && (int)$selected['id']===(int)$entry['id'];
            $detailUrl=nexa_wallet_url(['filter'=>$filter,'from'=>$from,'to'=>$to,'page'=>$page,'entry'=>(int)$entry['id']]);
            echo nexa_wallet_row($entry,$detailUrl,$isSelected);
        }
        echo '</ul>';
        if ((int)$wallet['pages']>1) {
            echo '<nav class="nxw-pager" aria-label="صفحه‌بندی تراکنش‌ها">';
            if ($page>1) echo '<a class="nxw-pager__step" rel="prev" href="'.h(nexa_wallet_url(['filter'=>$filter,'from'=>$from,'to'=>$to,'page'=>$page-1])).'">صفحهٔ قبل</a>';
            echo '<span class="nxw-pager__count">صفحهٔ '.fa($page).' از '.fa((int)$wallet['pages']).'</span>';
            if ($page<(int)$wallet['pages']) echo '<a class="nxw-pager__step" rel="next" href="'.h(nexa_wallet_url(['filter'=>$filter,'from'=>$from,'to'=>$to,'page'=>$page+1])).'">صفحهٔ بعد</a>';
            echo '</nav>';
        }
    }
    echo '</section>';

    // 4 — Transaction details panel: open with the selected entry, or on click.
    $closeUrl=nexa_wallet_url(['filter'=>$filter,'from'=>$from,'to'=>$to,'page'=>$page]);
    $open=$selected!==null || $missingEntry;
    echo '<aside class="nxw-detail'.($open?' is-open':'').'" data-nexa-detail aria-labelledby="nxw-detail-title"'.($open?'':' hidden').'>';
    echo '<header class="nxw-detail__head"><h2 id="nxw-detail-title">جزئیات تراکنش</h2><a class="nxw-detail__close" href="'.h($closeUrl).'" data-nexa-close aria-label="بستن جزئیات تراکنش">'.panel_icon('close',18).'</a></header>';
    echo '<div class="nxw-detail__body" data-nexa-detail-body'.($selected===null?' hidden':'').'>'.nexa_wallet_detail_body($selected).'</div>';
    echo '<p class="nxw-detail__missing" data-nexa-detail-missing'.($missingEntry?'':' hidden').'>این تراکنش پیدا نشد یا به حساب تو تعلق ندارد.</p>';
    echo '<div class="nxw-detail__loading" data-nexa-detail-loading hidden aria-hidden="true"><span class="nxw-skeleton nxw-skeleton--amount"></span><span class="nxw-skeleton nxw-skeleton--line"></span><span class="nxw-skeleton nxw-skeleton--line"></span><span class="nxw-skeleton nxw-skeleton--line"></span><span class="nxw-skeleton nxw-skeleton--line"></span></div>';
    echo '<div class="nxw-detail__error" data-nexa-detail-error role="alert" hidden></div>';
    echo '</aside>';

    echo '</div></div>';
}
