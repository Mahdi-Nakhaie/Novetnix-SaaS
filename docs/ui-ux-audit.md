# DS-01 — UI/UX و معماری Frontend | Noventix

تاریخ: 2026-11-12 · نوع: Audit فقط (هیچ فایل محصول تغییر نکرد؛ هیچ Commit انجام نشد)
مبنای بررسی: کد واقعی `src/`، `public/`، `site/` و `public/assets/*`؛ بدون اجرای مرورگر یا سرور (طبق محدودیت محیط) — پس ترکیب نهایی ریندر فقط از روی کد و CSS ارزیابی شده است.

---

## 1. خلاصه وضعیت فعلی

Noventix یک اپ PHP سرور-ریندری بدون فریم‌ورک است (روتر دستی در `src/router.php`، قالب‌ها با `echo` در `src/views.php` و چند `*_views.php`). یک CSS اصلی (`style.css`، ۱۴۱۲ خط) به‌همراه چند CSS صفحه‌ای و یک build استاتیک موازی در `site/` وجود دارد.

نقاط قوت واقعی:

- طراحی visual identity باورپذیر: بنفش `#6A0DAD` به‌عنوان `--brand`، طلایی `#B8860B` برای پلن طلایی، پس‌زمینه تیره `#21112F` در بندها/سایدبار. حس premium-در-حد-مناسب دارد.
- توکن‌های پایه خوب تعریف شده‌اند (`:root` با brand/ink/muted/line/bg/card/dark، `--space-1..8`، `--r-sm..xl`، سه سطح سایه).
- RTL درست است (استفاده از logical properties مانند `margin-inline-start` و `inset-inline`)، فونت فارسی Estedad با ۸ وزن به‌صورت سلف‌هاست.
- `prefers-reduced-motion` در style.css ۱۴ بار، در داریچه/پنل/فری‌کورس هم وجود دارد؛ `:focus-visible` تعریف شده.
- دسترسی‌پذیری پایه‌ای جلوه دارد: skip-link در دریچه، `aria-current`، `role="progressbar"`، `aria-live`، label روی فرم‌ها.

نقاط ضعف اصلی:

- **Dark Mode اصلاً وجود ندارد** (نه `prefers-color-scheme`، نه `data-theme`، نه toggle) در حالی که در جهت ریدیزاین الزام است.
- دو نسخه موازی از استایل‌ها (`site/assets/style.css` ۹۹۴ خط و `public/assets/style.css` ۱۴۱۲ خط) که هر دو در حال رشدند و drift دارند.
- سیستم طراحی «توکن دارد ولی قانون ندارد»: کنار توکن‌ها ۱۵۹ بار `#fff`، ده‌ها رنگ literal بنفش متفاوت (`#703b91`، `#713a91`، `#64159b`، `#856009`، `#946139`…) و مقیاس تایپوگرافی و فاصله پراکنده.
- ۷۷ بلوک `@media` با حداقل **۱۲ بریک‌پوینت متفاوت** (560/580/600/620/640/700/720/760/800/820/860/900/960/1000/1050/1080/1100/1180/1200/1380…).
- استایل‌های قدیمی پاک‌نشده (`upcoming-plan`، `plan-comparison`، `pricing-plan` و variantها، `plan-tile`، `price-card`، `code-glow`/`glow-orbit` که با جهت جدید ناسازگارند) داخل همان فایل فعال‌اند.

نتیجه: پایه بصری خوب ولی بدون governance؛ ریدیزاین باید ابتدا «تثبیت Design System» کند، نه بازرنگ‌آمیزی همه صفحات.

---

## 2. فهرست کامل صفحات شناسایی‌شده (فقط موجود در کد)

منبع: `src/router.php` و شاخه‌های `panel()`/`admin_panel()` و روت‌های `seo_route`.

### عمومی (بدون نیاز به ورود)
| مسیر | رندر | نوع |
|---|---|---|
| `/` | `home()` — views.php:199 | خانه |
| `/articles` و `/articles/{slug}` | `page_articles` / `page_article` — articles.php | فهرست و جزئیات مقاله |
| `/course/{slug}` | `page_course()` — router.php:169 | صفحه دوره (هر slug غیر free) |
| `/course/ai-foundations` | `page_free_course()` — views.php:219 | صفحه فروش دوره پرچم‌دار (course-sales) |
| `/courses` | 301 → `/articles` | ریدایرکت |
| `/projects`، `/project/{i}` | `page_projects` / `lp_page` | کاتالوگ و جزئیات پروژه |
| `/pricing` | `page_pricing()` — router.php:198 | قیمت‌گذاری + جدول مقایسه + شرایط |
| `/about` | `page_about()` | درباره ما |
| `/contact` | `page_contact()` | تماس + فرم |
| `/community` | `page_community()` | انجمن (feed عمومی) |
| `/learners`، `/member/{id}` | `page_learners` / `page_skill_profile` | دایرکتوری و پروفایل مهارتی |
| `/glossary`، `/glossary/{slug}` | glossary.php | لغت‌نامه و جزئیات اصطلاح |
| `/help`، `/terms`، `/privacy` | views.php | راهنما، قوانین، حریم خصوصی |
| `/cart` | `cart_page()` — payments.php:334 | سبد خرید |
| خطای 404 | `page_not_found()` | صفحه اختصاصی |

### احراز هویت
| مسیر | رندر |
|---|---|
| `/login` | `page_login(false)` — views.php:330 |
| `/register` | `page_login(true)` |
| `/verify` | `page_verify()` — views.php:370 |
| `/admin-login` | `page_admin_login()` — views.php:349 (شامل حالت «تعیین رمز مدیریت») |
| `/payment/sandbox/{authority}` | `payment_sandbox_page` |
| `/payment/zarinpal/callback` | بدون UI (redirect) |

### کاربری / آموزشی (پنل دانش‌آموز)
`dashboard` (نمای کلی)، `dashboard/profile`، `dashboard/learning`، `dashboard/projects`، `dashboard/community`، `dashboard/support`، `dashboard/activity`، `dashboard/challenges`، `dashboard/settings`، `dashboard/gamification`، `dashboard/subscription`، `dashboard/payments`، `dashboard/payment-history`، `messages`، `messages/{id}`، `dashboard/nova` (فقط صفحه «به‌زودی»)، `dashboard/darycheh` و `dashboard/darycheh/{id}` (سناریوی دریچه)، `dashboard/workspace` و `/dashboard/workspace/{id}` (میزکار پایتون)، `dashboard/course/{slug}` (فضای یادگیری + آزمون).

### مدیریتی
`dashboard` (admin overview)، `dashboard/users`، `users-new`، `courses`، `catalog`، `subscriptions`، `messages`، `analytics` (cohort table)، `payments`، `announcements`، `content`، `glossary` + `glossary/new` + `glossary/edit`، `dashboard/settings`، `dashboard/workspace-templates`، `dashboard/darycheh-manage`.

