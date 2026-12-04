<?php
declare(strict_types=1);

// Support ticketing.
//
// The repository already carried two support tables from the early panel:
// tickets (owner, subject, priority, open/closed) and ticket_replies (a flat
// thread). They are kept and extended here instead of being replaced: the
// existing student page and the account-deletion path still read them, and the
// migration backfills every legacy row. The domain is split into the four
// responsibilities the support brief names, expressed as function groups in the
// native style of this codebase rather than as framework-style classes:
//
//   ticket_auth_*    — TicketAuthorizationService: who may see or change what
//   ticket_status_*  — TicketStatusService: the lifecycle and its transitions
//   ticket_*         — TicketService: tickets, counts, close/reopen
//   ticket_message_* — TicketMessageService: messages, read state, unread counts
//
// Every write is validated and authorized here; the HTTP layer in support_api.php
// only parses input and shapes output. Times are stored in UTC with the same
// gmdate('Y-m-d H:i:s') form the rest of the schema uses.

const SUPPORT_TICKET_STATUSES = ['open','awaiting_support','awaiting_user','answered','closed'];
const SUPPORT_OPEN_STATUSES = ['open','awaiting_support','awaiting_user','answered'];
// The one list both panels render: the student form, the list filter and the
// admin queue all read it from the bootstrap endpoint, so a category can never
// exist in one place and be missing from another.
const SUPPORT_CATEGORIES = [
    'account'=>'حساب کاربری',
    'course'=>'دوره‌ها و آموزش',
    'workspace'=>'Python Workspace',
    'projects'=>'پروژه‌ها و چالش‌ها',
    'billing'=>'پرداخت و اشتراک',
    'technical'=>'گزارش خطا',
    'other'=>'سایر موارد',
];
// The stored priority keeps the Persian labels the early table already used, so
// legacy rows and the existing panel stay readable; the API speaks in stable
// machine codes and maps both ways.
const SUPPORT_PRIORITIES = ['low'=>'کم','normal'=>'متوسط','high'=>'زیاد','urgent'=>'بحرانی'];
const SUPPORT_PRIORITY_BY_LABEL = ['کم'=>'low','متوسط'=>'normal','زیاد'=>'high','بحرانی'=>'urgent'];
const SUPPORT_SUBJECT_MIN = 5;
const SUPPORT_SUBJECT_MAX = 180;
const SUPPORT_OPENING_MESSAGE_MIN = 10;
const SUPPORT_MESSAGE_MIN = 1;
const SUPPORT_MESSAGE_MAX = 5000;
const SUPPORT_CREATE_LIMIT = 5;
const SUPPORT_CREATE_WINDOW = 3600;
const SUPPORT_MESSAGE_LIMIT = 20;
const SUPPORT_MESSAGE_WINDOW = 600;
const SUPPORT_REOPEN_DAYS = 7;
const SUPPORT_PAGE_DEFAULT = 20;
const SUPPORT_PAGE_MAX = 50;
const SUPPORT_MESSAGE_PAGE_MAX = 100;

class TicketError extends RuntimeException {
    public int $status;
    public string $errorCode;
    public array $fields;
    public ?int $retryAfter;

    public function __construct(int $status,string $errorCode,string $message,array $fields=[],?int $retryAfter=null) {
        parent::__construct($message);
        $this->status=$status;
        $this->errorCode=$errorCode;
        $this->fields=$fields;
        $this->retryAfter=$retryAfter;
    }
}

function support_now(): string { return gmdate('Y-m-d H:i:s'); }

// A public ticket number is opaque and unguessable, but it is only a label:
// every read and write still resolves the row against the signed-in account
// (or the admin role), never against the number alone.
function support_public_id(): string { return 'NV-'.strtoupper(bin2hex(random_bytes(6))); }

function support_public_id_valid(string $value): bool { return (bool)preg_match('/^NV-[A-F0-9]{12}$/D',$value); }

function support_status_valid(string $status): bool { return in_array($status,SUPPORT_TICKET_STATUSES,true); }

// The badge text is part of the contract: a panel never translates a status by
// itself. $self switches the one status whose wording depends on who is
// looking — a student is told the reply is «waiting for you», an agent is told
// it is waiting for the customer.
function support_status_label(string $status,bool $self=false): string {
    return [
        'open'=>'باز',
        'awaiting_support'=>'در انتظار پاسخ پشتیبانی',
        'awaiting_user'=>$self ? 'منتظر پاسخ شما' : 'در انتظار پاسخ کاربر',
        'answered'=>'پاسخ داده شده',
        'closed'=>'بسته شده',
    ][$status] ?? 'نامشخص';
}

function support_category_code(mixed $value): ?string {
    $code=is_string($value) ? strtolower(trim($value)) : '';
    return isset(SUPPORT_CATEGORIES[$code]) ? $code : null;
}

function support_priority_code(mixed $value): ?string {
    if (!is_string($value)) return null;
    $value=trim($value);
    if (isset(SUPPORT_PRIORITIES[$value])) return $value;
    return SUPPORT_PRIORITY_BY_LABEL[$value] ?? null;
}

function support_priority_label(string $code): string { return SUPPORT_PRIORITIES[$code] ?? SUPPORT_PRIORITIES['normal']; }

function support_request_key(mixed $value): ?string {
    if ($value===null || $value==='') return null;
    if (!is_string($value) || !preg_match('/^[A-Za-z0-9_-]{8,64}$/D',$value)) {
        throw new TicketError(422,'validation_error','کلید درخواست معتبر نیست.',['request_key'=>'کلید باید ۸ تا ۶۴ نویسهٔ لاتین، رقم، خط تیره یا زیرخط باشد.']);
    }
    return $value;
}

