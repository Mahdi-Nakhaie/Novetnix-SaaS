<?php
declare(strict_types=1);

/* Engine 2 — the declarative scenario engine.
 *
 * Engine 1 is a single simulation of an order pipeline: five fixed operations,
 * four fixed tests and one fixed rubric. It stays untouched so every attempt
 * already stored against a 1.x release keeps working. Engine 2 generalises the
 * same eight-step learning journey to any decision problem: each step declares
 * its own fields, every option carries its own score and feedback, and the
 * rubric is derived from those fields instead of being hard-coded.
 *
 * The persistence layer (releases, attempts, actions, evaluations) is shared
 * with engine 1. Only definition validation, reduction, evaluation and view
 * projection differ, and each of those dispatches on `engine_version`.
 */

const DR2_STEP_KINDS=['intro','evidence','problem','solution','consequence','feedback','retry','transfer','transfer_feedback','report'];
const DR2_MAX_OPTION_LABEL=240;

function dr2_is(array $d): bool {
    return ($d['engine_version'] ?? '1')==='2';
}

function dr2_opt(array $option): array {
    if (is_string($option)) return ['label'=>$option,'score'=>0,'feedback'=>''];
    return ['label'=>(string)($option['label'] ?? ''),'score'=>(int)($option['score'] ?? 0),'feedback'=>(string)($option['feedback'] ?? '')];
}

/* The dimension a scored field belongs to. Declared per field; otherwise the
   step kind names it, with consequence answering for "testing". */
function dr2_dimension(string $kind,array $field): string {
    $dimension=(string)($field['dimension'] ?? match($kind) {
        'consequence'=>'testing', 'transfer'=>'transfer', default=>$kind,
    });
    return $dimension;
}

function dr2_max_for_multi(array $field): int {
    $scores=[];
    foreach ($field['options'] as $option) $scores[]=max(0,dr2_opt($option)['score']);
    rsort($scores,SORT_NUMERIC);
    return array_sum(array_slice($scores,0,max(1,(int)$field['max'])));
}

function dr2_field_max(array $field): int {
    return match($field['kind']) {
        'single'=>max(array_map(static fn($o)=>max(0,dr2_opt($o)['score']),$field['options'])),
        'multi'=>dr2_max_for_multi($field),
        'order'=>count($field['correct']),
        default=>0,
    };
}

/* Scores one stored answer. Returns earned points, the field maximum and
   whether the answer was fully correct; the caller derives partial from the
   pair. */
function dr2_score_field(array $field,mixed $answer): array {
    $max=dr2_field_max($field); $earned=0;
    if ($field['kind']==='single') {
        $earned=is_string($answer) && isset($field['options'][$answer]) ? max(0,dr2_opt($field['options'][$answer])['score']) : 0;
    } elseif ($field['kind']==='multi') {
        foreach (is_array($answer) ? $answer : [] as $key) {
            if (is_string($key) && isset($field['options'][$key])) $earned+=max(0,dr2_opt($field['options'][$key])['score']);
        }
        $earned=min($earned,$max);
    } else {
        $correct=$field['correct'];
        $given=is_array($answer) ? array_values($answer) : [];
        foreach ($correct as $position=>$key) if (($given[$position] ?? null)===$key) $earned++;
    }
    return ['earned'=>$earned,'max'=>$max,'passed'=>$max>0 && $earned===$max];
}

function dr2_answer_of(array $d,array $state,string $fieldKey): mixed {
    foreach ($d['steps'] as $step) {
        if (!isset($step['fields'][$fieldKey])) continue;
        $kind=$step['kind'];
        return $state['answers'][$kind][$fieldKey] ?? null;
    }
    return null;
}

/* A step may swap its title and text for a variant chosen by an earlier
   answer, which is how a later stage reflects the learner's own decision. */
function dr2_stage(array $d,string $stepKey,array $state): array {
    $step=$d['steps'][$stepKey];
    if (isset($step['variants'])) {
        $variant=$step['variants'];
        $value=dr2_answer_of($d,$state,(string)$variant['field']);
        $case=is_string($value) && isset($variant['cases'][$value]) ? $variant['cases'][$value] : ($variant['default'] ?? null);
        if (is_array($case)) {
            if (is_string($case['title'] ?? null) && $case['title']!=='') $step['title']=$case['title'];
            if (is_string($case['text'] ?? null) && $case['text']!=='') $step['text']=$case['text'];
        }
    }
    return $step;
}

