<?php

// NEXA wallet ledger (task 04-C).
//
// Runs against a fresh SQLite database built from the deployed schema and
// migrations, and drives the real domain functions: validation, append-only
// ledger, derived balance, no negative balance, idempotency, authorization,
// concurrency and the read model behind GET /gamification/nexa.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$work = getenv('NEXA_WORK') ?: '/tmp/nt-nexa';
if (!is_dir($work) && !mkdir($work, 0775, true) && !is_dir($work)) { fwrite(STDERR, "cannot create $work\n"); exit(1); }
$dbPath = getenv('NEXA_DB') ?: $work.'/db.sqlite';
putenv('DB_DSN=sqlite:'.$dbPath);
foreach (glob($work.'/logs/app-*.log*') ?: [] as $staleLog) @unlink($staleLog);
putenv('LOG_DIR='.$work.'/logs');
putenv('LOG_LEVEL=debug');
putenv('APP_ENV=test');
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad("$what: got ".var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function truthy($got,string $what): void { if (!$got) bad("$what: expected a truthy value, got ".var_export($got,true)); ok($what); }
function falsy($got,string $what): void { if ($got) bad("$what: expected a falsy value, got ".var_export($got,true)); ok($what); }
function throws(callable $fn,string $what): void { try { $fn(); } catch (Throwable $e) { ok($what); return; } bad($what.': nothing was thrown'); }
function nx_count(string $sql,array $params=[]): int { return (int)q($sql,$params)->fetchColumn(); }

db()->exec('PRAGMA busy_timeout=15000');
if (nx_count('SELECT COUNT(*) FROM nexa_transactions')>0) {
    fwrite(STDERR,"FAIL: this suite needs a fresh database (run it through tools/tests/run.sh)\n");
    exit(1);
}

function nx_user(string $phone): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',['کاربر',$phone]);
    return (int)db()->lastInsertId();
}
function nx_admin(string $username,string $phone,string $status='active'): int {
    $now=time();
    q('INSERT INTO admin_accounts(username,phone,password_hash,status,password_changed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?)',
        [$username,$phone,password_hash('secret-'.$username,PASSWORD_DEFAULT),$status,$now,$now,$now]);
    return (int)db()->lastInsertId();
}

// ------------------------------------------------------------- A. schema

echo "\nA. Ledger schema\n";
same(nx_count("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='nexa_transactions'"),1,'the ledger table exists');
$migration=(string)file_get_contents(ROOT.'/database/migrations/041_nexa_wallet.sqlite.sql');
try {
    foreach (preg_split('/;\s*\n/',$migration) as $statement) {
        $statement=trim($statement);
        if ($statement==='' || str_starts_with($statement,'--')) continue;
        db()->exec($statement);
    }
    ok('re-applying migration 041 is a safe no-op');
} catch (Throwable $e) { bad('re-applying migration 041 failed: '.$e->getMessage()); }
$userA=nx_user('09150000001');
throws(fn()=>q("INSERT INTO nexa_transactions(user_id,amount,kind,reason,source) VALUES (?,10,'spend','bad sign','suite')",[$userA]),'a spend row with a positive amount is refused by the schema');
throws(fn()=>q("INSERT INTO nexa_transactions(user_id,amount,kind,reason,source) VALUES (?,0,'adjust','zero','suite')",[$userA]),'a zero-amount row is refused by the schema');
throws(fn()=>q("INSERT INTO nexa_transactions(user_id,amount,kind,reason,source) VALUES (?,10,'gift','bad kind','suite')",[$userA]),'an unknown kind is refused by the schema');
throws(fn()=>q("INSERT INTO nexa_transactions(user_id,amount,kind,reason,source) VALUES (?,-5,'spend','x','suite')",[$userA]),'a reason shorter than three characters is refused by the schema');

// ------------------------------------------------------------ B. empty wallet

echo "\nB. An empty wallet is zero, not an error\n";
same(nexa_balance($userA),0,'a learner with no ledger rows has a zero balance');
$read=nexa_read($userA);
same($read['currency'],'NEXA','the read model names the currency');
same($read['balance'],0,'the read model balance is zero');
same($read['earned_total'],0,'nothing was earned');
same($read['spent_total'],0,'nothing was spent');
same($read['transactions'],[],'the transaction list is empty');
same($read['total'],0,'the transaction count is zero');
same($read['pages'],1,'an empty ledger is still one page');

