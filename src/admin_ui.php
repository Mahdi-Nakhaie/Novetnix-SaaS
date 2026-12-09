<?php
declare(strict_types=1);

/*
 * The panel's shared component kit.
 *
 * Every page of the admin panel is assembled from these functions, so a table
 * looks and behaves the same on the dashboard as it will in the task 03 modules.
 * Two rules keep it reusable:
 *
 *   - a component takes data, never queries. Pages resolve their own data and
 *     hand it over, which is what lets the same table serve users, orders and
 *     tickets later.
 *   - text arguments are escaped here; an argument named *html* is already
 *     built markup and the caller is responsible for it. Nothing accepts a raw
 *     value it will echo unescaped.
 *
 * Markup is plain and semantic; behaviour is attached by public/assets/admin.js
 * through data-adm-* hooks, and every component still works without it.
 */

function adm_icon(string $name,int $size=20): string {
    return panel_icon($name,$size);
}

/* -------------------------------------------------------------------------
 * Buttons and status
 * ---------------------------------------------------------------------- */

// o: href, variant(primary|outline|ghost|danger), size(sm), icon, icon_after,
//    type, name, value, disabled, loading, class, attrs (array name=>value),
//    tip (tooltip text when the label is hidden)
function adm_btn(string $label,array $o=[]): string {
    $variant=(string)($o['variant'] ?? 'outline');
    $classes=['adm-btn','adm-btn--'.$variant];
    if (($o['size'] ?? '')==='sm') $classes[]='adm-btn--sm';
    if (($o['loading'] ?? false)===true) $classes[]='is-loading';
    if (($o['class'] ?? '')!=='') $classes[]=(string)$o['class'];
    $attrs='';
    foreach (($o['attrs'] ?? []) as $name=>$value) $attrs.=' '.h((string)$name).'="'.h((string)$value).'"';
    $inner=(isset($o['icon']) ? adm_icon((string)$o['icon'],18) : '')
        .'<span>'.h($label).'</span>'
        .(isset($o['icon_after']) ? adm_icon((string)$o['icon_after'],18) : '');
    if (isset($o['href'])) {
        return '<a class="'.h(implode(' ',$classes)).'" href="'.h((string)$o['href']).'"'.$attrs.'>'.$inner.'</a>';
    }
    $type=(string)($o['type'] ?? 'submit');
    $extra='';
    if (isset($o['name'])) $extra.=' name="'.h((string)$o['name']).'" value="'.h((string)($o['value'] ?? '')).'"';
    if (($o['disabled'] ?? false)===true) $extra.=' disabled';
    if (($o['loading'] ?? false)===true) $extra.=' aria-busy="true"';
    return '<button class="'.h(implode(' ',$classes)).'" type="'.h($type).'"'.$extra.$attrs.'>'.$inner.'</button>';
}

// A square button whose only visible content is an icon. The label is kept as
// the accessible name and as the tooltip, so the meaning is never icon-only.
function adm_icon_btn(string $icon,string $label,array $o=[]): string {
    $classes=['adm-icon-btn'];
    if (($o['variant'] ?? '')==='ghost') $classes[]='adm-icon-btn--ghost';
    if (($o['size'] ?? '')==='sm') $classes[]='adm-icon-btn--sm';
    if (($o['class'] ?? '')!=='') $classes[]=(string)$o['class'];
    $attrs='';
    foreach (($o['attrs'] ?? []) as $name=>$value) $attrs.=' '.h((string)$name).'="'.h((string)$value).'"';
    $body=adm_icon($icon,(int)($o['icon_size'] ?? 19));
    $tip=($o['tip'] ?? true)===true ? ' data-tip="'.h($label).'"' : '';
    if (isset($o['href'])) {
        return '<a class="'.h(implode(' ',$classes)).'" href="'.h((string)$o['href']).'" aria-label="'.h($label).'"'.$tip.$attrs.'>'.$body.'</a>';
    }
    $extra='';
    if (isset($o['name'])) $extra.=' name="'.h((string)$o['name']).'" value="'.h((string)($o['value'] ?? '')).'"';
    if (($o['disabled'] ?? false)===true) $extra.=' disabled';
    return '<button class="'.h(implode(' ',$classes)).'" type="'.h((string)($o['type'] ?? 'button')).'" aria-label="'.h($label).'"'.$tip.$extra.$attrs.'>'.$body.'</button>';
}

function adm_badge(string $label,string $tone='neutral'): string {
    return '<span class="adm-badge adm-badge--'.h($tone).'">'.h($label).'</span>';
}

// A dot plus a word: the dot is the fast read, the word removes the ambiguity
// colour alone would leave for a colour-blind owner.
function adm_status(string $label,string $tone='neutral'): string {
    return '<span class="adm-status adm-status--'.h($tone).'"><span class="adm-status__dot" aria-hidden="true"></span>'.h($label).'</span>';
}

