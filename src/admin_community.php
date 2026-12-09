<?php
declare(strict_types=1);

/*
 * Community administration services.
 *
 * The panel's view of the community: the list of every post whatever its
 * state, one post with its thread, and the writes an owner may make. The
 * public services in community_feed.php / community_post.php / community_compose.php
 * stay the authority on what a *member* may do; this file is the second
 * authorization domain, the owner's, and it reuses their validators, their
 * visibility rule and their thread rules instead of restating them.
 *
 * What this file owns:
 *   - every read is one query with its counters as index lookups, so a page of
 *     twenty posts is one read, not sixty;
 *   - every write is a guarded statement inside a transaction together with
 *     its audit row, so a change and the record of it cannot disagree;
 *   - an owner's post or reply is authored by the admin_accounts row, never by
 *     a users row: the author of existing content is never rewritten, and a
 *     learner's post stays the learner's.
 *
 * Nothing here invents data. A post with no views has zero views, a range with
 * no new posts is a real zero, and a state the model cannot express is not
 * offered as a filter.
 */

const ADMIN_COMMUNITY_PAGE_SIZE = 20;
const ADMIN_COMMUNITY_COMMENTS_PAGE_SIZE = 20;
const ADMIN_COMMUNITY_AUDIT_PAGE_SIZE = 12;

/** The three stored post states, in the order the panel lists them. */
function admin_community_statuses(): array {
    return ['published'=>'منتشرشده','hidden'=>'مخفی','pending'=>'در انتظار بررسی'];
}

function admin_community_status_label(array $row): array {
    if (($row['deleted_at'] ?? null)!==null) return ['label'=>'حذف‌شده','tone'=>'err'];
    $status=(string)($row['status'] ?? '');
    if ($status==='hidden') return ['label'=>'مخفی','tone'=>'warn'];
    if ($status==='pending') return ['label'=>'در انتظار بررسی','tone'=>'neutral'];
    return ['label'=>'منتشرشده','tone'=>'ok'];
}

/** The sort keys the list accepts, mapped to their real expression. */
function admin_community_sorts(): array {
    return [
        'newest'=>'جدیدترین',
        'oldest'=>'قدیمی‌ترین',
        'likes'=>'بیشترین لایک',
        'comments'=>'بیشترین کامنت',
        'views'=>'بیشترین بازدید',
    ];
}

/* -------------------------------------------------------------------------
 * Filters
 * ---------------------------------------------------------------------- */

// One validated shape for the whole query string. Anything unrecognised falls
// back to the default instead of reaching SQL, so the URL can only choose
// between the options this file defines.
function admin_community_post_filters(array $query): array {
    $search=trim((string)($query['q'] ?? ''));
    $search=mb_substr(preg_replace('/\s+/u',' ',$search) ?? '',0,80);

    $status=(string)($query['status'] ?? '');
    if (!in_array($status,array_merge([''],array_keys(admin_community_statuses()),['deleted']),true)) $status='';

    $category=(string)($query['category'] ?? '');
    if (!isset(COMMUNITY_POST_CATEGORIES[$category])) $category='';

    $kind=(string)($query['kind'] ?? '');
    if (!isset(COMMUNITY_POST_KINDS[$kind])) $kind='';

    $author=(string)($query['author'] ?? '');
    if (!preg_match('/^[0-9]{1,18}$/D',$author)) $author='';

    $comments=(string)($query['comments'] ?? '');
    if (!in_array($comments,['yes','no'],true)) $comments='';

    // "Engagement" is a real, stored fact: at least one like or one visible
    // comment. A threshold would be a product decision, so the filter states
    // exactly what it counts instead of inventing a cut-off.
    $engaged=(string)($query['engaged'] ?? '');
    if (!in_array($engaged,['yes','no'],true)) $engaged='';

    $sort=(string)($query['csort'] ?? 'newest');
    if (!isset(admin_community_sorts()[$sort])) $sort='newest';
    $dir=(string)($query['cdir'] ?? '')==='asc' ? 'asc' : 'desc';
    if ($sort==='newest' || $sort==='oldest') $dir=$sort==='oldest' ? 'asc' : 'desc';

    $page=max(1,(int)($query['page'] ?? 1));

    [$from,$to,$dateError]=admin_user_date_bounds((string)($query['from'] ?? ''),(string)($query['to'] ?? ''));

    return [
        'q'=>$search,
        'status'=>$status,
        'category'=>$category,
        'kind'=>$kind,
        'author'=>$author,
        'comments'=>$comments,
        'engaged'=>$engaged,
        'sort'=>$sort,
        'dir'=>$dir,
        'page'=>$page,
        'from'=>$from,
        'to'=>$to,
        'error'=>$dateError,
    ];
}

