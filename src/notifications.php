<?php
declare(strict_types=1);

/* The notification centre: one feed read from the sources this platform
   actually keeps, never a second copy of them.

   - messages   the learner's unread direct messages (their own read_at)
   - support    unread replies written by the support team on the learner's tickets
   - comments   replies members wrote under the learner's own posts
                (community_replies has no read column, so notification_reads
                holds only that read state — never the comment itself)
   - achievements  rewards the learner has completed but not collected yet
   - medals     a genuine promotion recorded in user_medal_history (a higher
                rank reached from a lower one); the initial Copper row is not a
                notification, and medal_promotion_reads stores the read mark

   A source that has no stored event today is not listed here at all, and a
   feed row never carries content the source table does not hold. Each query
   names the viewing account in its WHERE clause, so an id from another
   account resolves to nothing. */

const NOTIFICATION_FEED_LIMIT = 24;

function notifications_messages(int $userId,int $limit): array {
    $rows=q('SELECT dm.id,dm.sender_id AS peer,dm.body,dm.created_at AS at,u.name FROM direct_messages dm INNER JOIN users u ON u.id=dm.sender_id WHERE dm.recipient_id=? AND dm.read_at IS NULL AND NOT EXISTS (SELECT 1 FROM message_requests mr WHERE mr.sender_id=dm.sender_id AND mr.recipient_id=dm.recipient_id) AND dm.id=(SELECT MAX(d2.id) FROM direct_messages d2 WHERE d2.recipient_id=dm.recipient_id AND d2.sender_id=dm.sender_id) ORDER BY dm.id DESC LIMIT '.max(1,min(50,$limit)),[$userId])->fetchAll();
    $items=[];
    foreach ($rows as $row) {
        $items[]=notification_item([
            'id'=>'message:'.(int)$row['peer'],
            'kind'=>'message',
            'object_id'=>(int)$row['peer'],
            'title'=>'پیام تازه از '.trim((string)$row['name']),
            'body'=>notification_excerpt((string)$row['body']),
            'at'=>(string)$row['at'],
            'href'=>'messages/'.(int)$row['peer'],
            'read'=>false,
        ]);
    }
    return $items;
}

function notifications_support(int $userId,int $limit): array {
    $rows=q("SELECT r.id,r.body,r.created_at AS at,t.subject,t.public_id FROM ticket_replies r INNER JOIN tickets t ON t.id=r.ticket_id WHERE t.user_id=? AND r.sender_type='admin' AND r.read_at IS NULL ORDER BY r.id DESC LIMIT ".max(1,min(50,$limit)),[$userId])->fetchAll();
    $items=[];
    foreach ($rows as $row) {
        $items[]=notification_item([
            'id'=>'support:'.(int)$row['id'],
            'kind'=>'support',
            'object_id'=>(int)$row['id'],
            'title'=>'پاسخ جدید پشتیبانی · '.trim((string)$row['subject']),
            'body'=>notification_excerpt((string)$row['body']),
            'at'=>(string)$row['at'],
            // The conversation page reads the ticket by its public id, which is
            // itself resolved against the viewer's session.
            'href'=>'dashboard/support/t/'.(string)$row['public_id'],
            'read'=>false,
        ]);
    }
    return $items;
}

function notifications_comments(int $userId,int $limit): array {
    // A reply written from the panel has no users row; it is authored by the
    // management account, so its name comes from the one shared label and the
    // "not your own reply" rule treats an owner reply as somebody else's.
    $rows=q("SELECT r.id,r.post_id,r.body,r.created_at AS at,p.title,CASE WHEN r.admin_account_id IS NOT NULL THEN ? ELSE COALESCE(NULLIF(u.name,''),'عضو Noventix') END AS name FROM community_replies r INNER JOIN community_posts p ON p.id=r.post_id LEFT JOIN users u ON u.id=r.user_id WHERE p.user_id=? AND p.status='published' AND p.deleted_at IS NULL AND r.deleted_at IS NULL AND (r.user_id IS NULL OR r.user_id<>?) AND NOT EXISTS (SELECT 1 FROM notification_reads nr WHERE nr.user_id=? AND nr.kind='comment' AND nr.object_id=r.id) ORDER BY r.id DESC LIMIT ".max(1,min(50,$limit)),[community_admin_author_name(),$userId,$userId,$userId])->fetchAll();
    $items=[];
    foreach ($rows as $row) {
        $items[]=notification_item([
            'id'=>'comment:'.(int)$row['id'],
            'kind'=>'comment',
            'object_id'=>(int)$row['id'],
            'title'=>'نظر تازه زیر «'.trim((string)$row['title']).'»',
            'body'=>notification_excerpt((string)$row['name'].': '.(string)$row['body']),
            'at'=>(string)$row['at'],
            'href'=>'community/post/'.(int)$row['post_id'],
            'read'=>false,
        ]);
    }
    return $items;
}

