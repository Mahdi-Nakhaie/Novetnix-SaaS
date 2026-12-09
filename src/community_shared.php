<?php
declare(strict_types=1);

/**
 * The two small formatters the community's two view layers share: the stored
 * avatar's public URL and the relative publication time. They live on their
 * own so the feed and the post page use one implementation, and neither has
 * to include the other's page builder to get them.
 */

/** The stored avatar, only when the filename is exactly what the uploader writes. */
function community_feed_avatar_url(string $image): ?string {
    return preg_match('~^[a-f0-9]{32}\.(?:jpg|jpeg|png|webp)$~D', $image)===1 ? url('uploads/profiles/'.$image) : null;
}

/** «۲ ساعت پیش» for recent posts, the full date once a week has passed. */
function community_feed_relative_time(string $utc): string {
    $ts=strtotime($utc.' UTC');
    if (!$ts) return '—';
    $diff=max(0, time()-$ts);
    if ($diff<60) return 'همین حالا';
    if ($diff<3600) return fa(intdiv($diff,60)).' دقیقه پیش';
    if ($diff<86400) return fa(intdiv($diff,3600)).' ساعت پیش';
    if ($diff<604800) return fa(intdiv($diff,86400)).' روز پیش';
    return jdate($utc);
}

/**
 * The name an owner-written post or comment carries.
 *
 * The panel owner is an admin_accounts row, not a member, so the content is
 * published in the community's own management voice rather than under a
 * personal name. Every surface that prints an author reads this, so the label
 * cannot drift between the feed, the post page and the panel.
 */
const COMMUNITY_ADMIN_AUTHOR_NAME='مدیریت Noventix';

function community_admin_author_name(): string {
    return COMMUNITY_ADMIN_AUTHOR_NAME;
}

/** The author fields every shape carries, from a row that joined both identities. */
function community_author_fields(array $row): array {
    $isAdmin=isset($row['admin_account_id']) && $row['admin_account_id']!==null;
    // The public reads select the member's name as `name`; the panel aliases it
    // `author_user_name` beside its own columns. Both shapes reach this helper.
    $userName=trim((string)($row['name'] ?? $row['author_user_name'] ?? ''));
    return [
        'user_id'=>isset($row['user_id']) && $row['user_id']!==null ? (int)$row['user_id'] : null,
        'author_is_admin'=>$isAdmin,
        'author_name'=>$isAdmin ? community_admin_author_name() : ($userName!=='' ? $userName : 'عضو Noventix'),
        'author_image'=>$isAdmin ? '' : (string)($row['profile_image'] ?? ''),
    ];
}
