<?php
declare(strict_types=1);

/* Darecheh views.
 *
 * Two engines share one shell. Engine 1 renders its simulation result cards;
 * engine 2 renders per-decision feedback derived from the scenario's own
 * rubric. The catalogue, the eight-step journey, the form controls and the
 * summary are shared so a learner meets the same interface in every scenario.
 */

function dr_form(string $path,?array $view=null,string $action='submit'): void {
    form_start($path,'dr-form');
    echo '<input type="hidden" name="_html" value="1"><input type="hidden" name="request_key" value="'.h(bin2hex(random_bytes(16))).'">';
    if ($view) echo '<input type="hidden" name="scenario_key" value="'.h($view['scenario_key']).'"><input type="hidden" name="id" value="'.h($view['attempt_id']).'"><input type="hidden" name="revision" value="'.h($view['revision']).'"><input type="hidden" name="action" value="'.h($action).'">';
}

function dr_stage_labels(): array {
    return ['intro'=>'ورود به موقعیت','evidence'=>'جمع‌آوری اطلاعات','problem'=>'تعریف مسئله','solution'=>'ساخت راه‌حل','consequence'=>'مشاهدهٔ پیامد','feedback'=>'بازخورد آموزشی','retry'=>'بازبینی و اصلاح','transfer'=>'انتقال آموخته','transfer_feedback'=>'بازخورد انتقال','report'=>'گزارش تجربه'];
}

function dr_position(string $kind): int {
    return ['intro'=>0,'evidence'=>1,'problem'=>2,'solution'=>3,'consequence'=>4,'feedback'=>5,'retry'=>6,'transfer'=>7,'transfer_feedback'=>7,'report'=>8][$kind];
}

function dr_journey(?string $kind=null): void {
    $labels=['ورود به موقعیت','جمع‌آوری اطلاعات','تعریف مسئله','ساخت راه‌حل','مشاهدهٔ پیامد','بازخورد آموزشی','بازبینی و اصلاح','انتقال آموخته'];
    $position=$kind===null?-1:dr_position($kind);
    echo '<section class="dr-card dr-journey" aria-labelledby="dr-journey-title"><div class="dr-section-heading"><div><span class="dr-kicker">مسیر این تجربه</span><h2 id="dr-journey-title">از نشانه تا راه‌حل قابل آزمون</h2></div></div><ol class="dr-steps">';
    foreach ($labels as $index=>$label) {
        $current=$index===$position;
        $done=$position>=0 && $index<$position;
        echo '<li'.($current?' aria-current="step"':'').' class="'.($current?'is-current':($done?'is-done':($position===8?'is-finished':''))).'"><span class="dr-step-number" aria-hidden="true">'.fa($index+1).'</span><span>'.h($label).($current?'<small>اکنون اینجایی</small>':'').'</span></li>';
    }
    echo '</ol><p class="dr-footnote">این مسیر جایگاه تجربه را نشان می‌دهد، نه درصد تسلط. برگشت و بازبینی بخشی از یادگیری است.</p></section>';
}

function dr_hero(bool $compact=false): void {
    $image='/assets/noventix-floating-3d-question-marks.webp';
    echo '<header class="dr-hero'.($compact?' dr-hero-compact':'').'"><div class="dr-hero-copy"><span class="dr-kicker">دریچه · تمرین تصمیم‌گیری</span><h1>فراتر از خواندن؛ تصمیم بگیر و اثرش را ببین.</h1><p>وارد یک موقعیت واقعی‌نما شو؛ اطلاعات را جدا کن، تصمیم بگیر و پیامد انتخاب‌هایت را ببین. هیچ‌جای این مسیر جواب آماده ندارد.</p><ul class="dr-hero-facts"><li>۱۵ سناریوی مستقل</li><li>بدون تایمر و جریمهٔ سرعت</li><li>پیشرفت ذخیره می‌شود</li></ul></div><div class="dr-hero-art"><img src="'.h($image).'" alt="" width="860" height="574" decoding="async"></div></header>';
}

function dr_status_region(): void {
    // The only thing the stage writes into the page is its progress line. A
    // message about the answer itself is a timed alert over the page, so no
    // result text is printed inside the form.
    echo '<div id="dr-save-status" class="dr-message dr-message-loading" role="status" aria-live="polite" hidden><span class="dr-loading-mark" aria-hidden="true"></span><span>در حال ثبت انتخاب و آماده‌سازی مرحلهٔ بعد…</span></div>';
}

function dr_error_card(string $title,string $message,int $status,?int $id=null): void {
    echo '<section class="dr-card dr-empty dr-error" id="dr-content" tabindex="-1" role="alert"><h2>'.h($title).'</h2><p>'.h($message).'</p><div class="dr-actions">';
    linkto('dashboard/darycheh','بازگشت به فهرست دریچه','btn dr-button dr-button-primary');
    if ($id!==null && $status!==404) linkto('dashboard/darycheh/'.$id,'بارگذاری دوباره','btn dr-button dr-button-secondary');
    echo '</div></section>';
}