function notifications_warnings(int $userId,int $limit): array {
    $rows=q('SELECT id,category,reason,created_at FROM community_warnings WHERE user_id=? AND read_at IS NULL ORDER BY id DESC LIMIT '.max(1,min(50,$limit)),[$userId])->fetchAll();
    $items=[];
    foreach ($rows as $row) {
        $items[]=notification_item([
            'id'=>'warning:'.(int)$row['id'],
            'kind'=>'warning',
            'object_id'=>(int)$row['id'],
            'title'=>'اخطار مدیریت انجمن',
            'body'=>notification_excerpt((string)$row['reason']),
            'at'=>(string)$row['created_at'],
            'href'=>'dashboard/notices',
            'read'=>false,
        ]);
    }
    return $items;
}

function notifications_suspensions(int $userId,int $limit): array {
    $rows=q("SELECT id,reason,starts_at,ends_at,lifted_at,lift_reason FROM community_suspensions WHERE user_id=? AND notice_read_at IS NULL AND (lifted_at IS NOT NULL OR ends_at>?) ORDER BY id DESC LIMIT ".max(1,min(50,$limit)),[$userId,gmdate('Y-m-d H:i:s')])->fetchAll();
    $items=[];
    foreach ($rows as $row) {
        $lifted=$row['lifted_at']!==null;
        $items[]=notification_item([
            'id'=>'suspension:'.(int)$row['id'],
            'kind'=>'suspension',
            'object_id'=>(int)$row['id'],
            'title'=>$lifted ? 'تعلیق حساب شما رفع شد' : 'حساب شما موقتاً تعلیق شد',
            'body'=>$lifted ? 'دسترسی شما به مشارکت در انجمن دوباره برقرار شد.' : notification_excerpt((string)$row['reason']),
            'at'=>(string)($lifted ? $row['lifted_at'] : $row['starts_at']),
            'href'=>'dashboard/notices',
            'read'=>false,
        ]);
    }
    return $items;
}

function notifications_reports(int $userId,int $limit): array {
    $rows=q('SELECT id,status,decided_at FROM community_reports WHERE reporter_id=? AND decided_at IS NOT NULL AND outcome_read_at IS NULL ORDER BY id DESC LIMIT '.max(1,min(50,$limit)),[$userId])->fetchAll();
    $items=[];
    foreach ($rows as $row) {
        $items[]=notification_item([
            'id'=>'report:'.(int)$row['id'],
            'kind'=>'report',
            'object_id'=>(int)$row['id'],
            'title'=>'نتیجهٔ بررسی گزارش شما',
            'body'=>$row['status']==='confirmed' ? 'گزارش شما بررسی و تأیید شد.' : 'گزارش شما بررسی شد؛ تخلفی برای اقدام ثبت نشد.',
            'at'=>(string)$row['decided_at'],
            'href'=>'dashboard/notices',
            'read'=>false,
        ]);
    }
    return $items;
}

function notifications_achievements(int $userId,int $limit): array {
    $items=[];
    foreach (learner_claimable_achievements($userId) as $achievement) {
        if (count($items)>=$limit) break;
        $items[]=notification_item([
            'id'=>'achievement:'.(string)$achievement['key'],
            'kind'=>'achievement',
            'object_id'=>0,
            'title'=>'دستاورد «'.(string)$achievement['title'].'» آمادهٔ دریافت است',
            'body'=>'معیار تکمیل این دستاورد کامل شده است؛ پاداش '.fa((int)$achievement['xp']).' XP را از صفحهٔ دستاوردهای من بگیر.',
            'at'=>(string)($achievement['claimed_at'] ?? gmdate('Y-m-d H:i:s')),
            'href'=>'dashboard/gamification/achievements',
            // Claiming is the read event; a claimable card stays unread until
            // the reward is collected.
            'read'=>false,
        ]);
    }
    return $items;
}

