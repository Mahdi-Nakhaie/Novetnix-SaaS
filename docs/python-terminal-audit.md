# ممیزی زیرساخت اجرای Python — امکان Terminal اختصاصی

> این سند فقط ممیزی وضعیت موجود است. هیچ کدی، جدولی، تنظیمی یا زیرساختی تغییر نکرده است.
> تاریخ: 2026-11-18 · دامنه: `/project/services/python-runner/*`، `src/workspace.php`، `docs/python-workspace.md`، وضعیت تنظیمات روی سرور ثبت‌شده.

## خلاصهٔ اجرایی

اجرای Python در NOVENTIX **از میزبان PHP جدا است**: PHP فقط HTTPS به یک سرویس runner بیرونی می‌فرستد و کد کاربر در هیچ حالتی داخل فرایند PHP یا روی میزبان وب اجرا نمی‌شود. runner هر اجرا را در یک container تازه با gVisor/runsc اجرا می‌کند. این پیش‌نیاز اصلی Terminal اختصاصی («اجرای دستور کاربر روی میزبان اصلی PHP نه») تأمین شده است.

اما «ترمینال» فعلی **شبیه‌ساز دستور محدود** است، نه shell: یک فایل پایتون هر بار با یک فرمان به sandbox فرستاده می‌شود، با زمان‌سقف سخت ۲۵ ثانیه و بدون تعامل. پس Terminal اختصاصی (نشست پایدار، ورودی/خروجی جریانی، چند فرمان پیاپی) با این مدل **امروز امکان‌پذیر نیست** و نیازمند یک مسیر اجرای دوگانه در runner است.

وضعیت عملیاتی: روی سرور `62.60.191.247` کلیدهای `PYTHON_RUNNER_URL` و `PYTHON_RUNNER_TOKEN` تنظیم نشده‌اند (`config_value()` فقط از `getenv` می‌خواند). بنابراین در تولید، اجرا و ترمینال هر دو با پیام صریح 503 خاموش‌اند و هیچ سرویس runner واقعی فعال نیست.

## ۱. موتور فعلی اجرای Python

| لایه | فایل | نقش |
|---|---|---|
| PHP | `src/workspace.php:303-319` `ws_runner_ready()` / `ws_runner()` | کلاینت HTTPS به runner؛ بدون curl/URL/token → 503 |
| PHP | `src/workspace.php:433-488` `workspace/run` | اعتبارسنجی، snapshot، ارسال به `POST /jobs` |
| runner | `services/python-runner/server.py` | HTTP API، صف SQLite، worker، ساخت و پاک‌سازی container |
| داخل container | `services/python-runner/bootstrap.py` | نوشتن فایل‌ها، اجرای entrypoint، جمع‌آوری خروجی و artifacts |
| داخل container | `services/python-runner/plotting.py` | اجرای واقعی اسکریپت با matplotlib Agg |
| داخل container | `services/python-runner/terminal.py` | شبیه‌ساز دستور محدود (ls/cat/pwd/python/pip list) |
| سیاست فایل | `services/python-runner/policy.py` | مسیر، اندازه، manifest |

پروفایل ثابت Python 3.12 با numpy، pandas، scipy، scikit-learn، matplotlib، joblib؛ نصب حین اجرا، شبکه و URL دلخواه ممنوع. مدل اجرا: **یک job = یک container تازه = یک اجرای غیرتعاملی**.

## ۲. محل اجرای فرایندها

- اجرا **هرگز** روی میزبان PHP نیست. PHP درخواست را با `CURLOPT_PROTOCOLS => CURLPROTO_HTTPS`، بدون redirect و با Bearer token به `PYTHON_RUNNER_URL` می‌فرستد.
- runner روی میزبان اختصاصی Linux اجرا می‌شود و با Docker CLI (`docker create/start`) container می‌سازد.
- کد کاربر داخل container با UID/GID 65532، root filesystem فقط‌خواندنی، `--network=none`، `--cap-drop=ALL`، no-new-privileges و workspace/tmp روی tmpfs اجرا می‌شود.
- entrypoint با `runpy` و `sys.path` پروژه اجرا می‌شود؛ ورودی از stdin و خروجی به‌صورت JSON یک‌باره در stdout.

