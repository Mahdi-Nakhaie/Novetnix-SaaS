<?php
declare(strict_types=1);

/* PROPOSED MEDAL EVALUATION — REQUIRES PRODUCT APPROVAL.

   This file is a *proposal*, not an active rule. Nothing here writes to the
   database, no event handler reads it and `medal_auto_enabled` stays 0. It
   exists so the product owner can review the criteria, weights and thresholds
   and see their simulated outcome on real data before approving any of them.

   Scoring model (proposal v1):
     score = round( Σ (weight_i × min(1, value_i / target_i)) )
     on a 0..100 scale, where each criterion reads an existing stored metric
     from `learner_achievement_metrics()` — no new counter is invented.
   XP is deliberately not a criterion: the medal is not the XP level.

   thresholds: the highest rank whose min_score <= score is suggested; a score
   below copper suggests no rank. The seven rank keys match the approved medal
   catalog (`database/seeds/gamification/catalog.php`). */

return [
    'proposal_id' => 'medal-evaluation-v1',
    'version' => 1,
    'status' => 'proposed',
    'approved' => false,
    'active' => false,
    'summary' => 'ارزیابی خودکار مدال مهارت بر پایهٔ شواهد واقعی (پروژه‌های تأییدشده، دروس تأییدشده، عملکرد ارزیابی، خروجی فنی و استمرار).',

    // evidence → metric name in learner_achievement_metrics() → weight → target
    'criteria' => [
        [
            'key' => 'verified_projects',
            'title' => 'پروژه‌های تأییدشده',
            'metric' => 'challenges',
            'source' => 'project_completions — تنها پروژه‌هایی که ارزیابی را گذرانده‌اند',
            'weight' => 25,
            'target' => 8,
            'unit' => 'پروژه',
        ],
        [
            'key' => 'verified_lessons',
            'title' => 'دروس تأییدشده',
            'metric' => 'lessons',
            'source' => 'lesson_progress — درس‌های تکمیل‌شده با آزمون تأییدشده',
            'weight' => 15,
            'target' => 24,
            'unit' => 'درس',
        ],
        [
            'key' => 'assessment_results',
            'title' => 'نتیجهٔ ارزیابی‌ها',
            'metric' => 'first_try',
            'source' => 'آزمون‌های موفق در تلاش اول',
            'weight' => 15,
            'target' => 10,
            'unit' => 'موفقیت',
        ],
        [
            'key' => 'technical_output',
            'title' => 'خروجی فنی',
            'metric' => 'successful_runs',
            'source' => 'workspace_runs — اجراهای موفق ثبت‌شده در سرور',
            'weight' => 15,
            'target' => 60,
            'unit' => 'اجرا',
        ],
        [
            'key' => 'project_breadth',
            'title' => 'گسترهٔ پروژه‌ها',
            'metric' => 'projects_ran',
            'source' => 'پروژه‌های متمایز با دست‌کم یک اجرای موفق',
            'weight' => 15,
            'target' => 8,
            'unit' => 'پروژه',
        ],
        [
            'key' => 'progression',
            'title' => 'استمرار و پیشرفت',
            'metric' => 'active_days',
            'source' => 'روزهای فعال ثبت‌شده در بازهٔ فعالیت یادگیری',
            'weight' => 15,
            'target' => 30,
            'unit' => 'روز',
        ],
    ],

    // Proposed rank thresholds on the 0..100 score.
    'thresholds' => [
        ['rank' => 'copper',   'min_score' => 8],
        ['rank' => 'bronze',   'min_score' => 18],
        ['rank' => 'silver',   'min_score' => 30],
        ['rank' => 'gold',     'min_score' => 44],
        ['rank' => 'platinum', 'min_score' => 58],
        ['rank' => 'diamond',  'min_score' => 72],
        ['rank' => 'titanium', 'min_score' => 86],
    ],

    'notes' => [
        'هیچ‌کدام از این قواعد فعال نیست؛ فعال‌سازی خودکار نیازمند تأیید محصول است.',
        'مدال از سطح XP جداست و XP معیار امتیاز نیست.',
        'تغییر رتبه در این پیشنهاد باید از مسیر ثبت‌شده و قابل‌حسابرسی (با نسخهٔ قواعد) انجام شود.',
        'نسخهٔ قواعد پیشنهادی: 1؛ پس از تأیید، هر تغییر وزن یا آستانه نسخهٔ تازه می‌گیرد.',
    ],
];