// The WHERE clause and its parameters, shared by the page query and the count
// query so the two can never disagree about which rows were selected.
function admin_community_post_where(array $filters): array {
    $conditions=[];
    $params=[];
    if ($filters['q']!=='') {
        $like='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$filters['q']).'%';
        $search=["p.title LIKE ? ESCAPE '\\'","p.body LIKE ? ESCAPE '\\'","u.name LIKE ? ESCAPE '\\'"];
        $params[]=$like;
        $params[]=$like;
        $params[]=$like;
        if (preg_match('/^[0-9]{1,18}$/D',$filters['q'])) { $search[]='p.id = ?'; $params[]=(int)$filters['q']; }
        $conditions[]='('.implode(' OR ',$search).')';
    }
    if ($filters['status']==='deleted') {
        $conditions[]='p.deleted_at IS NOT NULL';
    } elseif ($filters['status']!=='') {
        $conditions[]='p.status = ?';
        $conditions[]='p.deleted_at IS NULL';
        $params[]=$filters['status'];
    }
    if ($filters['category']!=='') { $conditions[]='p.category = ?'; $params[]=$filters['category']; }
    if ($filters['kind']!=='') { $conditions[]='p.kind = ?'; $params[]=$filters['kind']; }
    if ($filters['author']!=='') { $conditions[]='p.user_id = ?'; $params[]=(int)$filters['author']; }
    if ($filters['comments']==='yes') $conditions[]='EXISTS (SELECT 1 FROM community_replies r WHERE r.post_id=p.id AND r.deleted_at IS NULL)';
    if ($filters['comments']==='no') $conditions[]='NOT EXISTS (SELECT 1 FROM community_replies r WHERE r.post_id=p.id AND r.deleted_at IS NULL)';
    if ($filters['engaged']!=='') {
        $engagedSql='(EXISTS (SELECT 1 FROM post_reactions pr WHERE pr.post_id=p.id) OR EXISTS (SELECT 1 FROM community_replies r WHERE r.post_id=p.id AND r.deleted_at IS NULL))';
        $conditions[]=$filters['engaged']==='yes' ? $engagedSql : 'NOT '.$engagedSql;
    }
    if ($filters['from']!==null) { $conditions[]='p.created_at >= ?'; $params[]=$filters['from']; }
    if ($filters['to']!==null) { $conditions[]='p.created_at < ?'; $params[]=$filters['to']; }
    return [$conditions ? ' WHERE '.implode(' AND ',$conditions) : '',$params];
}

function admin_community_post_order(array $filters): string {
    $expression=[
        'newest'=>'p.created_at',
        'oldest'=>'p.created_at',
        'likes'=>'(SELECT COUNT(*) FROM post_reactions pr WHERE pr.post_id=p.id AND pr.kind=\'like\')',
        'comments'=>'(SELECT COUNT(*) FROM community_replies r WHERE r.post_id=p.id AND r.deleted_at IS NULL)',
        'views'=>'(SELECT COUNT(*) FROM community_post_views v WHERE v.post_id=p.id)',
    ][$filters['sort']];
    $direction=$filters['dir']==='asc' ? 'ASC' : 'DESC';
    // The id is the tie-breaker, so two posts with the same count keep a stable
    // order across pages instead of shuffling between requests.
    return ' ORDER BY '.$expression.' '.$direction.', p.id '.$direction;
}

/* -------------------------------------------------------------------------
 * List and counters
 * ---------------------------------------------------------------------- */