/* ---------- Engine 1 result cards (the order pipeline) ------------------ */
function dr_render_results(array $view): void {
    $operations=['duplicate'=>'بررسی سابقه','validate'=>'اعتبارسنجی تعداد','capacity'=>'کنترل ظرفیت','reserve'=>'ثبت رزرو','remember'=>'ثبت نتیجه'];
    $statuses=['reserved'=>'ثبت شد','rejected'=>'رد شد','pending'=>'روند بدون نتیجه پایان یافت'];
    if (isset($view['main'])) {
        $main=$view['main'];
        echo '<section class="dr-results" aria-labelledby="dr-results-title"><div class="dr-section-heading"><div><span class="dr-kicker">انتخاب تو، پیامد واقعی در شبیه‌سازی</span><h3 id="dr-results-title">نتایج اجرای '.fa($view['round']).'</h3></div><span class="dr-score-pill">'.fa($main['score']).' از ۱۶</span></div><div class="dr-test-grid">';
        foreach ($main['tests'] as $key=>$test) {
            echo '<article class="dr-test '.($test['passed']?'is-success':'needs-review').'"><div class="dr-test-heading"><span class="dr-test-id">'.h(strtoupper($key)).'</span><span class="dr-outcome '.($test['passed']?'dr-outcome-success':'dr-outcome-review').'">'.($test['passed']?'معیار برقرار است':'نیازمند اصلاح').'</span></div><h4>'.h($test['label']).'</h4>';
            if (isset($view['predictions'][$key])) echo '<p class="dr-prediction">پیش‌بینی تو: '.h($view['predictions'][$key]).'</p>';
            echo '<dl class="dr-test-facts"><div><dt>ظرفیت نهایی</dt><dd>'.fa($test['final']['capacity']).'</dd></div><div><dt>تعداد رزرو</dt><dd>'.fa($test['final']['reservations']).'</dd></div></dl><p class="dr-test-result">'.h($statuses[$test['final']['status']]).($test['final']['replayed']?'؛ نتیجهٔ درخواست قبلی بازگردانده شد.':'').'</p>';
            if (!$test['passed']) echo '<p class="dr-review-note">این خروجی با معیار پذیرش سازگار نیست. ردگیری را باز کن و ترتیب کنترل‌ها را پیش از تغییر ظرفیت بررسی کن.</p>';
            echo '<details class="dr-trace"><summary>ردگیری این تست</summary><ol>';
            foreach ($test['trace'] as $event) echo '<li><span><bdi>'.h($event['request']).'</bdi> · '.h($operations[$event['operation']]).'</span><small>پیش از عمل: ظرفیت '.fa($event['capacity']).'، رزرو '.fa($event['reservations']).'</small></li>';
            echo '</ol></details></article>';
        }
        echo '</div><p class="dr-footnote">نتایج، اجرای روند انتخابی تو هستند. پس از اصلاح، همهٔ تست‌ها دوباره اجرا می‌شوند؛ نه فقط تست ناموفق.</p></section>';
    }
    if (isset($view['transfer'])) {
        $transfer=$view['transfer'];
        echo '<section class="dr-transfer-result" aria-labelledby="dr-transfer-title"><div class="dr-section-heading"><h3 id="dr-transfer-title">همان اصل، در موقعیتی تازه</h3><span class="dr-score-pill">'.fa($transfer['score']).' از ۴</span></div><p>'.($transfer['is_independent']?'این بسته پیش از ارسال پاسخ افشاشده نداشت.':'این بسته قبلاً دیده شده است؛ این نتیجه شاهد مستقل تازه نیست.').'</p><p>اصل قابل انتقال: درخواست تکراری را پیش از تغییر موجودی تشخیص بده و ورودی نامعتبر و موجودی ناکافی را بیازما.</p><p>موجودی صحیح این بسته: <strong>'.fa($transfer['expected']['remaining']).'</strong></p></section>';
    }
}

/* ---------- Shared form controls ---------------------------------------- */
function dr_render_fields(array $view): void {
    $stage=$view['stage']; $answers=$view['answers'][$stage['kind']] ?? [];
    foreach ($stage['fields'] as $key=>$field) {
        $id='dr-field-'.$key;
        $navigation=($field['navigation'] ?? false)===true;
        echo '<fieldset class="dr-fieldset" id="'.h($id).'" data-dr-kind="'.h($field['kind']).'"'.($field['kind']!=='single'?' data-dr-min="'.h($field['min']).'" data-dr-max="'.h($field['max']).'"':'').'><legend>'.h($field['label']).'</legend>';
        if ($field['kind']==='order') {
            echo '<p class="dr-field-help">هر کارت فقط یک‌بار. ترتیب با انتخاب گام‌ها مشخص می‌شود؛ نیازی به کشیدن کارت‌ها نیست.</p><div class="dr-order-list">';
            for ($position=0;$position<$field['max'];$position++) {
                echo '<label class="dr-order-row"><span class="dr-order-number">'.fa($position+1).'</span><span class="dr-order-label">گام '.fa($position+1).'<select name="payload['.h($key).'][]" aria-describedby="dr-order-help"><option value="">حذف این گام</option>';
                foreach ($field['options'] as $value=>$option) {
                    $label=is_string($option) ? $option : $option['label'];
                    echo '<option value="'.h($value).'"'.(($answers[$key][$position] ?? '')===(string)$value?' selected':'').'>'.h($label).'</option>';
                }
                echo '</select></span></label>';
            }
            echo '</div><p id="dr-order-help" class="dr-field-help">حذف یک گام مجاز است تا پیامدش را ببینی؛ تکرار همان کارت مجاز نیست.</p>';
        } else {
            if ($field['kind']==='multi') echo '<p class="dr-field-help">'.fa($field['min']).' گزینه انتخاب کن؛ انتخاب و تفسیر شاهد ارزیابی می‌شود.</p>';
            echo '<div class="dr-choice-grid'.($navigation?' dr-choice-grid-inline':'').'">';
            foreach ($field['options'] as $value=>$option) {
                $value=(string)$value; $multi=$field['kind']==='multi';
                $label=is_string($option) ? $option : $option['label'];
                $checked=$multi?in_array($value,$answers[$key] ?? [],true):($answers[$key] ?? '')===$value;
                echo '<label class="dr-choice"><input type="'.($multi?'checkbox':'radio').'" name="payload['.h($key).']'.($multi?'[]':'').'" value="'.h($value).'"'.($checked?' checked':'').($multi?'':' required').'><span>'.h($label).'</span></label>';
            }
            echo '</div>';
        }
        echo '</fieldset>';
    }
}