### خارج از محدوده گزارش
- `site/**`: build استاتیک نمایشی/دمو با `demo.js`؛ صفحه‌هایش (دوره‌های python-foundations، data-analysis، ml-basics، deep-learning، nlp-practice، api-deployment و panel/student، panel/admin) **محصول واقعی نیستند** ولی CSS آن‌ها (۹۹۴ خط) یک fork سوم محسوب می‌شود.
- `/courses` صرفاً ریدایرکت است و صفحه ندارد.

---

## 3. مشکلات UI/UX هر صفحه

### 3.1 خانه `/`
- ساختار: hero دو ستونی + کد نمونه، metrics، features، فهرست مقاله، فهرست پروژه، dark-band، مسیر شروع، پلن‌ها، CTA. طولانی ولی منظم.
- مشکل **P1**: چهار «کارت‌آمار» با نشانه‌های `۰۱/۰۲/۰۳/∞` (views.php:207) شماره‌گذاری اند ولی معنای metric ندارند؛ از حس «آمار واقعی» سوء‌استفاده می‌کنند و با عدد آزاد `۳۴۵+` و `۱۲` در صفحه About ناسازگارند.
- مشکل **P2**: hero روی موبایل `< 900px` با `order:-1` کد نمایشی را بالای پیام هویتی می‌آورد (style.css:886) — نمایش فنی‌ترین عنصر صفحه قبل از ارزش پیشنهادی برای مخاطب مبتدی.
- مشکل **P2**: کارت‌های پلن خانه (`upcoming_plan_cards()`، views.php:137) از سیستم متفاوت پلن (`upcoming-plan` + `--metal`) و صفحه pricing از `pricing-plan` استفاده می‌کند؛ دو ظاهر متفاوت برای همان محصول.
- مشکل **P2**: صفحه home پلن‌های «به‌زودی» را در توضیح توصیف می‌کند اما کارت‌ها دکمهٔ خرید یا «دیدن جزئیات» دارند — متن و CTA هم‌تراز نیستند (بازتابی از تغییرات اخیر).

### 3.2 قیمت‌گذاری `/pricing`
- ساختار: hero → کارت‌های پلن → جدول مقایسه → «پیش از خرید بدان» → CTA.
- مشکل **P1**: وضعیت پلن‌ها بین سه نمایش متفاوت است: pricing (`pricing-plan`)، خانه (`upcoming-plan`)، پنل subscription (`sub-plan` + جدول `sub-compare`). جدول‌ها هم از داده متفاوت ساخته می‌شوند (pricing از `COMPARISON_GROUPS`، پنل از آرایه inline در payments.php:196 که `array_fill(0,4,…)` با ۴ ستون ثابت دارد حتی وقتی تعداد پلن کمتر است).
- مشکل **P2**: دو راهنمای نزدیک به هم («شرایط پرداخت» در pricing و «شرایط پرداخت» در checkout پنل) با متن کمی متفاوت.
- مشکل **P2**: جدول مقایسه در موبایل `min-width:680px` دارد + `overflow-x:auto` با hint کافی، ولی `th:first-child` روی موبایل با `min-width:180px` ستون فشرده فضای محتوا را می‌گیرد.

### 3.3 دوره پرچم‌دار `/course/ai-foundations`
- ساختار: `course-sales` hero دو ستونه + کارت خرید sticky + grid بخش‌ها + FAQ.
- مشکل **P1**: صفحه از کلاس‌های `fc-breadcrumb`، `fc-eyebrow`، `fc-facts`، `fc-text-link` استفاده می‌کند (views.php:240) ولی این کلاس‌ها فقط در `free-course.css` تعریف شده‌اند، و `free-course.css` در `head_page` برای همین مسیر درست inject می‌شود (views.php:15-16). بررسی مجدد: کلاس‌های مذکور روی `main.course-sales` معتبرند، پس ریسک واقعی محقق نشد؛ ولی این **وابستگی پنهان** (صفحه فروش به CSS صفحه دیگری چسبیده) خودش بدهی نگه‌داری است.
- مشکل **P2**: `fc-lead` تنها کلاس override شده داخل `style.css` است (line 1373) در حالی که بقیه در فایل دیگر — fragment شدن همان component.

### 3.4 دوره‌های دیگر `/course/{slug}`
- مشکل **P1**: قالب کلی `course-overview` است ولی این مسیر برای همه slugهای منتشرشده غیر از free-course است. با رشد کاتالوگ، قالب generality کم دارد (متن‌ها هاردکد: «شروعی روشن برای ساختن با AI»، views.php:183).

### 3.5 پروژه‌ها `/projects` و جزئیات
- ساختار: hero + `project_cards` + صفحه جزئیات `lp-page-lp-detail` با CSS مستقل.
- مشکل **P2**: `learning-projects.css` فقط از داخل `lp_page()` بصورت inline link inject می‌شود (learning_project_views.php:25) — نه از `head_page`؛ بارگذاری CSS وسط `<body>` است و از قواعد cascade/dedupe خارج می‌شود. همین الگو در `ws_assets()` هم هست.
- مشکل **P2**: `projects-hero>p` از `white-space:nowrap`/`overflow` استفاده می‌کند تا در موبایل override شود (style.css:267)؛ حل‌المسئله غیرضروری است.

### 3.6 انجمن `/community` و `dashboard/community`
- مشکل **P1**: دو پیاده‌سازی از همان فید: `page_community()` عمومی و `panel('community')` لاگین‌شده. ظاهر/رفتار (پاسخ، لایک، حذف) باید یکسان باشد اما در دو فایل تکرار شده‌اند؛ اصلاح یک باگ در یکی دیگری را همیشه هم‌گام نمی‌کند.
- مشکل **P2**: `community-guidelines` فقط در نسخه عمومی دیده می‌شود؛ کاربر لاگین‌شده راهنما را در فید پنل ندارد.

### 3.7 پروفایل مهارتی `/member/{id}`، `/learners`
- مشکل **P2**: `skill-meter` مقدار درصد را در inline style می‌گذارد (profile_views.php:10)؛ استاندارد `role="progressbar"` هست ولی `aria-valuetext` ندارد.
- مشکل **P2**: `profile-avatar` با اولین حرف نام ساخته می‌شود، برای نام لاتین/فارسی خوب است ولی برای نام خالی fallback «ک/ن» اعمال می‌شود که در ۳ جا متفاوت نوشته شده.

### 3.8 ورود و ثبت‌نام `/login`، `/register`، `/verify`
- ساختار: کارت ۵۶۰px، tek فرم، سوییچ بین دو حالت، mascot Nova.
- مشکل **P1**: در `register` فرم «نام» و «نام خانوادگی» جدا دارد ولی ذخیره به `users.name` تک‌ستونی نگاشت می‌شود (در `auth/request` بررسی شود) — کاربر هیچ‌گاه «نام خانوادگی» را مستقل نمی‌بیند در آینده.
- مشکل **P1**: `login` به‌صورت پیش‌فرض کپچای متنی ۵ کاراکتری دارد اما `register` نه؛ عدم تقارن امنیتی/UX. علاوه بر آن فیلد کپچا و باکس کپچا برای کاربر شناخته نیست توضیح ندارد.
- مشکل **P2**: `register` فیلد رمز را بدون `aria-describedby` به `fine-print` وصل می‌کند (شاهد: views.php:342) در حالی که `admin-login` آن را دارد (views.php:361) — inconsistency.
- مشکل **P2**: `password-toggle` سه بار SVG کامل تکرار شده (register + confirmation) — کاندید component function.

