<?php
declare(strict_types=1);

/* Content contract for the Darecheh curriculum.
 *
 * The integration suite proves that a scenario can be walked; this file proves
 * that the fifteen definitions are a coherent, non-duplicated curriculum in the
 * data-and-machine-learning domain, with the required 10/3/2 difficulty split
 * and the full ten-step journey. It reads the definitions only and never
 * touches the database.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-darycheh-content.php */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
require ROOT.'/src/darycheh_engine.php';
require ROOT.'/src/darycheh_engine2.php';
require ROOT.'/src/darycheh_content.php';

$pass=0; $fail=0;
function ok(bool $condition,string $label): void {
    global $pass,$fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}

$definitions=dr2_builtin_all();
$keys=array_keys($definitions);

echo "catalogue shape\n";
ok(count($definitions)===15,'exactly fifteen scenarios are published');
ok(count(array_unique($keys))===15,'scenario keys are unique');
$titles=array_map(static fn(array $d)=>$d['title'],$definitions);
ok(count(array_unique($titles))===15,'scenario titles are unique');
$summaries=array_map(static fn(array $d)=>$d['summary'],$definitions);
ok(count(array_unique($summaries))===15,'scenario summaries are unique');

$difficulties=array_values(array_map(static fn(array $d)=>(int)$d['difficulty'],$definitions));
$sorted=$difficulties; sort($sorted);
ok($difficulties===$sorted,'difficulty rises with the file order');
$ratio=array_count_values($difficulties); ksort($ratio);
ok(($ratio[1] ?? 0)===10 && ($ratio[2] ?? 0)===3 && ($ratio[3] ?? 0)===2,'the split is ten foundation, three intermediate and two advanced');

echo "\nevery scenario carries the full journey\n";
$kinds=['intro','evidence','problem','solution','consequence','feedback','retry','transfer','transfer_feedback','report'];
foreach ($definitions as $key=>$d) {
    $counts=[];
    foreach ($d['steps'] as $step) $counts[$step['kind']]=($counts[$step['kind']] ?? 0)+1;
    $complete=true;
    foreach ($kinds as $kind) if (($counts[$kind] ?? 0)!==1) $complete=false;
    ok($complete,$key.' has each of the ten steps exactly once');
    ok(count($d['steps'])===10,$key.' has exactly ten steps');
    ok($d['entry_step_key']==='intro',$key.' starts at the intro');
    ok(count($d['hints'])===3,$key.' carries three hints');
    ok(count($d['transfer_bundles'])===2,$key.' carries two transfer bundles');
    ok(count($d['rubric']['dimensions'])===5,$key.' scores five dimensions');
}

echo "\nthe curriculum stays inside the data and machine-learning domain\n";
$domainTerms=['داده','مدل','آموزش','پیش‌بینی','ویژگی','خطا','معیار','آزمون','دقت','تحلیل','یادگیری','نشت','انحراف','سوگیری','اعتبارسنجی','نمودار'];
foreach ($definitions as $key=>$d) {
    $haystack=$d['title'].' '.$d['summary'].' '.$d['context'].' '.$d['steps'][$d['entry_step_key']]['text'];
    $matches=0;
    foreach ($domainTerms as $term) if (mb_strpos($haystack,$term)!==false) $matches++;
    ok($matches>=3,$key.' names at least three domain terms in its title, summary or context');
}

echo "\nno scenario repeats another scenario's copy\n";
$allOptionLabels=[];
$bundleKeys=[];
$duplicateLabels=[];
$duplicateBundles=[];
foreach ($definitions as $key=>$d) {
    foreach ($d['steps'] as $step) {
        foreach ($step['fields'] as $fieldKey=>$field) {
            if ($field['navigation'] ?? false) continue;
            foreach ($field['options'] as $optionKey=>$option) {
                $label=is_string($option) ? $option : (string)$option['label'];
                if (isset($allOptionLabels[$label])) $duplicateLabels[]=$key.'/'.$optionKey;
                $allOptionLabels[$label]=true;
            }
        }
    }
    foreach ($d['transfer_bundles'] as $bundleKey=>$bundle) {
        if (isset($bundleKeys[$bundle['exposure_key']])) $duplicateBundles[]=$bundle['exposure_key'];
        $bundleKeys[$bundle['exposure_key']]=true;
    }
}
ok($duplicateLabels===[],'no option label is repeated across scenarios'.($duplicateLabels?' ('.implode(', ',array_slice($duplicateLabels,0,5)).')':''));
ok($duplicateBundles===[],'every transfer bundle has its own exposure key');

echo "\nthe title and the content agree\n";
foreach ($definitions as $key=>$d) {
    // The intro, summary and context are written for the same situation; they
    // must share at least one substantive word so the card and the stage read
    // as the same scenario rather than two unrelated paragraphs.
    $words=preg_split('~\s+~u',preg_replace('~[؛،.:!?()«»٫٬]~u',' ',$d['summary'].' '.$d['context']) ?? '');
    $words=array_values(array_filter($words,static fn(string $w)=>mb_strlen($w)>=4));
    $intro=$d['steps'][$d['entry_step_key']]['text'];
    $shared=0;
    foreach (array_unique($words) as $word) if (mb_strpos($intro,$word)!==false) $shared++;
    ok($shared>=2,$key.' intro, summary and context describe the same situation');
    ok(mb_strlen($d['context'])>=40,$key.' has a usable context paragraph');
    ok(mb_strlen($d['summary'])>=40,$key.' has a usable summary');
}

echo "\nevery option that scores carries a reason\n";
foreach ($definitions as $key=>$d) {
    $missing=[];
    foreach ($d['steps'] as $step) {
        foreach ($step['fields'] as $fieldKey=>$field) {
            if ($field['navigation'] ?? false) continue;
            foreach ($field['options'] as $optionKey=>$option) {
                if (is_string($option)) continue;
                if ((int)$option['score']>0 && trim((string)$option['feedback'])==='') $missing[]=$fieldKey.'/'.$optionKey;
            }
        }
    }
    ok($missing===[],$key.' gives every scoring option a reason'.($missing?' ('.implode(', ',$missing).')':''));
}

echo "\nthe ending is not a fixed verdict\n";
foreach ($definitions as $key=>$d) {
    $report=null;
    foreach ($d['steps'] as $step) if ($step['kind']==='report') $report=$step;
    ok($report!==null && str_contains($report['text'],'گزارش'),$key.' ends on the report step');
}

echo "\n----------------------------------------\n$pass passed, $fail failed\n";
exit($fail===0?0:1);