function support_page_int(mixed $value,int $default,int $min,int $max): int {
    $page=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);
    return $page===false || $page===null ? $default : (int)$page;
}

function support_reopen_deadline(array $ticket): ?int {
    if (($ticket['status'] ?? '')!=='closed' || empty($ticket['closed_at'])) return null;
    $closed=strtotime((string)$ticket['closed_at'].' UTC');
    return $closed===false ? null : $closed+SUPPORT_REOPEN_DAYS*86400;
}

function support_reopen_allowed(array $ticket,bool $admin): bool {
    if (($ticket['status'] ?? '')!=='closed') return false;
    if ($admin) return true;
    $deadline=support_reopen_deadline($ticket);
    return $deadline!==null && time()<=$deadline;
}

// ---------------------------------------------------------------- authorization

function ticket_is_admin(array $user): bool { return ($user['role'] ?? '')==='admin'; }

function ticket_auth_owner(array $user,array $ticket): bool {
    return (int)($user['id'] ?? 0)>0 && (int)($user['id'] ?? 0)===(int)($ticket['user_id'] ?? 0);
}

function ticket_auth_can_view(array $user,array $ticket): bool {
    return ticket_is_admin($user) || ticket_auth_owner($user,$ticket);
}

function ticket_require_admin(array $user): void {
    if (!ticket_is_admin($user)) throw new TicketError(403,'forbidden','این عملیات فقط برای مدیر پشتیبانی مجاز است.');
}

// A student's lookup always names the owner in the WHERE clause. A ticket that
// belongs to somebody else is reported as missing, not as forbidden, so the
// endpoint cannot be used to confirm that a public id exists.
function ticket_find_for_user(array $user,string $publicId): array {
    if (!support_public_id_valid($publicId)) throw new TicketError(404,'not_found','تیکت پیدا نشد.');
    $sql='SELECT t.*,u.name AS owner_name,u.phone AS owner_phone FROM tickets t INNER JOIN users u ON u.id=t.user_id WHERE t.public_id=?';
    $params=[$publicId];
    if (!ticket_is_admin($user)) { $sql.=' AND t.user_id=?'; $params[]=(int)$user['id']; }
    $row=q($sql,$params)->fetch();
    if (!$row) throw new TicketError(404,'not_found','تیکت پیدا نشد.');
    return $row;
}

// The legacy panel addresses a ticket by its numeric row id. The owner is still
// part of the lookup; an id from another account never resolves.
function ticket_public_id_for_owner(int $ticketId,int $userId): ?string {
    $public=q('SELECT public_id FROM tickets WHERE id=? AND user_id=?',[$ticketId,$userId])->fetchColumn();
    return is_string($public) && $public!=='' ? $public : null;
}

// ---------------------------------------------------------------------- status

function ticket_status_transition_allowed(string $from,string $to,bool $admin): bool {
    if (!support_status_valid($from) || !support_status_valid($to)) return false;
    if ($from===$to) return true;
    // Only a support agent may move a ticket between statuses directly; a
    // student moves it through the events that own each transition (message,
    // read, close, reopen).
    if (!$admin) return false;
    // A closed ticket has to be reopened before it can take a support-side
    // status such as answered or awaiting_user.
    if ($from==='closed') return in_array($to,['open','awaiting_support'],true);
    return true;
}

function ticket_lock_row(int $ticketId): array {
    $sql='SELECT * FROM tickets WHERE id=?';
    if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') $sql.=' FOR UPDATE';
    $row=q($sql,[$ticketId])->fetch();
    if (!$row) throw new TicketError(404,'not_found','تیکت پیدا نشد.');
    return $row;
}

// ------------------------------------------------------------- notifications

// The platform has no per-user notification table: its event stream is
// activities, and its badge surface is the unread count. Support events are
// recorded there and nothing is faked as email or SMS, because neither is
// configured for support in this deployment.
function ticket_notify(int $userId,string $event,array $ticket,array $extra=[]): void {
    try {
        record_activity_event($userId,$event,array_merge([
            'ticket'=>(string)($ticket['public_id'] ?? ''),
            'status'=>(string)($ticket['status'] ?? ''),
        ],$extra));
    } catch (Throwable $e) {
        // A failed audit row must not undo a ticket that was already committed.
        error_log('Support notification failed: '.get_class($e));
    }
}

// ------------------------------------------------------------------ payloads

function ticket_payload(array $row,bool $viewerIsAdmin=false): array {
    $category=isset(SUPPORT_CATEGORIES[(string)($row['category'] ?? '')]) ? (string)$row['category'] : 'other';
    $priority=support_priority_code((string)($row['priority'] ?? '')) ?? 'normal';
    $payload=[
        'public_id'=>(string)($row['public_id'] ?? ''),
        'subject'=>(string)($row['subject'] ?? ''),
        'category'=>$category,
        'category_label'=>SUPPORT_CATEGORIES[$category],
        'status'=>(string)($row['status'] ?? 'open'),
        'status_label'=>support_status_label((string)($row['status'] ?? 'open'),!$viewerIsAdmin),
        'priority'=>$priority,
        'priority_label'=>support_priority_label($priority),
        'created_at'=>(string)($row['created_at'] ?? ''),
        'updated_at'=>(string)($row['updated_at'] ?? ''),
        'last_message_at'=>(string)($row['last_message_at'] ?? ''),
        'closed_at'=>($row['closed_at'] ?? null) !== null ? (string)$row['closed_at'] : null,
        'unread_count'=>(int)($row['unread_count'] ?? 0),
    ];
    if (array_key_exists('message_count',$row)) $payload['message_count']=(int)$row['message_count'];
    if ($viewerIsAdmin) {
        $payload['owner']=[
            'id'=>(int)($row['user_id'] ?? 0),
            'name'=>trim((string)($row['owner_name'] ?? ''))!=='' ? trim((string)$row['owner_name']) : 'کاربر Noventix',
            'phone'=>(string)($row['owner_phone'] ?? ''),
        ];
    }
    return $payload;
}