function dr2_validate_definition(array $d): void {
    foreach (['scenario_key','content_version','engine_version','assessment_version','entry_step_key'] as $key) {
        dr_require(dr_identifier($d[$key] ?? null),'تعریف سناریو ناقص است.',409);
    }
    dr_require(($d['definition_schema_version'] ?? null)===2 && $d['engine_version']==='2' && $d['assessment_version']==='2','نسخهٔ موتور یا ارزیابی پشتیبانی نمی‌شود.',409);
    dr_require(is_string($d['title'] ?? null) && trim($d['title'])!=='' && mb_strlen($d['title'])<=160,'عنوان سناریو معتبر نیست.',409);
    dr_require(is_string($d['summary'] ?? null) && trim($d['summary'])!=='' && mb_strlen($d['summary'])<=320,'خلاصهٔ سناریو معتبر نیست.',409);
    dr_require(is_string($d['context'] ?? null) && trim($d['context'])!=='','زمینهٔ سناریو ناقص است.',409);
    dr_require(in_array($d['difficulty'] ?? null,[1,2,3],true),'سطح دشواری معتبر نیست.',409);
    dr_require(is_string($d['duration'] ?? null) && trim($d['duration'])!=='','زمان تقریبی سناریو ناقص است.',409);
    dr_require(is_array($d['steps'] ?? null) && count($d['steps'])===10,'ساختار هشت‌مرحله‌ای ناقص است.',409);

    $counts=[];
    foreach ($d['steps'] as $key=>$step) {
        dr_require(dr_identifier($key) && is_array($step) && in_array($step['kind'] ?? '',DR2_STEP_KINDS,true),'نوع مرحله معتبر نیست.',409);
        $counts[$step['kind']]=($counts[$step['kind']] ?? 0)+1;
        dr_require(is_string($step['title'] ?? null) && trim($step['title'])!=='' && is_string($step['text'] ?? null) && trim($step['text'])!=='' && is_array($step['fields'] ?? null),'اطلاعات مرحله ناقص است.',409);
        foreach ($step['fields'] as $fieldKey=>$field) {
            dr_require(dr_identifier($fieldKey) && is_array($field) && in_array($field['kind'] ?? '',['single','multi','order'],true),'نوع ورودی مرحله معتبر نیست.',409);
            dr_require(is_string($field['label'] ?? null) && trim($field['label'])!=='' && is_array($field['options'] ?? null) && count($field['options'])>=2,'گزینه‌های مرحله ناقص است.',409);
            foreach ($field['options'] as $optionKey=>$option) {
                dr_require(dr_identifier((string)$optionKey),'شناسهٔ گزینه نامعتبر است.',409);
                $label=is_string($option) ? $option : ($option['label'] ?? null);
                dr_require(is_string($label) && trim($label)!=='' && mb_strlen($label)<=DR2_MAX_OPTION_LABEL,'برچسب گزینه معتبر نیست.',409);
                if (!is_string($option)) {
                    dr_require(is_int($option['score'] ?? null) && $option['score']>=0 && $option['score']<=3,'امتیاز گزینه معتبر نیست.',409);
                    dr_require(is_string($option['feedback'] ?? null),'بازخورد گزینه معتبر نیست.',409);
                    if ($option['score']>0) dr_require(trim($option['feedback'])!=='','گزینهٔ امتیازدار باید بازخورد داشته باشد.',409);
                }
            }
            if ($field['kind']==='single') {
                if (!($field['navigation'] ?? false)) {
                    $scores=array_map(static fn($o)=>max(0,dr2_opt($o)['score']),$field['options']);
                    dr_require(max($scores)>0 && min($scores)===0,'گزینهٔ درست و نامناسب باید هر دو وجود داشته باشند.',409);
                }
            } else {
                dr_require(is_int($field['min'] ?? null) && is_int($field['max'] ?? null) && $field['min']>=1 && $field['max']>=1 && $field['max']<=count($field['options']),'محدودیت انتخاب معتبر نیست.',409);
            }
            if ($field['kind']==='multi') {
                dr_require($field['min']<=$field['max'] && count(array_filter($field['options'],static fn($o)=>dr2_opt($o)['score']>0))>=$field['max'],'گزینه‌های امتیازدار برای این انتخاب کافی نیستند.',409);
            }
            if ($field['kind']==='order') {
                dr_require(is_array($field['correct'] ?? null) && array_is_list($field['correct']) && count($field['correct'])>=2 && count($field['correct'])<=$field['max'],'ترتیب صحیح مرحله ناقص است.',409);
                dr_require(count(array_unique($field['correct']))===count($field['correct']),'ترتیب صحیح تکراری است.',409);
                foreach ($field['correct'] as $optionKey) dr_require(is_string($optionKey) && isset($field['options'][$optionKey]),'ارجاع ترتیب صحیح نامعتبر است.',409);
            }
        }
        dr_require(!isset($step['variants']) || is_array($step['variants']),'نسخهٔ متنی مرحله ناقص است.',409);
        $targets=array_merge(array_values($step['routes'] ?? []),isset($step['next'])?[$step['next']]:[]);
        dr_require($step['kind']==='report' || count($targets)>0,'مسیر مرحله ناقص است.',409);
        foreach ($targets as $target) dr_require(is_string($target) && isset($d['steps'][$target]),'مقصد مرحله وجود ندارد.',409);
    }
    foreach (DR2_STEP_KINDS as $kind) dr_require(($counts[$kind] ?? 0)===1,'ساختار تجربهٔ سناریو ناقص است.',409);

    $byKind=[];
    foreach ($d['steps'] as $key=>$step) $byKind[$step['kind']]=$key;
    dr_require($d['entry_step_key']===$byKind['intro'],'مرحلهٔ آغاز باید ورود به موقعیت باشد.',409);
    $chain=['intro'=>'evidence','evidence'=>'problem','problem'=>'solution','solution'=>'consequence','consequence'=>'feedback','feedback'=>'retry','transfer'=>'transfer_feedback'];
    foreach ($chain as $kind=>$nextKind) {
        $step=$d['steps'][$byKind[$kind]];
        dr_require(isset($step['next']) && $d['steps'][$step['next']]['kind']===$nextKind && !isset($step['routes']),'ترتیب مراحل با مسیر یادگیری سازگار نیست.',409);
    }
    $branches=['retry'=>['revise'=>'solution','redefine'=>'evidence','continue'=>'transfer'],'transfer_feedback'=>['retry'=>'transfer','finish'=>'report']];
    foreach ($branches as $kind=>$routes) {
        $step=$d['steps'][$byKind[$kind]];
        dr_require(array_keys($step['routes'] ?? [])===array_keys($routes),'شاخه‌های مرحله ناقص است.',409);
        dr_require(array_keys($step['fields']['route']['options'] ?? [])===array_keys($routes),'گزینه‌های شاخهٔ مرحله ناقص است.',409);
        foreach ($routes as $route=>$targetKind) dr_require($d['steps'][$step['routes'][$route]]['kind']===$targetKind,'مقصد شاخه نامعتبر است.',409);
        dr_require($step['fields']['route']['kind']==='single' && ($step['fields']['route']['navigation'] ?? false)===true,'ورودی شاخه باید تک‌انتخابی و بدون امتیاز باشد.',409);
    }
    dr_require(!isset($d['steps'][$byKind['report']]['next']) && !isset($d['steps'][$byKind['report']]['routes']),'گزارش باید پایان مسیر باشد.',409);
    foreach (['intro','feedback','report'] as $kind) dr_require($d['steps'][$byKind[$kind]]['fields']===[],'این مرحله نباید ورودی داشته باشد.',409);

    $evidenceFields=$d['steps'][$byKind['evidence']]['fields'];
    dr_require(count($evidenceFields)===1 && reset($evidenceFields)['kind']==='multi','مرحلهٔ شواهد باید یک انتخاب چندگانه باشد.',409);
    foreach (['problem'=>[3,4],'consequence'=>[2,4],'transfer'=>[3,4]] as $kind=>[$min,$max]) {
        $fields=$d['steps'][$byKind[$kind]]['fields'];
        dr_require(count($fields)>=$min && count($fields)<=$max,'تعداد ورودی مرحله با قرارداد سازگار نیست.',409);
        foreach ($fields as $field) dr_require($field['kind']==='single','ورودی این مرحله باید تک‌انتخابی باشد.',409);
    }
    $solutionFields=$d['steps'][$byKind['solution']]['fields'];
    dr_require(count($solutionFields)>=1 && count($solutionFields)<=2,'مرحلهٔ راه‌حل باید یک یا دو تصمیم داشته باشد.',409);
    foreach ($solutionFields as $field) dr_require(in_array($field['kind'],['single','multi','order'],true),'نوع تصمیم راه‌حل معتبر نیست.',409);

    $fields=[];
    foreach ($d['steps'] as $stepKey=>$step) foreach ($step['fields'] as $fieldKey=>$field) {
        if ($field['navigation'] ?? false) continue;
        dr_require(!isset($fields[$fieldKey]),'شناسهٔ ورودی تکراری است.',409);
        $fields[$fieldKey]=['step'=>$stepKey,'kind'=>$step['kind'],'dimension'=>dr2_dimension($step['kind'],$field),'label'=>$field['label'],'field'=>$field];
    }
    foreach ($d['steps'] as $stepKey=>$step) {
        if (!isset($step['variants'])) continue;
        $variant=$step['variants'];
        dr_require(is_string($variant['field'] ?? null) && isset($fields[$variant['field']]),'ارجاع نسخهٔ متنی نامعتبر است.',409);
        dr_require($fields[$variant['field']]['field']['kind']==='single','نسخهٔ متنی باید به یک تصمیم تک‌انتخابی اشاره کند.',409);
        dr_require(is_array($variant['cases'] ?? null) && $variant['cases']!==[],'حالت‌های نسخهٔ متنی ناقص است.',409);
        foreach ($variant['cases'] as $case=>$copy) {
            dr_require(is_string($case) && isset($fields[$variant['field']]['field']['options'][$case]),'حالت نسخهٔ متنی در گزینه‌ها نیست.',409);
            dr_require(is_array($copy) && (isset($copy['title']) || isset($copy['text'])),'متن نسخهٔ متنی ناقص است.',409);
        }
    }

    $rubric=$d['rubric'] ?? null;
    dr_require(is_array($rubric) && is_int($rubric['minimum_percent'] ?? null) && $rubric['minimum_percent']>=40 && $rubric['minimum_percent']<=100,'آستانهٔ قبولی معتبر نیست.',409);
    dr_require(is_array($rubric['critical'] ?? null) && array_is_list($rubric['critical']) && count($rubric['critical'])>=1,'معیارهای حیاتی ناقص است.',409);
    foreach ($rubric['critical'] as $fieldKey) dr_require(is_string($fieldKey) && isset($fields[$fieldKey]),'ارجاع معیار حیاتی نامعتبر است.',409);
    dr_require(is_array($rubric['dimensions'] ?? null) && $rubric['dimensions']!==[],'ابعاد ارزیابی ناقص است.',409);
    foreach ($rubric['dimensions'] as $dimension=>$label) dr_require(is_string($label) && trim($label)!=='','برچسب بُعد ارزیابی معتبر نیست.',409);
    $used=[];
    foreach ($fields as $field) $used[$field['dimension']]=true;
    foreach (array_keys($used) as $dimension) dr_require(isset($rubric['dimensions'][$dimension]),'بُعد ارزیابی برای یک ورودی تعریف نشده است.',409);
    dr_require(isset($used['transfer']),'سناریو باید تصمیم انتقال داشته باشد.',409);

    dr_require(is_array($d['objectives'] ?? null) && is_array($d['skills'] ?? null),'اهداف و مهارت‌ها ناقص است.',409);
    foreach ($rubric['dimensions'] as $dimension=>$label) {
        dr_require(is_string($d['objectives'][$dimension] ?? null) && trim($d['objectives'][$dimension])!=='','هدف یادگیری بُعد ناقص است.',409);
        dr_require(is_string($d['skills'][$dimension] ?? null) && trim($d['skills'][$dimension])!=='','مهارت بُعد ناقص است.',409);
    }
    $skills=$d['skill_assessment'] ?? null;
    dr_require(is_array($skills) && count($skills)>=4 && count($skills)<=9,'تعریف مهارت‌ها ناقص است.',409);
    foreach ($skills as $skillKey=>$spec) {
        dr_require(dr_identifier($skillKey) && is_array($spec) && is_string($spec['label'] ?? null) && trim($spec['label'])!=='' && is_string($spec['description'] ?? null) && trim($spec['description'])!=='','معیار مهارت ناقص است.',409);
        dr_require(is_array($spec['criteria'] ?? null) && count($spec['criteria'])>=2,'معیارهای مهارت ناقص است.',409);
        $seen=[];
        foreach ($spec['criteria'] as $criterion) {
            dr_require(is_array($criterion) && is_string($criterion['dimension'] ?? null) && is_string($criterion['key'] ?? null) && is_string($criterion['label'] ?? null) && trim($criterion['label'])!=='','ارجاع معیار مهارت نامعتبر است.',409);
            dr_require(isset($fields[$criterion['key']]) && $fields[$criterion['key']]['dimension']===$criterion['dimension'],'ارجاع معیار مهارت به ورودی موجود نیست.',409);
            dr_require(!isset($seen[$criterion['key']]),'معیار مهارت تکراری است.',409);
            $seen[$criterion['key']]=true;
        }
    }
    dr_require(is_array($d['hints'] ?? null) && array_is_list($d['hints']) && count($d['hints'])===3 && count(array_filter($d['hints'],'is_string'))===3,'راهنمایی ناقص است.',409);
    dr_require(is_array($d['transfer_bundles'] ?? null) && count($d['transfer_bundles'])===2,'بستهٔ انتقال ناقص است.',409);
    foreach ($d['transfer_bundles'] as $bundleKey=>$bundle) {
        dr_require(dr_identifier($bundleKey) && is_array($bundle) && dr_identifier($bundle['exposure_key'] ?? null) && is_string($bundle['label'] ?? null) && trim($bundle['label'])!=='' && is_string($bundle['text'] ?? null) && trim($bundle['text'])!=='','بستهٔ انتقال ناقص است.',409);
    }
    dr_require(count(array_unique(array_column($d['transfer_bundles'],'exposure_key')))===2,'کلید افشای بستهٔ انتقال تکراری است.',409);
}