/* -------------------------------------------------------------------------
 * Cards
 * ---------------------------------------------------------------------- */

// Remembers whether the last opened card still has an open body element. A page
// that opens a card with a body must always produce balanced markup, even when
// it closes with adm_card_close() and does not repeat the body class; without
// this, the following card nests inside the previous one and the two surfaces
// look glued together.
function adm_card_body_open(?bool $set=null): bool {
    static $open=false;
    if ($set!==null) $open=$set;
    return $open;
}

// o: title, subtitle, actions (html), class, id, tone, body_class
function adm_card_open(array $o=[]): void {
    $classes=['adm-card'];
    if (($o['tone'] ?? '')!=='') $classes[]='adm-card--'.(string)$o['tone'];
    if (($o['class'] ?? '')!=='') $classes[]=(string)$o['class'];
    echo '<section class="'.h(implode(' ',$classes)).'"'.(isset($o['id'])?' id="'.h((string)$o['id']).'"':'').'>';
    if (isset($o['title']) || isset($o['actions'])) {
        echo '<header class="adm-card__head"><div class="adm-card__titles">';
        if (isset($o['title'])) echo '<h2 class="adm-card__title">'.h((string)$o['title']).'</h2>';
        if (isset($o['subtitle'])) echo '<p class="adm-card__subtitle">'.h((string)$o['subtitle']).'</p>';
        echo '</div>';
        if (isset($o['actions'])) echo '<div class="adm-card__actions">'.$o['actions'].'</div>';
        echo '</header>';
    }
    if (isset($o['body_class'])) echo '<div class="'.h((string)$o['body_class']).'">';
    adm_card_body_open(isset($o['body_class']));
}

function adm_card_close(array $o=[]): void {
    if (adm_card_body_open()) echo '</div>';
    adm_card_body_open(false);
    echo '</section>';
}

// A labelled block inside a card or page: the one way a page introduces a
// group of fields or a block of prose.
function adm_section(string $title,string $bodyHtml,array $o=[]): string {
    return '<section class="adm-section'.(($o['class'] ?? '')!==''?' '.h((string)$o['class']):'').'">'
        .'<h2 class="adm-section__title">'.h($title).'</h2>'
        .'<div class="adm-section__body">'.$bodyHtml.'</div></section>';
}

// A metric card always shows something real: a value, an explicit "unavailable"
// state, a skeleton while loading, or an error with a retry. It never invents a
// number, which is why the value is nullable by design.
function adm_metric_card(string $key,array $m): string {
    $format=(string)($m['format'] ?? 'number');
    $value=$m['value'] ?? null;
    if (($m['available'] ?? true)!==true || $value===null) {
        $valueHtml='<span class="adm-metric__na" title="داده‌ای برای این بازه ثبت نشده است">—</span>';
    } elseif ($format==='toman') {
        $valueHtml=plan_toman((int)$value);
    } elseif ($format==='percent') {
        // A ratio is a float; the Persian decimal separator is the only change
        // the number needs once it is rounded to one digit.
        $rounded=rtrim(rtrim(number_format(round((float)$value,1),1,'.',''),'0'),'.');
        $valueHtml=fa(str_replace('.','٫',$rounded)).'<span class="adm-metric__unit">٪</span>';
    } else {
        $valueHtml=fa((string)$value);
    }
    $tone=(string)($m['tone'] ?? 'brand');
    $state=(string)($m['state'] ?? 'ready');
    return '<article class="adm-metric adm-metric--'.h($tone).'" data-adm-metric="'.h($key).'" data-state="'.h($state).'">'
        .'<header class="adm-metric__head"><span class="adm-metric__label">'.h((string)($m['label'] ?? '')).'</span>'
        .'<span class="adm-metric__icon" aria-hidden="true">'.adm_icon((string)($m['icon'] ?? 'chart'),18).'</span></header>'
        .'<p class="adm-metric__value" data-adm-metric-value>'.$valueHtml.'</p>'
        .'<p class="adm-metric__detail" data-adm-metric-detail>'.h((string)($m['detail'] ?? '')).'</p>'
        .'<p class="adm-metric__hint">'.h((string)($m['hint'] ?? '')).'</p>'
        .'</article>';
}