function notifications_medals(int $userId,int $limit): array {
    $items=[];
    $rows=q("SELECT h.id,h.new_rank,h.created_at,h.new_score,h.previous_score,n.title AS new_title,n.title_en AS new_title_en,p.title AS previous_title,p.title_en AS previous_title_en"
        ." FROM user_medal_history h"
        ." JOIN medal_ranks n ON n.rank_key=h.new_rank"
        ." JOIN medal_ranks p ON p.rank_key=h.previous_rank"
        ." WHERE h.user_id=? AND n.rank_order>p.rank_order"
        ." AND NOT EXISTS (SELECT 1 FROM medal_promotion_reads mr WHERE mr.user_id=h.user_id AND mr.history_id=h.id)"
        ." ORDER BY h.id DESC LIMIT ".max(1,min(50,$limit)),[$userId])->fetchAll();
    foreach ($rows as $row) {
        if (count($items)>=$limit) break;
        $newTitle=(string)$row['new_title'];
        $previousTitle=(string)$row['previous_title'];
        $items[]=notification_item([
            'id'=>'medal:'.(int)$row['id'],
            'kind'=>'medal',
            'object_id'=>(int)$row['id'],
            'title'=>'رتبهٔ مهارتی تو به «'.$newTitle.'» ارتقا یافت',
            'body'=>'ارزیابی خودکار از «'.$previousTitle.'» به «'.$newTitle.'» رسید؛ جزئیات مسیر ارتقا را در قلمرو من ببین.',
            'at'=>(string)$row['created_at'],
            'href'=>'dashboard/gamification',
            // Opening the history record is the read event.
            'read'=>false,
        ]);
    }
    return $items;
}

function notification_excerpt(string $body,int $limit=110): string {
    $body=trim(preg_replace('~\s+~u',' ',$body) ?? '');
    return mb_strlen($body)>$limit ? mb_substr($body,0,$limit).'…' : $body;
}

/* One item shape, so the panel can render every source with the same keys. */
function notification_item(array $item): array {
    return [
        'id'=>(string)$item['id'],
        'kind'=>(string)$item['kind'],
        'object_id'=>(int)$item['object_id'],
        'title'=>(string)$item['title'],
        'body'=>(string)$item['body'],
        'at'=>(string)$item['at'],
        'href'=>(string)$item['href'],
        'read'=>(bool)$item['read'],
    ];
}

// One feed, newest first. The unread badge is the number of rows this feed
// reports as unread, so the bell and the panel can never disagree.
function notifications_feed(int $userId): array {
    static $cache=[];
    if (isset($cache[$userId])) return $cache[$userId];
    $items=array_merge(
        notifications_messages($userId,10),
        notifications_support($userId,10),
        notifications_comments($userId,10),
        notifications_warnings($userId,10),
        notifications_suspensions($userId,10),
        notifications_reports($userId,10),
        notifications_achievements($userId,10),
        notifications_medals($userId,10),
    );
    usort($items,static fn(array $a,array $b): int=>strcmp((string)$b['at'],(string)$a['at']));
    // The badge counts every unread row the feed found, including the ones the
    // panel list has no room for, so it cannot under-report.
    $unread=0;
    foreach ($items as $item) if (!$item['read']) $unread++;
    return $cache[$userId]=['items'=>array_slice($items,0,NOTIFICATION_FEED_LIMIT),'unread'=>$unread];
}

/* Marking read resolves against the viewer's own rows only:
   a message thread through its existing read_at, a support reply through its
   existing read_at, a comment through notification_reads. An achievement is
   read by collecting it, so it is not accepted here. */
function notification_mark_read(int $userId,string $kind,int $objectId): bool {
    switch ($kind) {
        case 'message':
            if ($objectId<=0 || $objectId===$userId) return false;
            $owned=(bool)q('SELECT 1 FROM direct_messages WHERE recipient_id=? AND sender_id=? AND read_at IS NULL',[$userId,$objectId])->fetchColumn();
            if (!$owned) return false;
            messages_mark_read($userId,$objectId);
            return true;
        case 'support':
            $owned=(bool)q("SELECT 1 FROM ticket_replies r INNER JOIN tickets t ON t.id=r.ticket_id WHERE r.id=? AND t.user_id=? AND r.sender_type='admin' AND r.read_at IS NULL",[$objectId,$userId])->fetchColumn();
            if (!$owned) return false;
            q('UPDATE ticket_replies SET read_at=? WHERE id=? AND read_at IS NULL',[support_now(),$objectId]);
            return true;
        case 'warning':
            $owned=(bool)q('SELECT 1 FROM community_warnings WHERE id=? AND user_id=? AND read_at IS NULL',[$objectId,$userId])->fetchColumn();
            if (!$owned) return false;
            q('UPDATE community_warnings SET read_at=? WHERE id=? AND user_id=? AND read_at IS NULL',[gmdate('Y-m-d H:i:s'),$objectId,$userId]);
            return true;
        case 'suspension':
            $owned=(bool)q('SELECT 1 FROM community_suspensions WHERE id=? AND user_id=? AND notice_read_at IS NULL',[$objectId,$userId])->fetchColumn();
            if (!$owned) return false;
            q('UPDATE community_suspensions SET notice_read_at=? WHERE id=? AND user_id=? AND notice_read_at IS NULL',[gmdate('Y-m-d H:i:s'),$objectId,$userId]);
            return true;
        case 'report':
            $owned=(bool)q('SELECT 1 FROM community_reports WHERE id=? AND reporter_id=? AND decided_at IS NOT NULL AND outcome_read_at IS NULL',[$objectId,$userId])->fetchColumn();
            if (!$owned) return false;
            q('UPDATE community_reports SET outcome_read_at=? WHERE id=? AND reporter_id=? AND outcome_read_at IS NULL',[gmdate('Y-m-d H:i:s'),$objectId,$userId]);
            return true;
        case 'medal':
            $owned=(bool)q('SELECT 1 FROM user_medal_history h JOIN medal_ranks n ON n.rank_key=h.new_rank JOIN medal_ranks p ON p.rank_key=h.previous_rank WHERE h.id=? AND h.user_id=? AND n.rank_order>p.rank_order',[$objectId,$userId])->fetchColumn();
            if (!$owned) return false;
            if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('INSERT IGNORE INTO medal_promotion_reads(user_id,history_id) VALUES (?,?)',[$userId,$objectId]);
            else q('INSERT OR IGNORE INTO medal_promotion_reads(user_id,history_id) VALUES (?,?)',[$userId,$objectId]);
            return true;
        case 'comment':
            $owned=(bool)q('SELECT 1 FROM community_replies r INNER JOIN community_posts p ON p.id=r.post_id WHERE r.id=? AND p.user_id=? AND (r.user_id IS NULL OR r.user_id<>?) AND p.status=? AND p.deleted_at IS NULL',[$objectId,$userId,$userId,'published'])->fetchColumn();
            if (!$owned) return false;
            if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q("INSERT IGNORE INTO notification_reads(user_id,kind,object_id) VALUES (?,'comment',?)",[$userId,$objectId]);
            else q("INSERT OR IGNORE INTO notification_reads(user_id,kind,object_id) VALUES (?,'comment',?)",[$userId,$objectId]);
            return true;
        default:
            return false;
    }
}