function dr2_validate_payload(array $step,array $payload): array {
    dr_require(strlen(dr_json($payload))<=8192,'حجم پاسخ بیش از حد مجاز است.');
    dr_require(!array_diff(array_keys($payload),array_keys($step['fields'])),'فیلد ناشناخته ارسال شده است.');
    $answer=[];
    foreach ($step['fields'] as $key=>$field) {
        $value=$payload[$key] ?? null;
        if ($field['kind']==='single') {
            dr_require(is_string($value) && array_key_exists($value,$field['options']),'برای هر بخش یک گزینهٔ مجاز انتخاب کن.');
            $answer[$key]=$value;
            continue;
        }
        dr_require(is_array($value) && array_is_list($value),'ساختار انتخاب معتبر نیست.');
        if ($field['kind']==='order') $value=array_values(array_filter($value,static fn($item)=>$item!=='' && $item!==null));
        dr_require(count($value)>=$field['min'] && count($value)<=$field['max'],'تعداد انتخاب‌ها معتبر نیست.');
        foreach ($value as $item) dr_require(is_string($item) && array_key_exists($item,$field['options']),'انتخاب ناشناخته ارسال شده است.');
        dr_require(count(array_unique($value))===count($value),'گزینهٔ تکراری مجاز نیست.');
        if ($field['kind']==='multi') sort($value,SORT_STRING);
        $answer[$key]=$value;
    }
    return $answer;
}

