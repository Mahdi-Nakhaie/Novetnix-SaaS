<?php
declare(strict_types=1);

/* Small authoring helpers shared by the built-in scenario files. Only files
   that start with an underscore are skipped by the loader, so this file is
   never treated as a scenario. */

function dopt(string $label,int $score=0,string $feedback=''): array {
    return ['label'=>$label,'score'=>$score,'feedback'=>$feedback];
}

function dsingle(string $label,array $options,string $dimension=''): array {
    $field=['kind'=>'single','label'=>$label,'options'=>$options];
    if ($dimension!=='') $field['dimension']=$dimension;
    return $field;
}

function dmulti(string $label,int $min,int $max,array $options): array {
    return ['kind'=>'multi','label'=>$label,'min'=>$min,'max'=>$max,'options'=>$options];
}

function dorder(string $label,array $options,array $correct,int $max=0): array {
    return ['kind'=>'order','label'=>$label,'options'=>$options,'correct'=>$correct,'min'=>1,'max'=>$max>0?$max:count($correct)];
}

function droute(array $options): array {
    return ['kind'=>'single','label'=>'گام بعدی','options'=>$options,'navigation'=>true];
}