function dr_skill_cards(array $skills): void {
    echo '<div class="dr-progress-grid">';
    foreach ($skills as $skill) {
        echo '<article class="dr-progress-card"><h3>'.h($skill['label']).'</h3><p>'.h($skill['description']).'</p>';
        if ($skill['status']==='not_assessed') echo '<p class="dr-state dr-state-idle">هنوز ارزیابی نشده</p><p class="dr-footnote">شواهد کافی ثبت نشده است؛ بازدید و تکمیل مرحله به‌تنهایی نمره ندارد.</p>';
        else {
            echo '<p class="dr-state '.($skill['level']==='strength'?'dr-state-good':'dr-state-warn').'">'.($skill['level']==='strength'?'نقطهٔ قوت در این تجربه':'نیازمند تمرین').' · '.fa($skill['score']).' از ۴</p><p class="dr-footnote">'.fa($skill['passed_criteria']).' معیار از '.fa($skill['total_criteria']).' برقرار است؛ این امتیاز اعلام تسلط نیست.</p><details><summary>دلیل این بازخورد و معیارها</summary><ul>';
            foreach ($skill['evidence'] as $item) echo '<li>'.h($item['label']).' — '.($item['passed']?'در پاسخ ثبت‌شده برقرار بود':'در پاسخ ثبت‌شده برقرار نبود؛ این بخش را بازبینی کن').'</li>';
            echo '</ul></details>';
        }
        echo '</article>';
    }
    echo '</div>';
}

function dr_summary(array $summary): void {
    $endings=['independent'=>'شاهد عملکرد مستقل','supported'=>'تکمیل با پشتیبانی','needs_practice'=>'پایان تجربه؛ یک فرصت برای تمرین بیشتر','needs_fresh_evidence'=>'تمرین موفق؛ شاهد مستقل تازه لازم است'];
    $labels=['evidence'=>'تشخیص شواهد','problem'=>'تعریف مسئله','algorithm'=>'روند منطقی','testing'=>'آزمودن','transfer'=>'انتقال آموخته'];
    echo '<section class="dr-summary" aria-labelledby="dr-summary-title"><span class="dr-kicker">گزارش این تجربه</span><h3 id="dr-summary-title">'.h($endings[$summary['ending']]).'</h3><div class="dr-summary-score"><strong>'.fa($summary['score']).'</strong><span>از ۲۰ امتیاز قابل مشاهده</span></div><div class="dr-skill-grid">';
    foreach ($summary['dimensions'] as $dimension=>$score) echo '<div class="dr-skill"><label for="dr-skill-'.h($dimension).'">'.h($labels[$dimension]).'<span>'.fa($score).' از ۴</span></label><meter id="dr-skill-'.h($dimension).'" min="0" max="4" value="'.h($score).'">'.fa($score).' از ۴</meter></div>';
    echo '</div><p>قبولی فقط به مجموع نمره وابسته نیست؛ حداقل هر بُعد، تست‌های حیاتی و انتقال مستقل نیز لازم‌اند. این نتیجه تضمین تسلط یا حرفه‌ای‌شدن نیست.</p></section>';
    if (!empty($summary['skills'])) {
        echo '<section class="dr-results"><h3>مهارت‌ها بر اساس عملکرد همین تلاش</h3><p>مهارت‌ها از معیارهای مشترک استفاده می‌کنند؛ امتیاز آن‌ها با هم جمع نمی‌شود. '.($summary['is_independent']?'این تلاش بدون راهنمایی تکمیل شده است.':'این تلاش شاهد تسلط مستقل نیست؛ سابقهٔ راهنمایی و مشاهدهٔ پاسخ حفظ شده است.').'</p>';
        dr_skill_cards($summary['skills']); echo '</section>';
    }
}

