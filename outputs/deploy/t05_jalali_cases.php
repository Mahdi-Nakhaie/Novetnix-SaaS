<?php
declare(strict_types=1);

// Emits {iso: Persian label} pairs from the server's own date formatter, so the
// script's calendar arithmetic can be checked against the same source of truth
// the page prints. Run on the server:
//
//   php outputs/deploy/t05_jalali_cases.php > tools/tests/jalali-cases.json

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';
require ROOT.'/src/project_productivity_views.php';

$dates = [];
// Every month boundary of six Jalali years, so leap years and the 31/30 month
// switch are all covered.
for ($y = 1400; $y <= 1406; $y++) {
    $gy = $y + 621;
    foreach ([3, 4, 5, 6, 7, 8, 9, 10, 11, 12] as $gm) {
        $dates[] = sprintf('%04d-%02d-01', $gy, $gm);
        $dates[] = sprintf('%04d-%02d-15', $gy, $gm);
        $dates[] = sprintf('%04d-%02d-28', $gy, $gm);
    }
}
$dates[] = '2024-02-29';
$dates[] = '2028-02-29';
$dates[] = '2026-11-26';
$dates[] = '2026-03-20';
$dates[] = '2026-03-21';

$out = [];
foreach (array_unique($dates) as $iso) {
    $check = DateTimeImmutable::createFromFormat('!Y-m-d', $iso, new DateTimeZone('UTC'));
    if (!$check || $check->format('Y-m-d') !== $iso) continue;
    $out[$iso] = pp_date_label($iso);
}
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";