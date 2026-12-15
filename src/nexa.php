<?php
declare(strict_types=1);

/* NEXA: Noventix's virtual currency.

   NEXA is a separate economy: it is not XP and not a medal rank, and this
   module imports nothing from those systems. The wallet is an append-only
   ledger (`nexa_transactions`):

   * the balance is never stored — `nexa_balance()` is SUM(amount) for one
     learner, so the balance can never disagree with its own history;
   * every row is one signed movement: earn > 0, spend < 0, adjust <> 0;
   * `UNIQUE(user_id, source, source_key)` makes a repeated post with the same
     source identity a no-op, not a second credit;
   * a debit can never take the balance below zero: the check and the write
     are one atomic step for SQLite, and a locked row for MySQL.

   No earning or spending rule is active. There is no HTTP route that writes to
   this ledger: a learner can only read their own wallet through
   GET /gamification/nexa. A balance change can come only from trusted backend
   code calling nexa_credit()/nexa_debit(), or from an operator adjustment
   (`nexa_adjust_authorized()`), which requires an active administrator and is
   written to the gamification audit trail. */

const NEXA_CURRENCY = 'NEXA';
const NEXA_KINDS = ['earn','spend','adjust'];
const NEXA_REASON_MIN = 3;
const NEXA_REASON_MAX = 200;
const NEXA_SOURCE_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,63}$/D';
const NEXA_SOURCE_KEY_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D';
/* An upper bound on one movement. It is a sanity guard against a typo, not a
   product limit: no rule sets how much NEXA a movement may carry. */
const NEXA_AMOUNT_MAX = 1000000000;

// ------------------------------------------------------------------ reading

function nexa_balance(int $userId): int {
    if ($userId<=0) return 0;
    return (int)q('SELECT COALESCE(SUM(amount),0) FROM nexa_transactions WHERE user_id=?',[$userId])->fetchColumn();
}

function nexa_totals(int $userId): array {
    if ($userId<=0) return ['earned'=>0,'spent'=>0,'entries'=>0];
    $row=q("SELECT COALESCE(SUM(CASE WHEN amount>0 THEN amount ELSE 0 END),0) AS earned,"
        ." COALESCE(SUM(CASE WHEN amount<0 THEN -amount ELSE 0 END),0) AS spent, COUNT(*) AS entries"
        .' FROM nexa_transactions WHERE user_id=?',[$userId])->fetch();
    return ['earned'=>(int)$row['earned'],'spent'=>(int)$row['spent'],'entries'=>(int)$row['entries']];
}

function nexa_kind_direction(string $kind): string {
    return match ($kind) {
        'spend'=>'debit',
        'earn'=>'credit',
        default=>'adjust',
    };
}

/* The sign decides the money flow: a positive movement is incoming, a negative
   one is outgoing. The filter tabs and the two-colour list both read this. */
function nexa_flow(int $amount): string {
    return $amount>0 ? 'incoming' : 'outgoing';
}

/* The category is derived from the ledger's own kind and source, never typed
   by the browser. It is a code; the view owns the Persian label. */
function nexa_entry_category(string $kind,string $source): string {
    if ($kind==='adjust') return 'adjustment';
    $known=['reward'=>'reward','course'=>'course','challenge'=>'challenge','lesson'=>'lesson','quiz'=>'assessment','assessment'=>'assessment','exam'=>'assessment','system'=>'system','manual'=>'other','admin'=>'other'];
    return $known[strtolower($source)] ?? 'other';
}

/* Every ledger row is a committed, immutable movement: the table has no
   pending or failed state. The status reports exactly that fact. */
function nexa_entry_status(): string {
    return 'completed';
}

function nexa_reference(int $id): string {
    return 'NEXA-'.str_pad((string)$id,6,'0',STR_PAD_LEFT);
}

/* Display labels for the three read-model codes. They live beside the codes so
   the server-rendered page and the JSON detail endpoint can never disagree. */
function nexa_category_label(string $category): string {
    return match ($category) {
        'adjustment'=>'اصلاح موجودی',
        'reward'=>'پاداش',
        'course'=>'دوره',
        'challenge'=>'چالش',
        'lesson'=>'درس',
        'assessment'=>'ارزیابی',
        'system'=>'سیستمی',
        default=>'سایر',
    };
}