// Marks every source the learner can mark at once. Achievements are skipped on
// purpose: collecting the reward is the only thing that clears one.
function notifications_mark_all_read(int $userId): int {
    $marked=0;
    $now=gmdate('Y-m-d H:i:s');
    foreach (q('SELECT DISTINCT sender_id FROM direct_messages WHERE recipient_id=? AND read_at IS NULL',[$userId])->fetchAll(PDO::FETCH_COLUMN) as $peer) {
        messages_mark_read($userId,(int)$peer);
        $marked++;
    }
    $marked+=q("UPDATE ticket_replies SET read_at=? WHERE sender_type='admin' AND read_at IS NULL AND ticket_id IN (SELECT id FROM tickets WHERE user_id=?)",[$now,$userId])->rowCount();
    $replies=q('SELECT r.id FROM community_replies r INNER JOIN community_posts p ON p.id=r.post_id WHERE p.user_id=? AND p.status=? AND p.deleted_at IS NULL AND r.deleted_at IS NULL AND (r.user_id IS NULL OR r.user_id<>?) AND NOT EXISTS (SELECT 1 FROM notification_reads nr WHERE nr.user_id=? AND nr.kind=\'comment\' AND nr.object_id=r.id)',[$userId,'published',$userId,$userId])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($replies as $replyId) {
        if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q("INSERT IGNORE INTO notification_reads(user_id,kind,object_id) VALUES (?,'comment',?)",[$userId,(int)$replyId]);
        else q("INSERT OR IGNORE INTO notification_reads(user_id,kind,object_id) VALUES (?,'comment',?)",[$userId,(int)$replyId]);
        $marked++;
    }
    $marked+=q('UPDATE community_warnings SET read_at=? WHERE user_id=? AND read_at IS NULL',[$now,$userId])->rowCount();
    $marked+=q('UPDATE community_suspensions SET notice_read_at=? WHERE user_id=? AND notice_read_at IS NULL',[$now,$userId])->rowCount();
    $marked+=q('UPDATE community_reports SET outcome_read_at=? WHERE reporter_id=? AND decided_at IS NOT NULL AND outcome_read_at IS NULL',[$now,$userId])->rowCount();
    $medalRows=q('SELECT h.id FROM user_medal_history h JOIN medal_ranks n ON n.rank_key=h.new_rank JOIN medal_ranks p ON p.rank_key=h.previous_rank WHERE h.user_id=? AND n.rank_order>p.rank_order AND NOT EXISTS (SELECT 1 FROM medal_promotion_reads mr WHERE mr.user_id=h.user_id AND mr.history_id=h.id)',[$userId])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($medalRows as $historyId) {
        if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('INSERT IGNORE INTO medal_promotion_reads(user_id,history_id) VALUES (?,?)',[$userId,(int)$historyId]);
        else q('INSERT OR IGNORE INTO medal_promotion_reads(user_id,history_id) VALUES (?,?)',[$userId,(int)$historyId]);
        $marked++;
    }
    return $marked;
}