function dr2_skill_evaluation(array $d,array $criteria): array {
    $index=[];
    foreach ($criteria as $criterion) {
        if (!is_array($criterion)) continue;
        $index[$criterion['objective_key'].':'.$criterion['criterion_key']]=$criterion;
    }
    $skills=[];
    foreach (($d['skill_assessment'] ?? []) as $key=>$spec) {
        $passed=0; $total=0; $evidence=[];
        foreach ($spec['criteria'] as $reference) {
            $criterion=$index[$reference['dimension'].':'.$reference['key']] ?? null;
            if ($criterion===null) continue;
            $total++; $passed+=(int)$criterion['passed'];
            $evidence[]=['criterion_key'=>$reference['key'],'label'=>$reference['label'],'passed'=>(bool)$criterion['passed']];
        }
        $complete=$total===count($spec['criteria']);
        $score=!$complete?null:(int)round(($passed/$total)*4);
        $skills[$key]=['label'=>$spec['label'],'description'=>$spec['description'],'score'=>$score,'max_score'=>4,'status'=>!$complete?'not_assessed':'assessed','passed_criteria'=>$passed,'total_criteria'=>$total,'evidence'=>$evidence,'level'=>!$complete?'not_assessed':($score>=3?'strength':'practice')];
    }
    return $skills;
}