// -------------------------------------------------------- C. credit and debit

echo "\nC. Credit, debit and the derived balance\n";
$credit=nexa_credit($userA,100,'اعتبار اولیه','manual','seed-a');
truthy($credit['ok'],'a credit is accepted');
same($credit['balance'],100,'the credit raises the balance');
truthy($credit['entry_id']!==null,'the credit returns its ledger id');
same($credit['duplicate'],false,'the first post is not a duplicate');
$debit=nexa_debit($userA,30,'برداشت آزمایشی','manual','debit-a');
truthy($debit['ok'],'a debit within the balance is accepted');
same($debit['balance'],70,'the debit lowers the balance');
same(nexa_balance($userA),70,'the balance equals the sum of the ledger');
same(nx_count('SELECT SUM(amount) FROM nexa_transactions WHERE user_id=?',[$userA]),70,'SQL SUM agrees with nexa_balance()');
$read=nexa_read($userA);
same($read['balance'],70,'the read model reports the derived balance');
same($read['earned_total'],100,'lifetime credit is 100');
same($read['spent_total'],30,'lifetime debit is 30');
same($read['total'],2,'the ledger has two movements');
same(count($read['transactions']),2,'the first page carries both movements');
same($read['transactions'][0]['kind'],'spend','the newest movement is first');
same($read['transactions'][0]['direction'],'debit','a spend is a debit movement');
same($read['transactions'][0]['amount'],-30,'the spend amount is negative');
same($read['transactions'][1]['direction'],'credit','an earn is a credit movement');
same($read['transactions'][1]['amount'],100,'the credit amount is positive');
truthy(is_int($read['transactions'][0]['id']),'the entry id is an integer');
truthy(isset($read['transactions'][0]['created_at'],$read['transactions'][0]['reason']),'each entry explains itself (time and reason)');

// ------------------------------------------------------------ D. validation

echo "\nD. Validation refuses malformed movements\n";
same(nexa_credit($userA,0,'صفر','manual')['reason'],'invalid_amount','a zero credit is refused');
same(nexa_credit($userA,-10,'منفی','manual')['reason'],'invalid_amount','a negative credit is refused');
same(nexa_debit($userA,0,'صفر','manual')['reason'],'invalid_amount','a zero debit is refused');
same(nexa_debit($userA,-5,'منفی','manual')['reason'],'invalid_amount','a negative debit is refused');
same(nexa_credit($userA,10,'ab','manual')['reason'],'invalid_reason','a too-short reason is refused');
same(nexa_credit($userA,10,str_repeat('x',201),'manual')['reason'],'invalid_reason','a too-long reason is refused');
same(nexa_credit($userA,10,'دلیل معتبر','Bad Source')['reason'],'invalid_source','a malformed source is refused');
same(nexa_credit($userA,10,'دلیل معتبر','manual','bad key with spaces')['reason'],'invalid_source_key','a malformed source key is refused');
same(nexa_credit(999999,10,'دلیل معتبر','manual')['reason'],'user_not_found','an unknown learner is refused');
same(nexa_post_entry($userA,'gift',10,'دلیل معتبر')['reason'],'invalid_kind','an unknown kind is refused');
same(nexa_post_entry($userA,'earn',-10,'دلیل معتبر')['reason'],'invalid_amount','an earn with a negative amount is refused');
same(nexa_post_entry($userA,'spend',10,'دلیل معتبر')['reason'],'invalid_amount','a spend with a positive amount is refused');
same(nexa_balance($userA),70,'refused movements change nothing');

// ----------------------------------------------------- E. no negative balance