function admin_community_posts_list(array $filters): array {
    [$where,$params]=admin_community_post_where($filters);
    $from=' FROM community_posts p LEFT JOIN users u ON u.id=p.user_id';
    $filtered=(int)q('SELECT COUNT(*)'.$from.$where,$params)->fetchColumn();

    $pages=$filtered>0 ? (int)ceil($filtered/ADMIN_COMMUNITY_PAGE_SIZE) : 1;
    $page=min($filters['page'],$pages);
    $offset=($page-1)*ADMIN_COMMUNITY_PAGE_SIZE;

    $sql='SELECT p.id,p.user_id,p.admin_account_id,p.title,p.body,p.kind,p.category,p.status,p.image,p.created_at,p.updated_at,p.deleted_at,'
        .'u.name AS author_user_name,u.phone AS author_phone,aa.username AS admin_username,'
        .'(SELECT COUNT(*) FROM post_reactions pr WHERE pr.post_id=p.id AND pr.kind=\'like\') AS likes,'
        .'(SELECT COUNT(*) FROM community_replies r WHERE r.post_id=p.id AND r.deleted_at IS NULL) AS comments,'
        .'(SELECT COUNT(*) FROM community_post_views v WHERE v.post_id=p.id) AS views'
        .' FROM community_posts p LEFT JOIN users u ON u.id=p.user_id LEFT JOIN admin_accounts aa ON aa.id=p.admin_account_id'
        .$where.admin_community_post_order($filters)
        .' LIMIT '.ADMIN_COMMUNITY_PAGE_SIZE.' OFFSET '.$offset;
    $rows=q($sql,$params)->fetchAll();

    return [
        'rows'=>$rows,
        'total'=>(int)q('SELECT COUNT(*) FROM community_posts')->fetchColumn(),
        'filtered'=>$filtered,
        'page'=>$page,
        'pages'=>$pages,
        'page_size'=>ADMIN_COMMUNITY_PAGE_SIZE,
    ];
}

// The five cards above the table. Each number is a count of stored rows; the
// "new" card names the window it counted, so a zero is never ambiguous.
function admin_community_stats(array $filters): array {
    $total=(int)q('SELECT COUNT(*) FROM community_posts')->fetchColumn();
    $published=(int)q("SELECT COUNT(*) FROM community_posts WHERE status='published' AND deleted_at IS NULL")->fetchColumn();
    $hidden=(int)q("SELECT COUNT(*) FROM community_posts WHERE (status='hidden' OR deleted_at IS NOT NULL)")->fetchColumn();
    $comments=(int)q('SELECT COUNT(*) FROM community_replies WHERE deleted_at IS NULL')->fetchColumn();

    $from=$filters['from'];
    $to=$filters['to'];
    $window='بازهٔ انتخابی';
    if ($from===null && $to===null) {
        $from=gmdate('Y-m-d H:i:s',time()-30*86400);
        $window='۳۰ روز گذشته';
    }
    $newParams=[];
    $newWhere='';
    if ($from!==null) { $newWhere.=' AND created_at >= ?'; $newParams[]=$from; }
    if ($to!==null) { $newWhere.=' AND created_at < ?'; $newParams[]=$to; }
    $new=(int)q('SELECT COUNT(*) FROM community_posts WHERE 1=1'.$newWhere,$newParams)->fetchColumn();

    return [
        'total'=>$total,
        'published'=>$published,
        'hidden'=>$hidden,
        'new'=>$new,
        'new_window'=>$window,
        'comments'=>$comments,
    ];
}

/* -------------------------------------------------------------------------
 * Detail
 * ---------------------------------------------------------------------- */

// One post with everything the review page shows, whatever its state. Unlike
// the public reader this does not require 'published': a hidden or removed post
// is exactly what the owner came here to look at.
function admin_community_post_detail(int $postId): ?array {
    if ($postId<=0) return null;
    $row=q('SELECT p.id,p.user_id,p.admin_account_id,p.title,p.body,p.kind,p.category,p.status,p.image,p.created_at,p.updated_at,p.deleted_at,'
        .'u.name AS author_user_name,u.phone AS author_phone,u.profile_image AS author_image,u.status AS author_status,'
        .'aa.username AS admin_username,aa.status AS admin_status,'
        .'(SELECT COUNT(*) FROM post_reactions pr WHERE pr.post_id=p.id AND pr.kind=\'like\') AS likes,'
        .'(SELECT COUNT(*) FROM community_replies r WHERE r.post_id=p.id AND r.deleted_at IS NULL) AS comments,'
        .'(SELECT COUNT(*) FROM community_post_views v WHERE v.post_id=p.id) AS views'
        .' FROM community_posts p LEFT JOIN users u ON u.id=p.user_id LEFT JOIN admin_accounts aa ON aa.id=p.admin_account_id WHERE p.id=?',[$postId])->fetch();
    if (!$row) return null;
    return [
        'post'=>$row,
        'author'=>community_author_fields($row),
        'audit'=>admin_community_audit_history('post',$postId),
    ];
}