// A chart card owns its own loading, empty and error presentation. The values
// travel as a data attribute (the CSP allows no inline script), and a plain
// table inside the same card is the readable version for a browser without
// JavaScript or for anyone who needs the numbers, not the shape.
function adm_chart_card(array $o): string {
    $id=(string)($o['id'] ?? 'chart');
    $kind=(string)($o['kind'] ?? 'line');
    $series=(array)($o['series'] ?? []);
    $unit=(string)($o['unit'] ?? 'count');
    $empty=$o['empty'] ?? null;
    $fallback=(string)($o['fallback'] ?? '');
    $classes=['adm-card','adm-chart-card'];
    if (($o['class'] ?? '')!=='') $classes[]=(string)$o['class'];
    $html='<section class="'.h(implode(' ',$classes)).'" id="'.h($id).'">'
        .'<header class="adm-card__head"><div class="adm-card__titles">'
        .'<h2 class="adm-card__title">'.h((string)($o['title'] ?? '')).'</h2>'
        .'<p class="adm-card__subtitle">'.h((string)($o['description'] ?? '')).'</p></div>'
        .(isset($o['actions']) ? '<div class="adm-card__actions">'.$o['actions'].'</div>' : '')
        .'</header>';
    $key=(string)($o['key'] ?? $id);
    $html.='<div class="adm-chart" data-adm-chart="'.h((string)json_encode($series,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)).'" data-adm-chart-key="'.h($key).'" data-adm-chart-kind="'.h($kind).'" data-adm-chart-unit="'.h($unit).'" data-adm-chart-title="'.h((string)($o['title'] ?? '')).'" data-state="ready">';
    $html.='<div class="adm-chart__loading" data-adm-chart-loading hidden>'.adm_skeleton('chart').'</div>';
    $html.='<div class="adm-chart__error" data-adm-chart-error hidden><p>نمودار بارگذاری نشد.</p>'.adm_btn('تلاش دوباره',['variant'=>'ghost','size'=>'sm','type'=>'button','icon'=>'refresh','attrs'=>['data-adm-chart-retry'=>'1']]).'</div>';
    $html.='<div class="adm-chart__empty" data-adm-chart-empty hidden>'.adm_empty_state('داده‌ای برای نمایش نیست',(string)($empty ?? 'در این بازه هیچ رکوردی ثبت نشده است.'),'chart').'</div>';
    $html.='<div class="adm-chart__canvas" data-adm-chart-canvas role="img" aria-label="'.h((string)($o['title'] ?? '')).'"></div>';
    $html.='<div class="adm-chart__legend" data-adm-chart-legend hidden></div>';
    $html.='<div class="adm-chart__tip" data-adm-chart-tip hidden></div>';
    $html.='<details class="adm-chart__data"><summary>داده‌های این نمودار</summary>'.$fallback.'</details>';
    $html.='</div></section>';
    return $html;
}

/* -------------------------------------------------------------------------
 * Tables
 * ---------------------------------------------------------------------- */

// o: columns [key=>[label, numeric?, class?, sort?]], rows [key=>[cell=>html]],
//    caption, empty [title,message,icon], loading(bool), error(string|null),
//    pagination(html), sort [key,dir], sort_url (callable(key)=>url),
//    row_attrs (callable(row)=>array), class
// Cells are HTML built by the page, so a badge or a link is possible; the
// column label is escaped here and repeated as data-label for the mobile card
// layout, where the header row is not visible.
function adm_table(array $o): string {
    $columns=(array)($o['columns'] ?? []);
    $rows=(array)($o['rows'] ?? []);
    $loading=($o['loading'] ?? false)===true;
    $error=$o['error'] ?? null;
    $empty=(array)($o['empty'] ?? []);
    $sort=(array)($o['sort'] ?? []);
    $html='<div class="adm-table-wrap'.(($o['class'] ?? '')!==''?' '.h((string)$o['class']):'').'">';
    if ($loading) {
        $html.=adm_skeleton('table',3);
    } elseif ($error!==null) {
        $html.='<div class="adm-table__state">'.adm_empty_state('جدول بارگذاری نشد',(string)$error,'alert',
            adm_btn('تلاش دوباره',['variant'=>'outline','size'=>'sm','href'=>(string)($o['retry_url'] ?? '#'),'icon'=>'refresh'])).'</div>';
    } elseif (!$rows) {
        $html.='<div class="adm-table__state">'.adm_empty_state(
            (string)($empty['title'] ?? 'موردی وجود ندارد'),
            (string)($empty['message'] ?? 'با تغییر بازه یا فیلترها دوباره بررسی کنید.'),
            (string)($empty['icon'] ?? 'inbox')
        ).'</div>';
    } else {
        $tableClass='adm-table'.(($o['class'] ?? '')!==''?' '.h((string)$o['class']):'');
        $html.='<table class="'.$tableClass.'">';
        if (($o['caption'] ?? '')!=='') $html.='<caption>'.h((string)$o['caption']).'</caption>';
        $html.='<thead><tr>';
        foreach ($columns as $key=>$column) {
            $isNumeric=($column['numeric'] ?? false)===true;
            $sortKey=(string)($column['sort'] ?? '');
            $label=h((string)($column['label'] ?? $key));
            if ($sortKey!=='') {
                $active=((string)($sort['key'] ?? '')===$sortKey);
                $next=$active && (string)($sort['dir'] ?? 'desc')==='desc' ? 'asc' : 'desc';
                $url=isset($o['sort_url']) ? (string)($o['sort_url'])($sortKey,$next) : '#';
                $aria=$active ? ' aria-sort="'.($sort['dir']==='asc'?'ascending':'descending').'"' : '';
                $label='<a class="adm-table__sort'.($active?' is-active':'').'" href="'.h($url).'"'.$aria.'>'.$label
                    .'<span class="adm-table__sort-icon" aria-hidden="true">'.($active && $sort['dir']==='asc'?'↑':'↓').'</span></a>';
            }
            $html.='<th scope="col"'.($isNumeric?' class="is-numeric"':'').'>'.$label.'</th>';
        }
        $html.='</tr></thead><tbody>';
        foreach ($rows as $row) {
            $attrs='';
            if (isset($o['row_attrs'])) {
                foreach ((array)($o['row_attrs'])($row) as $name=>$value) $attrs.=' '.h((string)$name).'="'.h((string)$value).'"';
            }
            $html.='<tr'.$attrs.'>';
            foreach ($columns as $key=>$column) {
                $isNumeric=($column['numeric'] ?? false)===true;
                $classes=[];
                if ($isNumeric) $classes[]='is-numeric';
                if (($column['class'] ?? '')!=='') $classes[]=(string)$column['class'];
                $html.='<td'.($classes?' class="'.h(implode(' ',$classes)).'"':'').' data-label="'.h((string)($column['label'] ?? $key)).'">'.(string)($row[$key] ?? '—').'</td>';
            }
            $html.='</tr>';
        }
        $html.='</tbody></table>';
    }
    $html.='</div>';
    if (($o['pagination'] ?? '')!=='') $html.=(string)$o['pagination'];
    return $html;
}