### 3.9 پنل کاربری `dashboard*`
- ساختار: sidebar ثابت ۲۴۸px + `.panel-body` + top strip با ☰.
- مشکل **P2 (شواهد)**: منوی `panel_nav()` برچسب‌های ترکیبی فارسی/انگلیسی دارد: «Community»، «Nova AI»، «Gamification»، «Overview»، «Courses & Lessons»، «Analytics»، «Current Plan»، «Usage»، «AI Credits». در `admin_nav()` نسخه فارسی وجود دارد (`انجمن`، `پیشرفت و امتیازها`). هویت زبانی پنل ناسازگار است.
- مشکل **P2**: `dashboard/settings` در منوی دانش‌آموز هست (views.php:57) ولی در `panel()` شاخه‌ای برای دانش‌آموز تنظیم برای `dashboard/settings` دیده نمی‌شود (فقط `$sub==='settings'` با `require_admin` در handle_post). هرچند در `panel()` باید شاخه‌ی settings بررسی دقیق شود — در audit کد خط 533 `elseif ($sub==='settings')` بدون role guard است؛ ولی منوی دانش‌آموز لینکش را نشان می‌دهد.
- مشکل **P1**: `dashboard/challenges` در `$allowed` روتر هست و `panel()` شاخه‌ی `$sub==='challenges'` برای نقش‌ها باز می‌شود و به `ws_challenges()` می‌رسد که CSS را وسط `<body>` با `ws_assets()` تزریق می‌کند — یعنی صفحه‌ی «چالش» از مسیر «پنل» وابسته به بارگذاری یک stylesheet از بیرون `head_page` است.
- مشکل **P2**: top strip پنل فقط avatar اولیه دارد بدون منوی حساب؛ تنها راه خروج در پایین سایدبار است، روی موبایل که سایدبار مخفی است.

### 3.10 میزکار پایتون `dashboard/workspace`
- ساختار: `ws-*` کامپوننت مستقل با `workspace.css` (۳۰KB) + `workspace.js` (۳۶KB) + `python-runner.js` و `python-worker.js`.
- مشکل **P1**: بزرگ‌ترین فایل رفتاری پروژه است و وابستگی سخت به Web Worker دارد؛ estimator editor/tree/terminal همه در یک JS.
- مشکل **P2**: `ws_index()` چند `<h2>` بدون wrapper وبا فاصله‌ی ad-hoc دارد (شاهد: «پروژه‌های ذخیره‌شده»، «تمرین‌های منتشرشده»، «اتصال پروژه‌های قبلی» در workspace_views.php) — سلسله‌مراتب بصری بین `panel-card`ها مبهم است.

### 3.11 دریچه `dashboard/darycheh` و مدیریت
- ساختار: `darycheh.css` ۱۳۵ خط و اسکوپ بسیار خوب (`dr-page`) با `forced-colors`، `prefers-reduced-motion`، breakpointهای min-width 600/1200/1380 و max-width 380. بهترین کیفیت CSS در پروژه.
- مشکل **P2**: تنها بخشی است که از `:has()` استفاده می‌کند؛ در پشتیبانی‌پذیری مرورگر قدیمی‌تر ممکن است برچسب انتخاب علامت‌گذاری نشود؛ fallback ندارد.

### 3.12 پنل مدیریت `dashboard/*` (admin)
- ساختار: سایدبار گروه‌بندی‌شده + admin.css.
- مشکل **P1**: `admin_nav()` کاملاً فارسی است، ولی `admin_overview()` و برخی جدول‌ها labelهای انگلیسی (`Conversion`، `Lead`، `High Intent`) از `LEAD_STAGES` (app.php:283) را به‌صورت badge روی صفحه نمایش می‌دهند — ناسازگاری زبانی در همان پنل.
- مشکل **P2**: جدول‌های admin داخل `.table-wrap` هستند و `<table>` بدون کلاس از `panel-card thead th` استایل می‌گیرد (درست). ولی `dir="ltr"` فقط روی برخی سلول‌ها (تلفن و تاریخ در جدول `subscriptions`، views.php:546) گذاشته شده و بقیه اعداد لاتین در رشته‌ی RTL ممکن است بی‌جهت دیده شوند.

### 3.13 خطاها و empty states
- مشکل **P2**: پیام 404 اختصاصی و خوب است. اما empty-state مشابه با متن‌های متفاوت چند بار تکرار شده (`<div class="empty-state">`) و فلش «←» به‌صورت literal داخل لینک‌ها نوشته شده، نه با قاعده‌ی RTL-aware (`inline-start`/`inline-end`).

---

## 4. وضعیت معماری Frontend

### 4.1 نقشه فایل‌ها
- PHP UI: `views.php` ۶۹۲ خط (home, panel, admin, free course, course workspace, auth pages)، `router.php` ۳۷۳، `app.php` ۶۷۵ — بیشتر از نصف منطق UX و HTML در ۲ فایل متمرکز است.
- CSS: `style.css` ۱۴۱۲ خط (عملاً یک monolith)، `workspace.css` 107، `darycheh.css` 133، `admin.css` 121، `editorial.css` 263، `header.css` 196، `free-course.css` 1 (minified single line)، `articles.css` 2, `learning-projects.css` 90.
- JS: `workspace.js` 46KB، `app.js` ۱۰KB، `demo.js` در site 56KB، `python-runner.js`, `python-worker.js`, `playback-events.js`.
- Site build: `site/assets/style.css` (995) و `site/assets/app.js` (219) و `site/assets/demo.js` (1151) — fork مستقل.

