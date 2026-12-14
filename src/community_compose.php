<?php
declare(strict_types=1);

/**
 * The post composer's data layer: the one place that validates, stores,
 * edits and removes a post.
 *
 * Every rule lives here, so the create form, the edit form, the inline edit on
 * the post page and a hand-crafted request all meet the same limits:
 *   - the author is always the session's own user id, never a posted one;
 *   - a post is visible only while it is published and not removed;
 *   - only the author edits, only the author or an administrator removes;
 *   - a post hidden by moderation cannot be edited back into view;
 *   - one picture per post, validated by its real MIME and image bytes, stored
 *     under a random name; a replaced or removed picture is deleted;
 *   - a repeated submit (same request key) returns the post it already made
 *     instead of writing a second one.
 */

/** Title limits, mirrored by the input's own attributes. */
const COMMUNITY_POST_TITLE_MIN = 5;
const COMMUNITY_POST_TITLE_MAX = 180;

/** Body limits, mirrored by the textarea's own attributes. */
const COMMUNITY_POST_BODY_MIN = 10;
const COMMUNITY_POST_BODY_MAX = 5000;

/** One picture per post, at most one megabyte: small enough for a shared host. */
const COMMUNITY_POST_IMAGE_BYTES = 1048576;

/** Posts one session may publish inside the window. */
const COMMUNITY_POST_RATE_COUNT = 5;
const COMMUNITY_POST_RATE_WINDOW = 600;

/** A compose error carries the HTTP status and the per-field messages. */
final class CommunityPostError extends RuntimeException {
    public function __construct(string $message, public readonly int $status=422, public readonly array $fields=[]) {
        parent::__construct($message);
    }
}

/**
 * The visibility every public read shares.
 *
 * A removed post keeps its row (so its comments keep a parent) but must never
 * reach a feed, a profile, a detail page or a notification. Writing the rule
 * once keeps a new query from forgetting half of it.
 */
function community_post_visible_sql(string $alias='p'): string {
    return $alias.".status='published' AND ".$alias.'.deleted_at IS NULL';
}

/** The directory the post pictures live in, created on first use. */
function community_post_image_dir(): string {
    $dir=dirname(__DIR__).'/public/uploads/community';
    if (!is_dir($dir) && !mkdir($dir,0750,true) && !is_dir($dir)) {
        throw new CommunityPostError('محل ذخیرهٔ تصویر آماده نشد؛ دوباره تلاش کنید.',500);
    }
    return $dir;
}

/** A stored picture's public URL, or null for an empty or forged name. */
function community_post_image_url(?string $name): ?string {
    $name=(string)$name;
    return preg_match('~^[a-f0-9]{32}\.(?:jpg|png|webp)$~D',$name)===1 ? url('uploads/community/'.$name) : null;
}

/**
 * Validates one uploaded picture without moving it.
 *
 * Returns null when no file was chosen. The real MIME type and the decoded
 * image dimensions are both required, so a renamed script is refused even
 * when its extension says .jpg. The caller that accepts a browser upload must
 * also prove the file came through PHP's upload path (see the upload wrapper).
 */
