<?php
declare(strict_types=1);

/* The approved catalog identities.
 *
 * Kept out of the migrations on purpose: a migration is schema, a catalog is
 * product data, and an operator applying a schema should be able to see exactly
 * which identities were seeded. This file is read only by
 * gamification_catalog_seed() (src/gamification_catalog.php) and by the CLI
 * tools/gamification_catalog.php.
 *
 * What is approved here is the *identity*: a stable slug, a Persian name and an
 * English name. Nothing else. Descriptions are empty because no official copy
 * has been approved, and no badge has an earning condition, a tier assignment
 * or a reward.
 */

return [
    // Seven approved badge identities (task 04-A.1 §3.1).
    'badges' => [
        ['badge_key'=>'python-alchemist','title'=>'افسونگر پایتون','title_en'=>'Python Alchemist'],
        ['badge_key'=>'neural-architect','title'=>'معمار هوشمند','title_en'=>'Neural Architect'],
        ['badge_key'=>'data-explorer','title'=>'کاوشگر داده','title_en'=>'Data Explorer'],
        ['badge_key'=>'bug-hunter','title'=>'شکارچی باگ','title_en'=>'Bug Hunter'],
        ['badge_key'=>'analytical-mind','title'=>'ذهن تحلیل‌گر','title_en'=>'Analytical Mind'],
        ['badge_key'=>'future-builder','title'=>'سازنده آینده','title_en'=>'Future Builder'],
        ['badge_key'=>'challenge-conqueror','title'=>'فاتح چالش','title_en'=>'Challenge Conqueror'],
    ],

    // Six approved tier identities, in their approved order (§3.2).
    'tiers' => [
        ['tier_key'=>'initiate','tier_order'=>1,'title'=>'نوآموز','title_en'=>'Initiate'],
        ['tier_key'=>'apprentice','tier_order'=>2,'title'=>'جوینده','title_en'=>'Apprentice'],
        ['tier_key'=>'adept','tier_order'=>3,'title'=>'پیشرو','title_en'=>'Adept'],
        ['tier_key'=>'expert','tier_order'=>4,'title'=>'چیره‌دست','title_en'=>'Expert'],
        ['tier_key'=>'master','tier_order'=>5,'title'=>'استاد','title_en'=>'Master'],
        ['tier_key'=>'grandmaster','tier_order'=>6,'title'=>'اسطوره','title_en'=>'Grandmaster'],
    ],

    // Seven approved medal ranks, in their approved order (§3.3).
    'ranks' => [
        ['rank_key'=>'copper','rank_order'=>1,'title'=>'کارآموز','title_en'=>'Copper'],
        ['rank_key'=>'bronze','rank_order'=>2,'title'=>'در حال رشد','title_en'=>'Bronze'],
        ['rank_key'=>'silver','rank_order'=>3,'title'=>'توانمند','title_en'=>'Silver'],
        ['rank_key'=>'gold','rank_order'=>4,'title'=>'حرفه‌ای','title_en'=>'Gold'],
        ['rank_key'=>'platinum','rank_order'=>5,'title'=>'پیشرفته','title_en'=>'Platinum'],
        ['rank_key'=>'diamond','rank_order'=>6,'title'=>'نخبه','title_en'=>'Diamond'],
        ['rank_key'=>'titanium','rank_order'=>7,'title'=>'استثنایی','title_en'=>'Titanium'],
    ],
];