/* ---------- Engine 2: per-decision feedback ----------------------------- */
function dr2_feedback_html(mixed $feedback): string {
    if (is_string($feedback)) return $feedback==='' ? '' : '<p class="dr-decision-feedback">'.h($feedback).'</p>';
    if (!is_array($feedback) || $feedback===[]) return '';
    $html='<ul class="dr-feedback-list">';
    foreach ($feedback as $part) {
        if (isset($part['position'])) {
            $state=$part['passed']?'dr-fb-good':'dr-fb-bad';
            $html.='<li class="'.$state.'"><span class="dr-fb-mark" aria-hidden="true">'.($part['passed']?'✓':'✕').'</span><div><strong>گام '.fa($part['position']).'</strong><span>انتظار: '.h($part['expected']).($part['actual']!==null?' · انتخاب تو: '.h($part['actual']):' · این گام خالی ماند').'</span></div></li>';
            continue;
        }
        $state=$part['correct']&&$part['selected']?'dr-fb-good':(!$part['selected']&&$part['correct']?'dr-fb-miss':(!$part['correct']&&$part['selected']?'dr-fb-bad':'dr-fb-neutral'));
        $mark=$part['correct']&&$part['selected']?'✓':($part['selected']?'✕':'•');
        $note=$part['feedback']!==''?$part['feedback']:($part['correct']?'این شاهد مرتبط بود.':'این مورد به تشخیص مسئله کمک نمی‌کرد.');
        $html.='<li class="'.$state.'"><span class="dr-fb-mark" aria-hidden="true">'.$mark.'</span><div><strong>'.h($part['label']).'</strong><span>'.h($note).'</span></div></li>';
    }
    return $html.'</ul>';
}

function dr2_render_criteria(array $result,string $heading): void {
    $states=['good'=>'درست','partial'=>'ناقص','bad'=>'نامناسب'];
    echo '<section class="dr-results" aria-labelledby="'.h($heading).'-title"><div class="dr-section-heading"><div><span class="dr-kicker">ارزیابی بر اساس پاسخ ثبت‌شدهٔ خودت</span><h3 id="'.h($heading).'-title">'.($heading==='transfer'?'همان اصل، در موقعیتی تازه':'نتیجهٔ تصمیم‌ها').'</h3></div><span class="dr-score-pill">'.fa($result['percent']).'٪ · '.fa($result['score']).' از '.fa($result['max_score']).'</span></div><div class="dr-decision-grid">';
    foreach ($result['criteria'] as $criterion) {
        $state=$criterion['passed']?'good':($criterion['score']>0?'partial':'bad');
        echo '<article class="dr-decision is-'.$state.'"><div class="dr-decision-head"><h4>'.h($criterion['label']).'</h4><span class="dr-outcome '.($state==='good'?'dr-outcome-success':'dr-outcome-review').'">'.$states[$state].'</span></div><p class="dr-decision-score">'.fa($criterion['score']).' از '.fa($criterion['max_score']).'</p>'.dr2_feedback_html($criterion['feedback']).'</article>';
    }
    echo '</div></section>';
}

function dr2_render_results(array $view): void {
    if (isset($view['main'])) dr2_render_criteria($view['main'],'main');
    if (isset($view['transfer'])) {
        $transfer=$view['transfer'];
        echo '<section class="dr-transfer-result"><div class="dr-section-heading"><h3>انتقال آموخته</h3><span class="dr-score-pill">'.fa($transfer['percent']).'٪</span></div><p>'.($transfer['is_independent']?'این بسته پیش از ارسال پاسخ افشاشده نداشت.':'این بسته قبلاً دیده شده است؛ این نتیجه شاهد مستقل تازه نیست.').'</p></section>';
        dr2_render_criteria($transfer,'transfer');
    }
}

function dr2_summary(array $summary): void {
    $endings=['independent'=>'شاهد عملکرد مستقل','supported'=>'تکمیل با پشتیبانی','needs_practice'=>'پایان تجربه؛ یک فرصت برای تمرین بیشتر','needs_fresh_evidence'=>'تمرین موفق؛ شاهد مستقل تازه لازم است'];
    $labels=['evidence'=>'تشخیص شواهد','problem'=>'تعریف مسئله','solution'=>'طراحی راه‌حل','testing'=>'تحلیل پیامد','transfer'=>'انتقال آموخته'];
    echo '<section class="dr-summary" aria-labelledby="dr-summary-title"><span class="dr-kicker">گزارش این تجربه</span><h3 id="dr-summary-title">'.h($endings[$summary['ending']]).'</h3><div class="dr-summary-score"><strong>'.fa($summary['percent']).'٪</strong><span>'.fa($summary['score']).' از '.fa($summary['max_score']).' تصمیم درست</span></div><div class="dr-skill-grid">';
    foreach ($summary['dimensions'] as $dimension=>$points) {
        $max=(int)($summary['dimension_max'][$dimension] ?? 0);
        $percent=$max>0?(int)round(($points/$max)*100):0;
        echo '<div class="dr-skill"><label for="dr-skill-'.h($dimension).'">'.h($labels[$dimension] ?? $dimension).'<span>'.fa($points).' از '.fa($max).'</span></label><meter id="dr-skill-'.h($dimension).'" min="0" max="'.h((string)max(1,$max)).'" value="'.h((string)$points).'">'.fa($percent).'٪</meter></div>';
    }
    echo '</div><p>قبولی به مجموع درصد، معیارهای حیاتی و انتقال مستقل وابسته است. این نتیجه تضمین تسلط یا حرفه‌ای‌شدن نیست.</p></section>';
    if (!empty($summary['skills'])) {
        echo '<section class="dr-results"><h3>مهارت‌ها بر اساس عملکرد همین تلاش</h3><p>مهارت‌ها از معیارهای مشترک استفاده می‌کنند؛ امتیاز آن‌ها با هم جمع نمی‌شود. '.($summary['is_independent']?'این تلاش بدون راهنمایی تکمیل شده است.':'این تلاش شاهد تسلط مستقل نیست؛ سابقهٔ راهنمایی و مشاهدهٔ پاسخ حفظ شده است.').'</p>';
        dr_skill_cards($summary['skills']); echo '</section>';
    }
}