function community_post_image_check(?array $upload): ?array {
    if (!$upload || (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE) return null;
    $tmp=(string)($upload['tmp_name'] ?? '');
    if ((int)($upload['error'] ?? UPLOAD_ERR_OK)!==UPLOAD_ERR_OK || $tmp==='' || !is_file($tmp)) {
        throw new CommunityPostError('تصویر ارسال نشد؛ دوباره تلاش کنید.',422,['image'=>'ارسال تصویر کامل نشد.']);
    }
    if ((int)($upload['size'] ?? 0)<1 || (int)$upload['size']>COMMUNITY_POST_IMAGE_BYTES) {
        throw new CommunityPostError('حجم تصویر باید حداکثر ۱ مگابایت باشد.',422,['image'=>'حجم تصویر بیش از حد مجاز است.']);
    }
    $types=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
    if (!isset($types[$mime]) || @getimagesize($tmp)===false) {
        throw new CommunityPostError('فقط تصویر JPG، PNG یا WebP مجاز است.',422,['image'=>'نوع تصویر مجاز نیست.']);
    }
    return ['tmp'=>$tmp,'ext'=>$types[$mime]];
}

/**
 * The boundary for a real browser upload: the file must have arrived through
 * PHP's upload handling, not be a path the request named.
 */
function community_post_image_upload(?array $upload): ?array {
    $checked=community_post_image_check($upload);
    if ($checked!==null && !is_uploaded_file($checked['tmp'])) {
        throw new CommunityPostError('تصویر ارسال‌شده معتبر نیست.',422,['image'=>'تصویر معتبر نیست.']);
    }
    return $checked;
}

/** Stores a checked picture under a random name; returns the stored name. */
function community_post_image_store(array $image): string {
    $dir=community_post_image_dir();
    $name=bin2hex(random_bytes(16)).'.'.$image['ext'];
    $bytes=file_get_contents($image['tmp']);
    if (!is_string($bytes) || $bytes==='' || file_put_contents($dir.'/'.$name,$bytes,LOCK_EX)!==strlen($bytes)) {
        throw new CommunityPostError('ذخیرهٔ تصویر انجام نشد؛ دوباره تلاش کنید.',500,['image'=>'ذخیرهٔ تصویر انجام نشد.']);
    }
    return $name;
}

/** Removes one stored picture; a missing or forged name is ignored. */
function community_post_image_remove(?string $name): void {
    $name=(string)$name;
    if (preg_match('~^[a-f0-9]{32}\.(?:jpg|png|webp)$~D',$name)!==1) return;
    $path=community_post_image_dir().'/'.$name;
    if (is_file($path)) @unlink($path);
}

/**
 * The session's sliding window. It answers 429 with a message that says how
 * long the author waits, rather than silently dropping the post.
 */
function community_post_rate_check(): void {
    $now=time();
    $times=[];
    foreach ((array)($_SESSION['community_post_times'] ?? []) as $stamp) {
        if ($now-(int)$stamp<COMMUNITY_POST_RATE_WINDOW) $times[]=(int)$stamp;
    }
    $_SESSION['community_post_times']=$times;
    if (count($times)>=COMMUNITY_POST_RATE_COUNT) {
        $wait=max(1,(int)ceil((COMMUNITY_POST_RATE_WINDOW-($now-min($times)))/60));
        throw new CommunityPostError('در '.fa($wait).' دقیقهٔ آینده می‌توانید پست تازه منتشر کنید.',429);
    }
}

/** Records one published post in the session's window. */
function community_post_rate_mark(): void {
    $_SESSION['community_post_times'][]=time();
}

/** The request key a form carries, so a retry cannot create a second post. */
function community_post_request_key(mixed $posted): string {
    $key=trim((string)$posted);
    return preg_match('~^[a-f0-9]{32}$~D',$key)===1 ? $key : bin2hex(random_bytes(16));
}

/** The post a key already created in this session, if any. */
function community_post_key_lookup(string $key): ?int {
    $keys=(array)($_SESSION['community_post_keys'] ?? []);
    return isset($keys[$key]) ? (int)$keys[$key] : null;
}

/** Remembers a key for the rest of the session, keeping the last twenty. */
function community_post_key_remember(string $key, int $postId): void {
    $keys=(array)($_SESSION['community_post_keys'] ?? []);
    $keys[$key]=$postId;
    $_SESSION['community_post_keys']=array_slice($keys,-20,20,true);
}

/**
 * Validates the three text fields and the two choices. Every message names the
 * field it belongs to, so the form can print it beside that field.
 */
function community_post_normalize(array $source): array {
    $title=trim((string)($source['title'] ?? ''));
    $title=trim((string)(preg_replace('/\s+/u',' ',$title) ?? $title));
    $body=str_replace(["\r\n","\r"],"\n",trim((string)($source['body'] ?? '')));
    $kind=(string)($source['kind'] ?? 'discussion');
    $category=(string)($source['category'] ?? 'general');
    $fields=[];
    $titleLength=mb_strlen($title);
    if ($titleLength<COMMUNITY_POST_TITLE_MIN) $fields['title']='عنوان را بنویسید؛ حداقل '.fa(COMMUNITY_POST_TITLE_MIN).' نویسه.';
    elseif ($titleLength>COMMUNITY_POST_TITLE_MAX) $fields['title']='عنوان حداکثر '.fa(COMMUNITY_POST_TITLE_MAX).' نویسه است.';
    $bodyLength=mb_strlen($body);
    if ($bodyLength<COMMUNITY_POST_BODY_MIN) $fields['body']='متن پست را کامل‌تر بنویسید؛ حداقل '.fa(COMMUNITY_POST_BODY_MIN).' نویسه.';
    elseif ($bodyLength>COMMUNITY_POST_BODY_MAX) $fields['body']='متن پست حداکثر '.fa(COMMUNITY_POST_BODY_MAX).' نویسه است.';
    if (!isset(COMMUNITY_POST_KINDS[$kind])) $fields['kind']='نوع پست معتبر نیست.';
    if (!isset(COMMUNITY_POST_CATEGORIES[$category])) $fields['category']='موضوع پست معتبر نیست.';
    if ($fields) throw new CommunityPostError('برای انتشار، موارد مشخص‌شده را اصلاح کنید.',422,$fields);
    return ['title'=>$title,'body'=>$body,'kind'=>$kind,'category'=>$category];
}

/** One post row by id, whatever its state; the caller decides what it may do. */
function community_post_row(int $postId): ?array {
    if ($postId<=0) return null;
    $row=q('SELECT id,user_id,admin_account_id,title,body,kind,category,status,image,created_at,updated_at,deleted_at FROM community_posts WHERE id=?',[$postId])->fetch();
    return $row ?: null;
}

/**
 * Creates one post for the signed-in member.
 *
 * The member's own row is re-read here, so a suspended account cannot publish
 * by posting to the route directly, whatever the page showed.
 */
function community_post_create(int $userId, array $source, ?array $image=null): array {
    $account=q('SELECT id,status,suspended_until FROM users WHERE id=?',[$userId])->fetch();
    if (!$account) throw new CommunityPostError('برای انتشار پست وارد حساب خود شوید.',401);
    // The moderation gate is shared with the panel, so a dated suspension, an
    // expired one and an indefinite block all read exactly the same here.
    try { community_user_require_active($userId,'انتشار پست جدید'); }
    catch (CommunityModerationError $e) { throw new CommunityPostError($e->getMessage(),403); }
    $data=community_post_normalize($source);
    $key=community_post_request_key($source['request_key'] ?? '');
    if (($existing=community_post_key_lookup($key))!==null) {
        return ['id'=>$existing,'duplicate'=>true,'key'=>$key,'post'=>community_post_row($existing)];
    }
    community_post_rate_check();
    $stored=$image!==null ? community_post_image_store($image) : '';
    try {
        q("INSERT INTO community_posts(user_id,title,body,kind,category,status,image) VALUES (?,?,?,?,?,'published',?)",[
            $userId,$data['title'],$data['body'],$data['kind'],$data['category'],$stored,
        ]);
    } catch (Throwable $e) {
        if ($stored!=='') community_post_image_remove($stored);
        throw $e;
    }
    $id=(int)db()->lastInsertId();
    community_post_key_remember($key,$id);
    community_post_rate_mark();
    // Detection only queues the post for a human; it never hides it.
    community_moderation_flag_content('post',$id);
    // The post is published and stored; the fact is reported once, so a repeat
    // of the same request (which the key above already answers as a duplicate)
    // cannot report it twice.
    gamification_emit_safe(['event_type'=>'community.post_published','user_id'=>$userId,'source_module'=>'community','source_entity_type'=>'post','source_entity_id'=>$id,'source_event_id'=>'post:'.$id,'payload'=>['post_id'=>$id]]);
    return ['id'=>$id,'duplicate'=>false,'key'=>$key,'post'=>community_post_row($id)];
}

/**
 * Saves an edit to the author's own post.
 *
 * The row is read first: someone else's post is a 403, a removed post is a
 * 410, and a post moderation has hidden is a 403 — an edit can never be the
 * way back into the public feed. created_at is never written.
 */
function community_post_update(int $userId, int $postId, array $source, ?array $image=null, bool $removeImage=false): array {
    $row=community_post_row($postId);
    if (!$row) throw new CommunityPostError('این پست پیدا نشد.',404);
    if ((int)$row['user_id']!==$userId) throw new CommunityPostError('فقط نویسنده می‌تواند این پست را ویرایش کند.',403);
    // An edit is a write to public content, so a suspended author cannot use it
    // to publish new text while the restriction is active.
    try { community_user_require_active($userId,'ویرایش پست'); }
    catch (CommunityModerationError $e) { throw new CommunityPostError($e->getMessage(),403); }
    if ($row['deleted_at']!==null) throw new CommunityPostError('این پست حذف شده است و ویرایش نمی‌شود.',410);
    if ($row['status']!=='published') throw new CommunityPostError('این پست از دید عمومی خارج شده است و ویرایش نمی‌شود.',403);
    $data=community_post_normalize($source);
    $previous=(string)($row['image'] ?? '');
    $stored=$previous;
    $newFile=null;
    if ($image!==null) { $newFile=community_post_image_store($image); $stored=$newFile; }
    elseif ($removeImage) { $stored=''; }
    try {
        q('UPDATE community_posts SET title=?,body=?,kind=?,category=?,image=?,updated_at=COALESCE(updated_at,?) WHERE id=? AND user_id=?',[
            $data['title'],$data['body'],$data['kind'],$data['category'],$stored,gmdate('Y-m-d H:i:s'),$postId,$userId,
        ]);
    } catch (Throwable $e) {
        if ($newFile!==null) community_post_image_remove($newFile);
        throw $e;
    }
    if ($previous!=='' && $previous!==$stored) community_post_image_remove($previous);
    return ['id'=>$postId,'post'=>community_post_row($postId)];
}

/**
 * Removes a post the way the community keeps its history: the row stays, its
 * comments keep their parent, and every public read stops returning it.
 *
 * The author removes their own post; an administrator may remove any post.
 * Removing an already removed post is a no-op, not an error.
 */
function community_post_soft_delete(int $userId, int $postId, bool $isAdmin=false): array {
    $row=community_post_row($postId);
    if (!$row) throw new CommunityPostError('این پست پیدا نشد.',404);
    if (!$isAdmin && (int)$row['user_id']!==$userId) throw new CommunityPostError('فقط نویسنده می‌تواند این پست را حذف کند.',403);
    if ($row['deleted_at']!==null) return ['id'=>$postId,'already'=>true];
    q('UPDATE community_posts SET deleted_at=?,deleted_by=? WHERE id=?',[gmdate('Y-m-d H:i:s'),$userId,$postId]);
    return ['id'=>$postId,'already'=>false];
}

/**
 * The post an edit page may open, or the status that refuses it.
 *
 * A missing row answers null (the caller renders the 404 screen); every other
 * refusal is an exception carrying the status the page should answer with.
 */
function community_post_edit_target(int $postId, ?array $viewer): ?array {
    $row=community_post_row($postId);
    if (!$row) return null;
    if ($viewer===null) throw new CommunityPostError('برای ویرایش پست وارد حساب خود شوید.',401);
    if ((int)$row['user_id']!==(int)$viewer['id']) throw new CommunityPostError('این پست متعلق به شما نیست.',403);
    if ($row['deleted_at']!==null) throw new CommunityPostError('این پست حذف شده است.',410);
    if ($row['status']!=='published') throw new CommunityPostError('این پست از دید عمومی خارج شده است و ویرایش نمی‌شود.',403);
    return $row;
}