### 4.2 یافته‌های معماری (با شاهد)
1. **Duplication واقعی**: `site/assets/style.css` و `public/assets/style.css` هر دو وجود دارند و هم‌پوشانی زیادی دارند؛ جدا از هم رشد کرده‌اند و drift دارند (شاهد: `git diff --no-index --stat` → فایل‌ها متفاوت‌اند).
2. **CSS orphan/inline injection**: `editorial.css` (263 خط) هیچ‌جا با `link` از `head_page` بارگذاری نمی‌شود (`grep editorial.css src/` = صفر). یعنی یا مرده است یا با مکانیزمی خارج از این ریپو بارگذاری می‌شود — **قابل بررسی نبود** که آیا در build استاتیک مصرف می‌شود؛ باید در DS-02 تصمیم‌گیری شود.
3. **CSS orphan در style.css**: بخش‌های `upcoming-plans`/`upcoming-plan` (lines 4-27)، `plan-comparison*` (16-25) هنوز تعریف می‌شوند؛ `plan-comparison-lock`, `plan-coming-soon`, `plan-chain` برای مفهومی هستند که از pricing از صفحه حذف شده‌اند ولی CSS مانده است.
4. **Duplicate component names**: پلن‌ها: `upcoming-plan`, `pricing-plan`, `sub-plan`, `plan-tile`, `price-card`. کارت ویژگی: `feature` و `ws-challenge-card`. قالب‌بندی تقویم: `activity-strip` و `cohort-table`.
5. **No JS framework/no build step**: تمام JS دستی؛ `app.js` شامل ۶ قابلیت مستقل (nav, form validation, loading, glossary search, password toggle, data-toggle) در یک IIFE. قابل تقسیم ولی فعلاً monolith کوچک.
6. **Templating با escape ناپیوسته**: `h()` تقریباً همه‌جا استفاده می‌شود، ولی ساخت رشته‌ی class در `linkto()` و `form_start()` (views.php) بدون escape انجام می‌شود — بدهی خوانایی و ریسک بلندمدت.
7. **`panel()` و `admin_panel()` giant switch**: ~۲۰۰ خط شرط عمیق + HTML در یک تابع.
8. **سرور-ریندر و GET forms**: `learners` search با GET (درست)، ولی `admin/users` هم GET (درست)؛ اما پارامترهای query برای صفحه‌بندی در همه جاها render نمی‌شود (مثلاً پروژه‌ها و مقاله‌ها).
9. **`three.min.js` + `three-scene.js` (670KB) در assets** ولی هیچ ارجاعی در `src/` پیدا نشد (فقط `tools/test_three_scene.js`) — احتمالاً فایل مرده است؛ اما نمی‌توان رد کرد که build استاتیک از آن استفاده کند (در DS-02 باید تصمیم گرفته شود).

### 4.3 Performance
- فونت: ۸ فایل TTF Estedad (هریک ~۱۴۲KB = مجموع ~۱.۱MB) + Vazirmatn ۶۷KB؛ همه با `@font-face` و `font-display:swap`، ولی **بدون `preload`** و **بدون subset**. وزن‌ها ۱۰۰–۸۰۰ ثبت شده‌اند، ولی وزن ۵۰۰ در `@font-face` وجود ندارد در حالی که CSS جاهایی `font-weight:500` دارد (مثلاً glossary) → مرورگر وزن مصنوعی می‌سازد.
- تصاویر: ۲۸ فایل `*.webp` مجموعاً ~۱۲.۸MB در assets، همه eager (بدون `loading="lazy"` به‌جز برخی). صفحه `index` و `projects` تصاویر webp بزرگ (بیش از ۱MB) را در کارت‌ها نمایش می‌دهند — بهینه‌سازی لازم است.
- CSS: یک فایل ۱۷۰KB استاتیک بدون minify (public)، در حالی که build در `site/` نسخه‌ی minify دارد؛ هر دو بدون build step هستند.
- JS: `workspace.js` در همه صفحه‌های پنل بارگذاری می‌شود؟ بررسی: `ws_assets()` فقط از `ws_index/ws_editor/ws_challenges` فراخوانی می‌شود — پس scope درست است. `app.js` (۱۰KB) در همه صفحه‌ها بارگذاری می‌شود (قابل قبول).
- هیچ `preload`/`preconnect` برای فونت‌ها و نشان اعتماد وجود ندارد.

---

## 5. وضعیت Design System

| جزء | وضعیت | شاهد |
|---|---|---|
| Color Palette | ناقص | توکن‌های اصلی وجود دارد ولی ۱۵۹ بار `#fff`، نوشتار کوچک `#6a0dad` در برخی جاها، و بیش از ۳۰ hex منحصربه‌فرد بنفش/خاکستری (grep counts) |
| Typography Scale | ناقص | ۱۶ اندازه‌ی دستی (`.8125rem` ۸۹ بار، `.82`، `.85`، `.86`، `.88`، `.9`...) بدون scale نام‌گذاری‌شده |
| Spacing Scale | ناقص | توکن `--space-1..8` هست ولی فقط در `editorial.css` استفاده می‌شود؛ `style.css` از literal (`.7rem .9rem`, `1rem 1.1rem`…) استفاده می‌کند |
| Border Radius | نیمه‌استاندارد | توکن `--r-*` وجود دارد ولی radiusهای ad-hoc: 9px, 10px, 11px, 12px, 14px, 16px, 18px, 20px, 22px, 26px, 28px, 30px |
| Shadows | نیمه‌استاندارد | ۳ سطح توکن + `box-shadow`های آدهاک (به‌ویژه `0 12px 26px rgba(17,17,17,.08)` در glossary) |
| Elevation / Depth | ناقص | سایه‌ها دو-جهتی‌اند؛ سایه‌های رنگی-بنفش («premium 3D») پراکنده‌اند، بدون قاعده‌ی «card-on-bg» در برابر «card-on-card» |
| Buttons | استاندارد (بهترین بخش) | `btn + btn-primary/outline/light/gold/danger/small/full` با `:hover`, `focus-visible`, min-height 44+ در فایل‌های صفحه‌ای |
| Cards | ناقص | ۱۰+ کارت با نام مستقل (`panel-card`, `feature`, `post-card`, `course-card`, `project-card`, `price-card`, `learner-card`, `glossary-card`, `dr-card`, `stat-card`) بدون base مشترک |
| Forms | ناقص | `stack-form` برای input استایل دارد ولی فقط داخل `.stack-form`؛ `select` در admin بدون کلاس، استایل بومی مرورگر باقی می‌ماند؛ checkbox/radio کلاً بی‌استایل‌اند جز در quiz |
| Navigation | نیمه‌استاندارد | header و sidebar جدا؛ sidebar admin متفاوت؛ mobile nav دو پیاده‌سازی (menu-toggle + panel-menu) با JS مشترک |
| Modals | **وجود ندارد** | هیچ modal component نیست؛ `<details>` برای delete account و FAQ و `hidden` toggle برای tickets |
| Responsive breakpoints | ناقص | ۱۲+ breakpoint؛ ۷۷ `@media`؛ بعضی `min-width` بعضی `max-width` |
| Dark Mode | **وجود ندارد** | هیچ `prefers-color-scheme` یا theme-toggle |
| Motion & Transitions | ناقص | hover transform در `.btn`/کارت‌ها + `@keyframes` (dashboard-code-floats, glossary-topic-float) و glow-orbit؛ reduced-motion پوشش خوبی دارد ولی نه کامل (articles.css/header.css/learning-projects.css بدون rule) |
| Icons | **وجود ندارد** | آیکون‌ها ترکیبی از emoji (⬇ 🔒 ☰)، SVG inline و کاراکتر (◇ ✦ ⌘) — بدون نظام آیکون |

**جمع‌بندی:** توکن‌ها وجود دارند ولی Design System منسجم با component API وجود ندارد. بهترین بخش: Button؛ بدترین: Icon، Dark Mode، Modal، Typography scale.

---

## 6. مشکلات Responsive