/* ---------- Learner overview -------------------------------------------- */
function dr_learner_overview(int $userId): array {
    $rows=q('SELECT t.id,t.scenario_key,t.status,t.attempt_no,t.updated_at,e.scope,e.result_json FROM darycheh_attempts t LEFT JOIN darycheh_evaluations e ON e.attempt_id=t.id WHERE t.user_id=? ORDER BY t.id',[$userId])->fetchAll();
    $overview=[];
    foreach ($rows as $row) {
        $key=$row['scenario_key'];
        $item=$overview[$key] ?? ['attempts'=>0,'in_progress'=>null,'last_completed'=>null,'completed'=>0,'best_percent'=>null,'last_attempt'=>null];
        if ($row['status']==='in_progress') $item['in_progress']=(int)$row['id'];
        if ($row['status']==='completed') { $item['completed']++; $item['last_completed']=(int)$row['id']; }
        $item['last_attempt']=(int)$row['id'];
        if ($row['scope']==='summary' && is_string($row['result_json'])) {
            try {
                $result=json_decode($row['result_json'],true,32,JSON_THROW_ON_ERROR);
                $percent=isset($result['percent']) ? (int)$result['percent'] : (isset($result['score'],$result['max_score']) && $result['max_score']>0 ? (int)round($result['score']/$result['max_score']*100) : null);
                if ($percent!==null && ($item['best_percent']===null || $percent>$item['best_percent'])) $item['best_percent']=$percent;
            } catch (JsonException $e) { /* an unreadable row never breaks the catalogue */ }
        }
        $overview[$key]=$item;
    }
    $counts=[];
    foreach (q('SELECT scenario_key,COUNT(*) AS total FROM darycheh_attempts WHERE user_id=? GROUP BY scenario_key',[$userId])->fetchAll() as $row) $counts[$row['scenario_key']]=(int)$row['total'];
    foreach ($overview as $key=>$item) $overview[$key]['attempts']=$counts[$key] ?? 0;
    return $overview;
}

function dr_difficulty_label(int $difficulty): string {
    return [1=>'سطح پایه',2=>'سطح میانی',3=>'سطح پیشرفته'][$difficulty] ?? 'سطح پایه';
}

function dr_scenario_grid(array $scenarios,array $overview): void {
    echo '<div class="dr-scenario-grid">';
    foreach ($scenarios as $scenario) {
        $state=$overview[$scenario['scenario_key']] ?? null;
        $status=$state===null?'new':($state['in_progress']!==null?'active':($state['completed']>0?'done':'new'));
        $statusLabel=['new'=>'شروع‌نشده','active'=>'در حال انجام','done'=>'تجربه‌شده'][$status];
        $href=$state!==null && $state['in_progress']!==null ? 'dashboard/darycheh/'.$state['in_progress'] : '';
        echo '<article class="dr-scenario dr-scenario-'.$status.'" data-dr-difficulty="'.h((string)$scenario['difficulty']).'"><div class="dr-scenario-top"><span class="dr-tier">'.h(dr_difficulty_label($scenario['difficulty'])).'</span><span class="dr-state dr-state-'.($status==='active'?'run':($status==='done'?'good':'idle')).'">'.h($statusLabel).'</span></div><h3>'.h($scenario['title']).'</h3><p>'.h($scenario['summary']).'</p><div class="dr-scenario-meta"><span>'.h($scenario['duration']).'</span>'.($state!==null && $state['best_percent']!==null?'<span>بهترین نتیجه: '.fa($state['best_percent']).'٪</span>':'').'</div>';
        if ($href!=='') linkto($href,'ادامهٔ تجربه','btn dr-button dr-button-primary dr-scenario-cta');
        else {
            dr_form('darycheh/start');
            echo '<input type="hidden" name="scenario_key" value="'.h($scenario['scenario_key']).'"><button class="btn dr-button '.($status==='done'?'dr-button-secondary':'dr-button-primary').' dr-scenario-cta" type="submit">'.($status==='done'?'تجربهٔ دوباره':'شروع این سناریو').'</button></form>';
        }
        echo '</article>';
    }
    echo '</div>';
}