/* Scores every answer in a scope. `main` covers every decision except the
   transfer stage; `transfer` covers only the transfer step. */
function dr2_evaluate(array $d,array $state,string $scope): array {
    $byKind=[];
    foreach ($d['steps'] as $stepKey=>$step) $byKind[$step['kind']]=$stepKey;
    $kinds=$scope==='transfer' ? ['transfer'] : ['evidence','problem','solution','consequence'];
    $criteria=[]; $dimensions=[]; $dimensionMax=[];
    foreach ($kinds as $kind) {
        $stepKey=$byKind[$kind]; $step=$d['steps'][$stepKey];
        foreach ($step['fields'] as $fieldKey=>$field) {
            if ($field['navigation'] ?? false) continue;
            $answer=$state['answers'][$kind][$fieldKey] ?? null;
            $score=dr2_score_field($field,$answer);
            $dimension=dr2_dimension($kind,$field);
            $feedback='';
            if ($field['kind']==='single' && is_string($answer) && isset($field['options'][$answer])) $feedback=dr2_opt($field['options'][$answer])['feedback'];
            if ($field['kind']==='multi') {
                $chosen=is_array($answer) ? $answer : [];
                $parts=[];
                foreach ($field['options'] as $optionKey=>$option) {
                    $selected=in_array((string)$optionKey,$chosen,true);
                    $points=max(0,dr2_opt($option)['score']);
                    if ($selected || $points>0) $parts[]=['key'=>(string)$optionKey,'label'=>dr2_opt($option)['label'],'selected'=>$selected,'correct'=>$points>0,'feedback'=>dr2_opt($option)['feedback']];
                }
                $feedback=$parts;
            }
            if ($field['kind']==='order') {
                $given=is_array($answer) ? array_values($answer) : [];
                $parts=[];
                foreach ($field['correct'] as $position=>$optionKey) {
                    $actual=$given[$position] ?? null;
                    $parts[]=[
                        'position'=>$position+1,
                        'expected'=>dr2_opt($field['options'][$optionKey])['label'],
                        'actual'=>is_string($actual) && isset($field['options'][$actual]) ? dr2_opt($field['options'][$actual])['label'] : null,
                        'passed'=>$actual===$optionKey,
                    ];
                }
                $feedback=$parts;
            }
            $criteria[]=[
                'criterion_key'=>$fieldKey,'objective_key'=>$dimension,'skill_key'=>$d['skills'][$dimension],
                'label'=>$field['label'],'score'=>$score['earned'],'max_score'=>$score['max'],'passed'=>$score['passed'],'feedback'=>$feedback,
            ];
            $dimensions[$dimension]=($dimensions[$dimension] ?? 0)+$score['earned'];
            $dimensionMax[$dimension]=($dimensionMax[$dimension] ?? 0)+$score['max'];
        }
    }
    $earned=array_sum($dimensions); $max=array_sum($dimensionMax);
    $percent=$max>0 ? (int)round(($earned/$max)*100) : 0;
    $criticalPassed=true;
    if ($scope==='main') {
        foreach ($d['rubric']['critical'] as $fieldKey) {
            foreach ($criteria as $criterion) if ($criterion['criterion_key']===$fieldKey && !$criterion['passed']) $criticalPassed=false;
        }
    }
    $threshold=$scope==='transfer' ? max(40,(int)floor($d['rubric']['minimum_percent']/2)) : (int)$d['rubric']['minimum_percent'];
    return [
        'criteria'=>$criteria,'dimensions'=>$dimensions,'dimension_max'=>$dimensionMax,
        'score'=>$earned,'max_score'=>$max,'percent'=>$percent,
        'passed'=>$max>0 && $percent>=$threshold && $criticalPassed,
        'critical_passed'=>$criticalPassed,
        'support_level'=>dr_support($state),'is_independent'=>$state['help']===0,
    ];
}