function nexa_status_label(string $status): string {
    return $status==='completed' ? 'موفق' : 'نامشخص';
}

function nexa_flow_label(string $flow): string {
    return $flow==='incoming' ? 'دریافتی' : 'مصرف‌شده';
}

function nexa_decode_entry(array $row): array {
    $kind=(string)$row['kind'];
    $amount=(int)$row['amount'];
    $source=(string)$row['source'];
    $category=nexa_entry_category($kind,$source);
    $status=nexa_entry_status();
    $flow=nexa_flow($amount);
    return [
        'id'=>(int)$row['id'],
        'amount'=>$amount,
        'kind'=>$kind,
        'direction'=>nexa_kind_direction($kind),
        'flow'=>$flow,
        'flow_label'=>nexa_flow_label($flow),
        'category'=>$category,
        'category_label'=>nexa_category_label($category),
        'status'=>$status,
        'status_label'=>nexa_status_label($status),
        'reference'=>nexa_reference((int)$row['id']),
        'title'=>(string)$row['reason'],
        'reason'=>(string)$row['reason'],
        'source'=>$source,
        'created_at'=>(string)$row['created_at'],
    ];
}

function nexa_date_valid(string $value): bool {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$match)) return false;
    $year=(int)$match[1]; $month=(int)$match[2]; $day=(int)$match[3];
    return $year>=2000 && $year<=2100 && checkdate($month,$day,$year);
}

/* Validates the wallet read query (direction filter, date range, page and
   page size). An invalid value is refused rather than silently ignored; the
   API answers 422. */
function nexa_list_filters(array $query): array {
    $filter=(string)($query['filter'] ?? 'all');
    if ($filter==='') $filter='all';
    if (!in_array($filter,['all','incoming','outgoing'],true)) throw new InvalidArgumentException('فیلتر تراکنش‌های NEXA معتبر نیست.');
    $from=trim((string)($query['from'] ?? ''));
    $to=trim((string)($query['to'] ?? ''));
    if ($from!=='' && !nexa_date_valid($from)) throw new InvalidArgumentException('تاریخ شروع معتبر نیست.');
    if ($to!=='' && !nexa_date_valid($to)) throw new InvalidArgumentException('تاریخ پایان معتبر نیست.');
    if ($from!=='' && $to!=='' && $from>$to) throw new InvalidArgumentException('بازهٔ تاریخ معتبر نیست.');
    $page=1;
    if (array_key_exists('page',$query) && $query['page']!=='' && $query['page']!==null) {
        $parsed=filter_var($query['page'],FILTER_VALIDATE_INT);
        if ($parsed===false || $parsed<1) throw new InvalidArgumentException('شمارهٔ صفحه معتبر نیست.');
        $page=(int)$parsed;
    }
    $perPage=10;
    if (array_key_exists('per_page',$query) && $query['per_page']!=='' && $query['per_page']!==null) {
        $parsed=filter_var($query['per_page'],FILTER_VALIDATE_INT);
        if ($parsed===false || $parsed<1) throw new InvalidArgumentException('اندازهٔ صفحه معتبر نیست.');
        $perPage=(int)$parsed;
    }
    return ['filter'=>$filter,'from'=>$from!=='' ? $from : null,'to'=>$to!=='' ? $to : null,'page'=>max(1,$page),'per_page'=>max(1,min(50,$perPage))];
}

function nexa_history_where(int $userId,array $filters): array {
    $where=['user_id=?'];
    $params=[$userId];
    $filter=(string)($filters['filter'] ?? 'all');
    if ($filter==='incoming') $where[]='amount>0';
    if ($filter==='outgoing') $where[]='amount<0';
    if (!empty($filters['from'])) { $where[]='created_at>=?'; $params[]=$filters['from'].' 00:00:00'; }
    if (!empty($filters['to'])) { $where[]='created_at<=?'; $params[]=$filters['to'].' 23:59:59'; }
    return [implode(' AND ',$where),$params];
}