// A two-column fact table. Account, transaction and ticket details are all
// label/value pairs, so they render as a real table: aligned columns, a header
// that names both sides, and the same scrolling and phone behaviour as every
// other list in the panel.
// rows: label => html value.
function adm_facts_table(array $rows,array $o=[]): string {
    $body=[];
    foreach ($rows as $label=>$value) {
        $body[]=[
            'fact'=>'<span class="adm-table__muted">'.h((string)$label).'</span>',
            'value'=>(string)$value,
        ];
    }
    return adm_table([
        'columns'=>[
            'fact'=>['label'=>(string)($o['label_header'] ?? 'ویژگی')],
            'value'=>['label'=>(string)($o['value_header'] ?? 'مقدار')],
        ],
        'rows'=>$body,
        'class'=>'adm-table--facts'.(($o['class'] ?? '')!==''?' '.h((string)$o['class']):''),
        'empty'=>(array)($o['empty'] ?? ['title'=>'اطلاعاتی ثبت نشده','message'=>'برای این بخش داده‌ای وجود ندارد.','icon'=>'note']),
    ]);
}

// The one download control in the panel, so every table exports the same way.
// It is a normal link to a real CSV route and is excluded from the in-place
// navigation, because a download must reach the browser, not the script.
function adm_csv_button(string $url,string $label='CSV'): string {
    return '<a class="adm-btn adm-btn--ghost adm-btn--sm" href="'.h($url).'" data-adm-no-spa download>'
        .adm_icon('download',16).'<span>'.h($label).'</span></a>';
}

// Pagination as real links, so it works before any script runs and can be
// bookmarked or opened in a new tab. The current page is text, not a link.
function adm_pagination(int $page,int $pages,string $baseUrl,array $query=[]): string {
    if ($pages<2) return '';
    $link=static function(int $target) use ($baseUrl,$query): string {
        $params=$query;
        $params['page']=$target;
        return $baseUrl.'?'.http_build_query($params);
    };
    $html='<nav class="adm-pagination" aria-label="صفحه‌بندی"><span class="adm-pagination__summary">صفحهٔ '.fa($page).' از '.fa($pages).'</span><div class="adm-pagination__links">';
    $html.=$page>1
        ? '<a class="adm-pagination__btn" href="'.h($link($page-1)).'" rel="prev" aria-label="صفحهٔ قبل">'.adm_icon('chevron-right',18).'</a>'
        : '<span class="adm-pagination__btn is-disabled" aria-hidden="true">'.adm_icon('chevron-right',18).'</span>';
    $from=max(1,$page-2);
    $to=min($pages,$page+2);
    if ($from>1) $html.='<a class="adm-pagination__num" href="'.h($link(1)).'">'.fa(1).'</a>'.($from>2?'<span class="adm-pagination__gap">…</span>':'');
    for ($i=$from;$i<=$to;$i++) {
        $html.=$i===$page
            ? '<span class="adm-pagination__num is-current" aria-current="page">'.fa($i).'</span>'
            : '<a class="adm-pagination__num" href="'.h($link($i)).'">'.fa($i).'</a>';
    }
    if ($to<$pages) $html.=($to<$pages-1?'<span class="adm-pagination__gap">…</span>':'').'<a class="adm-pagination__num" href="'.h($link($pages)).'">'.fa($pages).'</a>';
    $html.=$page<$pages
        ? '<a class="adm-pagination__btn" href="'.h($link($page+1)).'" rel="next" aria-label="صفحهٔ بعد">'.adm_icon('chevron',18).'</a>'
        : '<span class="adm-pagination__btn is-disabled" aria-hidden="true">'.adm_icon('chevron',18).'</span>';
    return $html.'</div></nav>';
}

