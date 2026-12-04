<?php
declare(strict_types=1);

// Reads the support module through the deployed code against a copy of the
// production database. It never writes: every check is a read or a render.
ob_start();
$root = getenv('APP_ROOT') ?: dirname(__DIR__);
require $root.'/config/config.php';
require $root.'/database/connection.php';
require $root.'/src/app.php';
require $root.'/src/views.php';

$fail = 0;
$lines = [];
function check(string $label, bool $ok, string $detail = ''): void {
    global $fail, $lines;
    if (!$ok) $fail++;
    $lines[] = sprintf("%s %s%s", $ok ? 'PASS' : 'FAIL', $label, $detail === '' ? '' : ' — '.$detail);
}

$owner = ['id'=>1,'name'=>'owner','username'=>'owner','role'=>'admin'];
$db = db();

$counts = admin_support_counts();
check('counts: total matches tickets table', $counts['total'] === (int)$db->query('SELECT COUNT(*) FROM tickets')->fetchColumn(), 'total='.$counts['total']);
check('counts: by_status sums to total', array_sum($counts['by_status']) === $counts['total'], json_encode($counts['by_status'], JSON_UNESCAPED_UNICODE));
check('counts: unread is student messages with read_at NULL', $counts['unread_messages'] === (int)$db->query("SELECT COUNT(*) FROM ticket_replies WHERE read_at IS NULL AND sender_type='student'")->fetchColumn(), 'unread='.$counts['unread_messages']);

$filters = admin_support_filters([]);
$list = admin_support_list($owner, $filters);
check('list: items not exceeding page size', count($list['items']) <= $list['per_page'], 'items='.count($list['items']).' of '.$list['total']);
check('list: total equals tickets count', $list['total'] === $counts['total']);
check('list: each item carries the learner name', array_reduce($list['items'], fn($c,$r) => $c && ($r['owner']['name'] ?? '') !== '', true));
check('list: each item carries a public id', array_reduce($list['items'], fn($c,$r) => $c && preg_match('/^NV-[A-F0-9]{12}$/', (string)$r['public_id']) === 1, true));

$ticket = $db->query('SELECT public_id FROM tickets ORDER BY id DESC LIMIT 1')->fetch();
if ($ticket) {
    $publicId = (string)$ticket['public_id'];
    $ticketId = (int)$db->query('SELECT id FROM tickets WHERE public_id='.$db->quote($publicId))->fetchColumn();
    $detail = admin_support_detail($owner, $publicId);
    check('detail: ticket found', $detail !== null);
    if ($detail) {
        $st = $db->prepare('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id=?');
        $st->execute([$ticketId]);
        check('detail: messages match replies table', count($detail['messages']) === (int)$st->fetchColumn(), 'messages='.count($detail['messages']));
        $ordered = true; $prev = '';
        foreach ($detail['messages'] as $m) { if ($prev !== '' && $m['created_at'] < $prev) $ordered = false; $prev = $m['created_at']; }
        check('detail: messages in chronological order', $ordered);
        check('detail: learner row present', ($detail['ticket']['owner']['id'] ?? 0) > 0);
    }
}

// Render the pages exactly as the panel does, then look for the pieces the
// owner actually uses. The output is never sent anywhere.
ob_start();
admin_page_support($owner, []);
$queueHtml = (string)ob_get_clean();
check('render: queue page has the filters form', str_contains($queueHtml, 'name="q"') && str_contains($queueHtml, 'name="status"'));
check('render: queue page lists the ticket id', $ticket ? str_contains($queueHtml, (string)$ticket['public_id']) : true);
check('render: queue page has no raw PHP warning', !str_contains($queueHtml, 'Warning:') && !str_contains($queueHtml, 'Notice:'));

if ($ticket) {
    ob_start();
    admin_page_support_ticket($owner, (string)$ticket['public_id'], []);
    $ticketHtml = (string)ob_get_clean();
    check('render: ticket page has the reply form', str_contains($ticketHtml, 'name="message"') && str_contains($ticketHtml, 'name="request_key"'));
    check('render: ticket page has the status dialog', str_contains($ticketHtml, 'data-adm-dialog-open'));
    check('render: ticket page has conversation bubbles', str_contains($ticketHtml, 'adm-msg'));
    check('render: ticket page has no raw PHP warning', !str_contains($ticketHtml, 'Warning:') && !str_contains($ticketHtml, 'Notice:'));
}

ob_end_clean();
echo implode("\n", $lines), "\n\n", $fail === 0 ? 'ALL CHECKS PASSED' : $fail.' CHECK(S) FAILED', "\n";
exit($fail === 0 ? 0 : 1);
