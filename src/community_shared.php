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