// The thread as the panel shows it: every comment including deleted
// placeholders, each with all of its replies, because a moderator needs the
// whole branch and not the first three replies a reader gets.
function admin_community_thread(int $postId,int $page=1): array {
    $page=max(1,$page);
    $total=(int)q('SELECT COUNT(*) FROM community_replies WHERE post_id=? AND parent_id IS NULL',[$postId])->fetchColumn();
    $pages=$total>0 ? (int)ceil($total/ADMIN_COMMUNITY_COMMENTS_PAGE_SIZE) : 1;
    $page=min($page,$pages);
    $offset=($page-1)*ADMIN_COMMUNITY_COMMENTS_PAGE_SIZE;

    $roots=q('SELECT r.id,r.parent_id,r.user_id,r.admin_account_id,r.body,r.created_at,r.updated_at,r.deleted_at,u.name,u.profile_image '
        .'FROM community_replies r LEFT JOIN users u ON u.id=r.user_id WHERE r.post_id=? AND r.parent_id IS NULL '
        .'ORDER BY r.id ASC LIMIT '.ADMIN_COMMUNITY_COMMENTS_PAGE_SIZE.' OFFSET '.$offset,[$postId])->fetchAll();

    $comments=[];
    foreach ($roots as $root) {
        $replies=[];
        foreach (q('SELECT r.id,r.parent_id,r.user_id,r.admin_account_id,r.body,r.created_at,r.updated_at,r.deleted_at,u.name,u.profile_image '
            .'FROM community_replies r LEFT JOIN users u ON u.id=r.user_id WHERE r.post_id=? AND r.parent_id=? ORDER BY r.id ASC',[$postId,(int)$root['id']])->fetchAll() as $reply) {
            $replies[]=admin_community_reply_shape($reply);
        }
        $shaped=admin_community_reply_shape($root);
        $shaped['replies']=$replies;
        $shaped['reply_count']=count($replies);
        $comments[]=$shaped;
    }

    return ['comments'=>$comments,'total'=>$total,'page'=>$page,'pages'=>$pages];
}

function admin_community_reply_shape(array $row): array {
    $author=community_author_fields($row);
    return [
        'id'=>(int)$row['id'],
        'parent_id'=>$row['parent_id']!==null ? (int)$row['parent_id'] : null,
        'user_id'=>$author['user_id'],
        'author_is_admin'=>$author['author_is_admin'],
        'author_name'=>$author['author_name'],
        'author_image'=>$author['author_image'],
        'body'=>(string)$row['body'],
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>$row['updated_at']!==null ? (string)$row['updated_at'] : null,
        'deleted'=>$row['deleted_at']!==null,
    ];
}

/* -------------------------------------------------------------------------
 * Audit
 * ---------------------------------------------------------------------- */

// One management event. The detail carries what changed, never a password, a
// token or a full message body.
function admin_community_audit(string $event,string $outcome,int $adminId,array $detail): void {
    admin_audit($event,$outcome,$adminId,$detail);
}