/* -------------------------------------------------------------------------
 * Filters
 * ---------------------------------------------------------------------- */

// The toolbar is a real GET form: every control writes a query parameter the
// page reads on the server, so filtering survives a reload and needs no script.
// o: action, method(get), fields(html), reset_url, submit_label, extra(hidden
//    name=>value), class, live(bool), live_target(selector). A live toolbar is
//    still a real GET form; the script only asks the same URL for the result
//    block and replaces it, so search and filters apply without a reload.
function adm_filter_toolbar(array $o): string {
    $attrs='';
    if (($o['live'] ?? false)===true) {
        $attrs.=' data-adm-live-form="1"';
        if (($o['live_target'] ?? '')!=='') $attrs.=' data-adm-live-target="'.h((string)$o['live_target']).'"';
    }
    $html='<form class="adm-filters'.(($o['class'] ?? '')!==''?' '.h((string)$o['class']):'').'" action="'.h((string)($o['action'] ?? '')).'" method="'.h((string)($o['method'] ?? 'get')).'" role="search"'.$attrs.'>';
    foreach ((array)($o['extra'] ?? []) as $name=>$value) $html.='<input type="hidden" name="'.h((string)$name).'" value="'.h((string)$value).'">';
    $html.='<div class="adm-filters__fields">'.(string)($o['fields'] ?? '').'</div>';
    $html.='<div class="adm-filters__actions">'
        .adm_btn((string)($o['submit_label'] ?? 'اعمال فیلتر'),['variant'=>'primary','icon'=>'search','type'=>'submit','class'=>'adm-filters__submit'])
        .(isset($o['reset_url']) ? adm_btn('حذف فیلترها',['variant'=>'ghost','href'=>(string)$o['reset_url'],'icon'=>'close','class'=>'adm-filters__reset']) : '')
        .'</div></form>';
    return $html;
}

function adm_search_input(string $name,string $value,string $placeholder='جستجو'): string {
    return '<label class="adm-input adm-input--search"><span class="adm-sr">'.h($placeholder).'</span>'
        .adm_icon('search',18)
        .'<input type="search" name="'.h($name).'" value="'.h($value).'" placeholder="'.h($placeholder).'" autocomplete="off" data-adm-live-input></label>';
}

// options: value=>label. An empty value is the "all" choice. The native select
// stays in the form; the script paints the menu beside it, so the control works
// with and without scripting.
function adm_select(string $name,string $value,array $options,string $label=''): string {
    $html='<div class="adm-select" data-adm-select>';
    $html.='<select name="'.h($name).'"'.($label!==''?' aria-label="'.h($label).'"':'').'>';
    foreach ($options as $optionValue=>$optionLabel) {
        $html.='<option value="'.h((string)$optionValue).'"'.((string)$optionValue===$value?' selected':'').'>'.h((string)$optionLabel).'</option>';
    }
    return $html.'</select>'.adm_icon('chevron-down',16).'</div>';
}

// A labelled select for a form. It is adm_field's sibling: same label, required
// mark and help wiring, but a real <select> with the given options.
// o: name, label, value, options(value=>label), required, help
function adm_select_field(array $o): string {
    $name=(string)$o['name'];
    $id=(string)($o['id'] ?? $name);
    $value=(string)($o['value'] ?? '');
    $required=($o['required'] ?? false)===true;
    $help=(string)($o['help'] ?? '');
    $html='<label class="adm-field" for="'.h($id).'"><span class="adm-field__label">'.h((string)($o['label'] ?? '')).($required?' <span class="adm-field__req" aria-hidden="true">*</span>':'').'</span>'
        .'<select class="adm-field__input" id="'.h($id).'" name="'.h($name).'"'.($required?' required':'').($help!==''?' aria-describedby="'.h($id).'-help"':'').'>';
    foreach ((array)$o['options'] as $optionValue=>$optionLabel) {
        $html.='<option value="'.h((string)$optionValue).'"'.((string)$optionValue===$value?' selected':'').'>'.h((string)$optionLabel).'</option>';
    }
    $html.='</select></label>';
    if ($help!=='') $html.='<p class="adm-field__help" id="'.h($id).'-help">'.h($help).'</p>';
    return $html;
}