function nexa_history(int $userId,int $page=1,int $perPage=20,array $filters=[]): array {
    $perPage=max(1,min(50,$perPage));
    $page=max(1,$page);
    [$where,$params]=nexa_history_where($userId,$filters);
    $total=(int)q('SELECT COUNT(*) FROM nexa_transactions WHERE '.$where,$params)->fetchColumn();
    $rows=q('SELECT id,user_id,amount,kind,reason,source,created_at FROM nexa_transactions WHERE '.$where.' ORDER BY id DESC LIMIT '.$perPage.' OFFSET '.min($page-1,10000)*$perPage,$params)->fetchAll();
    return [
        'items'=>array_map('nexa_decode_entry',$rows),
        'total'=>$total,
        'page'=>$page,
        'pages'=>max(1,(int)ceil($total/$perPage)),
        'per_page'=>$perPage,
    ];
}

/* One transaction of this learner's own ledger. A foreign id resolves to null
   and the API answers 404, so another member's entry is never exposed. */
function nexa_entry(int $userId,int $id): ?array {
    if ($userId<=0 || $id<=0) return null;
    $row=q('SELECT id,user_id,amount,kind,reason,source,created_at FROM nexa_transactions WHERE id=? AND user_id=?',[$id,$userId])->fetch();
    return $row ? nexa_decode_entry($row) : null;
}

function nexa_summary(int $userId): array {
    $totals=nexa_totals($userId);
    return [
        'currency'=>NEXA_CURRENCY,
        'balance'=>nexa_balance($userId),
        'earned_total'=>$totals['earned'],
        'spent_total'=>$totals['spent'],
    ];
}

/* The payload GET /gamification/nexa returns: the learner's own balance,
   lifetime totals and one filtered page of the ledger, newest first. */
function nexa_read(int $userId,int $page=1,int $perPage=10,array $filters=[]): array {
    $history=nexa_history($userId,$page,$perPage,$filters);
    return array_merge(nexa_summary($userId),[
        'transactions'=>$history['items'],
        'total'=>$history['total'],
        'page'=>$history['page'],
        'pages'=>$history['pages'],
        'per_page'=>$history['per_page'],
        'filter'=>(string)($filters['filter'] ?? 'all'),
        'from'=>$filters['from'] ?? null,
        'to'=>$filters['to'] ?? null,
    ]);
}

// ------------------------------------------------------------------ writing

function nexa_result(bool $ok,string $reason,string $message,array $extra=[]): array {
    return array_merge(['ok'=>$ok,'reason'=>$reason,'message'=>$message,'entry_id'=>null,'balance'=>0,'duplicate'=>false],$extra);
}

function nexa_validate_post(int $userId,string $kind,int $amount,string $reason,string $source,?string $sourceKey): array {
    if ($userId<=0) return ['ok'=>false,'reason'=>'user_not_found','message'=>'کاربر مشخص نیست.'];
    if (!$user=q('SELECT id FROM users WHERE id=?',[$userId])->fetch()) {
        return ['ok'=>false,'reason'=>'user_not_found','message'=>'کاربر موردنظر وجود ندارد.'];
    }
    if (!in_array($kind,NEXA_KINDS,true)) return ['ok'=>false,'reason'=>'invalid_kind','message'=>'نوع تراکنش NEXA معتبر نیست.'];
    if ($amount===0 || abs($amount)>NEXA_AMOUNT_MAX) return ['ok'=>false,'reason'=>'invalid_amount','message'=>'مبلغ تراکنش NEXA معتبر نیست.'];
    if ($kind==='earn' && $amount<=0) return ['ok'=>false,'reason'=>'invalid_amount','message'=>'مبلغ اعتبار باید مثبت باشد.'];
    if ($kind==='spend' && $amount>=0) return ['ok'=>false,'reason'=>'invalid_amount','message'=>'مبلغ برداشت باید منفی باشد.'];
    $reason=trim($reason);
    $length=mb_strlen($reason);
    if ($length<NEXA_REASON_MIN || $length>NEXA_REASON_MAX) {
        return ['ok'=>false,'reason'=>'invalid_reason','message'=>'دلیل تراکنش باید بین '.NEXA_REASON_MIN.' تا '.NEXA_REASON_MAX.' نویسه باشد.'];
    }
    if (!preg_match(NEXA_SOURCE_PATTERN,$source)) {
        return ['ok'=>false,'reason'=>'invalid_source','message'=>'منبع تراکنش NEXA معتبر نیست.'];
    }
    if ($sourceKey!==null && !preg_match(NEXA_SOURCE_KEY_PATTERN,$sourceKey)) {
        return ['ok'=>false,'reason'=>'invalid_source_key','message'=>'شناسهٔ منبع تراکنش NEXA معتبر نیست.'];
    }
    return ['ok'=>true,'reason'=>'valid','message'=>''];
}