// The panel's own audit rows for one post or comment. The id lives in the
// event's JSON detail, which every writer here produces; json_extract reads it
// back so the history is a query and not a scan of the whole log.
function admin_community_audit_history(string $type,int $objectId,int $limit=ADMIN_COMMUNITY_AUDIT_PAGE_SIZE): array {
    $limit=max(1,min(50,$limit));
    $key=$type==='post' ? 'post_id' : 'comment_id';
    $driver=db()->getAttribute(PDO::ATTR_DRIVER_NAME);
    $path='$.'.$key;
    $sql=$driver==='mysql'
        ? "SELECT id,account_id,event,outcome,detail,created_at FROM admin_audit_log WHERE event LIKE 'admin.community.%' AND CAST(JSON_UNQUOTE(JSON_EXTRACT(detail,'".$path."')) AS SIGNED)=CAST(? AS SIGNED) ORDER BY id DESC LIMIT ".$limit
        : "SELECT id,account_id,event,outcome,detail,created_at FROM admin_audit_log WHERE event LIKE 'admin.community.%' AND json_valid(detail) AND CAST(json_extract(detail,'".$path."') AS INTEGER)=CAST(? AS INTEGER) ORDER BY id DESC LIMIT ".$limit;
    try {
        $rows=q($sql,[$objectId])->fetchAll();
    } catch (Throwable $e) {
        error_log('Admin community audit read failed: '.get_class($e));
        return [];
    }
    $accounts=[];
    foreach ($rows as &$row) {
        $accountId=(int)$row['account_id'];
        if (!isset($accounts[$accountId])) {
            $accounts[$accountId]=(string)q('SELECT username FROM admin_accounts WHERE id=?',[$accountId])->fetchColumn();
        }
        $row['when']=admin_datetime_fa((int)$row['created_at']);
        $row['account']=$accounts[$accountId]!=='' ? $accounts[$accountId] : '—';
        $row['label']=admin_community_event_label((string)$row['event']);
    }
    unset($row);
    return $rows;
}

function admin_community_event_label(string $event): string {
    $labels=[
        'admin.community.post.create'=>'ایجاد پست مدیریتی',
        'admin.community.post.update'=>'ویرایش پست',
        'admin.community.post.hide'=>'مخفی‌کردن پست',
        'admin.community.post.publish'=>'انتشار دوبارهٔ پست',
        'admin.community.post.delete'=>'حذف پست',
        'admin.community.post.restore'=>'بازگردانی پست',
        'admin.community.comment.reply'=>'پاسخ مدیریت به کامنت',
        'admin.community.comment.delete'=>'حذف کامنت',
        'community.report.created'=>'ثبت گزارش کاربر',
        'community.report.reviewing'=>'گزارش در حال بررسی',
        'community.report.confirmed'=>'تأیید گزارش',
        'community.report.rejected'=>'رد گزارش',
        'community.flag.created'=>'شناسایی خودکار محتوا',
        'community.flag.cleared'=>'تأیید سالم‌بودن محتوا',
        'community.flag.confirmed'=>'تأیید تخلف تشخیص‌شده',
        'community.violation.recorded'=>'ثبت تخلف',
        'community.warning.issued'=>'صدور اخطار',
        'community.suspension.started'=>'تعلیق حساب',
        'community.suspension.lifted'=>'رفع تعلیق',
        'community.suspension.expired'=>'انقضای خودکار تعلیق',
        'community.detection.run'=>'اجرای بررسی محتوای تازه',
    ];
    return $labels[$event] ?? $event;
}

/* -------------------------------------------------------------------------
 * Writes
 * ---------------------------------------------------------------------- */