1. **P1 — دکمه‌ی منوی موبایل در صفحات پنل**: `menu-toggle` (هدر عمومی) و `panel-menu` (پنل) هر دو ☰ هستند. در صفحه‌هایی که `is-panel` دارند (مثل `dashboard/course/{slug}`) فقط `panel-menu` رندر می‌شود و این درست است؛ اما برچسب/رفتار این دو یکسان نیست و `aria-expanded` آن‌ها از JS مشترک `app.js` تغذیه می‌شود — باید در DS-05 یکسان شوند.
2. **P1 — Sidebar پنل روی موبایل با transform مشکوک در RTL**: `[dir=rtl] .sidebar{transform:translateX(100%)}` (style.css:892). در RTL سایدبار با `inset-inline-start:0` روی لبه‌ی راست قرار می‌گیرد، لذا `translateX(100%)` آن را به بیرون صفحه می‌برد — اما باید در DS-02 با تست واقعی تأیید شود. **این مورد به‌عنوان ریسک RTL ثبت شده، نه باگ قطعی** (تست مرورگر در این محیط ممنوع است).
3. **P2 — hero موبایل**: order:-1 باعث جابه‌جایی کد نمایشی به اول می‌شود (< 900px).
4. **P2 — header ۱۱ آیتم**: منوی اصلی ۱۱ لینک؛ بین ۱۱۸۱-۱۹۱۹px فاصله‌ها shrink می‌شوند (header.css) ولی زیر ۱۱۸۰ فقط hamburger؛ بین ۹۰۰-۱۱۸۰ فضای خالی middle زیاد.
5. **P2 — گرید `article-grid`**: در ۱۰۵۰px ۲ ستون، ۷۶۰px ۱ ستون؛ در کلاس `feature` در ۶۴۰px ۱ ستون — شکست نرم نیست چون طول متن متغیر است.
6. **P2 — pricing/cart جدول‌های بزرگ**: `min-width:680px` داخل `overflow`؛ hint اسکرول افزوده شده.
7. **P2 — `[hover:none]` rule (style.css:868)**: فقط روی بخشی از کارت‌ها transform را خنثی می‌کند؛ بقیه hover states بی‌معنا در تاچ باقی می‌مانند.
8. **P2 — `body{overflow-x}`**: `body.is-panel{overflow-x:clip}` هست، ولی صفحه‌های عمومی `overflow-x` محافظت ندارند و `dashboard-code-floats` max-width:28vw دارد — در دیدبازهای باریک احتمال سرریز.

---

## 7. باگ‌های شناسایی‌شده

### Critical (P0)
هیچ Critical قطعی مشاهده نشد که اثبات‌اش از کد یا اجراست. فقط یک ریسک critically-class مشروط:

| ID | محل | توضیح | شدت | شاهد |
|---|---|---|---|---|
| C-1 | `public/assets/style.css:891-893` | transform سایدبار پنل در موبایل (RTL) مشکوک است، اما `visibility:hidden` هم‌زمان اعمال می‌شود؛ پس در حالت بسته پنهان است و فقط در حین transition ممکن است artifact بدهد — به همین دلیل **Critical نیست** (P2 ریسک). | P2 (ریسک) | نیازمند تأیید بصری؛ در این محیط ممنوع |

### Major (P1)
| ID | محل | یافته | شاهد |
|---|---|---|---|
| M-1 | `panel_nav()`/`admin_nav()` — views.php:51-69 | برچسب‌های انگلیسی در پنل فارسی؛ ناسازگاری زبان | `Overview`, `Community`, `Gamification`, `Current Plan` |
| M-2 | `payments.php:187-200` | جدول مقایسه پنل `array_fill(0,4,…)` با ۴ ستون سخت‌کد؛ با تغییر `PLANS` تعداد `<th>` و `<td>` از هم جدا می‌شود | `array_fill(0,4,…)` سخت‌کد |
| M-3 | `views.php` ۴۳۹ و ۴۵۲ | دو `elseif ($sub==='learning')` پشت سر هم: دومی غیرقابل‌دسترس است و برخی مسیرهای `dashboard/course` در اولی گم می‌شوند | تکرار شاخه |
| M-4 | `views.php:342` (register) | «نام» و «نام خانوادگی» جدا رندر می‌شوند اما باید در `auth.php` بررسی شد که ذخیره‌ی تک‌ستونی `users.name` هر دو را با فاصله ادغام می‌کند یا نه — **نیاز به تأیید در DS-02** | فرض: ادغام با فاصله |
| M-5 | `views.php:183` | متن course-overview برای همه‌ی دوره‌ها hard-code شده؛ هر دوره‌ی غیر از free-course همان نام را می‌گیرد | متن hard-coded |
| M-6 | `public/assets/editorial.css` | هیچ `link` از PHP برای این فایل وجود ندارد — کامپوننت مرده یا خارج از ریپو بارگذاری می‌شود | `grep editorial.css src` = 0 |
| M-7 | `style.css` ۴-۲۷ و ۱۶-۲۵ | استایل‌های `upcoming-plan` و `plan-comparison` (شامل `plan-coming-soon`) برای صفحه‌هایی که دیگر استفاده نمی‌شوند | کلاس‌های orphan |
| M-8 | `site/assets/style.css` vs `public/assets/style.css` | دو سیستم استایل محصول که drift می‌کنند؛ ناسازگاری ریدیزاین‌ها | دو فایل متفاوت |
| M-9 | ۸ فونت TTF (۱.۱MB) بدون subset — در هر بازدید صفحه | performance جدی بارگذاری | `@font-face` × ۸ |
| M-10 | `workspace.js` (36KB) + `python-worker` (10KB) — monolith UI/code | ادغام editor/tree/console در یک فایل | line counts |
| M-11 | `views.php` + `app.php` + `router.php` (۱۷۴۰ خط) — UI و منطق در چند تابع غول‌آسا | نگه‌داری و تست سخت | line counts |