**ریسک:** اتصال `docker` از سمت runner به docker daemon دسترسی بسیار قدرتمند است؛ daemon نباید در دسترس وب‌اپ یا container کاربر باشد. امروز این جدایی در کد رعایت شده (فقط سرور runner به docker دسترسی دارد).

## ۳. امکان اتصال Terminal به Runtime

**امروز: نه.** دلایل عینی از کد:

1. مسیر `workspace/run` فرمان را در فایل `noventix_terminal.py` می‌پیچد و همان مسیر یک‌بارهٔ اجرا را می‌فرستد (`src/workspace.php:453-460`).
2. `terminal.py` فقط دستورهای از پیش تعیین‌شده را می‌پذیرد و shell operator را صریحاً رد می‌کند (`terminal.py:49`).
3. `bootstrap.py` فرایند را با `stdin=DEVNULL` و `start_new_session=True` اجرا می‌کند؛ ورودی تعاملی وجود ندارد.
4. زمان‌سقف `RLIMIT_CPU` = ۲۰ ثانیه و سقف club ۲۵ ثانیه و deadline بیرونی ۴۰ ثانیه؛ فرایند پس از آن SIGKILL می‌شود.
5. container پس از هر job حذف می‌شود؛ هیچ وضعیت بین دو فرمان باقی نمی‌ماند.
6. `--network=none` و tmpfs ۱۶ MiB فقط برای مدت یک job.

پس برای یک ترمینال واقعی باید **مسیر دوم** (session) اضافه شود، نه تغییر مسیر اجرای فعلی. بدون تغییر معماری فعلی، فقط یک ترمینال «دستور به دستور بدون نشست» امکان‌پذیر است که ارزش محصولی پایینی دارد و مطابق قانون «No fake functionality» توصیه نمی‌شود.

## ۴. نحوه مدیریت Processها

- `Queue.submit()`: اعتبارسنجی مالک، `request_id` با الگوی `p<project>-<uuid>`، entrypoint، مسیر دیتاست؛ صف SQLite با index یکتای «یک اجرای فعال برای هر مالک».
- `Queue.claim()`: `BEGIN IMMEDIATE` + `state='running'` برای جلوگیری از claim هم‌زمان؛ بررسی checksum ورودی spool‌شده.
- `worker()`: دو worker؛ لغو با polling وضعیت `cancelling` هر ۰٫۱ ثانیه؛ خطای پاک‌سازی (`CleanupFailure`) سرویس را متوقف و `infrastructure_error` می‌کند.
- `Queue.cancel()`: `queued → cancelled` مستقیم، `running → cancelling` تا worker آن را در حلقه ببیند.
- `Queue.finish()`: نتیجه پایان‌یافته را در DB می‌نویسد و payload و فایل ورودی را پاک می‌کند.
- اجرای دوبارهٔ همان snapshot با fingerprint مسدود می‌شود.

## ۵. امکان دریافت stdout و stderr

- PHP خروجی نهایی را در `result_json` نگه می‌دارد و به مرورگر می‌دهد؛ `visibility: textContent`، بدون اجرای HTML.
- سقف‌ها: هر جریان ۶۴ KiB در پاسخ نهایی، مجموع ۱۲۸ KiB در container، پاسخ بیرونی ۸ MiB؛ بیش از آن `output_limit`.
- **stdout و stderr جدا نیستند در مسیر Docker**: `docker start -a` با `stderr=STDOUT` ادغام می‌شوند؛ تفکیک فقط در JSON داخلی `bootstrap.py` انجام می‌شود (که کلیدهای `stdout` و `stderr` را جدا می‌کند). در نتیجه اگر container قبل از نوشتن JSON بمیرد، متن خطا فقط به‌صورت blob ادغام‌شده می‌ماند.
- برای ترمینال واقعی، جریان بلندمدت (stream، chunk، backpressure) وجود ندارد؛ پاسخ فقط پس از پایان در دسترس است.

