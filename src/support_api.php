<?php
declare(strict_types=1);

// JSON contract for the support domain.
//
// Task 2 (student panel) and Task 3 (admin panel) consume these endpoints; no
// UI is rendered here. The HTTP layer only parses input, calls the service
// functions in support.php and shapes the answer. Every POST arrives through
// handle_post(), which has already enforced the session CSRF token (sent as the
// X-CSRF-Token header by a JSON client); every protected read resolves the user
// from the session, never from a request parameter.
//
// Answer shape:
//   success  { "ok": true,  "data": ... }
//   failure  { "ok": false, "error": { "code", "message", "fields"?, "retry_after"? } }

function support_api_encode(array $payload): string {
    return json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE);
}

function support_api_json(int $status,array $payload,?int $retryAfter=null): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    if ($retryAfter!==null) header('Retry-After: '.max(1,$retryAfter));
    echo support_api_encode($payload);
    exit;
}

function support_api_get(string $path): void { support_api_run($path,'GET'); }

function support_api_post(string $path): void { support_api_run($path,'POST'); }

function support_api_run(string $path,string $method): void {
    try {
        [$status,$payload]=support_api_dispatch($path,$method);
        support_api_json($status,$payload);
    } catch (TicketError $e) {
        $error=['code'=>$e->errorCode,'message'=>$e->getMessage()];
        if ($e->fields) $error['fields']=$e->fields;
        if ($e->retryAfter!==null) $error['retry_after']=$e->retryAfter;
        support_api_json($e->status,['ok'=>false,'error'=>$error],$e->retryAfter);
    } catch (Throwable $e) {
        // The class is logged; the response never carries SQL, paths or a trace.
        error_log('Support API failed: '.get_class($e));
        support_api_json(500,['ok'=>false,'error'=>['code'=>'server_error','message'=>'سرویس پشتیبانی موقتاً در دسترس نیست. کمی بعد دوباره تلاش کنید.']]);
    }
}

function support_api_require_user(): array {
    $u=user();
    if (!$u || (int)($u['id'] ?? 0)<1) throw new TicketError(401,'auth_required','برای استفاده از پشتیبانی وارد حساب خود شوید.');
    return $u;
}

function support_api_require_admin(): array {
    $u=support_api_require_user();
    if (!ticket_is_admin($u)) throw new TicketError(403,'forbidden','این بخش فقط برای مدیر پشتیبانی در دسترس است.');
    return $u;
}

function support_api_method(string $method,string $allowed): void {
    if ($method!==$allowed) throw new TicketError(405,'method_not_allowed','این متد برای این مسیر مجاز نیست.');
}

// A JSON client sends a body; the legacy form path sends $_POST. The body is
// capped before decoding so a large payload cannot be turned into memory.
function support_api_input(): array {
    $type=strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (!str_contains($type,'application/json')) return $_POST;
    $raw=file_get_contents('php://input');
    if ($raw===false) throw new TicketError(400,'invalid_json','بدنهٔ درخواست خوانده نشد.');
    if (strlen($raw)>65536) throw new TicketError(413,'payload_too_large','بدنهٔ درخواست بیش از حد بزرگ است.');
    if (trim($raw)==='') return [];
    try { $data=json_decode($raw,true,32,JSON_THROW_ON_ERROR); }
    catch (JsonException $e) { throw new TicketError(400,'invalid_json','بدنهٔ درخواست JSON معتبر نیست.'); }
    if (!is_array($data)) throw new TicketError(400,'invalid_json','بدنهٔ درخواست باید یک شیء JSON باشد.');
    return $data;
}

function support_api_query_int(string $key,int $default,int $min,int $max): int {
    return support_page_int($_GET[$key] ?? null,$default,$min,$max);
}

function support_api_status_list(bool $self=false): array {
    $list=[];
    foreach (SUPPORT_TICKET_STATUSES as $status) $list[]=['code'=>$status,'label'=>support_status_label($status,$self)];
    return $list;
}

function support_api_category_list(): array {
    $list=[];
    foreach (SUPPORT_CATEGORIES as $code=>$label) $list[]=['code'=>$code,'label'=>$label];
    return $list;
}