function dr_landing(array $u): void {
    $history=q('SELECT id,attempt_no,scenario_key,status,current_step_key,updated_at FROM darycheh_attempts WHERE user_id=? ORDER BY id DESC LIMIT 50',[(int)$u['id']])->fetchAll();
    $overview=dr_learner_overview((int)$u['id']);
    $active=null;
    foreach ($history as $row) if ($row['status']==='in_progress') { $active=$row; break; }
    $scenarios=[]; $availabilityError=null; $titles=[];
    try { $scenarios=dr_available_scenarios(); foreach ($scenarios as $card) $titles[$card['scenario_key']]=$card['title']; }
    catch (DarychehError $e) { $availabilityError=$e->getMessage(); }
    $done=0; $started=0;
    foreach ($overview as $item) { if ($item['completed']>0) $done++; if ($item['attempts']>0) $started++; }
    dr_hero();

    echo '<div class="dr-home-grid"><section class="dr-card dr-feature" aria-labelledby="dr-feature-title">';
    if ($active) {
        $labels=dr_stage_labels();
        echo '<span class="dr-kicker">تجربهٔ نیمه‌کاره</span><h2 id="dr-feature-title">از همان‌جا که بودی ادامه بده.</h2><p>تلاش '.fa($active['attempt_no']).' · '.h($labels[$active['current_step_key']] ?? 'مرحلهٔ ذخیره‌شده').'</p><p>تصمیم‌های ثبت‌شده در حساب تو مانده‌اند؛ ادامه به شروع تازه نیاز ندارد.</p><div class="dr-actions">';
        linkto('dashboard/darycheh/'.$active['id'],'ادامهٔ تجربهٔ ذخیره‌شده','btn dr-button dr-button-primary');
        echo '</div>';
    } else {
        echo '<span class="dr-kicker">از اینجا شروع کن</span><h2 id="dr-feature-title">یک مسئله انتخاب کن، نه یک درس.</h2><p>'.($scenarios?'سناریوها از سطح پایه شروع می‌شوند و به تصمیم‌گیری چندمرحله‌ای می‌رسند. هر سناریو یک موقعیت مستقل با معیارهای خودش است.':'وقتی سناریوی معتبری منتشر شود، شروع آن از همین‌جا امکان‌پذیر است.').'</p><ul class="dr-feature-facts"><li>'.fa($started).' تجربهٔ شروع‌شده</li><li>'.fa($done).' تجربهٔ تکمیل‌شده</li><li>ذخیره در حساب فعلی</li></ul>';
        if ($scenarios) { echo '<div class="dr-actions">'; linkto('#dr-catalogue','دیدن فهرست سناریوها','btn dr-button dr-button-primary'); echo '</div>'; }
    }
    echo '</section><aside class="dr-card dr-principles"><span class="dr-kicker">در این سوی دریچه</span><h2>جواب آماده کافی نیست.</h2><ol><li><strong>ببین</strong><span>نشانه را از فرضیه جدا کن.</span></li><li><strong>بساز</strong><span>تصمیمت را به یک برنامه تبدیل کن.</span></li><li><strong>بیازما</strong><span>پیامد را ببین و راهت را اصلاح کن.</span></li></ol><p class="dr-footnote">پیشرفت از عملکرد تو می‌آید؛ نه از تعداد کلیک یا زمان حضور.</p></aside></div>';

    echo '<section class="dr-card dr-catalogue" id="dr-catalogue" aria-labelledby="dr-catalogue-title"><div class="dr-section-heading"><div><span class="dr-kicker">فهرست سناریوها</span><h2 id="dr-catalogue-title">'.($scenarios?fa(count($scenarios)).' موقعیت برای تمرین تصمیم‌گیری':'فهرست در دسترس نیست').'</h2></div><p class="dr-catalogue-note">'.($scenarios?'ترتیب فهرست، مسیر پیشنهادی یادگیری است. هر سناریو مستقل است و معیارهای ارزیابی خودش را دارد.':'').'</p></div>';
    if ($availabilityError) echo '<p class="dr-message dr-message-error" role="alert">'.h($availabilityError).'</p>';
    elseif ($scenarios) dr_scenario_grid($scenarios,$overview);
    else echo '<div class="dr-empty"><h3>هنوز سناریویی منتشر نشده است.</h3><p>تجربه‌های قبلی، در صورت وجود، از تاریخچهٔ پایین صفحه در دسترس‌اند.</p></div>';
    echo '</section>';

    echo '<section class="dr-card" aria-labelledby="dr-history-title"><div class="dr-section-heading"><div><span class="dr-kicker">تجربه‌های تو</span><h2 id="dr-history-title">هر تلاش، بخشی از مسیر</h2></div><span class="dr-state dr-state-idle">خصوصی</span></div>';
    if (!$history) echo '<div class="dr-empty"><h3>هنوز قدم اول را ثبت نکرده‌ای.</h3><p>با شروع اولین تجربه، تصمیم‌ها، بازخوردها و گزارش تو اینجا در دسترس خواهند بود.</p></div>';
    else {
        $labels=dr_stage_labels(); $statuses=['in_progress'=>'در حال انجام','completed'=>'گزارش آماده','abandoned'=>'کنارگذاشته‌شده'];
        echo '<ul class="dr-history">';
        foreach ($history as $row) {
            $title=$titles[$row['scenario_key']] ?? 'سناریوی دریچه';
            echo '<li><div><span class="dr-history-number">'.fa($row['attempt_no']).'</span><div><strong>'.h($title).'</strong><span>'.h($statuses[$row['status']]).' · '.h($labels[$row['current_step_key']] ?? 'وضعیت ذخیره‌شده').'</span></div></div>';
            linkto('dashboard/darycheh/'.$row['id'],$row['status']==='in_progress'?'ادامهٔ تجربه':($row['status']==='completed'?'مشاهدهٔ گزارش':'مرور تلاش'),'dr-history-link');
            echo '</li>';
        }
        echo '</ul><p class="dr-footnote">حداکثر ۵۰ تجربهٔ اخیر نمایش داده می‌شود. شروع مجدد، تاریخچه و سابقهٔ مشاهدهٔ پاسخ را پاک نمی‌کند.</p>';
    }
    echo '</section>';

    $progress=dr_progress((int)$u['id']);
    foreach ($progress['skill_groups'] as $skillGroup) {
        echo '<section class="dr-card"><h2>مهارت‌ها؛ نقاط قوت و فرصت تمرین</h2><p>امتیاز آخرین گزارش در این نسخهٔ ارزیابی نمایش داده می‌شود؛ پایان سناریو با تسلط یکسان نیست. نسخه‌های مختلف با هم جمع نمی‌شوند.</p>';
        dr_skill_cards(array_map(static fn($history)=>$history['last'],$skillGroup));
        foreach ($skillGroup as $historyItem) if (isset($historyItem['last']['attempt_id'])) {
            echo '<p class="dr-footnote">اولین، بهترین و آخرین امتیازِ '.h($historyItem['last']['label']).': '.fa($historyItem['first']['score']).'، '.fa($historyItem['best']['score']).'، '.fa($historyItem['last']['score']).'</p>';
            linkto('dashboard/darycheh/'.$historyItem['last']['attempt_id'],'مشاهدهٔ گزارش و تصمیم‌های این مهارت','dr-inline-link');
        }
        echo '</section>';
    }
}