## ۶. امکان دریافت Exit Code

وجود دارد و در `bootstrap.py` ثبت می‌شود: `process.returncode` در کلید `exit_code`، و `succeeded`/`program_error`/`cpu_limit` از آن مشتق می‌شوند (کد ‎-`SIGXCPU` ← `cpu_limit`).

**محدودیت:** PHP `exit_code` را به مرورگر بازنمی‌گرداند (تأثیر آن را فقط در `state` می‌بینید) و `terminal.py` کد خروج خود دستور را از نتیجهٔ اصلی جدا نگه نمی‌دارد؛ فرمان نامعتبر `ValueError` می‌دهد و به `program_error` می‌رسد. برای ترمینال، گزارش صریح exit code هر دستور لازم است.

## ۷. امکان توقف فرایند

وجود دارد، در سه سطح:

| سطح | مکانیزم | اثر |
|---|---|---|
| صف | `DELETE /jobs/{id}?owner=` | `queued → cancelled` |
| در حال اجرا | worker هر ۰٫۱ ثانیه `cancelling` را می‌خواند | `docker stop` را از طریق `finally` و `remove_container` انجام می‌دهد |
| داخل container | `RLIMIT_CPU`، سقف زمان، `os.killpg(SIGKILL)` | `cpu_limit` / `timeout` |

**ریسک:** توقف از طریق حذف container است، نه سیگنال مستقیم به فرایند؛ بین تشخیص لغو و پایان واقعی، تأخیر وجود دارد و در آن بازه خروجی بیشتر تولید می‌شود (در سقف‌ها لحاظ شده). این برای اجرای یک‌باره کافی است، اما برای ترمینال تعاملی باید مسیر توقف سبک‌تر (SIGINT/SIGTERM به session) طراحی شود.

## ۸. نحوه مدیریت Sessionها

امروز **session وجود ندارد**. واحد کار `job` است و پایدار نیست:

- هر job container جدا و پس از پایان حذف می‌شود.
- وضعیت بین دو اجرا فقط از طریق فایل‌های پروژه (manifest در DB) منتقل می‌شود؛ هیچ process، environment variable، working directory یا تاریخچه فرمانی زنده نمی‌ماند.
- «session کاربر» فقط در HTTP شبیه‌سازی شده: `owner` در مسیرها و param پرس‌وجو.

برای Terminal اختصاصی، مفهوم `terminal_session` باید اضافه شود: مالک، پروژه، container پایدار با TTL، مالکیت انحصاری، کانال ورودی، و سیاست پاک‌سازی در crash.

## ۹. نحوه اعمال محدودیت CPU و RAM

RAM:

- `--memory=512m` و `--memory-swap=512m` (بدون swap اضافی) روی container.
- تشخیص OOM با `docker inspect ... .State.OOMKilled` و reporting `memory_limit`.

CPU:

- `--cpus=1`، `--cgroupns=private`.
- `--ulimit=cpu=20:21` (RLIMIT_CPU سخت ۲۱ ثانیه).
- زمان‌بندی: container ۲۵ ثانیه، deadline بیرونی ۴۰ ثانیه.

پروسه و فایل:

- سقف پرسه‌ها ۶۴ (`--pids-limit` در `docker_command`)، `nofile=64`، core=0.
- tmpfs هرکدام ۱۶ MiB با noexec/nosuid/nodev؛ artifact سقف ۱ MiB برای هر فایل.