### Minor (P2)
| ID | محل | یافته |
|---|---|---|
| m-1 | `style.css:114` و ۹۹۲ | `.brand-name` دو بار با `letter-spacing:-.03em` و `.02em` تعریف شده — دومی برنده می‌شود، اما ناسازگاری واقعی است |
| m-2 | `glossary` UI | ترکیب `.glossary-topic-window` با `#171724` و کارت‌های درونش با `#292536` — رنگ‌های outlier نسبت به جهت premium-dark |
| m-3 | Global | `#708090` muted روی `#F5F5F5` = 3.72:1 → زیر حد AA برای متن عادی (نیاز به 4.5) | شاهد: محاسبه WCAG |
| m-4 | Global | `#B8860B` gold روی سفید = 3.25:1، روی `#FBF5E7` = 2.99:1 | کنتراست کم برای عناوین کوچک/لینک طلایی |
| m-5 | Course sales | `#9d8bab` (fc-action-arrow) = 3.13:1 | زیر AA |
| m-6 | Fonts | `font-weight:500` استفاده می‌شود ولی `@font-face` برای 500 تعریف نشده → وزن مصنوعی مرورگر | grep `font-weight:500` vs @font-face |
| m-7 | Auth forms | `dir=ltr` روی `placeholder="you@example.com"` درست است، ولی گذاشتن `dir=ltr` روی فیلد تلفن با label فارسی بدون `lang`، اعلام‌گر صفحه‌خوان را گیج می‌کند |
| m-8 | Global | `title` و description هر صفحه مخلوط فارسی/لاتین است؛ در `head_page` فقط `title` بین صفحات تغییر می‌کند |
| m-9 | Auth | aria روی `password-toggle` کامل است، ولی focus ring از `:focus-visible` عمومی می‌آید و دکمه‌ی آیکونی ۳۶px استاندارد ۴۴px هدف لمسی را ندارد |
| m-10 | Header | لوگوی `<img>` در هدر بدون `width/height` صریح رندر می‌شود — CLS بالقوه |
| m-11 | Images | `loading="lazy"` روی تصویر نماد اعتماد به‌درستی هست؛ روی تصاویر پروژه‌ها تقریباً هیچ‌کدام نیست |
| m-12 | Plans | کارت‌های پلن خانه و pricing متن‌های `summary` و `features` را تکرار می‌کنند ولی layout‌شان متفاوت است |
| m-13 | Empty states | empty-state چالش‌ها و تمرین‌ها متن ناسازگار با بقیه دارد («تمرین منتشرشده و قابل‌دسترسی موجود نیست» عجیب است) |
| m-14 | Panel nav | لینک‌های منو در زیرمسیرها `aria-current` نمی‌گیرند (فقط match دقیق `href`) |
| m-15 | Plans | قالب `price small` در `price-card` «/ ماه» است ولی در `pricing-plan` «/ ۳۰ روز» — واحد ناسازگار |
| m-16 | Admin tables | `<th>`ها بدون `scope` هستند |
| m-17 | Notices | `notice` از kind کلاس `success/error` استفاده می‌کند، ولی قاعده‌ی `notice.success` پیدا نشد (`notice.error` هست) — احتمالاً بدون استایل |
| m-18 | Messages | query string redirect پیام‌ها (`?notice=…`) در همه‌ی مسیرها یکسان نیست |
| m-19 | Quiz forms | radio/checkbox در quiz با استایل بومی مرورگر رندر می‌شوند و هم‌شکل‌اند |
| m-20 | `dashboard/learning` | لینک empty-state به `/courses` می‌رود که 301 به `/articles` → دو hop ریدایرکت |

**بخش‌های غیرقابل بررسی در این محیط:** ریندر بصری، RTL visual of sidebar mobile transform، Intersection/scroll behavior، همه‌ی ruleهای cascade که نیاز به DOM دارند. این موارد در DS-02 باید با ابزارهای مجاز سرور یا تست دستی تأیید شوند.

---

## 8. پیشنهادهای بهبود

1. **Design Tokens نهایی** (بدون تغییر ظاهر در مرحله اول): یک `tokens.css` با palette کامل (brand/gold/neutral با scale 50-950)، type scale (۷ سطح: display/h1/h2/h3/body/body-sm/caption)، spacing scale، radius، shadow، motion duration/easing. `style.css` فعلی به مصرف همان توکن‌ها سوق داده شود.
2. **Dark + Light واقعی**: تعریف `[data-theme="dark"]` + `@media (prefers-color-scheme: dark)` با سامانه‌ی `--surface-*` و `--text-*` و یک toggle کوچک پایدار در header/پنل با ذخیره‌ی انتخاب. پیش‌نیاز تمام DS-0x بعدی.
3. **یک primitive برای Card**: `.card` + variants (`--flat`, `--raised`, `--brand`)؛ همه‌ی `.panel-card`/`.feature`/`.post-card`... به آن ارث برسند.
4. **پلن‌ها یکدست**: یک component `plan-card` (با `size: compact/full`) برای خانه، pricing و پنل؛ یک منبع داده `COMPARISON` فقط.
5. **کاهش breakpoints** به ۴ مرجع (مثلاً 425 / 768 / 1024 / 1280) و موبایل-فرست در جدید؛ legacy به‌تدریج منتقل.
6. **CSS build سبک**: حذف orphanها، جمع `site/assets` یا مرز رسمی با build استاتیک، minify در deploy.
7. **Fonts**: تبدیل Estedad به woff2، subsetting فارسی، فقط وزن‌های 400/600/700/800 با `preload`؛ حذف بقیه.
8. **Images**: `loading="lazy"` + `decoding="async"` در کارت‌های فهرست، `srcset` برای webp، تصویر بزرگ پروژه در page detail.
9. **Icon system**: یک SVG sprite کوچک (search/cart/user/arrow/check/lock/play) و حذف emoji در UI رسمی.
10. **Modal component**: برای تأییدهای حساس (حذف حساب، حذف پست) به‌جای `<details>`، با focus trap و Escape.
11. **Motion**: یک scale (`--dur-1: 120ms` ... `--ease-out`)، و قاعده‌ی «حرکت در حد یک transform + یک opacity»؛ متوقف‌کردن گلوی پس‌زمینه (`code-glow`، `glow-orbit`، `dashboard-code-floats`) به‌طور پیش‌فرض یا فقط روی دسکتاپ.
12. **زبان واحد پنل و پنل admin** (فارسی)؛ `LEAD_STAGES` labels برای کاربر ترجمه شوند.
13. **Split راه‌بری UI**: استخراج `partials/` از `views.php` (header, footer, panel-nav, plan-card, empty-state, notice) بدون تغییر رفتار. این پیش‌نیاز تغییرات امن‌تر است.

---

## 9. نقشه راه پیشنهادی زیرتسک‌های ریدیزاین

| مرحله | زیرتسک | محتوا | خروجی |
|---|---|---|---|
| DS-02 | Foundations | tokens.css، درخت تصمیم رنگ، type scale، spacing/radius/shadow، motion scale؛ بدون تغییر ظاهر | توکن‌های رسمی + مستند |
| DS-03 | Theme | Dark/Light real + toggle + prefers-color-scheme + prefers-reduced-motion audit | دو theme بدون broken surface |
| DS-04 | Primitives | Button / Input / Card / Badge / Notice / Empty state / Progress / Modal؛ مستند API | کامپوننت‌ها در style.css + حذف variantهای پراکنده |
| DS-05 | Layout Shell | Header (desktop/mobile)، Panel shell، Mobile sidebar، skip link، breadcrumbs | shell مشترک و RTL-verified |
| DS-06 | Public pages pass 1 | خانه، قیمت‌گذاری، دوره فروش (course-sales), پروژه‌ها | انطباق با DS-04 |
| DS-07 | Public pages pass 2 | مقالات، لغت‌نامه، درباره/تماس/راهنما/قوانین، انجمن، learners | انطباق |
| DS-08 | Auth + Cart + Checkout | login/register/verify/admin-login، cart، payment history، subscription | یکدست‌سازی وضعیت پلن‌ها |
| DS-09 | Learner dashboard | پنل home/profile/learning/community/support/activity | نقشه زبان فارسی و primitives |
| DS-10 | Learning surfaces | course workspace، quizzes، workspace editor/tree/console، darycheh | حفظ رفتار + استایل جدید |
| DS-11 | Admin | admin nav/overview، جدول‌ها، فرم‌ها، تحلیل | یکدست، فارسی، table patterns |
| DS-12 | Performance & a11y | fonts sub/webp/lazy، contrast fix، focus audit، landmarks، motion | همه یافته‌های m-*/M-9 برطرف |