function ticket_message_payload(array $row): array {
    return [
        'id'=>(int)$row['id'],
        'ticket'=>(string)($row['public_id'] ?? ''),
        'sender_type'=>(string)($row['sender_type'] ?? 'student'),
        'sender_id'=>(int)$row['user_id'],
        'sender_name'=>trim((string)($row['sender_name'] ?? ''))!=='' ? trim((string)$row['sender_name']) : 'کاربر Noventix',
        'is_support'=>(string)($row['sender_type'] ?? 'student')==='admin',
        'message'=>(string)$row['body'],
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>(string)($row['updated_at'] ?? $row['created_at']),
        'read_at'=>($row['read_at'] ?? null) !== null ? (string)$row['read_at'] : null,
    ];
}

// ------------------------------------------------------------- rate limiting

// Limits are counted from the tables themselves rather than a separate bucket
// table: the rows that the limit protects are the rows it counts. A duplicate
// request is recognised before the guard, so a retried submit is never charged
// twice.
function ticket_rate_guard(string $action,int $userId): void {
    $create=$action==='create';
    $table=$create ? 'tickets' : 'ticket_replies';
    $column='user_id';
    $limit=$create ? SUPPORT_CREATE_LIMIT : SUPPORT_MESSAGE_LIMIT;
    $window=$create ? SUPPORT_CREATE_WINDOW : SUPPORT_MESSAGE_WINDOW;
    $since=gmdate('Y-m-d H:i:s',time()-$window);
    $count=(int)q('SELECT COUNT(*) FROM '.$table.' WHERE '.$column.'=? AND created_at>=?',[$userId,$since])->fetchColumn();
    if ($count<$limit) return;
    $oldest=(string)q('SELECT MIN(created_at) FROM '.$table.' WHERE '.$column.'=? AND created_at>=?',[$userId,$since])->fetchColumn();
    $elapsed=$oldest!=='' ? max(0,time()-(int)strtotime($oldest.' UTC')) : 0;
    $retry=max(1,$window-$elapsed);
    throw new TicketError(429,'rate_limited',$create
        ? 'تعداد تیکت‌های تازه در این بازه زیاد است؛ کمی بعد دوباره تلاش کنید.'
        : 'تعداد پیام‌های ارسالی در این بازه زیاد است؛ کمی بعد دوباره تلاش کنید.',[],$retry);
}

// ------------------------------------------------------------- TicketService

function ticket_unique_public_id(): string {
    for ($i=0;$i<6;$i++) {
        $candidate=support_public_id();
        if (!q('SELECT 1 FROM tickets WHERE public_id=?',[$candidate])->fetchColumn()) return $candidate;
    }
    throw new TicketError(500,'server_error','ثبت تیکت ممکن نشد؛ دوباره تلاش کنید.');
}