function dr2_state_check(array $attempt,array $d,array $s): void {
    dr_require((int)$attempt['state_schema_version']===1 && isset($d['steps'][$attempt['current_step_key']]),'مرحله یا نسخهٔ وضعیت معتبر نیست.',409);
    foreach (array_keys(dr_initial_state()) as $key) dr_require(array_key_exists($key,$s),'وضعیت ذخیره‌شده ناقص است.',409);
    dr_require(is_array($s['answers']) && is_int($s['help']) && $s['help']>=0 && $s['help']<=3 && is_array($s['exposed_keys']),'وضعیت ذخیره‌شده نامعتبر است.',409);
    $byKind=[];
    foreach ($d['steps'] as $stepKey=>$step) $byKind[$step['kind']]=$stepKey;
    foreach ($s['answers'] as $kind=>$answers) {
        dr_require(isset($byKind[$kind]) && is_array($answers),'پاسخ ذخیره‌شده برای مرحلهٔ نامعتبر است.',409);
        try { dr2_validate_payload($d['steps'][$byKind[$kind]],$answers); }
        catch (DarychehError $e) { throw new DarychehError('پاسخ ذخیره‌شدهٔ مرحلهٔ قبلی معتبر نیست.',409); }
    }
    $kind=$d['steps'][$attempt['current_step_key']]['kind'];
    $required=match($kind) {
        'solution'=>['evidence','problem'],
        'consequence'=>['evidence','problem','solution'],
        'feedback','retry','transfer','transfer_feedback','report'=>['evidence','problem','solution','consequence'],
        'problem'=>['evidence'], default=>[],
    };
    foreach ($required as $answerKind) dr_require(isset($s['answers'][$answerKind]),'پاسخ مرحلهٔ قبلی ناقص است.',409);
    if (in_array($kind,['feedback','retry','transfer','transfer_feedback','report'],true)) dr_require(is_array($s['main']) && isset($s['main']['passed'],$s['main']['criteria'],$s['main']['percent']),'نتیجهٔ ارزیابی قبلی ناقص است.',409);
    if (in_array($kind,['transfer','transfer_feedback'],true)) dr_require(isset($d['transfer_bundles'][$s['bundle'] ?? '']),'بستهٔ انتقال معتبر نیست.',409);
    if ($kind==='report') dr_require(is_array($s['summary']) && isset($s['summary']['ending']),'گزارش نهایی ناقص است.',409);
}