function adm_date_range(string $fromName,string $toName,string $from,string $to): string {
    return '<div class="adm-daterange adm-daterange--compact">'
        .'<label class="adm-input adm-input--date"><span class="adm-sr">از تاریخ</span>'.adm_icon('calendar',17)
        .'<input type="date" name="'.h($fromName).'" value="'.h($from).'" aria-label="از تاریخ" dir="ltr"></label>'
        .'<span class="adm-daterange__sep" aria-hidden="true">تا</span>'
        .'<label class="adm-input adm-input--date"><span class="adm-sr">تا تاریخ</span>'.adm_icon('calendar',17)
        .'<input type="date" name="'.h($toName).'" value="'.h($to).'" aria-label="تا تاریخ" dir="ltr"></label>'
        .'</div>';
}

// o: label, name, id, type(text|date|search|tel|number), value, help, error,
//    required, placeholder, dir, autocomplete, attrs
function adm_field(array $o): string {
    $id=(string)($o['id'] ?? $o['name']);
    $error=(string)($o['error'] ?? '');
    $html='<label class="adm-field" for="'.h($id).'"><span class="adm-field__label">'.h((string)($o['label'] ?? '')).(($o['required'] ?? false)===true?' <span class="adm-field__req" aria-hidden="true">*</span>':'') .'</span>';
    $attrs='';
    foreach (($o['attrs'] ?? []) as $name=>$value) $attrs.=' '.h((string)$name).'="'.h((string)$value).'"';
    $commonAttrs=' id="'.h($id).'" name="'.h((string)$o['name']).'"'
        .(isset($o['placeholder']) ? ' placeholder="'.h((string)$o['placeholder']).'"' : '')
        .(isset($o['dir']) ? ' dir="'.h((string)$o['dir']).'"' : '')
        .(($o['required'] ?? false)===true ? ' required' : '')
        .($error!=='' ? ' aria-invalid="true" aria-describedby="'.h($id).'-error"' : (isset($o['help']) ? ' aria-describedby="'.h($id).'-help"' : ''))
        .$attrs;
    if (($o['type'] ?? 'text')==='textarea') {
        // A long free-text answer (a suspension reason, a note) needs a real
        // textarea; the same label, error and help wiring applies.
        $html.='<textarea class="adm-field__input adm-field__textarea'.($error!==''?' is-invalid':'').'"'.$commonAttrs.' rows="'.(int)($o['rows'] ?? 4).'">'.h((string)($o['value'] ?? '')).'</textarea>';
    } else {
        $html.='<input class="adm-field__input'.($error!==''?' is-invalid':'').'" type="'.h((string)($o['type'] ?? 'text')).'" value="'.h((string)($o['value'] ?? '')).'"'.$commonAttrs.'>';
    }
    $html.='</label>';
    if (isset($o['help']) && $error==='') $html.='<p class="adm-field__help" id="'.h($id).'-help">'.h((string)$o['help']).'</p>';
    if ($error!=='') $html.='<p class="adm-field__error" id="'.h($id).'-error">'.h($error).'</p>';
    return $html;
}

/* -------------------------------------------------------------------------
 * Time range
 * ---------------------------------------------------------------------- */

// A panel URL with its query string, built in one place so a link always keeps
// the parameters the page already depends on.
function adm_url(string $path,array $params=[]): string {
    $query=http_build_query(array_filter($params,static fn($v): bool => $v!==null && $v!==''));
    return url($path).($query!==''?'?'.$query:'');
}