function ticket_create(array $user,array $input): array {
    $userId=(int)$user['id'];
    $subject=is_string($input['subject'] ?? null) ? trim($input['subject']) : '';
    $message=is_string($input['message'] ?? null) ? trim($input['message']) : '';
    $category=support_category_code($input['category'] ?? 'other');
    $priority=support_priority_code($input['priority'] ?? 'normal');
    $requestKey=support_request_key($input['request_key'] ?? null);
    $fields=[];
    if (mb_strlen($subject)<SUPPORT_SUBJECT_MIN || mb_strlen($subject)>SUPPORT_SUBJECT_MAX) $fields['subject']='موضوع باید بین '.SUPPORT_SUBJECT_MIN.' تا '.SUPPORT_SUBJECT_MAX.' نویسه باشد.';
    if (mb_strlen($message)<SUPPORT_OPENING_MESSAGE_MIN || mb_strlen($message)>SUPPORT_MESSAGE_MAX) $fields['message']='متن اولیه باید بین '.SUPPORT_OPENING_MESSAGE_MIN.' تا '.SUPPORT_MESSAGE_MAX.' نویسه باشد.';
    if ($category===null) $fields['category']='دستهٔ درخواست معتبر نیست.';
    if ($priority===null) $fields['priority']='اولویت معتبر نیست.';
    if ($fields) throw new TicketError(422,'validation_error','اطلاعات تیکت کامل یا معتبر نیست.',$fields);

    if ($requestKey!==null) {
        $existing=q('SELECT * FROM tickets WHERE user_id=? AND request_key=?',[$userId,$requestKey])->fetch();
        if ($existing) return ['ticket'=>ticket_payload(ticket_find_for_user($user,(string)$existing['public_id']),ticket_is_admin($user)),'deduplicated'=>true];
    }
    ticket_rate_guard('create',$userId);

    $now=support_now();
    $publicId=ticket_unique_public_id();
    $senderType=ticket_is_admin($user) ? 'admin' : 'student';
    $pdo=db();
    $pdo->beginTransaction();
    try {
        q('INSERT INTO tickets(user_id,public_id,subject,category,priority,status,request_key,created_at,updated_at,last_message_at) VALUES (?,?,?,?,?,?,?,?,?,?)',[
            $userId,$publicId,$subject,$category,support_priority_label($priority),'open',$requestKey,$now,$now,$now,
        ]);
        $ticketId=(int)$pdo->lastInsertId();
        q('INSERT INTO ticket_replies(ticket_id,user_id,sender_type,body,created_at,updated_at) VALUES (?,?,?,?,?,?)',[$ticketId,$userId,$senderType,$message,$now,$now]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // The unique (user, request_key) index is the real guard when two
        // identical submits arrive together: the loser reads the winner.
        if ($e->getCode()==='23000' && $requestKey!==null) {
            $existing=q('SELECT * FROM tickets WHERE user_id=? AND request_key=?',[$userId,$requestKey])->fetch();
            if ($existing) return ['ticket'=>ticket_payload(ticket_find_for_user($user,(string)$existing['public_id']),ticket_is_admin($user)),'deduplicated'=>true];
        }
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    $ticket=ticket_find_for_user($user,$publicId);
    ticket_notify($userId,'ticket_created',$ticket);
    return ['ticket'=>ticket_payload($ticket,ticket_is_admin($user)),'deduplicated'=>false];
}

// The WHERE clause the list and the CSV export share. Keeping it in one place
// means a filter the owner applied to the queue is applied identically to the
// file, including the LIKE escaping and the date window.
function ticket_filter_sql(array $filters,bool $admin,int $userId,string $unreadType): array {
    $where=[];
    $whereParams=[];
    if (!$admin) { $where[]='t.user_id=?'; $whereParams[]=$userId; }
    $status=(string)($filters['status'] ?? '');
    if ($status!=='' && support_status_valid($status)) { $where[]='t.status=?'; $whereParams[]=$status; }
    $category=(string)($filters['category'] ?? '');
    if ($category!=='' && isset(SUPPORT_CATEGORIES[$category])) { $where[]='t.category=?'; $whereParams[]=$category; }
    $priority=(string)($filters['priority'] ?? '');
    if ($priority!=='' && isset(SUPPORT_PRIORITIES[$priority])) { $where[]='t.priority=?'; $whereParams[]=support_priority_label($priority); }
    // The panel's own search and date window. The student list never sends these
    // keys, so its query and its results are unchanged.
    $search=trim((string)($filters['q'] ?? ''));
    if ($search!=='') {
        $like='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],mb_substr($search,0,60)).'%';
        $where[]="(t.public_id LIKE ? ESCAPE '\\' OR t.subject LIKE ? ESCAPE '\\' OR u.name LIKE ? ESCAPE '\\' OR u.phone LIKE ? ESCAPE '\\')";
        array_push($whereParams,$like,$like,$like,$like);
    }
    $from=(string)($filters['from'] ?? '');
    if ($from!=='') { $where[]='t.created_at>=?'; $whereParams[]=$from; }
    $to=(string)($filters['to'] ?? '');
    if ($to!=='') { $where[]='t.created_at<?'; $whereParams[]=$to; }
    if (!empty($filters['unread'])) {
        $where[]='EXISTS (SELECT 1 FROM ticket_replies r WHERE r.ticket_id=t.id AND r.sender_type=? AND r.read_at IS NULL)';
        $whereParams[]=$unreadType;
    }
    return [$where ? ' WHERE '.implode(' AND ',$where) : '',$whereParams];
}

function ticket_list(array $user,array $filters,int $page,int $perPage): array {
    $admin=ticket_is_admin($user);
    $page=max(1,$page);
    $perPage=min(SUPPORT_PAGE_MAX,max(1,$perPage));
    $unreadType=$admin ? 'student' : 'admin';
    [$whereSql,$whereParams]=ticket_filter_sql($filters,$admin,(int)$user['id'],$unreadType);
    // The join is shared by the count and the page, so a filter that reads a
    // user column is applied identically to both.
    $fromSql=' FROM tickets t INNER JOIN users u ON u.id=t.user_id';
    $total=(int)q('SELECT COUNT(*)'.$fromSql.$whereSql,$whereParams)->fetchColumn();
    // A page past the end is clamped to the last page, so a stale link shows the
    // final page instead of an empty table.
    $pages=$total>0 ? (int)ceil($total/$perPage) : 0;
    if ($pages>0) $page=min($page,$pages);
    $offset=($page-1)*$perPage;
    // Ordering runs on the server so a page is consistent: only these clauses
    // are ever concatenated, and each ends with id DESC so the sort is stable.
    $orders=[
        'activity'=>'COALESCE(t.last_message_at,t.created_at) DESC, t.id DESC',
        'created'=>'t.created_at DESC, t.id DESC',
        'oldest'=>'t.created_at ASC, t.id ASC',
        'status'=>"CASE t.status WHEN 'open' THEN 1 WHEN 'awaiting_support' THEN 2 WHEN 'awaiting_user' THEN 3 WHEN 'answered' THEN 4 ELSE 5 END ASC, t.id DESC",
    ];
    $order=$orders[(string)($filters['sort'] ?? '')] ?? $orders['activity'];
    $sql='SELECT t.*,u.name AS owner_name,u.phone AS owner_phone,'
        .'(SELECT COUNT(*) FROM ticket_replies r WHERE r.ticket_id=t.id AND r.sender_type=? AND r.read_at IS NULL) AS unread_count '
        .$fromSql.$whereSql
        .' ORDER BY '.$order.' LIMIT '.$perPage.' OFFSET '.$offset;
    $rows=q($sql,array_merge([$unreadType],$whereParams))->fetchAll();
    $items=[];
    foreach ($rows as $row) $items[]=ticket_payload($row,$admin);
    return [
        'items'=>$items,
        'page'=>$page,
        'per_page'=>$perPage,
        'total'=>$total,
        'pages'=>$pages,
    ];
}

function ticket_get(array $user,string $publicId): array {
    $ticket=ticket_find_for_user($user,$publicId);
    $admin=ticket_is_admin($user);
    $payload=ticket_payload($ticket,$admin);
    $payload['message_count']=(int)q('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id=?',[(int)$ticket['id']])->fetchColumn();
    $payload['can_close']=$ticket['status']!=='closed';
    $payload['can_reopen']=support_reopen_allowed($ticket,$admin);
    $deadline=support_reopen_deadline($ticket);
    $payload['reopen_until']=$deadline!==null ? gmdate('Y-m-d H:i:s',$deadline) : null;
    return $payload;
}

function ticket_counts(int $userId): array {
    $rows=q('SELECT status,COUNT(*) AS total FROM tickets WHERE user_id=? GROUP BY status',[$userId])->fetchAll();
    $by=[];
    foreach (SUPPORT_TICKET_STATUSES as $status) $by[$status]=0;
    $total=0;
    foreach ($rows as $row) {
        $status=(string)$row['status'];
        if (isset($by[$status])) $by[$status]=(int)$row['total'];
        $total+=(int)$row['total'];
    }
    return [
        'total'=>$total,
        'open'=>$total-$by['closed'],
        'closed'=>$by['closed'],
        'by_status'=>$by,
        'unread_messages'=>ticket_unread_total($userId),
    ];
}

function ticket_close(array $user,string $publicId): array {
    $ticket=ticket_find_for_user($user,$publicId);
    if ($ticket['status']==='closed') return ['ticket'=>ticket_get($user,$publicId),'changed'=>false];
    $pdo=db();
    $pdo->beginTransaction();
    try {
        $locked=ticket_lock_row((int)$ticket['id']);
        if ($locked['status']==='closed') { $pdo->commit(); return ['ticket'=>ticket_get($user,$publicId),'changed'=>false]; }
        $now=support_now();
        q("UPDATE tickets SET status='closed',closed_at=?,updated_at=? WHERE id=? AND status<>'closed'",[$now,$now,(int)$ticket['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $fresh=ticket_find_for_user($user,$publicId);
    ticket_notify((int)$fresh['user_id'],'ticket_closed',$fresh,['by'=>ticket_is_admin($user)?'admin':'owner']);
    return ['ticket'=>ticket_get($user,$publicId),'changed'=>true];
}

function ticket_reopen(array $user,string $publicId): array {
    $ticket=ticket_find_for_user($user,$publicId);
    if ($ticket['status']!=='closed') throw new TicketError(409,'not_closed','این تیکت بسته نیست.');
    if (!support_reopen_allowed($ticket,ticket_is_admin($user))) {
        throw new TicketError(409,'reopen_expired','مهلت بازکردن این تیکت به پایان رسیده است؛ برای موضوع تازه، تیکت جدید ثبت کنید.');
    }
    $pdo=db();
    $pdo->beginTransaction();
    try {
        $locked=ticket_lock_row((int)$ticket['id']);
        if ($locked['status']!=='closed') { $pdo->rollBack(); throw new TicketError(409,'not_closed','این تیکت بسته نیست.'); }
        $now=support_now();
        q("UPDATE tickets SET status='awaiting_support',closed_at=NULL,updated_at=? WHERE id=? AND status='closed'",[$now,(int)$ticket['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $fresh=ticket_find_for_user($user,$publicId);
    ticket_notify((int)$fresh['user_id'],'ticket_reopened',$fresh,['by'=>ticket_is_admin($user)?'admin':'owner']);
    return ['ticket'=>ticket_get($user,$publicId),'changed'=>true];
}

// Admin-only direct status change. The client proposes a target; the transition
// table and the row's current status decide whether it is accepted.
function ticket_set_status(array $admin,string $publicId,string $target): array {
    ticket_require_admin($admin);
    if (!support_status_valid($target)) throw new TicketError(422,'validation_error','وضعیت مقصد معتبر نیست.',['status'=>'وضعیت معتبر نیست.']);
    $ticket=ticket_find_for_user($admin,$publicId);
    if ($ticket['status']===$target) return ['ticket'=>ticket_get($admin,$publicId),'changed'=>false];
    if (!ticket_status_transition_allowed((string)$ticket['status'],$target,true)) {
        throw new TicketError(409,'invalid_transition','این تغییر وضعیت از وضعیت فعلی مجاز نیست.');
    }
    $pdo=db();
    $pdo->beginTransaction();
    try {
        $locked=ticket_lock_row((int)$ticket['id']);
        $from=(string)$locked['status'];
        if ($from===$target) { $pdo->commit(); return ['ticket'=>ticket_get($admin,$publicId),'changed'=>false]; }
        if (!ticket_status_transition_allowed($from,$target,true)) { $pdo->rollBack(); throw new TicketError(409,'invalid_transition','این تغییر وضعیت از وضعیت فعلی مجاز نیست.'); }
        $now=support_now();
        $closedAt=$target==='closed' ? $now : null;
        q('UPDATE tickets SET status=?,closed_at=?,updated_at=? WHERE id=? AND status=?',[$target,$closedAt,$now,(int)$ticket['id'],$from]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $fresh=ticket_find_for_user($admin,$publicId);
    ticket_notify((int)$fresh['user_id'],'ticket_status_changed',$fresh,['from'=>(string)$ticket['status'],'to'=>$target,'by'=>'admin']);
    return ['ticket'=>ticket_get($admin,$publicId),'changed'=>true];
}

// ----------------------------------------------------- TicketMessageService

// A reply's author is either a learner (user_id) or the panel owner
// (admin_account_id). The idempotency key is scoped to that author, so two
// different people can never collide on the same key.
function ticket_message_find_request(int $senderId,string $requestKey,?int $adminAccountId=null): ?array {
    $sql='SELECT r.*,CASE WHEN r.sender_type=\'admin\' THEN COALESCE(NULLIF(a.username,\'\'),\'پشتیبانی Noventix\') ELSE COALESCE(NULLIF(u.name,\'\'),\'کاربر Noventix\') END AS sender_name,t.public_id '
        .'FROM ticket_replies r LEFT JOIN users u ON u.id=r.user_id LEFT JOIN admin_accounts a ON a.id=r.admin_account_id '
        .'INNER JOIN tickets t ON t.id=r.ticket_id WHERE r.request_key=?';
    $params=[$requestKey];
    if ($adminAccountId!==null) { $sql.=' AND r.admin_account_id=?'; $params[]=$adminAccountId; }
    else { $sql.=' AND r.user_id=?'; $params[]=$senderId; }
    $row=q($sql,$params)->fetch();
    return $row ?: null;
}

// $adminAccountId is set only when the panel owner is writing; it records the
// owner's own identity instead of borrowing a learner's row. Every other caller
// passes nothing and keeps the learner behaviour exactly as it was.
function ticket_message_add(array $user,string $publicId,string $message,?string $requestKey,?int $adminAccountId=null): array {
    $ticket=ticket_find_for_user($user,$publicId);
    $admin=ticket_is_admin($user);
    $senderType=$admin ? 'admin' : 'student';
    $message=str_replace("\0",'',trim($message));
    if (mb_strlen($message)<SUPPORT_MESSAGE_MIN || mb_strlen($message)>SUPPORT_MESSAGE_MAX) {
        throw new TicketError(422,'validation_error','متن پیام معتبر نیست.',['message'=>'متن پیام باید بین '.SUPPORT_MESSAGE_MIN.' تا '.SUPPORT_MESSAGE_MAX.' نویسه باشد.']);
    }
    $requestKey=support_request_key($requestKey);

    if ($requestKey!==null) {
        $existing=ticket_message_find_request((int)$user['id'],$requestKey,$adminAccountId);
        if ($existing) {
            if ((int)$existing['ticket_id']!==(int)$ticket['id']) throw new TicketError(409,'duplicate_request','این کلید درخواست به تیکت دیگری تعلق دارد.');
            return ['message'=>ticket_message_payload($existing),'ticket'=>ticket_get($user,$publicId),'deduplicated'=>true];
        }
    }
    ticket_rate_guard('message',(int)$user['id']);

    $now=support_now();
    $reopened=false;
    $pdo=db();
    $pdo->beginTransaction();
    try {
        $locked=ticket_lock_row((int)$ticket['id']);
        if ($locked['status']==='closed') {
            // A student replying inside the reopen window brings the ticket back
            // instead of losing the message; outside it, the write is refused.
            if (!$admin && support_reopen_allowed($locked,false)) {
                q("UPDATE tickets SET status='awaiting_support',closed_at=NULL,updated_at=? WHERE id=? AND status='closed'",[$now,(int)$ticket['id']]);
                $reopened=true;
            } else {
                $pdo->rollBack();
                throw new TicketError(409,'closed','این تیکت بسته است؛ ابتدا آن را باز کنید.');
            }
        }
        q('INSERT INTO ticket_replies(ticket_id,user_id,admin_account_id,sender_type,body,request_key,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)',[
            (int)$ticket['id'],$adminAccountId===null ? (int)$user['id'] : null,$adminAccountId,$senderType,$message,$requestKey,$now,$now,
        ]);
        $messageId=(int)$pdo->lastInsertId();
        $target=$admin ? 'answered' : 'awaiting_support';
        q('UPDATE tickets SET status=?,last_message_at=?,updated_at=? WHERE id=?',[$target,$now,$now,(int)$ticket['id']]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e->getCode()==='23000' && $requestKey!==null) {
            $existing=ticket_message_find_request((int)$user['id'],$requestKey,$adminAccountId);
            if ($existing && (int)$existing['ticket_id']===(int)$ticket['id']) {
                return ['message'=>ticket_message_payload($existing),'ticket'=>ticket_get($user,$publicId),'deduplicated'=>true];
            }
        }
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    $fresh=ticket_find_for_user($user,$publicId);
    if ($reopened) ticket_notify((int)$fresh['user_id'],'ticket_reopened',$fresh,['by'=>'owner']);
    if ($admin) ticket_notify((int)$fresh['user_id'],'ticket_answered',$fresh,['message_id'=>$messageId]);
    $row=q('SELECT r.*,CASE WHEN r.sender_type=\'admin\' THEN COALESCE(NULLIF(a.username,\'\'),\'پشتیبانی Noventix\') ELSE COALESCE(NULLIF(u.name,\'\'),\'کاربر Noventix\') END AS sender_name,t.public_id FROM ticket_replies r LEFT JOIN users u ON u.id=r.user_id LEFT JOIN admin_accounts a ON a.id=r.admin_account_id INNER JOIN tickets t ON t.id=r.ticket_id WHERE r.id=?',[$messageId])->fetch();
    return ['message'=>ticket_message_payload($row),'ticket'=>ticket_get($user,$publicId),'deduplicated'=>false];
}

function ticket_message_list(array $user,string $publicId,?int $beforeId,int $limit): array {
    $ticket=ticket_find_for_user($user,$publicId);
    $limit=min(SUPPORT_MESSAGE_PAGE_MAX,max(1,$limit));
    $sql='SELECT r.*,CASE WHEN r.sender_type=\'admin\' THEN COALESCE(NULLIF(a.username,\'\'),\'پشتیبانی Noventix\') ELSE COALESCE(NULLIF(u.name,\'\'),\'کاربر Noventix\') END AS sender_name,t.public_id FROM ticket_replies r LEFT JOIN users u ON u.id=r.user_id LEFT JOIN admin_accounts a ON a.id=r.admin_account_id INNER JOIN tickets t ON t.id=r.ticket_id WHERE r.ticket_id=?';
    $params=[(int)$ticket['id']];
    if ($beforeId!==null && $beforeId>0) { $sql.=' AND r.id<?'; $params[]=$beforeId; }
    $sql.=' ORDER BY r.id DESC LIMIT '.($limit+1);
    $rows=q($sql,$params)->fetchAll();
    $hasMore=count($rows)>$limit;
    if ($hasMore) array_pop($rows);
    $rows=array_reverse($rows);
    $items=[];
    foreach ($rows as $row) $items[]=ticket_message_payload($row);
    return [
        'items'=>$items,
        'has_more'=>$hasMore,
        'next_before_id'=>$hasMore && $items ? $items[0]['id'] : null,
    ];
}

// Marking a thread read is the event that moves an answered ticket to
// awaiting_user: the support reply has now been seen, so the next move is the
// student's. Marking read twice is harmless.
function ticket_message_mark_read(array $user,string $publicId): array {
    $ticket=ticket_find_for_user($user,$publicId);
    $admin=ticket_is_admin($user);
    $counterpart=$admin ? 'student' : 'admin';
    $now=support_now();
    $marked=q('UPDATE ticket_replies SET read_at=? WHERE ticket_id=? AND sender_type=? AND read_at IS NULL',[$now,(int)$ticket['id'],$counterpart])->rowCount();
    $status=(string)$ticket['status'];
    if (!$admin && $status==='answered') {
        $remaining=(int)q("SELECT COUNT(*) FROM ticket_replies WHERE ticket_id=? AND sender_type='admin' AND read_at IS NULL",[(int)$ticket['id']])->fetchColumn();
        if ($remaining===0) {
            // The NOT EXISTS repeats the check inside the write, so a support
            // reply that arrives between the count and this update keeps the
            // ticket in answered instead of being silently treated as read.
            $moved=q("UPDATE tickets SET status='awaiting_user',updated_at=? WHERE id=? AND status='answered' AND NOT EXISTS (SELECT 1 FROM ticket_replies r WHERE r.ticket_id=tickets.id AND r.sender_type='admin' AND r.read_at IS NULL)",[$now,(int)$ticket['id']])->rowCount();
            if ($moved===1) $status='awaiting_user';
        }
    }
    return ['marked'=>$marked,'status'=>$status,'status_label'=>support_status_label($status,!$admin)];
}

function ticket_unread_total(int $userId): int {
    return (int)q("SELECT COUNT(*) FROM ticket_replies r INNER JOIN tickets t ON t.id=r.ticket_id WHERE t.user_id=? AND r.sender_type='admin' AND r.read_at IS NULL",[$userId])->fetchColumn();
}

// ------------------------------------------------------------------ attachments
//
// The table was created with the support schema; this is the first writer and
// reader. Files live outside the web root and are only reachable through a
// route that resolves the viewer's session and authorizes the ticket, so a
// guessed attachment id never yields somebody else's file.

const SUPPORT_ATTACHMENT_MAX = 3;
const SUPPORT_ATTACHMENT_BYTES = 5242880;

function support_attachment_dir(): string {
    $dir=dirname(__DIR__).'/storage/support-attachments';
    if (!is_dir($dir) && !mkdir($dir,0750,true) && !is_dir($dir)) {
        throw new TicketError(500,'storage_error','محل ذخیرهٔ پیوست‌ها آماده نشد.');
    }
    return $dir;
}

function support_attachment_types(): array {
    return [
        'image/jpeg'=>'jpg',
        'image/png'=>'png',
        'image/webp'=>'webp',
        'image/gif'=>'gif',
        'application/pdf'=>'pdf',
        'text/plain'=>'txt',
        'application/zip'=>'zip',
        'application/x-zip-compressed'=>'zip',
    ];
}

// $_FILES gives one shape for a single field and another for an array; this
// turns either into a plain list so the rest of the service has one case.
function support_attachment_normalize(array $files): array {
    $out=[];
    $names=is_array($files['name'] ?? null) ? $files['name'] : [$files['name'] ?? ''];
    $tmpNames=is_array($files['tmp_name'] ?? null) ? $files['tmp_name'] : [$files['tmp_name'] ?? ''];
    $errors=is_array($files['error'] ?? null) ? $files['error'] : [$files['error'] ?? UPLOAD_ERR_NO_FILE];
    $sizes=is_array($files['size'] ?? null) ? $files['size'] : [$files['size'] ?? 0];
    foreach ($names as $index=>$name) {
        $error=(int)($errors[$index] ?? UPLOAD_ERR_NO_FILE);
        if ($error===UPLOAD_ERR_NO_FILE) continue;
        $out[]=['name'=>(string)$name,'tmp'=>(string)($tmpNames[$index] ?? ''),'error'=>$error,'size'=>(int)($sizes[$index] ?? 0)];
    }
    return $out;
}

function support_attachment_payload(array $row): array {
    return [
        'id'=>(int)$row['id'],
        'name'=>(string)$row['original_name'],
        'mime'=>(string)$row['mime_type'],
        'size'=>(int)$row['size_bytes'],
        'created_at'=>(string)$row['created_at'],
        'url'=>url('tickets/attachment/'.(int)$row['id']),
    ];
}

function support_attachment_size_label(int $bytes): string {
    if ($bytes>=1048576) return fa(rtrim(rtrim(number_format($bytes/1048576,1,'.',''),'0'),'.')).' مگابایت';
    if ($bytes>=1024) return fa((int)round($bytes/1024)).' کیلوبایت';
    return fa($bytes).' بایت';
}

function ticket_attachment_list(array $user,string $publicId): array {
    $ticket=ticket_find_for_user($user,$publicId);
    $rows=q('SELECT * FROM ticket_attachments WHERE ticket_id=? ORDER BY id ASC',[(int)$ticket['id']])->fetchAll();
    return array_map('support_attachment_payload',$rows);
}

// The one place a file may leave the server. The viewer must be the owner or an
// admin, and the stored path is rebuilt from the row's basename so a crafted
// value can never step outside the attachment directory.
function ticket_attachment_open(array $user,int $id): array {
    $row=q('SELECT a.*,t.user_id FROM ticket_attachments a INNER JOIN tickets t ON t.id=a.ticket_id WHERE a.id=?',[$id])->fetch();
    if (!$row) throw new TicketError(404,'not_found','این پیوست پیدا نشد.');
    if (!ticket_is_admin($user) && (int)$user['id']!==(int)$row['user_id']) throw new TicketError(404,'not_found','این پیوست پیدا نشد.');
    $path=support_attachment_dir().'/'.basename((string)$row['storage_path']);
    if (!is_file($path)) throw new TicketError(404,'not_found','فایل این پیوست در دسترس نیست.');
    return [$row,$path];
}

function ticket_attachment_upload(array $user,string $publicId,array $files): array {
    $ticket=ticket_find_for_user($user,$publicId);
    if ($ticket['status']==='closed') throw new TicketError(409,'ticket_closed','این تیکت بسته شده است و پیوست تازه نمی‌پذیرد.');
    $files=support_attachment_normalize($files);
    if (!$files) throw new TicketError(422,'validation_error','فایلی برای پیوست انتخاب نشده است.');
    $count=(int)q('SELECT COUNT(*) FROM ticket_attachments WHERE ticket_id=?',[(int)$ticket['id']])->fetchColumn();
    if ($count+count($files)>SUPPORT_ATTACHMENT_MAX) {
        throw new TicketError(422,'too_many_files','برای هر تیکت حداکثر '.SUPPORT_ATTACHMENT_MAX.' فایل می‌توانید پیوست کنید.',['files'=>'حداکثر '.SUPPORT_ATTACHMENT_MAX.' فایل مجاز است.']);
    }
    $types=support_attachment_types();
    $checked=[];
    foreach ($files as $file) {
        if ($file['error']!==UPLOAD_ERR_OK || $file['tmp']==='' || !is_uploaded_file($file['tmp'])) {
            throw new TicketError(422,'upload_failed','فایل ارسال نشد؛ دوباره تلاش کنید.',['files'=>'ارسال فایل کامل نشد.']);
        }
        if ($file['size']<1 || $file['size']>SUPPORT_ATTACHMENT_BYTES) {
            throw new TicketError(422,'file_too_large','هر فایل باید حداکثر ۵ مگابایت باشد.',['files'=>'حجم فایل بیش از حد مجاز است.']);
        }
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp']) ?: '';
        if (!isset($types[$mime])) {
            throw new TicketError(422,'file_type','فقط تصویر، PDF، متن یا فایل فشرده مجاز است.',['files'=>'نوع فایل مجاز نیست.']);
        }
        if (str_starts_with($mime,'image/') && @getimagesize($file['tmp'])===false) {
            throw new TicketError(422,'file_type','تصویر انتخاب‌شده معتبر نیست.',['files'=>'تصویر معتبر نیست.']);
        }
        $name=mb_substr(basename(str_replace('\\','/',$file['name'])),0,180);
        if ($name==='') $name='پیوست.'.$types[$mime];
        $checked[]=['tmp'=>$file['tmp'],'name'=>$name,'mime'=>$mime,'size'=>$file['size'],'ext'=>$types[$mime]];
    }
    $dir=support_attachment_dir();
    $stored=[];
    $saved=[];
    foreach ($checked as $file) {
        $storedName=bin2hex(random_bytes(16)).'.'.$file['ext'];
        if (!move_uploaded_file($file['tmp'],$dir.'/'.$storedName)) {
            foreach ($stored as $path) @unlink($path);
            throw new TicketError(500,'storage_error','ذخیرهٔ پیوست انجام نشد.');
        }
        $stored[]=$dir.'/'.$storedName;
        $saved[]=['stored'=>$storedName,'name'=>$file['name'],'mime'=>$file['mime'],'size'=>$file['size']];
    }
    $rows=[];
    $now=support_now();
    $pdo=db();
    try {
        $pdo->beginTransaction();
        foreach ($saved as $file) {
            q('INSERT INTO ticket_attachments(ticket_id,uploaded_by,storage_path,original_name,mime_type,size_bytes,created_at) VALUES (?,?,?,?,?,?,?)',[
                (int)$ticket['id'],(int)$user['id'],$file['stored'],$file['name'],$file['mime'],(int)$file['size'],$now,
            ]);
            $rows[]=(int)$pdo->lastInsertId();
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        foreach ($stored as $path) @unlink($path);
        throw $e;
    }
    $out=[];
    foreach ($rows as $id) {
        $row=q('SELECT * FROM ticket_attachments WHERE id=?',[$id])->fetch();
        if ($row) $out[]=support_attachment_payload($row);
    }
    return ['attachments'=>$out,'ticket'=>ticket_get($user,$publicId)];
}