**محدودیت ترمینال:** این سقف‌ها برای کار کوتاه‌مدت طراحی شده‌اند. یک ترمینال تعاملی با ۵۱۲ MB و ۲۰ ثانیه CPU برای نصب/اجرای کارهای سنگین کاربر گویا نیست و باید یا سقف‌های جدا برای session (با تأیید اختراع‌نکردن اعداد) تعریف شود یا دامنهٔ ترمینال صریحاً محدود بماند.

## ۱۰. امنیت محیط اجرا و جداسازی کاربران

قوی‌ترین نقاط موجود:

- gVisor/runsc **اجباری**؛ نبود runsc یا cgroups v2 مانع شروع سرویس می‌شود (`server.py:348-350`).
- تصویر pin‌شده با digest، `--pull=never`، pull خودکار ممنوع.
- کاربر غیرریشه، rootfs فقط‌خواندنی، همهٔ capabilityها حذف، no-new-privileges.
- بدون شبکه، بدون host mount، بدون انتقال متغیرهای محیطی میزبان.
- فایل‌های ورودی spool با مجوز ۰۶۰۰ در دایرکتوری ۰۷۰۰ و checksum SHA-256.
- runner فقط با Bearer token پاسخ می‌دهد؛ مقایسه با `hmac.compare_digest`.
- مالکیت در PHP پیش از ارسال با `ws_owned()` و در runner با `owner` در هر مسیر بررسی می‌شود.

ریسک‌های باقی‌مانده (از سند پروژه و کد):

1. sandbox مطلق نیست؛ امنیت به به‌روزبودن kernel و runtime و به میزبان اختصاصی وابسته است.
2. `RUNNER_DB` و دایرکتوری ورودی باید پایدار، خصوصی و پشتیبان‌پذیر باشند؛ در چند instance نیاز به flock سهوی نیست.
3. تصویر و وابستگی‌های گذرا هنوز build و اسکن تأییدشده ندارند.
4. آزمون واقعی ایزولاسیون و اعمال منابع (container) اجرا نشده است.
5. توکن runner، تنظیمات `PYTHON_RUNNER_TOKEN`، نباید در گزارش، log یا کد قرار بگیرد؛ اکنون تنظیم نشده است.

## زیرساخت‌ها، وابستگی‌ها و پیشنهاد پیاده‌سازی امن

### زیرساخت فعلی برای یک Terminal اختصاصی (مورد نیاز، نه اعمال‌شده)

| مورد | وضعیت |
|---|---|
| میزبان runner اختصاصی با Docker + runsc + cgroups v2 | فراهم نشده |
| تصویر Python 3.12 pin‌شده با digest | ساخته و تأیید نشده |
| TLS reverse proxy + firewall محدود به میزبان PHP | تنظیم نشده |
| `PYTHON_RUNNER_URL` و `PYTHON_RUNNER_TOKEN` روی PHP | تنظیم نشده (تولید 503) |
| ذخیره‌سازی پایدار صف + backup هماهنگ | تنظیم نشده |
| سرویس systemd + monitoring صف و خطای cleanup | تنظیم نشده |
| PTY/streaming channel بین مرورگر و container | **وجود ندارد** |

### پیشنهاد پیاده‌سازی امن (فقط پیشنهاد — نیازمند تأیید معماری شما)

**الف. مسیر اجرای دوگانه در runner**
ویژگی `terminal_session` جدا از `job` بماند. مسیر `job` بدون تغییر حفظ شود. `terminal_session` یک API تازه: `POST /sessions`، `POST /sessions/{id}/input`، `GET /sessions/{id}/output?cursor=`، `DELETE /sessions/{id}`.

**ب. اتصال خروجی**
به‌جای پاسخ یک‌باره، جریان چانک‌دار با cursor و سقف حجمی مشخص؛ output ring buffer با سقف کل (نه سقف ۶۴ KiB که برای job تعریف شده). ترجیحاً WebSocket/SSE فقط از سمت PHP به runner؛ مرورگر همان HTTP همان‌مبدأ وب را ببیند و هیچ‌گاه مستقیماً به runner وصل نشود. همان Bearer و همان محدودیت شبکه.