function nexa_is_unique_violation(Throwable $error): bool {
    if ($error instanceof PDOException && (string)$error->getCode()==='23000') return true;
    $message=$error->getMessage();
    return stripos($message,'UNIQUE constraint failed')!==false || stripos($message,'Duplicate entry')!==false;
}

/* Writes one ledger row. `$amount` is already signed and its sign has been
   checked against `$kind`. A repeated (user, source, source_key) returns
   ok=true, duplicate=true and leaves the balance untouched. */
function nexa_post_entry(int $userId,string $kind,int $amount,string $reason,string $source='system',?string $sourceKey=null,?int $actorId=null): array {
    $validated=nexa_validate_post($userId,$kind,$amount,$reason,$source,$sourceKey);
    if (!$validated['ok']) return nexa_result(false,$validated['reason'],$validated['message'],[ 'balance'=>nexa_balance($userId)]);
    $reason=trim($reason);

    $existing=nexa_find_by_source($userId,$source,$sourceKey);
    if ($existing!==null) {
        return nexa_result(true,'duplicate','این تراکنش قبلاً ثبت شده است.',[
            'entry_id'=>$existing,'balance'=>nexa_balance($userId),'duplicate'=>true,
        ]);
    }

    $pdo=db();
    $driver=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $ownTransaction=!$pdo->inTransaction();
    try {
        if ($driver==='sqlite') {
            // The balance check and the insert are one statement under SQLite's
            // write lock, so two simultaneous debits cannot both pass it.
            $inserted=q('INSERT INTO nexa_transactions(user_id,amount,kind,reason,source,source_key,actor_id)'
                .' SELECT ?,?,?,?,?,?,?'
                .' WHERE (SELECT COALESCE(SUM(amount),0) FROM nexa_transactions WHERE user_id=?)+?>=0',
                [$userId,$amount,$kind,$reason,$source,$sourceKey,$actorId,$userId,$amount]);
            if ($inserted->rowCount()!==1) {
                return nexa_result(false,'insufficient_balance','موجودی NEXA برای این تراکنش کافی نیست.',['balance'=>nexa_balance($userId)]);
            }
            $entryId=(int)$pdo->lastInsertId();
            $newBalance=nexa_balance($userId);
        } else {
            if ($ownTransaction) $pdo->beginTransaction();
            // Lock the learner's row so a concurrent balance change waits and
            // the check below sees the committed state.
            q('SELECT id FROM users WHERE id=? FOR UPDATE',[$userId])->fetch();
            $balance=nexa_balance($userId);
            if ($balance+$amount<0) {
                if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
                return nexa_result(false,'insufficient_balance','موجودی NEXA برای این تراکنش کافی نیست.',['balance'=>$balance]);
            }
            q('INSERT INTO nexa_transactions(user_id,amount,kind,reason,source,source_key,actor_id) VALUES (?,?,?,?,?,?,?)',
                [$userId,$amount,$kind,$reason,$source,$sourceKey,$actorId]);
            $entryId=(int)$pdo->lastInsertId();
            $newBalance=$balance+$amount;
            if ($ownTransaction) $pdo->commit();
        }
    } catch (Throwable $error) {
        if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
        if ($sourceKey!==null && nexa_is_unique_violation($error)) {
            $existing=nexa_find_by_source($userId,$source,$sourceKey);
            if ($existing!==null) {
                return nexa_result(true,'duplicate','این تراکنش قبلاً ثبت شده است.',[
                    'entry_id'=>$existing,'balance'=>nexa_balance($userId),'duplicate'=>true,
                ]);
            }
        }
        throw $error;
    }
    // Logged after the write: a line written before a rollback would claim a
    // movement that never happened.
    log_info('nexa','post','NEXA ledger entry recorded',[
        'user_id'=>$userId,
        'entry_id'=>$entryId,
        'amount'=>$amount,
        'kind'=>$kind,
        'source'=>$source,
        'has_source_key'=>$sourceKey!==null,
        'actor_id'=>$actorId,
        'balance'=>$newBalance,
    ]);
    return nexa_result(true,'posted','تراکنش NEXA ثبت شد.',['entry_id'=>$entryId,'balance'=>$newBalance,'duplicate'=>false]);
}