function dr2_reduce(array $d,string $stepKey,array $s,string $action,array $payload,array $seen): array {
    dr_require(isset($d['steps'][$stepKey]),'مرحلهٔ ذخیره‌شده معتبر نیست.',409);
    $step=$d['steps'][$stepKey]; $kind=$step['kind']; $evaluation=null; $exposed=[];
    if ($action==='hint') {
        dr_require(in_array($kind,['solution','feedback','retry'],true) && $payload===[] && $s['help']<3,'در این مرحله راهنمایی دیگری موجود نیست.');
        $s['hint']=$d['hints'][$s['help']]; $s['help']++;
        return ['state'=>$s,'next'=>$stepKey,'evaluation'=>null,'exposed_keys'=>[],'type'=>$s['help']===3?'answer_revealed':'hint_viewed'];
    }
    dr_require($action==='submit' && $kind!=='report','اقدام در این مرحله مجاز نیست.',409);
    $answer=dr2_validate_payload($step,$payload);
    $s['answers'][$kind]=$answer;
    $next=$step['next'] ?? null; $type=$kind.'_submitted';
    if ($kind==='solution') { $s['round']++; $s['main']=null; $s['transfer']=null; $s['summary']=null; }
    if ($kind==='consequence') {
        foreach (['evidence','problem','solution'] as $required) dr_require(isset($s['answers'][$required]),'اطلاعات مراحل قبلی ناقص است.',409);
        $s['main']=dr2_evaluate($d,$s,'main');
        $s['main']['skills']=dr2_skill_evaluation($d,$s['main']['criteria']);
        $evaluation=['scope'=>'main','result'=>$s['main']]; $type='decision_evaluated';
    }
    if ($kind==='retry') {
        $route=$answer['route'];
        dr_require($route!=='continue' || ($s['main']['passed'] ?? false),'پیش از انتقال، تصمیم‌های اصلی را اصلاح کن.',409);
        $next=$step['routes'][$route];
        if ($route==='continue') $s['bundle']=dr_bundle($d,$seen);
        else { $s['main']=null; $s['transfer']=null; $s['summary']=null; }
    }
    if ($kind==='transfer') {
        dr_require(isset($d['transfer_bundles'][$s['bundle'] ?? '']),'بستهٔ انتقال مشخص نیست.',409);
        $bundle=$d['transfer_bundles'][$s['bundle']];
        $s['transfer']=dr2_evaluate($d,$s,'transfer');
        $independent=!in_array($bundle['exposure_key'],$seen,true);
        $s['transfer']['is_independent']=$independent;
        $s['transfer']['support_level']=$independent?'none':'solution_revealed';
        $s['transfer']['bundle']=$s['bundle'];
        $s['transfer']['exposure_key']=$bundle['exposure_key'];
        $s['transfer']['bundle_label']=$bundle['label'];
        $evaluation=['scope'=>'transfer','result'=>$s['transfer']];
        $exposed=[$bundle['exposure_key']];
        $s['exposed_keys']=array_values(array_unique(array_merge($s['exposed_keys'],$exposed)));
    }
    if ($kind==='transfer_feedback') {
        dr_require(isset($s['main'],$s['transfer']),'نتایج ارزیابی ناقص است.',409);
        $next=$step['routes'][$answer['route']];
        if ($answer['route']==='retry') $s['bundle']=dr_bundle($d,$seen);
        else {
            $dimensions=$s['main']['dimensions']; $dimensionMax=$s['main']['dimension_max'];
            foreach ($s['transfer']['dimensions'] as $dimension=>$points) {
                $dimensions[$dimension]=($dimensions[$dimension] ?? 0)+$points;
                $dimensionMax[$dimension]=($dimensionMax[$dimension] ?? 0)+($s['transfer']['dimension_max'][$dimension] ?? 0);
            }
            $score=array_sum($dimensions); $max=array_sum($dimensionMax);
            $percent=$max>0 ? (int)round(($score/$max)*100) : 0;
            $eligible=$s['main']['passed'] && $s['transfer']['passed'] && $percent>=(int)$d['rubric']['minimum_percent'];
            $passed=$eligible && $s['transfer']['is_independent'];
            $independent=$passed && $s['help']===0;
            $support=dr_support($s);
            if (!$s['transfer']['is_independent']) $support='solution_revealed';
            $ending=$passed?($independent?'independent':'supported'):($eligible?'needs_fresh_evidence':'needs_practice');
            $criteria=array_merge($s['main']['criteria'],$s['transfer']['criteria']);
            $s['summary']=[
                'criteria'=>$criteria,'dimensions'=>$dimensions,'dimension_max'=>$dimensionMax,
                'score'=>$score,'max_score'=>$max,'percent'=>$percent,
                'passed'=>$passed,'is_independent'=>$independent,'support_level'=>$support,'ending'=>$ending,
            ];
            $s['summary']['skills']=dr2_skill_evaluation($d,$criteria);
            $evaluation=['scope'=>'summary','result'=>$s['summary']]; $type='completed';
        }
    }
    dr_require(is_string($next) && isset($d['steps'][$next]),'مسیر بعدی سناریو ناقص است.',409);
    return ['state'=>$s,'next'=>$next,'evaluation'=>$evaluation,'exposed_keys'=>$exposed,'type'=>$type];
}