/* ---------- Experience shell -------------------------------------------- */
function dr_experience_header(array $view): void {
    $statusLabel=$view['status']==='completed'?'تجربه پایان یافته':($view['status']==='abandoned'?'فقط مرور':'در حال تجربه');
    echo '<header class="dr-experience-header"><div><span class="dr-kicker">دریچه · تجربهٔ تصمیم‌گیری</span><h1>'.h($view['title']).'</h1>'.(($view['tagline'] ?? '')!==''?'<p class="dr-experience-summary">'.h($view['tagline']).'</p>':'').'</div><span class="dr-state '.($view['status']==='in_progress'?'dr-state-run':'dr-state-idle').'">'.h($statusLabel).'</span></header>';
}

function dr_aside(array $view): void {
    echo '<aside class="dr-side"><section class="dr-card dr-context"><span class="dr-kicker">پروندهٔ موقعیت</span><h2>پیش از راه‌حل، مسئله را ببین.</h2><p>'.h($view['context']).'</p>';
    if (isset($view['duration'])) echo '<dl><div><dt>زمان تقریبی</dt><dd>'.h($view['duration']).'</dd></div><div><dt>سطح</dt><dd>'.h(dr_difficulty_label((int)$view['difficulty'])).'</dd></div></dl>';
    echo '<p class="dr-footnote">این یک شبیه‌سازی آموزشی است؛ تصمیم‌های ثبت‌شده ارزیابی می‌شوند، نه یک سامانهٔ واقعی.</p></section>';
    if ($view['status']!=='abandoned') {
        echo '<details class="dr-card dr-restart"><summary>شروع یک تلاش تازه</summary><p>شروع مجدد، تلاش فعال را کنار می‌گذارد؛ تاریخچه و سابقهٔ مشاهدهٔ پاسخ باقی می‌مانند.</p>';
        dr_form('darycheh/restart',$view); echo '<button class="btn dr-button dr-button-secondary" type="submit">تأیید شروع مجدد</button></form></details>';
    }
    echo '<p class="dr-footnote dr-private-note">پیشرفت این تجربه خصوصی است و در پروفایل عمومی نمایش داده نمی‌شود.</p></aside>';
}

function dr_hint_and_form(array $view,string $submitLabel): void {
    if ($view['status']!=='in_progress') return;
    dr_form('darycheh/act',$view); dr_render_fields($view);
    echo '<div class="dr-form-footer"><button class="btn dr-button dr-button-primary" type="submit">'.h($submitLabel).'</button><p id="dr-edit-status" class="dr-footnote" aria-live="polite">فقط انتخاب‌های ارسال و تأییدشده ذخیره می‌شوند.</p></div></form>';
    if (in_array($view['stage']['kind'],['solution','feedback','retry'],true) && $view['help_level']<3) {
        dr_form('darycheh/act',$view,'hint'); echo '<button class="btn dr-button dr-button-secondary" type="submit">دریافت راهنمایی · در گزارش ثبت می‌شود</button></form>';
    }
}

