<?php
declare(strict_types=1);

/**
 * The community feed: the query layer and the ranking, and nothing else.
 *
 * Every tab is answered by the same page function, so the ordering, the
 * visibility rule and the cursor format are decided once. Presentation lives
 * in community_feed_views.php and never writes SQL; this file never echoes
 * markup, so the ranking can be tested without a browser and a change to the
 * card cannot change the order of posts.
 *
 * Visibility: only rows whose status is 'published' ever leave this file.
 * A hidden post, a post waiting for review, and a deleted post (the row is
 * gone) are all absent from every tab, every count and every cursor.
 */

/** The four orderings the page offers. The keys are the URL values. */
const COMMUNITY_FEED_TABS = [
    'latest'=>'جدیدترین‌ها',
    'popular'=>'محبوب‌ترین‌ها',
    'following'=>'دنبال‌شده‌ها',
    'questions'=>'پرسش‌ها',
];

/** A post's own kind, chosen at publish time. Never guessed from the text. */
const COMMUNITY_POST_KINDS = [
    'question'=>'پرسش',
    'discussion'=>'گفت‌وگو',
];

/** The topic a post is filed under, also chosen at publish time. */
const COMMUNITY_POST_CATEGORIES = [
    'programming'=>'برنامه‌نویسی',
    'ai'=>'هوش مصنوعی و یادگیری ماشین',
    'data'=>'تحلیل داده',
    'projects'=>'پروژه‌ها و تجربیات',
    'questions'=>'پرسش و پاسخ',
    'general'=>'گفت‌وگوهای عمومی',
];

/**
 * Every coefficient the popular ordering uses, in one place.
 *
 * like_weight 3.0 — a like is a deliberate, one-per-member act, but it is the
 *   cheapest way to engage, so it weighs least of the three signals.
 * comment_weight 6.0 — a reply costs the author real thought and carries more
 *   information about whether a post is worth reading.
 * view_weight 0.5 — an opening is passive. Weighting it low is what stops a
 *   post that was merely seen a lot from outranking one people engaged with.
 * engagement_ratio_weight 0.5 — a post that converts a larger share of its
 *   viewers into likes and replies earns up to +50%; it rewards substance,
 *   not reach.
 * time_offset_hours 4.0 — a post published minutes ago is not divided by
 *   almost zero, so the first hours do not produce a runaway score.
 * decay_factor 1.35 — with the offset above, a day-old post of equal
 *   engagement ranks about 14 times lower than a fresh one. That is enough
 *   for a new post to be seen without letting a strong post vanish in a day.
 * window_days 120 / candidate_cap 600 — the popular tab ranks a bounded
 *   window instead of the whole table. Older posts stay reachable from the
 *   latest tab, and the request stays O(window) rather than O(all posts).
 */
const COMMUNITY_RANKING = [
    'like_weight'=>3.0,
    'comment_weight'=>6.0,
    'view_weight'=>0.5,
    'engagement_ratio_weight'=>0.5,
    'time_offset_hours'=>4.0,
    'decay_factor'=>1.35,
    'window_days'=>120,
    'candidate_cap'=>600,
];

/** Posts per request. The page and the "load more" endpoint share it. */
const COMMUNITY_FEED_PAGE_SIZE = 10;

/** A cursor older than this cannot be replayed against the popular ranking. */
const COMMUNITY_FEED_AS_OF_MAX_AGE = 604800;