// The range control used by the dashboard and, later, every report. Presets are
// real links, so they work with no script at all; the custom dates live in a
// normal GET form that posts back to the same page. The active preset is marked
// with aria-current, not with colour alone.
// $endpoint is the JSON route this page can refresh from without a reload. The
// script only hijacks a preset when the picker names one, so a page that has no
// endpoint (or whose tab is a server-rendered list) navigates normally.
function adm_range_picker(array $range,string $action,array $extra=[],?string $endpoint=null): string {
    $presets=admin_range_presets();
    $html='<div class="adm-range" role="group" aria-label="بازهٔ زمانی"'
        .($endpoint!==null ? ' data-adm-range-endpoint="'.h($endpoint).'"' : '').'>';
    $html.='<div class="adm-range__presets">';
    foreach ($presets as $key=>$label) {
        $isActive=(string)$range['key']===$key;
        $html.='<a class="adm-range__preset'.($isActive?' is-active':'').'" href="'.h(adm_url($action,['range'=>$key]+$extra)).'"'
            .($isActive?' aria-current="true"':'').'>'.h($label).'</a>';
    }
    $html.='</div>';
    $isCustom=(string)$range['key']==='custom';
    $html.='<details class="adm-range__custom"'.($isCustom?' open':'').'>'
        .'<summary class="adm-range__summary'.($isCustom?' is-active':'').'"'.($isCustom?' aria-current="true"':'').'>'.adm_icon('calendar',17).'<span>'.($isCustom?h((string)$range['label']):'بازهٔ سفارشی').'</span></summary>'
        .'<form class="adm-range__form" action="'.h($action).'" method="get">'
        .'<input type="hidden" name="range" value="custom">';
    foreach ($extra as $name=>$value) $html.='<input type="hidden" name="'.h((string)$name).'" value="'.h((string)$value).'">';
    $html.=adm_date_range('from','to',(string)$range['from_date'],(string)$range['to_date'])
        .adm_btn('نمایش',['variant'=>'primary','size'=>'sm','type'=>'submit'])
        .'</form></details>';
    $html.='</div>';
    if (($range['error'] ?? null)!==null) $html.='<p class="adm-range__error" role="alert">'.h((string)$range['error']).'</p>';
    return $html;
}

// The readable version of a chart's series: the same numbers, as a table. It
// sits inside the chart card's <details> and is the fallback when the script
// cannot draw, so the data is never only in a picture.
function adm_series_table(array $labels,array $values,string $valueLabel,bool $toman=false): string {
    $html='<div class="adm-mini-table-wrap"><table class="adm-mini-table"><caption>'.h($valueLabel).'</caption><thead><tr><th scope="col">روز</th><th scope="col">'.h($valueLabel).'</th></tr></thead><tbody>';
    foreach (array_values($labels) as $i=>$label) {
        $full=is_array($label) ? (string)($label['full'] ?? $label['label'] ?? '') : (string)$label;
        $value=(int)($values[$i] ?? 0);
        $html.='<tr><td>'.h($full).'</td><td>'.($toman?plan_toman($value):fa($value)).'</td></tr>';
    }
    return $html.'</tbody></table></div>';
}

/* -------------------------------------------------------------------------
 * Navigation helpers
 * ---------------------------------------------------------------------- */

function adm_breadcrumb(array $crumbs): string {
    $html='<nav class="adm-breadcrumb" aria-label="مسیر صفحه"><ol>';
    $count=count($crumbs);
    foreach (array_values($crumbs) as $i=>$crumb) {
        $label=h((string)$crumb['label']);
        $html.='<li>';
        if ($i<$count-1 && isset($crumb['path']) && $crumb['path']!==null) {
            $html.='<a href="'.h(url((string)$crumb['path'])).'">'.$label.'</a>';
        } else {
            $html.='<span aria-current="page">'.$label.'</span>';
        }
        $html.='</li>';
    }
    return $html.'</ol></nav>';
}

// Tabs are links to the page with a tab parameter, so the server renders the
// selected panel and the state survives a reload. The script upgrades them to
// in-place switching; without it, each tab is still a working link.
function adm_tabs(array $tabs,string $active,string $baseUrl,array $query=[]): string {
    $html='<div class="adm-tabs" role="tablist" aria-label="بخش‌ها">';
    foreach ($tabs as $key=>$label) {
        $params=$query;
        $params['tab']=$key;
        $isActive=$key===$active;
        $html.='<a class="adm-tabs__tab'.($isActive?' is-active':'').'" role="tab" aria-selected="'.($isActive?'true':'false').'"'
            .' href="'.h($baseUrl.'?'.http_build_query($params)).'" data-adm-tab="'.h((string)$key).'">'.h((string)$label).'</a>';
    }
    return $html.'</div>';
}

// o: id, trigger(html), menu(html), align(start|end), label
function adm_dropdown(string $id,string $triggerHtml,string $menuHtml,array $o=[]): string {
    return '<div class="adm-dropdown" data-adm-dropdown>'
        .'<button class="adm-dropdown__trigger" type="button" aria-expanded="false" aria-controls="'.h($id).'" data-adm-dropdown-trigger>'.$triggerHtml.'</button>'
        .'<div class="adm-dropdown__menu" id="'.h($id).'" role="menu" hidden data-adm-dropdown-menu>'.$menuHtml.'</div>'
        .'</div>';
}