function support_api_priority_list(): array {
    $list=[];
    foreach (SUPPORT_PRIORITIES as $code=>$label) $list[]=['code'=>$code,'label'=>$label];
    return $list;
}

function support_api_dispatch(string $path,string $method): array {
    if ($path==='api/support/bootstrap') {
        support_api_method($method,'GET');
        $u=support_api_require_user();
        return [200,['ok'=>true,'data'=>[
            'user'=>['id'=>(int)$u['id'],'name'=>trim((string)$u['name'])],
            'csrf'=>csrf(),
            'statuses'=>support_api_status_list(true),
            'categories'=>support_api_category_list(),
            'priorities'=>support_api_priority_list(),
            'counts'=>ticket_counts((int)$u['id']),
            'reopen_days'=>SUPPORT_REOPEN_DAYS,
            'limits'=>[
                'subject'=>['min'=>SUPPORT_SUBJECT_MIN,'max'=>SUPPORT_SUBJECT_MAX],
                'opening_message'=>['min'=>SUPPORT_OPENING_MESSAGE_MIN,'max'=>SUPPORT_MESSAGE_MAX],
                'message'=>['min'=>SUPPORT_MESSAGE_MIN,'max'=>SUPPORT_MESSAGE_MAX],
                'create_per_hour'=>SUPPORT_CREATE_LIMIT,
                'messages_per_ten_minutes'=>SUPPORT_MESSAGE_LIMIT,
            ],
        ]]];
    }

    if ($path==='api/support/counts') {
        support_api_method($method,'GET');
        $u=support_api_require_user();
        return [200,['ok'=>true,'data'=>ticket_counts((int)$u['id'])]];
    }

    if ($path==='api/support/tickets') {
        if ($method==='GET') {
            $u=support_api_require_user();
            $list=ticket_list($u,['status'=>(string)($_GET['status'] ?? ''),'sort'=>(string)($_GET['sort'] ?? '')],support_api_query_int('page',1,1,100000),support_api_query_int('per_page',SUPPORT_PAGE_DEFAULT,1,SUPPORT_PAGE_MAX));
            return [200,['ok'=>true,'data'=>$list]];
        }
        support_api_method($method,'POST');
        $u=support_api_require_user();
        $result=ticket_create($u,support_api_input());
        return [$result['deduplicated'] ? 200 : 201,['ok'=>true,'data'=>$result]];
    }

    if (preg_match('~^api/support/tickets/(NV-[A-F0-9]{12})$~D',$path,$match)) {
        support_api_method($method,'GET');
        $u=support_api_require_user();
        return [200,['ok'=>true,'data'=>ticket_get($u,$match[1])]];
    }

    if (preg_match('~^api/support/tickets/(NV-[A-F0-9]{12})/messages$~D',$path,$match)) {
        $u=support_api_require_user();
        if ($method==='GET') {
            $before=support_api_query_int('before_id',0,0,2147483647);
            $list=ticket_message_list($u,$match[1],$before>0?$before:null,support_api_query_int('limit',50,1,SUPPORT_MESSAGE_PAGE_MAX));
            return [200,['ok'=>true,'data'=>$list]];
        }
        support_api_method($method,'POST');
        $input=support_api_input();
        $message=$input['message'] ?? $input['body'] ?? '';
        $result=ticket_message_add($u,$match[1],is_string($message) ? $message : '',$input['request_key'] ?? null);
        return [$result['deduplicated'] ? 200 : 201,['ok'=>true,'data'=>$result]];
    }

    if (preg_match('~^api/support/tickets/(NV-[A-F0-9]{12})/attachments$~D',$path,$match)) {
        $u=support_api_require_user();
        if ($method==='GET') return [200,['ok'=>true,'data'=>['items'=>ticket_attachment_list($u,$match[1]),'max'=>SUPPORT_ATTACHMENT_MAX]]];
        support_api_method($method,'POST');
        $files=$_FILES['files'] ?? $_FILES['attachments'] ?? null;
        if (!is_array($files)) throw new TicketError(422,'validation_error','فایلی برای پیوست انتخاب نشده است.',['files'=>'فایل انتخاب نشده است.']);
        return [201,['ok'=>true,'data'=>ticket_attachment_upload($u,$match[1],$files)]];
    }

    if (preg_match('~^api/support/tickets/(NV-[A-F0-9]{12})/read$~D',$path,$match)) {
        support_api_method($method,'POST');
        $u=support_api_require_user();
        return [200,['ok'=>true,'data'=>ticket_message_mark_read($u,$match[1])]];
    }

    if (preg_match('~^api/support/tickets/(NV-[A-F0-9]{12})/close$~D',$path,$match)) {
        support_api_method($method,'POST');
        $u=support_api_require_user();
        return [200,['ok'=>true,'data'=>ticket_close($u,$match[1])]];
    }

    if (preg_match('~^api/support/tickets/(NV-[A-F0-9]{12})/reopen$~D',$path,$match)) {
        support_api_method($method,'POST');
        $u=support_api_require_user();
        return [200,['ok'=>true,'data'=>ticket_reopen($u,$match[1])]];
    }

    // ---- admin integration surface: explicit admin authorization, no admin UI

    if ($path==='api/support/admin/tickets') {
        support_api_method($method,'GET');
        $u=support_api_require_admin();
        $filters=[
            'status'=>(string)($_GET['status'] ?? ''),
            'category'=>(string)($_GET['category'] ?? ''),
            'priority'=>(string)($_GET['priority'] ?? ''),
            'unread'=>($_GET['unread'] ?? '')==='1',
        ];
        $list=ticket_list($u,$filters,support_api_query_int('page',1,1,100000),support_api_query_int('per_page',SUPPORT_PAGE_DEFAULT,1,SUPPORT_PAGE_MAX));
        return [200,['ok'=>true,'data'=>$list]];
    }

    if (preg_match('~^api/support/admin/tickets/(NV-[A-F0-9]{12})$~D',$path,$match)) {
        support_api_method($method,'GET');
        $u=support_api_require_admin();
        return [200,['ok'=>true,'data'=>ticket_get($u,$match[1])]];
    }

    if (preg_match('~^api/support/admin/tickets/(NV-[A-F0-9]{12})/messages$~D',$path,$match)) {
        $u=support_api_require_admin();
        if ($method==='GET') {
            $before=support_api_query_int('before_id',0,0,2147483647);
            $list=ticket_message_list($u,$match[1],$before>0?$before:null,support_api_query_int('limit',50,1,SUPPORT_MESSAGE_PAGE_MAX));
            return [200,['ok'=>true,'data'=>$list]];
        }
        support_api_method($method,'POST');
        $input=support_api_input();
        $message=$input['message'] ?? $input['body'] ?? '';
        $result=ticket_message_add($u,$match[1],is_string($message) ? $message : '',$input['request_key'] ?? null);
        return [$result['deduplicated'] ? 200 : 201,['ok'=>true,'data'=>$result]];
    }

    if (preg_match('~^api/support/admin/tickets/(NV-[A-F0-9]{12})/read$~D',$path,$match)) {
        support_api_method($method,'POST');
        $u=support_api_require_admin();
        return [200,['ok'=>true,'data'=>ticket_message_mark_read($u,$match[1])]];
    }

    if (preg_match('~^api/support/admin/tickets/(NV-[A-F0-9]{12})/attachments$~D',$path,$match)) {
        support_api_method($method,'GET');
        $u=support_api_require_admin();
        return [200,['ok'=>true,'data'=>['items'=>ticket_attachment_list($u,$match[1]),'max'=>SUPPORT_ATTACHMENT_MAX]]];
    }

    if (preg_match('~^api/support/admin/tickets/(NV-[A-F0-9]{12})/status$~D',$path,$match)) {
        support_api_method($method,'POST');
        $u=support_api_require_admin();
        $input=support_api_input();
        $status=$input['status'] ?? '';
        return [200,['ok'=>true,'data'=>ticket_set_status($u,$match[1],is_string($status) ? $status : '')]];
    }

    throw new TicketError(404,'not_found','این مسیر پشتیبانی وجود ندارد.');
}