function dr2_view(int $userId,array $attempt,array $d,array $s): array {
    $stage=dr2_stage($d,$attempt['current_step_key'],$s);
    $step=$d['steps'][$attempt['current_step_key']];
    $view=dr_receipt($attempt)+[
        'engine'=>'2','scenario_key'=>$attempt['scenario_key'],'title'=>$d['title'],'tagline'=>$d['summary'],
        'context'=>$d['context'],'difficulty'=>(int)$d['difficulty'],'duration'=>$d['duration'],
        'attempt_no'=>(int)$attempt['attempt_no'],'content_version'=>$d['content_version'],
        'stage'=>['kind'=>$step['kind'],'title'=>$stage['title'],'text'=>$stage['text'],'fields'=>$step['fields']],
        'answers'=>$s['answers'],'hint'=>$s['hint'],'help_level'=>$s['help'],'round'=>$s['round'],
    ];
    // A retry that offers "continue" before the main decisions pass would only
    // be rejected by the server; hide it so the screen matches the rule.
    if ($step['kind']==='retry' && !($s['main']['passed'] ?? false)) unset($view['stage']['fields']['route']['options']['continue']);
    if (in_array($step['kind'],['feedback','retry','transfer','transfer_feedback','report'],true)) $view['main']=$s['main'];
    if (in_array($step['kind'],['transfer','transfer_feedback'],true)) {
        $bundle=$d['transfer_bundles'][$s['bundle']];
        $view['bundle']=['key'=>$s['bundle'],'label'=>$bundle['label'],'text'=>$bundle['text'],'previously_exposed'=>in_array($bundle['exposure_key'],dr_exposed($userId,$attempt['scenario_key']),true)];
    }
    if (in_array($step['kind'],['transfer_feedback','report'],true)) $view['transfer']=$s['transfer'];
    if ($step['kind']==='report') $view['summary']=$s['summary'];
    return $view;
}