function nexa_find_by_source(int $userId,string $source,?string $sourceKey): ?int {
    if ($sourceKey===null) return null;
    $id=q('SELECT id FROM nexa_transactions WHERE user_id=? AND source=? AND source_key=?',[$userId,$source,$sourceKey])->fetchColumn();
    return $id===false ? null : (int)$id;
}

/* Trusted backend entry points for a future approved earning/spending rule.
   Neither is reachable over HTTP. */
function nexa_credit(int $userId,int $amount,string $reason,string $source='system',?string $sourceKey=null,?int $actorId=null): array {
    if ($amount<=0) return nexa_result(false,'invalid_amount','مبلغ اعتبار باید عددی مثبت باشد.',['balance'=>nexa_balance($userId)]);
    return nexa_post_entry($userId,'earn',$amount,$reason,$source,$sourceKey,$actorId);
}

function nexa_debit(int $userId,int $amount,string $reason,string $source='system',?string $sourceKey=null,?int $actorId=null): array {
    if ($amount<=0) return nexa_result(false,'invalid_amount','مبلغ برداشت باید عددی مثبت باشد.',['balance'=>nexa_balance($userId)]);
    return nexa_post_entry($userId,'spend',-$amount,$reason,$source,$sourceKey,$actorId);
}

/* An operator correction. Like medal_assign_authorized(), it requires an
   active administrator account and records who made the change. */
function nexa_adjust_authorized(int $userId,int $amount,string $reason,int $adminId,string $source='manual',?string $sourceKey=null): array {
    if ($adminId<=0) throw new InvalidArgumentException('Authorization is required to adjust a NEXA balance.');
    $admin=q("SELECT id FROM admin_accounts WHERE id=? AND status='active'",[$adminId])->fetch();
    if (!$admin) throw new InvalidArgumentException('Authorization is required to adjust a NEXA balance.');
    $result=nexa_post_entry($userId,'adjust',$amount,$reason,$source,$sourceKey,$adminId);
    gamification_audit_log([
        'subject_type'=>'nexa','subject_id'=>$userId,'event_key'=>null,
        'action'=>$result['ok'] ? ($result['duplicate'] ? 'duplicate' : 'accepted') : 'rejected',
        'outcome'=>$result['ok'] ? ($result['duplicate'] ? 'duplicate' : 'success') : 'denied',
        'actor_type'=>'admin','actor_id'=>$adminId,
        'failure_category'=>$result['ok'] ? null : $result['reason'],
        'detail_json'=>['amount'=>$amount,'reason'=>$reason,'source'=>$source,'result'=>$result['reason']],
    ]);
    return $result;
}

// ---------------------------------------------------------------- diagnostics

/* Any learner whose ledger sums to a negative balance. An empty list is the
   healthy state; the write path is designed to make this impossible. */
function nexa_consistency_report(int $limit=50): array {
    $limit=max(1,min(500,$limit));
    $rows=q('SELECT user_id,SUM(amount) AS balance FROM nexa_transactions GROUP BY user_id HAVING SUM(amount)<0 ORDER BY user_id LIMIT '.$limit)->fetchAll();
    return array_map(static fn(array $row): array => ['user_id'=>(int)$row['user_id'],'balance'=>(int)$row['balance']],$rows);
}

function nexa_stats(): array {
    $row=q("SELECT COUNT(*) AS entries, COUNT(DISTINCT user_id) AS holders,"
        ." COALESCE(SUM(CASE WHEN amount>0 THEN amount ELSE 0 END),0) AS credited,"
        ." COALESCE(SUM(CASE WHEN amount<0 THEN -amount ELSE 0 END),0) AS debited"
        .' FROM nexa_transactions')->fetch();
    return [
        'entries'=>(int)$row['entries'],
        'holders'=>(int)$row['holders'],
        'credited'=>(int)$row['credited'],
        'debited'=>(int)$row['debited'],
        'negative_balances'=>count(nexa_consistency_report(500)),
    ];
}