echo "\nE. A balance cannot go below zero\n";
$over=nexa_debit($userA,71,'برداشت بیش از موجودی','manual','over-a');
falsy($over['ok'],'a debit larger than the balance is refused');
same($over['reason'],'insufficient_balance','the refusal names the balance rule');
same($over['balance'],70,'the refusal reports the unchanged balance');
same(nexa_balance($userA),70,'the balance is unchanged after the refused debit');
$adjust=nexa_adjust_authorized($userA,-80,'اصلاح منفی آزمون',nx_admin('nexa-admin-x','09050000001'),'suite','adjust-x');
falsy($adjust['ok'],'an operator adjustment may not take the balance negative');
same(nexa_balance($userA),70,'the balance is unchanged after the refused adjustment');
$exact=nexa_debit($userA,70,'برداشت دقیقاً تا صفر','manual','exact-a');
truthy($exact['ok'],'a debit equal to the balance is accepted');
same(nexa_balance($userA),0,'the balance reaches exactly zero');
same(nexa_consistency_report(),[],'no learner has a negative balance');

// ---------------------------------------------------- F. idempotency

echo "\nF. A repeated movement is a no-op\n";
$userB=nx_user('09150000002');
$first=nexa_credit($userB,50,'پاداش تکراری‌آزمون','manual','same-key');
$second=nexa_credit($userB,50,'پاداش تکراری‌آزمون','manual','same-key');
truthy($first['ok'] && !$first['duplicate'],'the first post is recorded');
truthy($second['ok'] && $second['duplicate'],'the repeated post is reported as a duplicate');
same($second['entry_id'],$first['entry_id'],'the duplicate points at the existing entry');
same(nexa_balance($userB),50,'the duplicate did not change the balance');
same(nx_count('SELECT COUNT(*) FROM nexa_transactions WHERE user_id=?',[$userB]),1,'only one row was written');
$otherSource=nexa_credit($userB,50,'پاداش منبع دیگر','other','same-key');
truthy($otherSource['ok'] && !$otherSource['duplicate'],'the same key from another source is a new movement');
same(nexa_balance($userB),100,'the balance includes the second source movement');
$noKey=nexa_credit($userB,5,'بدون کلید','manual');
$noKeyAgain=nexa_credit($userB,5,'بدون کلید','manual');
truthy($noKey['ok'] && !$noKey['duplicate'] && $noKeyAgain['ok'] && !$noKeyAgain['duplicate'],'two movements without a key are both recorded');
same(nexa_balance($userB),110,'the balance includes both keyless movements');

// --------------------------------------------------- G. authorization

echo "\nG. Operator adjustments are authorized and audited\n";
$activeAdmin=nx_admin('nexa-admin','09050000002','active');
$disabledAdmin=nx_admin('nexa-admin-off','09050000003','disabled');
throws(fn()=>nexa_adjust_authorized($userB,10,'اصلاح بدون مدیر',0),'a zero admin id is refused');
throws(fn()=>nexa_adjust_authorized($userB,10,'اصلاح مدیر ناشناس',999999),'an unknown admin is refused');
throws(fn()=>nexa_adjust_authorized($userB,10,'اصلاح مدیر غیرفعال',$disabledAdmin),'a disabled admin is refused');
same(nexa_balance($userB),110,'unauthorized attempts change nothing');
$adjusted=nexa_adjust_authorized($userB,20,'اصلاح مجاز آزمون',$activeAdmin,'suite','adj-ok');
truthy($adjusted['ok'],'an active admin adjustment is accepted');
same($adjusted['balance'],130,'the adjustment changes the balance');
same(nx_count("SELECT COUNT(*) FROM gamification_audit_logs WHERE subject_type='nexa' AND subject_id=? AND action='accepted' AND actor_type='admin' AND actor_id=?",[$userB,$activeAdmin]),1,'the accepted adjustment is audited');
$auditRow=q("SELECT detail_json FROM gamification_audit_logs WHERE subject_type='nexa' AND subject_id=? AND action='accepted'",[$userB])->fetch();
$auditDetail=json_decode((string)$auditRow['detail_json'],true);
same($auditDetail['amount'],20,'the audit row records the amount');
$rejected=nexa_adjust_authorized($userB,-999,'اصلاح ردشده',$activeAdmin,'suite','adj-bad');
falsy($rejected['ok'],'an adjustment below zero is refused');
same(nx_count("SELECT COUNT(*) FROM gamification_audit_logs WHERE subject_type='nexa' AND subject_id=? AND action='rejected' AND outcome='denied'",[$userB]),1,'the rejected adjustment is audited');
$duplicateAdjust=nexa_adjust_authorized($userB,20,'اصلاح مجاز آزمون',$activeAdmin,'suite','adj-ok');
truthy($duplicateAdjust['ok'] && $duplicateAdjust['duplicate'],'repeating the same adjustment key is a duplicate');
same(nexa_balance($userB),130,'the duplicate adjustment did not change the balance');