ترتیب وابستگی: DS-02 → DS-03/04 (DS-04 هم‌زمان با DS-02 قابل اجراست) → DS-05 → صفحات.

---

## 10. فایل‌ها و بخش‌هایی که در مراحل بعد باید تغییر کنند

| فایل/بخش | چرا در مرحله بعد | مرحله |
|---|---|---|
| `public/assets/style.css` | monolith اصلی؛ توکن‌ها و همه primitives | DS-02..05 |
| `public/assets/header.css` | هم‌پوشانی با `.site-header` در style.css؛ breakpoints 1181-1919 پیچیده | DS-05 |
| `public/assets/admin.css` | admin nav و ساختار جدا؛ ادغام در design system | DS-11 |
| `public/assets/workspace.css` | کامپوننت‌هایی که باید primitives را مصرف کنند | DS-10 |
| `public/assets/darycheh.css` | به‌عنوان مرجع کیفیت؛ سازگاری با theme | DS-10 |
| `public/assets/free-course.css` | به یک فایل با ساختار خوانا + انتقال کلاس‌های `fc-*` به component رسمی | DS-06 |
| `public/assets/articles.css` | تایپوگرافی مقاله و لیست کارت | DS-07 |
| `public/assets/editorial.css` | حذف یا رسمی‌سازی مسیر بارگذاری | DS-02 |
| `public/assets/learning-projects.css` | انتقال link به head_page + کامپوننت پروژه | DS-06/07 |
| `public/assets/app.js` | تقسیم به ماژول (nav, validation, glossary, toggle, loading)؛ theme toggle جدید | DS-03/04 |
| `public/assets/workspace.js` | الحاق UI behavior به component جدید | DS-10 |
| `src/views.php` (تقسیم) | header/footer/panel-nav/empty-state/notice به `partials/` | DS-02 (پیش‌نیاز) |
| `src/views.php` — `home()`, `upcoming_plan_cards()`, `price-card` | یکدست‌سازی پلن‌ها و metric‌ها | DS-06 |
| `src/router.php` — `page_pricing()`, `page_course()`, `page_free_course()` | یک component پلن/دوره | DS-06 |
| `src/payments.php` — `payment_checkout()`, جدول `sub-compare` | حذف داده hard-coded، استفاده `COMPARISON` | DS-08 |
| `src/auth.php`/`views.php` — `page_login` | نام/نام‌خانوادگی، captcha symmetry، aria-describedby | DS-08 |
| `src/profile_views.php` | skill meter + avatar fallback + progress aria | DS-09 |
| `src/message_views.php` | پیام‌ها و thread با primitives | DS-09 |
| `src/glossary.php` + `glossary_admin.php` | glossary UI رنگ‌های outlier | DS-07/11 |
| `src/darycheh_views.php` | فقط theme tokens | DS-10 |
| `src/workspace_views.php` | فهرست/ویرایشگر/چالش‌ها | DS-10 |
| `src/learning_project_views.php` | CSS injection و صفحه جزئیات | DS-06 |
| `src/views.php` — `panel()`/`panel_nav()`/`admin_panel()` | زبان فارسی، split منطق، primitiveها | DS-09/11 |
| `site/assets/*` | تصمیم: حذف یا آینه رسمی build | DS-02 (تصمیم) |
| `public/assets/*.webp` (۱۲.۸MB) | فشرده‌سازی/size-serving | DS-12 |
| فونت‌های TTF | تبدیل woff2/subset | DS-12 |

---

## Backlog پیشنهادی