**ج. مدل امنیتی Session**
- یک session فعال برای هر مالک، مالکیت انحصاری در DB، TTL مشخص (بعد از بی‌فعالیتی حذف)، حداکثر تعداد session فعال.
- container طولانی‌تر، اما با همان runtime و همان flags؛ فقط `--network=none` حفظ شود و هیچ mount به میزبان اضافه نشود.
- سقف RAM و CPU session جداگانه از job و در تنظیمات مرکزی به‌عنوان مقدار قابل‌تغییر (مانند بقیهٔ سقف‌ها) — مقدار اختراع نشود.
- پس از پایان یا TTL، حذف قطعی container + پاک‌سازی فایل‌ها؛ در crash، بازیابی startup آن را terminate واریز کند.
- جلوگیری از PowerShell/shell کامل: اگر دستور آزاد ممنوع است، همان whitelist `terminal.py` را نگه دارید و فقط زمان/تعامل را آزاد کنید. اگر shell آزاد لازم است، فقط داخل sandbox و با پذیرش مکتوب ریسک.

**د. گزارش دقیق**
هر دستور باید `exit_code`، stdout و stderr جداگانه، و زمان شروع/پایان داشته باشد. توقف دستی باید `SIGINT` به process group بفرستد و نتیجهٔ `cancelled` به کاربر برگردد.

**ه. گام‌های عملیاتی**
1. ابتدا runner را روی host اختصاصی راه‌اندازی و `/health` را واقعاً آزمون کنید.
2. سپس sandbox را با آزمون ایزولاسیون تأیید کنید.
3. سپس `terminal_session` را با API، صف/DB و مرورگر پیاده کنید.
4. تا آن زمان، ترمینال فعلی باید یا صریحاً «شبیه‌ساز دستور محدود» نامیده شود یا خاموش بماند.

## جمع‌بندی معیارها

| # | مورد خواسته‌شده | وضعیت |
|---|---|---|
| 1 | موتور فعلی اجرای Python | شناسایی شد — runner بیرونی + container gVisor |
| 2 | محل اجرای فرایند | بیرون از PHP، روی runner اختصاصی |
| 3 | اتصال Terminal به Runtime | ندارد — مدل job یک‌باره و غیرتعاملی |
| 4 | مدیریت Process | صف SQLite، worker، claim اتمیک، fingerprint |
| 5 | stdout/stderr | در JSON جدا، ولی در مسیر Docker ادغام‌شده |
| 6 | Exit Code | ثبت در bootstrap، به مرورگر نمی‌رسد |
| 7 | توقف فرایند | صف + worker + SIGKILL/finally |
| 8 | Session | ندارد |
| 9 | CPU/RAM | cgroups 512MB / 1 CPU / ulimit CPU 20s |
| 10 | امنیت و جداسازی | قوی؛ چند ریسک عملیاتی باقی (تصویر، آزمون، runtime) |

## PASS/FAIL

**PASS برای این ممیزی** (خواسته فقط ممیزی بود): تمام ده مورد بررسی شد، شواهد از کد و پیکربندی واقعی خوانده شد، و هیچ ترمینال یا تغییری در زیرساخت ایجاد نشد.

**FAIL برای «امکان Terminal اختصاصی امروز»**: زیرساخت فعلی Terminal تعاملی و نشست پایدار را پشتیبانی نمی‌کند؛ برای آن مسیر اجرای دوگانه، API جریانی، مدل session، سرویس‌های عملیاتی و تأیید معماری شما لازم است.

**نکتهٔ اجباری:** اجرای دستور کاربر امروز روی میزبان اصلی PHP انجام نمی‌شود و این الزام برقرار است؛ ولی هیچ سرویس runner واقعی هم روی سرور فعال نیست، پس ترمینال در تولید خاموش است (503) و این را نباید به‌عنوان «آماده» گزارش کرد.
