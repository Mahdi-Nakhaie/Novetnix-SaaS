<?php
declare(strict_types=1);

/* The approved identity catalog and its idempotent seed.
 *
 * Three catalogs, three tables, one rule: seeding never turns a badge into an
 * earnable one. A seeded badge is `catalog_active = 1` (it is listed) and
 * `active = 0`, `rule_approved = 0` (it awards nothing). A seeded tier is a
 * name and an order; no badge-to-tier row is created, because that assignment
 * is not approved.
 *
 * The seed is idempotent by key: an existing row with the same copy is
 * `unchanged`, a row whose display name differs is `updated` (display copy is
 * the seed's to own), and a row with a user-visible history is never deleted.
 * A badge that an operator created is not in this file and is not touched.
 */

/* The catalog, read once. A missing file is a deployment mistake, so it is
   reported rather than silently seeding an empty catalog. */
function gamification_catalog_definitions(): array {
    static $catalog=null;
    if ($catalog!==null) return $catalog;
    $path=dirname(__DIR__).'/database/seeds/gamification/catalog.php';
    if (!is_file($path)) throw new RuntimeException('The gamification catalog file is missing.');
    $loaded=require $path;
    if (!is_array($loaded)) throw new RuntimeException('The gamification catalog file is not an array.');
    return $catalog=$loaded;
}

/* One table, one list of rows, one report. `$apply === false` reports what
   would happen and writes nothing, which is what `seed --dry-run` uses. */
function gamification_catalog_seed(bool $apply=true): array {
    $definitions=gamification_catalog_definitions();
    $report=['inserted'=>[],'updated'=>[],'unchanged'=>[],'failed'=>[]];
    gamification_catalog_seed_badges($definitions['badges'] ?? [],$apply,$report);
    gamification_catalog_seed_tiers($definitions['tiers'] ?? [],$apply,$report);
    gamification_catalog_seed_ranks($definitions['ranks'] ?? [],$apply,$report);
    return $report;
}

/* Badges: the identity is approved, the earning rule is not. Seeding therefore
   writes the copy and the catalog flag and leaves `active` and `rule_approved`
   exactly as they are — a seed must never switch a rule on. */
function gamification_catalog_seed_badges(array $rows,bool $apply,array &$report): void {
    foreach ($rows as $row) {
        $key=(string)($row['badge_key'] ?? '');
        $title=(string)($row['title'] ?? '');
        $titleEn=(string)($row['title_en'] ?? '');
        if ($key==='' || $title==='' || $titleEn==='') {
            $report['failed'][]=['catalog'=>'badge','key'=>$key,'reason'=>'incomplete_identity'];
            continue;
        }
        try {
            $existing=q('SELECT badge_key,title,title_en,catalog_active FROM badge_definitions WHERE badge_key=?',[$key])->fetch();
            if (!$existing) {
                if ($apply) {
                    q("INSERT INTO badge_definitions(badge_key,title,title_en,description,description_en,kind,category,criteria_json,rules_version,active,catalog_active,rule_approved,sort_order) VALUES (?,?,?,'','','badge','general','{}',1,0,1,0,0)",[$key,$title,$titleEn]);
                }
                $report['inserted'][]=['catalog'=>'badge','key'=>$key];
                continue;
            }
            $changed=(string)$existing['title']!==$title || (string)$existing['title_en']!==$titleEn || (int)$existing['catalog_active']!==1;
            if (!$changed) { $report['unchanged'][]=['catalog'=>'badge','key'=>$key]; continue; }
            if ($apply) q('UPDATE badge_definitions SET title=?,title_en=?,catalog_active=1,updated_at=CURRENT_TIMESTAMP WHERE badge_key=?',[$title,$titleEn,$key]);
            $report['updated'][]=['catalog'=>'badge','key'=>$key];
        } catch (Throwable $error) {
            $report['failed'][]=['catalog'=>'badge','key'=>$key,'reason'=>'database'];
            log_exception($error,'catalog','seed_badge',['badge_key'=>$key],'error');
        }
    }
    if ($apply) badge_definitions_flush();
}

/* Tiers and medal ranks share their shape: a key, an order and a bilingual
   name. One function writes both, because the only difference is the table. */
function gamification_catalog_seed_tiers(array $rows,bool $apply,array &$report): void {
    gamification_catalog_seed_ordered($rows,$apply,$report,'tier',[
        'table'=>'badge_tier_catalog',
        'key'=>'tier_key',
        'order'=>'tier_order',
    ]);
}

function gamification_catalog_seed_ranks(array $rows,bool $apply,array &$report): void {
    gamification_catalog_seed_ordered($rows,$apply,$report,'rank',[
        'table'=>'medal_ranks',
        'key'=>'rank_key',
        'order'=>'rank_order',
    ]);
}

function gamification_catalog_seed_ordered(array $rows,bool $apply,array &$report,string $kind,array $shape): void {
    $keyColumn=$shape['key'];
    $orderColumn=$shape['order'];
    foreach ($rows as $row) {
        $key=(string)($row[$keyColumn] ?? '');
        $order=(int)($row[$orderColumn] ?? 0);
        $title=(string)($row['title'] ?? '');
        $titleEn=(string)($row['title_en'] ?? '');
        if ($key==='' || $order<1 || $title==='' || $titleEn==='') {
            $report['failed'][]=['catalog'=>$kind,'key'=>$key,'reason'=>'incomplete_identity'];
            continue;
        }
        try {
            $existing=q('SELECT '.$keyColumn.' AS k,title,title_en,'.$orderColumn.' AS o FROM '.$shape['table'].' WHERE '.$keyColumn.'=?',[$key])->fetch();
            if (!$existing) {
                if ($apply) {
                    q('INSERT INTO '.$shape['table'].'('.$keyColumn.','.$orderColumn.',title,title_en) VALUES (?,?,?,?)',[$key,$order,$title,$titleEn]);
                }
                $report['inserted'][]=['catalog'=>$kind,'key'=>$key];
                continue;
            }
            $changed=(string)$existing['title']!==$title || (string)$existing['title_en']!==$titleEn;
            if ((int)$existing['o']!==$order) {
                $report['failed'][]=['catalog'=>$kind,'key'=>$key,'reason'=>'order_differs'];
                continue;
            }
            if (!$changed) { $report['unchanged'][]=['catalog'=>$kind,'key'=>$key]; continue; }
            if ($apply) q('UPDATE '.$shape['table'].' SET title=?,title_en=?,updated_at=CURRENT_TIMESTAMP WHERE '.$keyColumn.'=?',[$title,$titleEn,$key]);
            // The order is part of the catalog, but it is deliberately not
            // rewritten by a seed: changing an approved order is a product
            // change, and an earned tier already stores the order it was
            // granted under. A difference is reported, not applied.
            $report['updated'][]=['catalog'=>$kind,'key'=>$key];
        } catch (Throwable $error) {
            $report['failed'][]=['catalog'=>$kind,'key'=>$key,'reason'=>'database'];
            log_exception($error,'catalog','seed_'.$kind,['key'=>$key],'error');
        }
    }
}

/* A one-line-per-entry summary for the CLI. It names every row it touched so
   an operator can diff the catalog against what the product approved. */
function gamification_catalog_report_lines(array $report): array {
    $lines=[];
    foreach (['inserted','updated','unchanged','failed'] as $outcome) {
        foreach ($report[$outcome] as $row) {
            $lines[]=$outcome.' '.$row['catalog'].' '.$row['key'].(isset($row['reason']) ? ' ('.$row['reason'].')' : '');
        }
    }
    return $lines;
}