// ------------------------------------------ H. isolation and pagination

echo "\nH. Isolation and pagination\n";
$userC=nx_user('09150000003');
nexa_credit($userC,7,'اعتبار کاربر سوم','manual','c-1');
same(nexa_balance($userC),7,'a second learner has their own balance');
same(nexa_balance($userA),0,'the first learner is unaffected by the second');
same(nexa_history($userC)['total'],1,'the second learner sees only their own ledger');
same(nexa_history($userA)['total'],3,'the first learner sees only their own three movements');
$paged=nexa_history($userB,1,2);
same($paged['per_page'],2,'per_page caps the page size');
same($paged['total'],5,'the paged history reports the full count');
same(count($paged['items']),2,'the page carries at most per_page items');
same($paged['pages'],3,'five rows at two per page is three pages');
$pageTwo=nexa_history($userB,2,2);
same(count($pageTwo['items']),2,'the second page carries the rest');
truthy($paged['items'][0]['id']>$paged['items'][1]['id'],'rows are newest first');
truthy($pageTwo['items'][0]['id']<$paged['items'][1]['id'],'pages continue without overlap');
same(nexa_history($userB,99,2)['page'],99,'an out-of-range page is reported as asked');

// ------------------------------------------------------ I. HTTP boundary

echo "\nI. No request can write to the ledger\n";
$router=(string)file_get_contents(ROOT.'/src/router.php');
$app=(string)file_get_contents(ROOT.'/src/app.php');
truthy(preg_match("~['\"]gamification/nexa['\"]~",$router)===1,'the NEXA read route exists');
falsy(str_contains($app,"'gamification/nexa"),'no POST handler accepts a NEXA path');
falsy(preg_match('~nexa_(credit|debit|post_entry|adjust_authorized)\s*\(~',$router.$app)===1,'the request layer never calls a ledger writer');
$writers=[];
foreach (glob(ROOT.'/src/*.php') ?: [] as $file) {
    $source=(string)file_get_contents($file);
    if (preg_match_all('~INSERT (?:OR IGNORE )?INTO nexa_transactions~',$source)) $writers[]=basename($file);
}
same($writers,['nexa.php'],'only the NEXA module writes a ledger row');
$routeBlock=strpos($router,'gamification/nexa');
truthy($routeBlock!==false,'the read route is located in the router');

// -------------------------------------------------------- J. diagnostics

echo "\nJ. Diagnostics\n";
$stats=nexa_stats();
truthy($stats['entries']>=8,'diagnostics count the ledger rows');
truthy($stats['holders']>=3,'diagnostics count the holders');
same($stats['negative_balances'],0,'diagnostics report no negative balance');
same(nexa_consistency_report(),[],'the consistency report is empty on healthy data');
q("INSERT INTO nexa_transactions(user_id,amount,kind,reason,source) VALUES (?,-50,'spend','ردیف دستی','suite')",[$userC]);
same(count(nexa_consistency_report()),1,'a manually inserted negative balance is caught by the consistency report');
q('DELETE FROM nexa_transactions WHERE user_id=? AND reason=?',[$userC,'ردیف دستی']);
same(nexa_consistency_report(),[],'the report clears once the bad row is gone');

// -------------------------------------------------------- K. concurrency