function community_feed_cursor_encode(array $value): string {
    return rtrim(strtr(base64_encode(json_encode($value, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
}

function community_feed_cursor_decode(?string $raw): ?array {
    if ($raw===null || $raw==='' || strlen($raw)>256) return null;
    $padded=strtr($raw, '-_', '+/');
    $padded.=str_repeat('=', (4-strlen($padded)%4)%4);
    $json=base64_decode($padded, true);
    if ($json===false) return null;
    try { $value=json_decode($json, true, 8, JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { return null; }
    return is_array($value) ? $value : null;
}

/**
 * Validates the whole query string in one place. Anything the page did not
 * define falls back to its default instead of reaching a query: an unknown
 * tab is "latest", an unknown category is no filter, and a cursor that is not
 * exactly the shape this file wrote is ignored.
 */
function community_feed_request(array $query, ?array $viewer): array {
    $tab=(string)($query['tab'] ?? 'latest');
    if (!isset(COMMUNITY_FEED_TABS[$tab])) $tab='latest';
    $category=null;
    if (isset($query['category']) && is_string($query['category']) && isset(COMMUNITY_POST_CATEGORIES[$query['category']])) $category=$query['category'];
    $cursor=community_feed_cursor_decode(isset($query['cursor']) && is_string($query['cursor']) ? $query['cursor'] : null);
    if ($cursor!==null) {
        $valid=$tab==='popular'
            ? (isset($cursor['s'],$cursor['id']) && is_numeric($cursor['s']) && (int)$cursor['id']>0)
            : (isset($cursor['at'],$cursor['id']) && is_string($cursor['at']) && preg_match('~^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$~D',$cursor['at'])===1 && (int)$cursor['id']>0);
        if (!$valid) $cursor=null;
    }
    $asOf=null;
    if (isset($query['as_of']) && is_string($query['as_of']) && preg_match('~^\d{1,12}$~D',$query['as_of'])===1) {
        $candidate=(int)$query['as_of'];
        $now=time();
        // A shared link may carry an older "as of" so its ordering stays put,
        // but never an arbitrary one: it is clamped to the last week.
        if ($candidate>0 && $candidate<=$now && $candidate>=$now-COMMUNITY_FEED_AS_OF_MAX_AGE) $asOf=$candidate;
    }
    return ['tab'=>$tab,'category'=>$category,'cursor'=>$cursor,'as_of'=>$asOf,'viewer_id'=>$viewer ? (int)$viewer['id'] : 0];
}

/** Published posts per topic, so a category chip never advertises an empty filter. */
function community_feed_category_counts(): array {
    $counts=array_fill_keys(array_keys(COMMUNITY_POST_CATEGORIES), 0);
    foreach (q("SELECT category, COUNT(*) AS n FROM community_posts WHERE status='published' AND deleted_at IS NULL GROUP BY category")->fetchAll() as $row) {
        $key=(string)$row['category'];
        if (isset($counts[$key])) $counts[$key]=(int)$row['n'];
    }
    return $counts;
}

/** Chunks an id list so a large page never exceeds a driver's parameter limit. */
function community_feed_id_chunks(array $ids, int $size=300): array {
    $ids=array_values(array_unique(array_map('intval', $ids)));
    return $ids ? array_chunk($ids, $size) : [];
}

function community_feed_in_placeholders(array $ids): string {
    return implode(',', array_fill(0, count($ids), '?'));
}

/**
 * Likes, replies and views for a set of posts, in three grouped queries.
 * A single grouped read per signal replaces what would otherwise be three
 * queries per card.
 *
 * The author's own like and the author's own replies are counted separately:
 * the card shows every like, the ranking uses only the ones other members
 * gave, so a member cannot lift their own post by reacting to it.
 */
function community_feed_stats(array $ids, array $authorOf): array {
    $stats=[];
    foreach ($ids as $id) $stats[(int)$id]=['likes'=>0,'comments'=>0,'views'=>0,'author_likes'=>0,'author_comments'=>0];
    foreach (community_feed_id_chunks($ids) as $chunk) {
        $marks=community_feed_in_placeholders($chunk);
        foreach (q("SELECT post_id, user_id, COUNT(*) AS n FROM post_reactions WHERE kind='like' AND post_id IN ($marks) GROUP BY post_id, user_id", $chunk)->fetchAll() as $row) {
            $post=(int)$row['post_id'];
            $n=(int)$row['n'];
            if (!isset($stats[$post])) continue;
            $stats[$post]['likes']+=$n;
            if ((int)$row['user_id']===(int)($authorOf[$post] ?? 0)) $stats[$post]['author_likes']+=$n;
        }
        foreach (q("SELECT post_id, user_id, COUNT(*) AS n FROM community_replies WHERE deleted_at IS NULL AND post_id IN ($marks) GROUP BY post_id, user_id", $chunk)->fetchAll() as $row) {
            $post=(int)$row['post_id'];
            $n=(int)$row['n'];
            if (!isset($stats[$post])) continue;
            $stats[$post]['comments']+=$n;
            if ((int)$row['user_id']===(int)($authorOf[$post] ?? 0)) $stats[$post]['author_comments']+=$n;
        }
        foreach (q("SELECT post_id, COUNT(*) AS n FROM community_post_views WHERE post_id IN ($marks) GROUP BY post_id", $chunk)->fetchAll() as $row) {
            $post=(int)$row['post_id'];
            if (isset($stats[$post])) $stats[$post]['views']=(int)$row['n'];
        }
    }
    return $stats;
}

/**
 * The popular score.
 *
 *   engagement = 3·likes + 6·replies + 0.5·uniqueViews      (author's own excluded)
 *   engagement = engagement · (1 + 0.5 · min(1, engagement / views))
 *   score      = engagement / (ageHours + 4)^1.35
 *
 * A post with no valid engagement scores zero: it has nothing to be popular
 * about, and the recency divisor alone must never put it on top.
 */
function community_rank_score(array $stat, int $createdAt, int $asOf): float {
    $rules=COMMUNITY_RANKING;
    $likes=max(0, (int)$stat['likes']-(int)$stat['author_likes']);
    $comments=max(0, (int)$stat['comments']-(int)$stat['author_comments']);
    $views=max(0, (int)$stat['views']);
    $engagement=$rules['like_weight']*$likes + $rules['comment_weight']*$comments + $rules['view_weight']*$views;
    if ($engagement<=0) return 0.0;
    if ($views>0) $engagement*=1+$rules['engagement_ratio_weight']*min(1.0, $engagement/$views);
    $ageHours=max(0.0, ($asOf-$createdAt)/3600);
    return $engagement/pow($ageHours+$rules['time_offset_hours'], $rules['decay_factor']);
}

/**
 * Hydrates raw post rows with their author, counters and the viewer's own
 * state. Everything here is a read of stored rows; nothing is invented.
 */
function community_feed_hydrate(array $rows, int $viewerId, ?array $stats=null): array {
    if (!$rows) return [];
    $ids=[]; $authorOf=[]; $authorIds=[];
    foreach ($rows as $row) {
        $id=(int)$row['id'];
        $ids[]=$id;
        $authorOf[$id]=(int)($row['user_id'] ?? 0);
        if (($row['user_id'] ?? null)!==null) $authorIds[]=(int)$row['user_id'];
    }
    $stats=$stats ?? community_feed_stats($ids, $authorOf);

    // The author's level comes from the XP ledger in one grouped read rather
    // than one query per card.
    $xp=[];
    foreach (community_feed_id_chunks($authorIds) as $chunk) {
        foreach (q('SELECT user_id, COALESCE(SUM(amount),0) AS total FROM xp_transactions WHERE user_id IN ('.community_feed_in_placeholders($chunk).') GROUP BY user_id', $chunk)->fetchAll() as $row) {
            $xp[(int)$row['user_id']]=(int)$row['total'];
        }
    }

    $authorMedals=function_exists('medal_map_for_users') ? medal_map_for_users($authorIds) : [];

    $liked=[]; $saved=[]; $following=[];
    if ($viewerId>0) {
        foreach (community_feed_id_chunks($ids) as $chunk) {
            foreach (q("SELECT post_id FROM post_reactions WHERE kind='like' AND user_id=? AND post_id IN (".community_feed_in_placeholders($chunk).')', array_merge([$viewerId], $chunk))->fetchAll() as $row) {
                $liked[(int)$row['post_id']]=true;
            }
            foreach (q("SELECT post_id FROM post_reactions WHERE kind='save' AND user_id=? AND post_id IN (".community_feed_in_placeholders($chunk).')', array_merge([$viewerId], $chunk))->fetchAll() as $row) {
                $saved[(int)$row['post_id']]=true;
            }
        }
        foreach (community_feed_id_chunks($authorIds) as $chunk) {
            foreach (q('SELECT followed_id FROM user_follows WHERE follower_id=? AND followed_id IN ('.community_feed_in_placeholders($chunk).')', array_merge([$viewerId], $chunk))->fetchAll() as $row) {
                $following[(int)$row['followed_id']]=true;
            }
        }
    }

    $posts=[];
    foreach ($rows as $row) {
        $id=(int)$row['id'];
        $author=isset($row['user_id']) && $row['user_id']!==null ? (int)$row['user_id'] : null;
        $authorFields=community_author_fields($row);
        $posts[]=[
            'id'=>$id,
            'user_id'=>$author,
            'author_is_admin'=>$authorFields['author_is_admin'],
            'title'=>(string)$row['title'],
            'body'=>(string)$row['body'],
            'created_at'=>(string)$row['created_at'],
            'updated_at'=>isset($row['updated_at']) && $row['updated_at']!==null ? (string)$row['updated_at'] : null,
            'image'=>(string)($row['image'] ?? ''),
            'kind'=>isset(COMMUNITY_POST_KINDS[(string)$row['kind']]) ? (string)$row['kind'] : 'discussion',
            'category'=>isset(COMMUNITY_POST_CATEGORIES[(string)$row['category']]) ? (string)$row['category'] : 'general',
            'author_name'=>$authorFields['author_name'],
            'author_image'=>$authorFields['author_image'],
            'author_xp'=>$author!==null ? ($xp[$author] ?? 0) : 0,
            'author_medal'=>$author!==null ? ($authorMedals[$author] ?? null) : null,
            'likes'=>(int)($stats[$id]['likes'] ?? 0),
            'comments'=>(int)($stats[$id]['comments'] ?? 0),
            'views'=>(int)($stats[$id]['views'] ?? 0),
            'liked'=>isset($liked[$id]),
            'saved'=>isset($saved[$id]),
            'following'=>$author!==null && isset($following[$author]),
            'rank'=>0.0,
        ];
    }
    return $posts;
}

/** The cursor for the last post of a page, in that tab's own shape. */
function community_feed_next_cursor(string $tab, array $posts): ?string {
    if (!$posts) return null;
    $last=end($posts);
    return $tab==='popular'
        ? community_feed_cursor_encode(['s'=>$last['rank'],'id'=>$last['id']])
        : community_feed_cursor_encode(['at'=>$last['created_at'],'id'=>$last['id']]);
}

/**
 * One page of the feed.
 *
 * Returns posts, the cursor for the next page, the "as of" instant the popular
 * ordering used (so the next page ranks against the same clock), and a state
 * the view turns into an empty, login or error message.
 */
function community_feed_page(string $tab, int $viewerId, ?string $category, ?array $cursor, ?int $asOf, int $limit=COMMUNITY_FEED_PAGE_SIZE): array {
    $limit=max(1, min(30, $limit));
    $asOf=$asOf ?? time();
    $page=['posts'=>[],'next'=>null,'as_of'=>$asOf,'state'=>'ok'];

    if ($tab==='following' && $viewerId<=0) {
        $page['state']='login';
        return $page;
    }

    $where=[community_post_visible_sql('p')];
    $params=[];
    if ($tab==='questions') $where[]="p.kind='question'";
    if ($category!==null) { $where[]='p.category=?'; $params[]=$category; }
    if ($tab==='following') {
        $where[]='EXISTS (SELECT 1 FROM user_follows f WHERE f.follower_id=? AND f.followed_id=p.user_id)';
        $params[]=$viewerId;
    }

    // The feed never carries a phone number: the card shows the display name
    // and the avatar, and the fallback name is written here, not derived from
    // the account identifier.
    $select='SELECT p.id,p.user_id,p.admin_account_id,p.title,p.body,p.created_at,p.updated_at,p.kind,p.category,p.image,u.name,u.profile_image FROM community_posts p LEFT JOIN users u ON u.id=p.user_id';

    if ($tab==='popular') {
        // Rank a bounded, recent window; a post older than the window is still
        // reachable from the latest tab, and the request never scans the table.
        $rules=COMMUNITY_RANKING;
        // The window is measured from the request's own clock, so a link that
        // carries an older "as of" ranks exactly the posts that existed then.
        $since=gmdate('Y-m-d H:i:s', $asOf-$rules['window_days']*86400);
        $candidates=q($select.' WHERE '.implode(' AND ', $where).' AND p.created_at>=? ORDER BY p.created_at DESC, p.id DESC LIMIT '.(int)$rules['candidate_cap'], array_merge($params, [$since]))->fetchAll();
        $authorOf=[];
        foreach ($candidates as $row) $authorOf[(int)$row['id']]=(int)$row['user_id'];
        $stats=community_feed_stats(array_keys($authorOf), $authorOf);
        $posts=community_feed_hydrate($candidates, $viewerId, $stats);
        foreach ($posts as $index=>$post) {
            $created=strtotime($post['created_at'].' UTC') ?: $asOf;
            $posts[$index]['rank']=community_rank_score($stats[$post['id']] ?? [], (int)$created, $asOf);
        }
        // Score first, then the id as the stable tie-breaker. The cursor
        // carries both, so a page boundary can never repeat or skip a post.
        usort($posts, static function(array $a, array $b): int {
            return $a['rank']===$b['rank'] ? $b['id']<=>$a['id'] : ($a['rank']<$b['rank'] ? 1 : -1);
        });
        if ($cursor!==null) {
            $cutScore=(float)$cursor['s'];
            $cutId=(int)$cursor['id'];
            $posts=array_values(array_filter($posts, static function(array $post) use ($cutScore, $cutId): bool {
                if ($post['rank']<$cutScore-1e-9) return true;
                if (abs($post['rank']-$cutScore)<=1e-9) return $post['id']<$cutId;
                return false;
            }));
        }
        $hasMore=count($posts)>$limit;
        if ($hasMore) $posts=array_slice($posts, 0, $limit);
        $page['posts']=$posts;
        $page['next']=$hasMore ? community_feed_next_cursor('popular', $posts) : null;
        if (!$posts) $page['state']=$cursor!==null ? 'end' : ($category===null ? 'empty' : 'filter-empty');
        return $page;
    }

    // Latest, following and questions walk (created_at, id) with a keyset, so
    // a page boundary is exact even while new posts arrive above it.
    if ($cursor!==null) {
        $where[]='(p.created_at<? OR (p.created_at=? AND p.id<?))';
        array_push($params, (string)$cursor['at'], (string)$cursor['at'], (int)$cursor['id']);
    }
    $rows=q($select.' WHERE '.implode(' AND ', $where).' ORDER BY p.created_at DESC, p.id DESC LIMIT '.($limit+1), $params)->fetchAll();
    $hasMore=count($rows)>$limit;
    if ($hasMore) array_pop($rows);
    $page['posts']=community_feed_hydrate($rows, $viewerId);
    $page['next']=$hasMore ? community_feed_next_cursor($tab, $page['posts']) : null;
    if (!$page['posts']) {
        if ($cursor!==null) $page['state']='end';
        elseif ($tab==='following') $page['state']='following-empty';
        elseif ($category!==null) $page['state']='filter-empty';
        else $page['state']='empty';
    }
    return $page;
}

/**
 * Records that a member opened a post. The primary key (post, member) makes a
 * refresh, a second tab or a re-render a no-op, so the number the card shows
 * is unique viewers rather than page loads.
 */
function community_post_view_record(int $postId, int $viewerId): void {
    if ($postId<=0 || $viewerId<=0) return;
    $visible=(bool)q("SELECT 1 FROM community_posts WHERE id=? AND status='published' AND deleted_at IS NULL", [$postId])->fetchColumn();
    if (!$visible) return;
    if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('INSERT IGNORE INTO community_post_views(post_id,viewer_id) VALUES (?,?)', [$postId, $viewerId]);
    else q('INSERT OR IGNORE INTO community_post_views(post_id,viewer_id) VALUES (?,?)', [$postId, $viewerId]);
}

/** A post the viewer is allowed to open, or null. */
function community_post_for_view(int $postId): ?array {
    if ($postId<=0) return null;
    $row=q("SELECT p.id,p.user_id,p.admin_account_id,p.title,p.body,p.created_at,p.updated_at,p.kind,p.category,p.image,u.name,u.phone,u.profile_image FROM community_posts p LEFT JOIN users u ON u.id=p.user_id WHERE p.id=? AND p.status='published' AND p.deleted_at IS NULL", [$postId])->fetch();
    return $row ?: null;
}

/**
 * The only paths a community action may return to.
 *
 * A reaction or a follow posts a return_to from the page that rendered it, and
 * that value is echoed into a Location header. Accepting anything else would
 * turn the form into an open redirect, so the value is matched against the
 * feed's own shapes and anything else falls back to the panel feed.
 */
function community_return_path(mixed $raw): string {
    $raw=(string)$raw;
    if ($raw==='community' || $raw==='dashboard/community') return $raw;
    if (preg_match('~^community/feed(?:\?tab=(?:latest|popular|following|questions)(?:&category=(?:programming|ai|data|projects|questions|general))?)?$~D', $raw)===1) return $raw;
    if (preg_match('~^community/post/[1-9][0-9]*$~D', $raw)===1) return $raw;
    if (preg_match('~^member/[1-9][0-9]*(?:/(?:followers|following))?(?:\?q=[^&\s]{1,60})?$~D', $raw)===1) return $raw;
    return 'dashboard/community';
}
