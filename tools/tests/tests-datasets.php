<?php
// The dataset library's compatibility rule and its cache. The library must only
// offer what the importer can really store: a public dataset with at least one
// small CSV/JSON/TXT file at an immutable revision. These cases pin that rule
// and the cache that keeps a search from re-listing every repository.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('DATASETS_DB') ?: '/tmp/nt-datasets/db.sqlite'));
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad("$what: got ".var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function truthy($got,string $what): void { if (!$got) bad($what); ok($what); }

function entry(string $path,int $size,string $sha='a',bool $lfs=false): array {
    $row=['rfilename'=>$path,'size'=>$size,'blobId'=>str_repeat($sha,40)];
    if ($lfs) $row['lfs']=['sha256'=>str_repeat($sha,64)];
    return $row;
}

echo "the importable rule\n";
$small=hf_importable(['siblings'=>[entry('data/Iris.csv',5107),entry('notes.json',1200,'b',true),entry('readme.txt',40,'c')]]);
same(count($small['files']),3,'a small CSV, JSON and TXT are all importable');
same($small['bytes'],6347,'the importable bytes are the sum of those files');
same($small['total'],6347,'the repository total is reported when every size is known');
same($small['files'][0]['algorithm'],'git-sha1','a regular blob is verified by its git hash');
same($small['files'][1]['algorithm'],'sha256','an LFS blob is verified by its sha256');

$over=hf_importable(['siblings'=>[entry('train.csv',WS_FILE_BYTES+1),entry('ok.csv',10)]]);
same(array_column($over['files'],'path'),['ok.csv'],'a file over the workspace ceiling is left out');
same($over['bytes'],10,'only the importable file is counted');

$formats=hf_importable(['siblings'=>[entry('data.parquet',100),entry('model.pkl',100),entry('set.zip',100),entry('plot.png',100)]]);
same($formats['files'],[],'a dataset whose files are all unreadable here is not importable');
same($formats['bytes'],0,'no bytes are offered when nothing can be stored');

$unsafe=hf_importable(['siblings'=>[entry('../escape.csv',10),entry('/abs.csv',10),entry('a//b.csv',10),entry('.hidden.csv',10),entry(' spaced .csv',10)]]);
same($unsafe['files'],[],'paths the workspace would refuse are not offered');

$nohash=hf_importable(['siblings'=>[['rfilename'=>'x.csv','size'=>10],entry('y.csv',10)]]);
same(array_column($nohash['files'],'path'),['y.csv'],'a file without a content hash is left out');

$unknown=hf_importable(['siblings'=>[entry('a.csv',10),['rfilename'=>'b.bin','size'=>null]]]);
same($unknown['total'],null,'an unknown sibling size makes the repository total unknown');
same(count($unknown['files']),1,'the unknown entry does not hide the importable one');

$many=hf_importable(['siblings'=>array_fill(0,1001,entry('a.csv',10))]);
same($many['files'],[],'a repository with more than a thousand entries is refused as a whole');

echo "\nthe compatibility cache\n";
$id='probe/never-on-the-hub';
same(hf_index_read($id),null,'a dataset that has not been checked has no verdict');
hf_index_write($id,str_repeat('d',40),['files'=>[['path'=>'a.csv','size'=>10,'hash'=>str_repeat('a',40),'algorithm'=>'git-sha1']],'bytes'=>10]);
$row=hf_index_read($id);
truthy($row!==null,'a written verdict is read back');
same($row['bytes'],10,'the verdict keeps the importable size');
same(count($row['files']),1,'the verdict keeps the importable files');
$compat=hf_compat([$id]);
same($compat[$id]??null,['files'=>1,'bytes'=>10],'a cached verdict answers without listing the Hub again');
q('UPDATE workspace_dataset_index SET checked_at=? WHERE dataset_id=?',[time()-HF_INDEX_TTL-1,$id]);
same(hf_index_read($id),null,'a verdict older than the window is not served');

echo "\nthe search guard\n";
try { hf_search('a',0); bad('a one-character query was accepted'); }
catch (InvalidArgumentException $e) { ok('a one-character query is refused before the Hub is called'); }

echo "\nall dataset cases passed\n";