echo "\nK. Concurrent writes\n";
$userD=nx_user('09150000004');
nexa_credit($userD,100,'موجودی مسابقه','manual','race-seed');
$worker=$work.'/nexa-worker.php';
file_put_contents($worker,<<<'PHP'
<?php
define('ROOT',getenv('APP_ROOT'));
putenv('DB_DSN=sqlite:'.getenv('NEXA_DB'));
putenv('LOG_DIR='.getenv('NEXA_LOG'));
putenv('APP_ENV=test');
require ROOT.'/src/app.php';
db()->exec('PRAGMA busy_timeout=25000');
$mode=(string)getenv('NEXA_MODE');
$userId=(int)getenv('NEXA_USER');
if ($mode==='debit') $result=nexa_debit($userId,80,'برداشت هم‌زمان','race');
else $result=nexa_credit($userId,25,'اعتبار هم‌زمان','race',(string)getenv('NEXA_KEY'));
if ($result['ok'] && !$result['duplicate']) echo 'posted';
elseif ($result['ok'] && $result['duplicate']) echo 'duplicate';
else echo $result['reason'];
PHP);
function nx_race(string $worker,array $env,string $mode,int $count): array {
    $handles=[]; $pipes=[];
    for ($i=0;$i<$count;$i++) {
        $childEnv=array_merge($env,['NEXA_MODE'=>$mode]);
        $handles[]=proc_open([PHP_BINARY,$worker],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,$childEnv);
    }
    $answers=[];
    foreach ($handles as $index=>$handle) {
        $answers[]=trim(stream_get_contents($pipes[$index][1]));
        $errors=trim(stream_get_contents($pipes[$index][2]));
        proc_close($handle);
        if ($errors!=='') bad('worker error: '.$errors);
    }
    return $answers;
}
$env=array_merge(getenv(),['APP_ROOT'=>ROOT,'NEXA_DB'=>$dbPath,'NEXA_LOG'=>$work.'/logs','NEXA_USER'=>(string)$userD]);
$answers=nx_race($worker,$env,'debit',4);
same(count(array_filter($answers,static fn(string $a): bool => $a==='posted')),1,'exactly one concurrent debit succeeds');
same(count(array_filter($answers,static fn(string $a): bool => $a==='insufficient_balance')),3,'the other three are refused for insufficient balance');
same(nexa_balance($userD),20,'the balance after four concurrent debits of 80 from 100 is 20');
same(nx_count("SELECT COUNT(*) FROM nexa_transactions WHERE user_id=? AND kind='spend'",[$userD]),1,'only one spend row exists');
$envKey=array_merge($env,['NEXA_KEY'=>'race-key']);
$answers=nx_race($worker,$envKey,'credit',4);
same(count(array_filter($answers,static fn(string $a): bool => $a==='posted')),1,'exactly one concurrent credit with the same key is recorded');
same(count(array_filter($answers,static fn(string $a): bool => $a==='duplicate')),3,'the other three see the duplicate');
same(nexa_balance($userD),45,'the duplicate credit was applied once');
same(nx_count("SELECT COUNT(*) FROM nexa_transactions WHERE user_id=? AND source_key='race-key'",[$userD]),1,'the unique key leaves one row');

// ----------------------------------------- L. filters, details, labels

echo "\nL. Filters, transaction details and read-model fields\n";
$userE=nx_user('09150000005');
$inCredit=nexa_credit($userE,40,'پاداش دورهٔ آزمایشی','course','course-1');
$outDebit=nexa_debit($userE,15,'هزینهٔ چالش آزمایشی','challenge','challenge-1');
$adjustEntry=nexa_adjust_authorized($userE,-5,'اصلاح آزمایشی',$activeAdmin,'suite','adj-e');
truthy($inCredit['ok'] && $outDebit['ok'] && $adjustEntry['ok'],'the mixed ledger is recorded');
$inEntry=nexa_entry($userE,(int)$inCredit['entry_id']);
truthy($inEntry!==null,'a learner can read their own transaction detail');
same($inEntry['flow'],'incoming','the credit detail is an incoming movement');
same($inEntry['flow_label'],'دریافتی','the credit detail carries its Persian flow label');
same($inEntry['category'],'course','a course-sourced credit is categorised as course');
same($inEntry['category_label'],'دوره','the category label is provided for the UI');
same($inEntry['status'],'completed','the ledger row reports its real completed status');
same($inEntry['status_label'],'موفق','the status label is provided for the UI');
same($inEntry['reference'],'NEXA-'.str_pad((string)$inCredit['entry_id'],6,'0',STR_PAD_LEFT),'the transaction reference is derived from the ledger id');
same($inEntry['title'],'پاداش دورهٔ آزمایشی','the transaction title is the stored reason');
same($inEntry['reason'],'پاداش دورهٔ آزمایشی','the detail carries the stored reason');
same($inEntry['source'],'course','the detail carries the stored source');
truthy(isset($inEntry['created_at']) && $inEntry['created_at']!=='','the detail carries the timestamp');
$outEntry=nexa_entry($userE,(int)$outDebit['entry_id']);
same($outEntry['flow'],'outgoing','the debit detail is an outgoing movement');
same($outEntry['flow_label'],'مصرف‌شده','the debit detail carries its Persian flow label');
same($outEntry['category'],'challenge','a challenge-sourced debit is categorised as challenge');
$adjEntry=nexa_entry($userE,(int)$adjustEntry['entry_id']);
same($adjEntry['category'],'adjustment','an adjustment is categorised as adjustment');
same($adjEntry['category_label'],'اصلاح موجودی','the adjustment category label is provided');
same(nexa_entry($userE,999999),null,'an unknown transaction resolves to null');
$foreignEntry=nexa_entry($userC,(int)$inCredit['entry_id']);
same($foreignEntry,null,'another learner cannot read this transaction detail');