// A native dialog: focus trapping, Escape and the backdrop come from the
// browser instead of from a script, and the form inside stays a real form.
// o: id, title, description, body(html), confirm_label, cancel_label, form_action,
//    csrf, tone, confirm_name
function adm_dialog(array $o): string {
    $id=(string)($o['id'] ?? 'dialog');
    $classes='adm-dialog'.(($o['class'] ?? '')!==''?' '.h((string)$o['class']):'');
    $html='<dialog class="'.$classes.'" id="'.h($id).'" aria-labelledby="'.h($id).'-title"'.(isset($o['description'])?' aria-describedby="'.h($id).'-desc"':'').'>';
    $html.='<form method="dialog" class="adm-dialog__close"><button type="submit" aria-label="بستن">'.adm_icon('close',18).'</button></form>';
    $html.='<div class="adm-dialog__body"><h2 class="adm-dialog__title" id="'.h($id).'-title">'.h((string)($o['title'] ?? '')).'</h2>';
    if (isset($o['description'])) $html.='<p class="adm-dialog__desc" id="'.h($id).'-desc">'.h((string)$o['description']).'</p>';
    $html.=(string)($o['body'] ?? '');
    $html.='</div>';
    if (isset($o['actions'])) {
        $html.='<div class="adm-dialog__actions">'.(string)$o['actions'].'</div>';
    } elseif (isset($o['form_action'])) {
        $html.='<form class="adm-dialog__actions" action="'.h((string)$o['form_action']).'" method="post" data-adm-dialog-form>';
        if (isset($o['csrf'])) $html.='<input type="hidden" name="csrf" value="'.h((string)$o['csrf']).'">';
        $html.='<button class="adm-btn adm-btn--ghost" type="button" data-adm-dialog-cancel>'.h((string)($o['cancel_label'] ?? 'انصراف')).'</button>';
        $html.='<button class="adm-btn adm-btn--'.h((string)($o['tone'] ?? 'danger')).'" type="submit">'.h((string)($o['confirm_label'] ?? 'تأیید')).'</button>';
        $html.='</form>';
    } else {
        $html.='<div class="adm-dialog__actions"><button class="adm-btn adm-btn--outline" type="button" data-adm-dialog-cancel>'.h((string)($o['cancel_label'] ?? 'بستن')).'</button></div>';
    }
    return $html.'</dialog>';
}

/* -------------------------------------------------------------------------
 * States
 * ---------------------------------------------------------------------- */

function adm_empty_state(string $title,string $message,string $icon='inbox',string $actionHtml=''): string {
    return '<div class="adm-empty"><span class="adm-empty__icon" aria-hidden="true">'.adm_icon($icon,24).'</span>'
        .'<p class="adm-empty__title">'.h($title).'</p><p class="adm-empty__text">'.h($message).'</p>'
        .($actionHtml!==''?'<div class="adm-empty__action">'.$actionHtml.'</div>':'').'</div>';
}

// variant: card | chart | table | text
function adm_skeleton(string $variant='card',int $count=1): string {
    $count=max(1,$count);
    $html='<div class="adm-skeleton adm-skeleton--'.h($variant).'" aria-hidden="true">';
    for ($i=0;$i<$count;$i++) {
        if ($variant==='text') $html.='<span class="adm-skeleton__line"></span>';
        elseif ($variant==='table') $html.='<div class="adm-skeleton__row"><span></span><span></span><span></span></div>';
        else $html.='<div class="adm-skeleton__block"></div>';
    }
    return $html.'</div>';
}

// A result of an action in the panel is an alert over the page, not a coloured
// strip of copy inside it. The page queues the message where it is rendered and
// the shell's toast stack draws it once, then it leaves on its own.
function adm_notice(string $text,string $tone='ok'): void {
    if (trim($text)==='') return;
    $GLOBALS['adm_toasts'][]=['text'=>$text,'tone'=>$tone==='ok'?'ok':'warn'];
}

// The single place a page announces a result. Server-queued items are drawn
// here; the script appends later ones to the same region. The region itself is
// always present so a screen reader has a live area.
function adm_toast_region(): string {
    $items='';
    foreach (($GLOBALS['adm_toasts'] ?? []) as $toast) {
        $tone=($toast['tone'] ?? 'ok')==='ok' ? 'ok' : 'warn';
        $items.='<p class="adm-toast adm-toast--'.$tone.'" data-adm-toast-auto>'.h((string)$toast['text']).'</p>';
    }
    $GLOBALS['adm_toasts']=[];
    return '<div class="adm-toasts" data-adm-toasts role="status" aria-live="polite" aria-atomic="false">'.$items.'</div>';
}

// The page-level fallback for a render error inside one card: the rest of the
// page stays usable instead of turning white.
function adm_error_state(string $title,string $message,string $retryUrl=''): string {
    return '<div class="adm-error" role="alert"><span class="adm-error__icon" aria-hidden="true">'.adm_icon('alert',22).'</span>'
        .'<div><p class="adm-error__title">'.h($title).'</p><p class="adm-error__text">'.h($message).'</p></div>'
        .($retryUrl!==''?'<a class="adm-btn adm-btn--outline adm-btn--sm" href="'.h($retryUrl).'">تلاش دوباره</a>':'')
        .'</div>';
}