// Creates one post authored by the signed-in owner. The author is the session's
// own admin account: there is no author field in the form and none is read from
// the request.
function admin_community_post_create(int $adminId,array $source,?array $image=null): array {
    try {
        $data=community_post_normalize($source);
    } catch (CommunityPostError $e) {
        return ['ok'=>false,'code'=>'invalid','error'=>$e->getMessage(),'fields'=>$e->fields];
    }
    $status=(string)($source['status'] ?? 'published');
    if (!isset(admin_community_statuses()[$status])) $status='published';

    $stored='';
    try {
        if ($image!==null) $stored=community_post_image_store($image);
    } catch (CommunityPostError $e) {
        return ['ok'=>false,'code'=>'invalid','error'=>$e->getMessage(),'fields'=>$e->fields];
    }

    $db=db();
    $db->beginTransaction();
    try {
        q("INSERT INTO community_posts(user_id,admin_account_id,title,body,kind,category,status,image) VALUES (NULL,?,?,?,?,?,?,?)",[
            $adminId,$data['title'],$data['body'],$data['kind'],$data['category'],$status,$stored,
        ]);
        $postId=(int)$db->lastInsertId();
        q('INSERT INTO admin_audit_log(account_id,event,outcome,ip_hash,user_agent_hash,detail,created_at) VALUES (?,?,?,?,?,?,?)',[
            $adminId,'admin.community.post.create','success',admin_client_hash(),admin_user_agent_hash(),
            json_encode(['post_id'=>$postId,'status'=>$status,'category'=>$data['category'],'kind'=>$data['kind']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),time(),
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($stored!=='') community_post_image_remove($stored);
        error_log('Admin community post create failed: '.get_class($e));
        return ['ok'=>false,'code'=>'failed','error'=>'انتشار پست انجام نشد. دوباره تلاش کنید.'];
    }
    return ['ok'=>true,'code'=>'created','id'=>$postId];
}

// Saves the owner's edit of any post, whoever wrote it. The author columns are
// never written here: the post keeps its member or management author, and the
// publication date it had. The edit is recorded with the field names that
// changed, so the history can tell a management correction from the author's.
function admin_community_post_update(int $adminId,int $postId,array $source,?array $image=null,bool $removeImage=false): array {
    $row=community_post_row($postId);
    if (!$row) return ['ok'=>false,'code'=>'not_found','error'=>'این پست پیدا نشد.'];
    if ($row['deleted_at']!==null) return ['ok'=>false,'code'=>'state','error'=>'این پست حذف شده است و ویرایش نمی‌شود.'];

    try {
        $data=community_post_normalize($source);
    } catch (CommunityPostError $e) {
        return ['ok'=>false,'code'=>'invalid','error'=>$e->getMessage(),'fields'=>$e->fields];
    }

    $previous=(string)($row['image'] ?? '');
    $stored=$previous;
    $newFile=null;
    try {
        if ($image!==null) { $newFile=community_post_image_store($image); $stored=$newFile; }
        elseif ($removeImage) { $stored=''; }
    } catch (CommunityPostError $e) {
        return ['ok'=>false,'code'=>'invalid','error'=>$e->getMessage(),'fields'=>$e->fields];
    }

    $changed=[];
    foreach (['title','body','kind','category'] as $field) {
        if ((string)$row[$field]!==$data[$field]) $changed[]=$field;
    }
    if ($stored!==$previous) $changed[]='image';
    if (!$changed) {
        if ($newFile!==null) community_post_image_remove($newFile);
        return ['ok'=>true,'code'=>'unchanged','id'=>$postId];
    }

    $db=db();
    $db->beginTransaction();
    try {
        q('UPDATE community_posts SET title=?,body=?,kind=?,category=?,image=?,updated_at=COALESCE(updated_at,?) WHERE id=?',[
            $data['title'],$data['body'],$data['kind'],$data['category'],$stored,gmdate('Y-m-d H:i:s'),$postId,
        ]);
        q('INSERT INTO admin_audit_log(account_id,event,outcome,ip_hash,user_agent_hash,detail,created_at) VALUES (?,?,?,?,?,?,?)',[
            $adminId,'admin.community.post.update','success',admin_client_hash(),admin_user_agent_hash(),
            json_encode(['post_id'=>$postId,'fields'=>$changed],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),time(),
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($newFile!==null) community_post_image_remove($newFile);
        error_log('Admin community post update failed: '.get_class($e));
        return ['ok'=>false,'code'=>'failed','error'=>'ذخیرهٔ تغییرات انجام نشد. دوباره تلاش کنید.'];
    }
    if ($previous!=='' && $previous!==$stored) community_post_image_remove($previous);
    return ['ok'=>true,'code'=>'updated','id'=>$postId];
}

// Publishes or hides a post. A hidden post leaves every public read because the
// one visibility rule already requires 'published'; its row, its comments and
// its counters stay exactly as they were.
function admin_community_post_set_status(int $adminId,int $postId,string $status): array {
    if (!in_array($status,['published','hidden'],true)) return ['ok'=>false,'code'=>'invalid','error'=>'وضعیت انتخاب‌شده معتبر نیست.'];
    $row=community_post_row($postId);
    if (!$row) return ['ok'=>false,'code'=>'not_found','error'=>'این پست پیدا نشد.'];
    if ($row['deleted_at']!==null) return ['ok'=>false,'code'=>'state','error'=>'این پست حذف شده است؛ ابتدا آن را بازگردانید.'];
    if ((string)$row['status']===$status) return ['ok'=>true,'code'=>'unchanged','id'=>$postId];

    $event=$status==='hidden' ? 'admin.community.post.hide' : 'admin.community.post.publish';
    $db=db();
    $db->beginTransaction();
    try {
        $updated=q('UPDATE community_posts SET status=? WHERE id=? AND status<>? AND deleted_at IS NULL',[$status,$postId,$status]);
        if ($updated->rowCount()!==1) {
            $db->rollBack();
            return ['ok'=>false,'code'=>'state','error'=>'وضعیت پست تغییر نکرد؛ صفحه را دوباره بارگذاری کنید.'];
        }
        q('INSERT INTO admin_audit_log(account_id,event,outcome,ip_hash,user_agent_hash,detail,created_at) VALUES (?,?,?,?,?,?,?)',[
            $adminId,$event,'success',admin_client_hash(),admin_user_agent_hash(),
            json_encode(['post_id'=>$postId,'from'=>(string)$row['status'],'to'=>$status],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),time(),
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Admin community post status failed: '.get_class($e));
        return ['ok'=>false,'code'=>'failed','error'=>'تغییر وضعیت پست انجام نشد. دوباره تلاش کنید.'];
    }
    return ['ok'=>true,'code'=>$status==='hidden' ? 'hidden' : 'published','id'=>$postId];
}

// Soft delete: the row stays so its comments keep a real parent. The author of
// the removal is the owner, so deleted_by (which names a users row) is left
// empty and the audit row is what records who removed it.
function admin_community_post_delete(int $adminId,int $postId): array {
    $row=community_post_row($postId);
    if (!$row) return ['ok'=>false,'code'=>'not_found','error'=>'این پست پیدا نشد.'];
    if ($row['deleted_at']!==null) return ['ok'=>true,'code'=>'unchanged','id'=>$postId];

    $db=db();
    $db->beginTransaction();
    try {
        $updated=q('UPDATE community_posts SET deleted_at=?,deleted_by=NULL WHERE id=? AND deleted_at IS NULL',[gmdate('Y-m-d H:i:s'),$postId]);
        if ($updated->rowCount()!==1) {
            $db->rollBack();
            return ['ok'=>true,'code'=>'unchanged','id'=>$postId];
        }
        q('INSERT INTO admin_audit_log(account_id,event,outcome,ip_hash,user_agent_hash,detail,created_at) VALUES (?,?,?,?,?,?,?)',[
            $adminId,'admin.community.post.delete','success',admin_client_hash(),admin_user_agent_hash(),
            json_encode(['post_id'=>$postId,'status'=>(string)$row['status']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),time(),
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Admin community post delete failed: '.get_class($e));
        return ['ok'=>false,'code'=>'failed','error'=>'حذف پست انجام نشد. دوباره تلاش کنید.'];
    }
    return ['ok'=>true,'code'=>'deleted','id'=>$postId];
}

// Brings a removed post back. Its status is whatever it was before the removal,
// so a post that was hidden stays hidden and an owner has to publish it too.
function admin_community_post_restore(int $adminId,int $postId): array {
    $row=community_post_row($postId);
    if (!$row) return ['ok'=>false,'code'=>'not_found','error'=>'این پست پیدا نشد.'];
    if ($row['deleted_at']===null) return ['ok'=>true,'code'=>'unchanged','id'=>$postId];

    $db=db();
    $db->beginTransaction();
    try {
        q('UPDATE community_posts SET deleted_at=NULL WHERE id=?',[$postId]);
        q('INSERT INTO admin_audit_log(account_id,event,outcome,ip_hash,user_agent_hash,detail,created_at) VALUES (?,?,?,?,?,?,?)',[
            $adminId,'admin.community.post.restore','success',admin_client_hash(),admin_user_agent_hash(),
            json_encode(['post_id'=>$postId,'status'=>(string)$row['status']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),time(),
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Admin community post restore failed: '.get_class($e));
        return ['ok'=>false,'code'=>'failed','error'=>'بازگردانی پست انجام نشد. دوباره تلاش کنید.'];
    }
    return ['ok'=>true,'code'=>'restored','id'=>$postId];
}

// Removes one comment or reply under a post the owner is moderating.
//
// The rule is the community's own (community_comment_delete): a reply, or a
// comment with nothing under it, is removed outright; a comment that still has
// replies keeps its row and loses its text, so the conversation keeps its shape.
function admin_community_comment_delete(int $adminId,int $postId,int $commentId): array {
    $db=db();
    $db->beginTransaction();
    try {
        $row=q('SELECT id,user_id,post_id,parent_id,deleted_at FROM community_replies WHERE id=?',[$commentId])->fetch();
        if (!$row || (int)$row['post_id']!==$postId) {
            $db->rollBack();
            return ['ok'=>false,'code'=>'not_found','error'=>'این نظر پیدا نشد.'];
        }
        if ($row['deleted_at']!==null) {
            $db->rollBack();
            return ['ok'=>true,'code'=>'unchanged','id'=>$commentId];
        }
        $isReply=$row['parent_id']!==null;
        $hasReplies=false;
        if (!$isReply) $hasReplies=(bool)q('SELECT 1 FROM community_replies WHERE parent_id=? AND deleted_at IS NULL LIMIT 1',[$commentId])->fetchColumn();
        if ($isReply || !$hasReplies) {
            q('DELETE FROM community_replies WHERE id=?',[$commentId]);
            $mode='removed';
        } else {
            q('UPDATE community_replies SET body=?,deleted_at=? WHERE id=?',['',gmdate('Y-m-d H:i:s'),$commentId]);
            $mode='placeholder';
        }
        q('INSERT INTO admin_audit_log(account_id,event,outcome,ip_hash,user_agent_hash,detail,created_at) VALUES (?,?,?,?,?,?,?)',[
            $adminId,'admin.community.comment.delete','success',admin_client_hash(),admin_user_agent_hash(),
            json_encode(['post_id'=>$postId,'comment_id'=>$commentId,'mode'=>$mode],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),time(),
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Admin community comment delete failed: '.get_class($e));
        return ['ok'=>false,'code'=>'failed','error'=>'حذف نظر انجام نشد. دوباره تلاش کنید.'];
    }
    return ['ok'=>true,'code'=>$mode==='removed' ? 'removed' : 'hidden','id'=>$commentId];
}

// The owner's reply inside a thread. It is written through the same rules the
// member path uses (the post must be published, the parent must be a comment of
// that post, a reply to a reply folds into its root) and stored with the admin
// account as its author, so the public thread shows it in the management voice
// without the owner signing in as a member.
function admin_community_reply(int $adminId,int $postId,int $parentId,string $body): array {
    try {
        $post=community_post_published($postId);
        $parent=community_thread_parent($postId,$parentId);
        $text=community_comment_body($body);
    } catch (CommunityThreadError $e) {
        return ['ok'=>false,'code'=>$e->status===404 ? 'not_found' : 'invalid','error'=>$e->getMessage()];
    }

    $db=db();
    $db->beginTransaction();
    try {
        q('INSERT INTO community_replies(post_id,user_id,admin_account_id,body,parent_id) VALUES (?,NULL,?,?,?)',[$postId,$adminId,$text,(int)$parent['id']]);
        $commentId=(int)$db->lastInsertId();
        q('INSERT INTO admin_audit_log(account_id,event,outcome,ip_hash,user_agent_hash,detail,created_at) VALUES (?,?,?,?,?,?,?)',[
            $adminId,'admin.community.comment.reply','success',admin_client_hash(),admin_user_agent_hash(),
            json_encode(['post_id'=>$postId,'comment_id'=>$commentId,'parent_id'=>(int)$parent['id']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),time(),
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Admin community reply failed: '.get_class($e));
        return ['ok'=>false,'code'=>'failed','error'=>'ارسال پاسخ انجام نشد. دوباره تلاش کنید.'];
    }
    return ['ok'=>true,'code'=>'replied','id'=>$commentId,'post'=>$post];
}