function dr1_experience(array $view): void {
    $stage=$view['stage'];
    dr_experience_header($view);
    dr_journey($stage['kind']);
    echo '<div class="dr-workspace"><section class="dr-card dr-stage" id="dr-content" tabindex="-1" aria-labelledby="dr-stage-title"><div class="dr-stage-meta"><span>تلاش '.fa($view['attempt_no']).'</span><span>'.($stage['kind']==='report'?'پس از عبور':'گام '.fa(min(8,dr_position($stage['kind'])+1)).' از ۸').'</span></div><h2 id="dr-stage-title">'.h($stage['title']).'</h2><p class="dr-stage-intro">'.h($stage['text']).'</p>';
    if (isset($view['bundle'])) echo '<div class="dr-situation"><span class="dr-kicker">موقعیت تازه / '.h($view['bundle']['label']).'</span><p>'.h($view['bundle']['text']).'</p>'.($view['bundle']['previously_exposed']?'<p class="dr-footnote">این بسته قبلاً پاسخ داده شده و برای تمرین است؛ شاهد مستقل تازه محسوب نمی‌شود.</p>':'').'</div>';
    if ($view['hint']) echo '<div class="dr-message dr-message-hint" role="status"><strong>راهنمایی ثبت‌شده</strong><p>'.h($view['hint']).'</p></div>';
    if (isset($view['summary'])) {
        dr_summary($view['summary']);
        echo '<section class="dr-results"><h3>از تحلیل به نمونهٔ عملی</h3><p>با تصمیم‌های همین تلاش، یک پروژهٔ پایتون و مشخصات فنی بساز. چهار معیار روشن، نتیجهٔ واقعی و دلیل رد یا پذیرش هر آزمون را نشان می‌دهند.</p><p class="dr-footnote">هر بار ساخت، یک پروژهٔ تازه از سهمیهٔ میزکار ایجاد می‌کند. اجرا به در دسترس بودن اجرای ایزولهٔ فعلی وابسته است.</p>';
        dr_form('darycheh/build',$view);
        echo '<button class="btn dr-button dr-button-primary" type="submit">ساخت پروژهٔ عملی تازه در میزکار</button></form>';
        linkto('dashboard/workspace','پروژه‌های ذخیره‌شدهٔ من','dr-inline-link');
        echo '</section>';
    }
    if (in_array($stage['kind'],['feedback','transfer_feedback'],true)) dr_render_results($view);
    dr_hint_and_form($view,$stage['kind']==='consequence'?'ثبت پیش‌بینی و اجرای تست‌ها':($stage['kind']==='intro'?'ورود به موقعیت':($stage['kind']==='transfer_feedback'?'ثبت گام بعد':'ثبت و ادامه')));
    if (!in_array($stage['kind'],['feedback','transfer_feedback'],true) && (isset($view['main']) || isset($view['transfer']))) { echo '<details class="dr-recap"><summary>مرور پیامدها و شواهد این تلاش</summary>'; dr_render_results($view); echo '</details>'; }
    echo '</section>'; dr_aside($view); echo '</div>';
}

function dr2_experience(array $view): void {
    $stage=$view['stage'];
    dr_experience_header($view);
    dr_journey($stage['kind']);
    echo '<div class="dr-workspace"><section class="dr-card dr-stage" id="dr-content" tabindex="-1" aria-labelledby="dr-stage-title"><div class="dr-stage-meta"><span>تلاش '.fa($view['attempt_no']).'</span><span>'.($stage['kind']==='report'?'پس از عبور':'گام '.fa(min(8,dr_position($stage['kind'])+1)).' از ۸').'</span></div><h2 id="dr-stage-title">'.h($stage['title']).'</h2><p class="dr-stage-intro">'.h($stage['text']).'</p>';
    if (isset($view['bundle'])) echo '<div class="dr-situation"><span class="dr-kicker">موقعیت تازه / '.h($view['bundle']['label']).'</span><p>'.h($view['bundle']['text']).'</p>'.($view['bundle']['previously_exposed']?'<p class="dr-footnote">این بسته قبلاً پاسخ داده شده و برای تمرین است؛ شاهد مستقل تازه محسوب نمی‌شود.</p>':'').'</div>';
    if ($view['hint']) echo '<div class="dr-message dr-message-hint" role="status"><strong>راهنمایی ثبت‌شده</strong><p>'.h($view['hint']).'</p></div>';
    if (isset($view['summary'])) dr2_summary($view['summary']);
    if (in_array($stage['kind'],['feedback','transfer_feedback'],true)) dr2_render_results($view);
    dr_hint_and_form($view,$stage['kind']==='consequence'?'ثبت تصمیم و دیدن پیامد':($stage['kind']==='intro'?'ورود به موقعیت':($stage['kind']==='transfer_feedback'?'ثبت گام بعد':'ثبت و ادامه')));
    if (!in_array($stage['kind'],['feedback','transfer_feedback'],true) && (isset($view['main']) || isset($view['transfer']))) { echo '<details class="dr-recap"><summary>مرور پیامدها و شواهد این تلاش</summary>'; dr2_render_results($view); echo '</details>'; }
    echo '</section>'; dr_aside($view); echo '</div>';
}

function dr_page(array $u,?int $id): void {
    echo '<main class="panel-content dr-page" id="dr-main"><a class="dr-skip-link" href="#dr-content">رفتن به محتوای دریچه</a>';
    dr_status_region();
    if ($id===null) { echo '<div id="dr-content" tabindex="-1">'; dr_landing($u); echo '</div></main>'; return; }
    try { $view=dr_view((int)$u['id'],$id); }
    catch (DarychehError $e) { http_response_code($e->status); dr_error_card($e->status===404?'تجربه پیدا نشد':'این تجربه فعلاً قابل ادامه نیست',$e->getMessage(),$e->status,$id); echo '</main>'; return; }
    if (($view['engine'] ?? '1')==='2') dr2_experience($view); else dr1_experience($view);
    echo '</main>';
}