$defaults=nexa_list_filters([]);
same($defaults['filter'],'all','the default filter is all');
same($defaults['page'],1,'the default page is one');
same($defaults['per_page'],10,'the default page size is ten');
same($defaults['from'],null,'no default start date');
same(nexa_list_filters(['filter'=>'incoming','page'=>'2','per_page'=>'5']),['filter'=>'incoming','from'=>null,'to'=>null,'page'=>2,'per_page'=>5],'a valid filter query is parsed');
throws(fn()=>nexa_list_filters(['filter'=>'weird']),'an unknown filter is refused');
throws(fn()=>nexa_list_filters(['from'=>'2026-13-40']),'an invalid start date is refused');
throws(fn()=>nexa_list_filters(['to'=>'not-a-date']),'an invalid end date is refused');
throws(fn()=>nexa_list_filters(['from'=>'2026-12-10','to'=>'2026-12-01']),'a reversed date range is refused');
throws(fn()=>nexa_list_filters(['page'=>'abc']),'a non-numeric page is refused');
throws(fn()=>nexa_list_filters(['page'=>'0']),'a zero page is refused');
throws(fn()=>nexa_list_filters(['per_page'=>'abc']),'a non-numeric page size is refused');
$incomingList=nexa_history($userE,1,20,['filter'=>'incoming']);
same($incomingList['total'],1,'the incoming filter counts only positive movements');
same($incomingList['items'][0]['amount'],40,'the incoming filter returns the positive movement');
$outgoingList=nexa_history($userE,1,20,['filter'=>'outgoing']);
same($outgoingList['total'],2,'the outgoing filter counts only negative movements');
truthy($outgoingList['items'][0]['amount']<0 && $outgoingList['items'][1]['amount']<0,'the outgoing filter returns only negative movements');
$allList=nexa_history($userE);
same($allList['total'],3,'the unfiltered history returns every movement');
same(nexa_history($userE,1,20,['filter'=>'incoming','from'=>'2026-01-10','to'=>'2026-01-10'])['total'],0,'a date range with no rows returns an empty page');
q("UPDATE nexa_transactions SET created_at='2026-01-10 09:30:00' WHERE id=?",[(int)$inCredit['entry_id']]);
$rangeList=nexa_history($userE,1,20,['from'=>'2026-01-10','to'=>'2026-01-10']);
same($rangeList['total'],1,'the date range keeps only movements inside the range');
same($rangeList['items'][0]['id'],(int)$inCredit['entry_id'],'the date-filtered row is the one inside the range');
$readFiltered=nexa_read($userE,1,10,['filter'=>'incoming','from'=>'2026-01-10','to'=>'2026-01-10']);
same($readFiltered['filter'],'incoming','the read model echoes the applied filter');
same($readFiltered['from'],'2026-01-10','the read model echoes the start date');
same($readFiltered['total'],1,'the read model applies the filters to its totals');
$routerSource=(string)file_get_contents(ROOT.'/src/router.php');
truthy(str_contains($routerSource,'gamification/nexa/transaction/'),'the detail route is registered in the router');
truthy(str_contains($routerSource,'nexa_list_filters($_GET)'),'the list route validates its query with the shared filter parser');

echo "\nAll NEXA checks passed.\n";