| Task ID | Page/Component | Problem | Proposed Solution | Priority | Dependencies | Acceptance Criteria |
|---|---|---|---|---|---|---|
| DS-A01 | Global / tokens | رنگ‌ها و فاصله و تایپ پراکنده، بدون scale | ساخت `tokens.css` (color/typography/space/radius/shadow/motion) و اتصال `style.css` به آن | P0 | — | همه `:root` از یک فایل؛ CSS عمومی بر tokenها؛ بدون تغییر بصری قابل تشخیص |
| DS-A02 | Global / theme | Dark Mode وجود ندارد | `data-theme` + `prefers-color-scheme` + toggle با persistence | P0 | DS-A01 | هر صفحه در هر دو theme خوانا (contrast ≥ 4.5 برای متن)؛ toggle بدون FOUC |
| DS-A03 | Global / motion | glow و انیمیشن‌های تزئینی، نبود scale | motion tokens + حذف/کاهش glow، تضمین reduced-motion | P1 | DS-A01 | هیچ `@keyframes` تزئینی بدون media reduce؛ هیچ disruptive pulse |
| DS-A04 | Global / a11y | muted 3.72، gold 3.25، fc-arrow 3.13 | اصلاح رنگ‌ها یا وزن/اندازه برای عبور 4.5/3 | P1 | DS-A01 | audit خودکار+جدولی با نسبت‌های ≥4.5 (متن عادی) و ≥3 (بزرگ) |
| DS-A05 | Header / shell | Header در همه صفحات عمومی + panel shell ناهمگون | یک shell مشترک: header (desktop/mobile)، panel sidebar، breadcrumb | P1 | DS-A01,A02 | یک mobile nav؛ aria-expanded درست؛ بدون layout shift |
| DS-A06 | Header mobile | hamburger + پنل خالی بین ۹۰۰-۱۱۸۰ | طراحی حالت فشرده/میانه منطقی | P2 | DS-A05 | بدون dead zone؛ هر لینک در ≤2 tap |
| DS-A07 | Panel sidebar mobile | `[dir=rtl] transform:translateX(100%)` ریسک | بررسی و اصلاح جهت transform + backdrop + focus trap | P1 | DS-A05 | سایدبار فقط با کلیک ☰ باز می‌شود، Escape/x بسته می‌شود، بدون artifact |
| DS-A08 | Plans | ۳ پیاده‌سازی مختلف پلن + داده‌های hard-coded | یک plan-card + یک CRUD داده `COMPARISON` | P0 | DS-A01,A04 | خانه، pricing و پنل از یک component؛ جدول تعداد ستون پویا |
| DS-A09 | Home metrics | `۰۱/۰۲/۰۳/∞` بی‌معنا | محتوای metric واقعی یا حذف بخش | P2 | DS-A01 | همه اعداد واقعی و قابل توضیح |
| DS-A10 | Home hero | کد نمایشی قبل از پیام در موبایل | ترتیب محتوا اصلاح (پیام → CTA → کد) | P2 | DS-A05 | hero موبایل با ارزش پیشنهادی شروع شود |
| DS-A11 | Course sales | `fc-*` از CSS صفحه دیگر + fragment `fc-lead` | migrate به component دوره و حذف وابستگی راه‌دور | P1 | DS-A01, A04 | `free-course.css` صفحه فروش تنها منبع نیست؛ `page_course` هم هم‌ظاهر (نه برای اسلاگ free) |
| DS-A12 | `/course/{slug}` | متن ثابت درباره AI | محتوای course overview از DB | P2 | DS-A11 | هر دوره متن خودش (بدون داده جعلی) |
| DS-A13 | Auth | captcha asymmetry و aria-describedby ناقص؛ نام/نام‌خانوادگی | یک form component auth + aria کامل + تصمیم نام | P1 | DS-A01,A04 | کپچای ممطقق؛ همه help-textها `aria-describedby` |
| DS-A14 | Auth / password | فیلد رمز سه بار SVG تکرار | component password field | P2 | DS-A04 | یک macro/function؛ نمایش/مخفی یکسان |
| DS-A15 | Cart & Checkout | جدول sub-compare hard-coded + تکرار شرایط | استفاده `COMPARISON` + متن واحد | P1 | DS-A08 | هیچ `array_fill` به‌جز از داده کلیدی؛ متن شرط‌ها یک‌منبع |
| DS-A16 | Dashboard home | برچسب‌های انگلیسی، لینک‌های عنوان | ترجمه فارسی + semantic nav | P1 | DS-A05 | هیچ label انگلیسی به‌جز نام‌های رسمی محصول |
| DS-A17 | Learning branch | `elseif learning` تکراری و مسیرهای گم‌شده | ادغام | P1 | DS-A05 | هیچ کد غیرقابل‌دسترس در panel؛ همه مسیرهای `dashboard/*` رندر شوند |
| DS-A18 | Community | دو پیاده‌سازی فید | یک partial مشترک | P1 | DS-A04 | صفحه عمومی و پنل یک component؛ قوانین در هر دو |
| DS-A19 | Glossary UI | رنگ‌های outlier + کارت‌ها متفاوت | توکن‌های theme (dark) + کارت مشترک | P2 | DS-A01,A02 | همه رنگ‌ها از token؛ contrast در هر دو theme |
| DS-A20 | Projects list/detail | CSS inline و hero nowrap hack | انتقال به head + رفع هک | P2 | DS-A05 | CSS از head؛ بدون `white-space:nowrap` غیرضروری |
| DS-A21 | Workspace index | تیترهای شناور و hierarchy مبهم | یک heading pattern + card | P2 | DS-A04 | ساختار h1>h2 در panel یکنواخت |
| DS-A22 | Workspace editor | monolith JS | تقسیم به ماژول (editor, tree, terminal, runner) | P1 | DS-A04 | فایل‌ها شکسته شوند، تست واحد برای منطق، بدون شکستن رفتار |
| DS-A23 | Darycheh | `:has()` بدون fallback | fallback انتخاب/فوکوس استایل | P2 | DS-A04 | انتخاب کاربر بدون `:has` هم دیده می‌شود |
| DS-A24 | Admin tables | scope روی thها، labelهای انگلیسی داده | scope + فارسی‌سازی `LEAD_STAGES` | P1 | DS-A05 | همه جداول با `<th scope>`؛ هیچ English label |
| DS-A25 | Modal | هیچ modal الگو ندارد | Modal component برای delete account/post | P1 | DS-A04 | حذف تنها با modal + دکمه خطر؛ Escape و focus trap |
| DS-A26 | Icon system | emoji + SVG پراکنده | SVG sprite سبک | P2 | DS-A04 | امتیازهای رسمی از sprite؛ بدون emoji در UI رسمی |
| DS-A27 | Fonts | ۸ TTF بدون subset | woff2 subset + preload | P1 | — | حجم فونت‌ها کمتر از نصف؛ هیچ `font-weight` بی‌کاور |
| DS-A28 | Images | ۱۲.۸MB webp eager | `loading=lazy`/srcset/فشرده‌سازی | P1 | — | LCP صفحه‌های فهرست بهبود؛ هیچ تصویر فهرست بیش از 300KB |
| DS-A29 | Styles duplication | site vs public + orphan CSS | تصمیم (حذف site assets در محصول یا آینه‌ی رسمی) + حذف orphans | P1 | DS-A01 | یک CSS محصول؛ هیچ کلاس orphan `plan-comparison-lock` در CSS نماند |
| DS-A30 | Notice states | `notice.success` استایل ندارد | تعریف success/info/warning and focus | P2 | DS-A04 | همه حالت‌ها ظاهر یکسان با ARIA role |
| DS-A31 | Tables responsive | جدول pricing و sub-compare فشرده | قرارداد table (stack در موبایل یا scroll + hint) | P2 | DS-A04 | در 360px بدون سرریز بیرونی؛ scroll داخلی با hint |
| DS-A32 | Forms global | select/checkbox بومی | input primitives | P1 | DS-A04 | همه select/radio یکسان و قابل‌پیمایش با keyboard |

---

## پیوست: شواهد کلیدی

- WCAG: muted `#708090`/`#F5F5F5` = 3.72؛ muted روی سفید = 4.05؛ gold `#B8860B`/`#FFF` = 3.25؛ gold/gold-soft = 2.99؛ `#9d8bab`/`#FFF` = 3.13. (بقیه: white on brand 9.24؛ white on danger 6.38؛ sidebar link 10.86؛ dark-band p 9.48)
- Breakpoints: ۷۷ `@media` در `public/assets`؛ ۱۲+ عرض متفاوت (560×21، 900×14، 640×12، 700×10، 760×9…).
- Color literals: `#fff` ۱۵۹ بار، `#6a0dad` ۴ بار، `#703b91`/`#713a91`/`#64159b`/`#856009`/`#946139`/`#536278`/`#5b4a86` (metal‌های پلن).
- Fonts: ۷ فایل Estedad + Vazirmatn در `public/assets`، هر Estedad ~۱۴x KB، مجموع ~۱.۱MB، بدون `preload`.
- Images: ۲۸ فایل webp، مجموع ~۱۲.۸MB.
- Orphans: `editorial.css` بدون ارجاع PHP؛ `three.min.js` (670KB) بدون ارجاع در `src/`.
- Duplicate scaffolds: `upcoming-plan`, `pricing-plan`, `sub-plan`, `plan-tile`, `price-card`.

### محدودیت بررسی
- `php` در این محیط موجود نیست؛ lint PHP و اجرای سرور انجام نشد.
- رندر بصری/مرورگر ممنوع است؛ همه‌ی یافته‌های Visual بر اساس خواندن CSS/DOM هستند. موارد دارای «نیاز به تأیید» در DS-02 باید با اجرای سرور رسمی و مشاهده‌ی واقعی تأیید شوند.
- رندر بصری/مرورگر ممنوع؛ همه‌ی یافته‌های Visual بر اساس خواندن CSS/DOM است. موارد دارای «نیاز به تأیید » در DS-02 باید با اجرای سرور رسمی و مشاهده‌ی واقعی تأیید شوند.
