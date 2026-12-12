# زیرساخت Frontend میزکار (React + TypeScript + MUI)

این سند مرزهای زیرساخت جدید را مشخص می‌کند: چه چیزی ساخته شده، از کجا بارگذاری می‌شود،
چرا سیاست امنیتی این‌گونه است، و کد بعدی باید کجا بنشیند. میزکار فعلی (PHP + workspace.js)
در این مرحله دست‌نخورده است و این زیرساخت فقط در یک مسیر مشخص mount می‌شود.

## ۱. ساختار

```
src/workspace-app/            کد منبع React — خارج از document root و غیرقابل سرو
  src/main.tsx                entry: پیدا کردن #ws-root و mount یک‌باره
  src/app/                    WorkspaceApp (پوستهٔ اپ) و FoundationPanel (صفحهٔ بررسی زیرساخت)
  src/api/                    client، errors، types، queries، context
  src/design/                 theme (پل توکن‌های --nv-*) و rtl (Emotion cache)
  src/providers/              AppProviders: cache → theme → baseline → query → api
  src/shared/bootstrap.ts     خواندن و اعتبارسنجی data-ws-bootstrap
  tests/                      تست‌های واحد که در Node اجرا می‌شوند
  scripts/run-tests.mjs       باندل تست با esbuild و اجرای آن
  vite.config.ts              build → public/assets/ws
public/assets/ws/             خروجی build (کامیت می‌شود): manifest.json + فایل‌های hash شده
src/workspace_assets.php      Asset Loader: خواندن manifest و تولید تگ‌ها
src/workspace_foundation.php  مسیر mount: bootstrap و رندر عنصر میزبان
```

`public/assets/ws/` تنها مسیر assetهای جدید است؛ هیچ مسیر پراکندهٔ دیگری ساخته نشده.

## ۲. Build

- ابزار: Vite 7 + `@vitejs/plugin-react`، TypeScript 7 (strict).
- اجرا: `cd src/workspace-app && npm ci && npm run typecheck && npm test && npm run build`.
- خروجی: `public/assets/ws/` با نام‌های content-hash (`ws-<hash>.js`، `ws-<hash>.css`) و
  `manifest.json`. `emptyOutDir` روشن است تا فایل کهنه از build قبلی باقی نماند.
- خروجی build **کامیت می‌شود**، چون سرور Production هیچ Node‌ای ندارد و روش استقرار موجود
  همین است. گیت `git diff --exit-code -- public/assets/ws` در
  `.github/workflows/workspace-app.yml` تضمین می‌کند build کامیت‌شده با منبع یکی باشد.
- نسخهٔ Node در `.nvmrc` و `engines` ثابت شده است.
- هیچ متغیر محیطی در build خوانده نمی‌شود (`envDir: false`): هر چیزی که Vite inline کند
  عمومی است، و این اپ به تنظیمات build-time نیاز ندارد.

## ۳. بارگذاری در PHP

`ws_app_head_tags()` در `src/workspace_assets.php`:

1. `manifest.json` را می‌خواند و entry را پیدا می‌کند (`src/main.tsx`، `isEntry: true`).
2. فایل JS و CSSهای وابسته را از manifest می‌گیرد و **وجود فیزیکی هر فایل را بررسی می‌کند**.
3. اگر هر بخش ناقص باشد، رشتهٔ خالی برمی‌گرداند — صفحه بدون اپ رندر می‌شود و پیام می‌دهد،
   به‌جای اینکه `<script>`ی چاپ کند که فقط می‌تواند 404 بگیرد.
4. نام فایل‌ها قبل از اتصال به مسیر اعتبارسنجی می‌شوند (`..`، `/`، `\` رد می‌شوند).

این تگ‌ها فقط در مسیر `dashboard/workspace-foundation` به `<head>` اضافه می‌شوند
(`src/views.php`). هیچ صفحهٔ دیگری asset جدید نمی‌گیرد.

از آنجا که نام فایل hash دارد و nginx این پسوندها را `immutable` کش می‌کند، **هیچ `?v=`
دستی لازم نیست**؛ هر build یک URL تازه است.

## ۴. CSP و Nonce

سیاست فعلی صفحه:

```
style-src 'self' 'nonce-<per-request>'      (فقط در مسیر foundation)
script-src 'self' 'nonce-<per-request>'
```

- Nonce همان مقدار `random_bytes(18)` هر پاسخ است که از قبل برای `script-src` ساخته
  می‌شد؛ هیچ تولیدکنندهٔ دومی اضافه نشده.
- `'unsafe-inline'` و `'unsafe-eval'` اضافه نشده‌اند.
- سایر مسیرها سیاست قبلی خود را بیت‌به‌بیت دارند: `style-src 'self'`.
- Nonce در `data-ws-bootstrap` به کلاینت می‌رسد و در `createCache({ nonce })` مصرف می‌شود؛
  Emotion آن را روی هر `<style>` می‌گذارد. در localStorage، URL یا فایل ذخیره نمی‌شود.

نکتهٔ مهم برای تسک‌های بعد: اگر مسیر دیگری از این اپ استفاده کرد، باید همان شرط در
`public/index.php` گسترش یابد، وگرنه استایل‌های MUI مسدود می‌شوند.

## ۵. RTL

- `direction: 'rtl'` در theme و `dir="rtl"` روی `<html>` (از قبل).
- Emotion cache با `stylisPlugins: [prefixer, rtlPlugin]` — ترتیب مهم است: prefixer اول،
  سپس flip؛ وگرنه مقدارهای vendor-prefixed جهت فیزیکی خود را نگه می‌دارند.
- Portalها (Dialog، Drawer، Menu، Popover) داخل همین `ThemeProvider` هستند، پس همان جهت
  را می‌گیرند.
- عناصر LTR (کد، مسیر فایل، خروجی) با `codeTextStyle` (`direction: ltr` +
  `unicode-bidi: isolate`) ایزوله می‌شوند تا اعداد و متن فارسی اطراف را نشکنند.
- فونت‌ها دوباره دانلود نشده‌اند: theme همان `--nv-font-fa` / `--nv-font-code` را می‌خواند
  که `design-system.css` تعریف کرده (Vazirmatn، Inter، JetBrains Mono).

## ۶. Bootstrap

PHP یک `data-ws-bootstrap` روی `#ws-root` می‌گذارد و React آن را با
`readBootstrap()` می‌خواند. محتوا عمداً کوچک است:

`projectId, csrf, nonce, plan, capabilities, editor{tier,features}, limits, assetBase`

- `csrf` همان قراردادی است که فرم‌های فعلی دارند (`$_POST['csrf']`).
- هیچ password، session id، secret یا محتوای فایل پروژه در آن نیست.
- payload با `JSON_HEX_*` و سپس `h()` دوبار escape می‌شود.

## ۷. لایهٔ API

`src/api/client.ts` تنها جایی است که درخواست زده می‌شود:

- `credentials: 'same-origin'`، `Accept: application/json`
- `FormData` یا شیء ساده (که به FormData تبدیل می‌شود)؛ `csrf` اگر نبود اضافه می‌شود
- `AbortController` با مهلت ۳۰ ثانیه، ترکیب‌شده با signal فراخوان (TanStack Query)
- پاسخ غیر JSON → `auth` (برای 401/403/419) یا `unreadable`
- خطاها به `ApiError` با `kind` نرمال می‌شوند و `code`، `status`، `body` و پیام فارسی سرور
  **دست‌نخورده** می‌مانند:

| وضعیت | kind |
|---|---|
| 401، 419 | `auth` |
| 403 + `project_limit` | `limit` |
| 403 (سایر، از جمله `editor_capability`) | `capability` |
| 404 | `not_found` |
| 409 | `conflict` |
| 422 | `invalid` |
| 429 (`owner_capacity`/`capacity`/`kernel_busy`) | `capacity` |
| 503 (`kernel_unavailable`) | `unavailable` |
| سایر 5xx | `server` |
| شبکه/مهلت/لغو | `transport` (`timedOut` / `aborted`) |

client هیچ مسیر، پارامتر یا شکل پاسخی را تغییر نمی‌دهد و هیچ درخواستی را خودکار تکرار
نمی‌کند: چند POST میزکار با revision محافظت می‌شوند و retry کورکورانه همان lost update است.

## ۸. Server State

`createWorkspaceQueryClient()` با `retry: false`، `refetchOnWindowFocus: false`،
`staleTime: 10s`. کلیدها در `workspaceKeys`. دو query پایه وجود دارد
(`useRuntimeHealth`، `useVersionPanel`) و هر دو GET و خواندنی‌اند.

Polling در این تسک عمداً وجود ندارد: حلقهٔ اجرا و کرنل به backoff، لغو و جلوگیری از
درخواست تکراری نیاز دارد و باید همراه سطحی که از آن استفاده می‌کند بیاید.

**Revision مال Backend است.** کلاینت هرگز revision را افزایش نمی‌دهد؛ همیشه مقدار پاسخ
سرور را برمی‌گرداند.

## ۹. مرز استایل React و Legacy

- `workspace-app.css` فقط `#ws-root` را هدف می‌گیرد: بدون selector سراسری، بدون reset.
- `ScopedCssBaseline` استفاده می‌شود، نه `CssBaseline`: reset سراسری پوستهٔ پنل و
  استایل‌های legacy را می‌شکند.
- `workspace.css`، `workspace.js` و `notebook.js` حذف یا جایگزین نشده‌اند و در مسیر خودشان
  بدون تغییر کار می‌کنند.
- تا وقتی یک سطح به React منتقل نشده، هر دو رابط هم‌زمان فعال نمی‌شوند: مسیر جدید فقط
  صفحهٔ بررسی زیرساخت است و هیچ قابلیت میزکار را دو بار ارائه نمی‌دهد.

## ۱۰. سیستم طراحی

توکن‌ها، تم، RTL، کتابخانهٔ کامپوننت‌ها، وضعیت‌ها و صفحهٔ نمونه در سند جداگانه آمده‌اند:
[`docs/workspace-design-system.md`](workspace-design-system.md). هر تغییر در ظاهر میزکار باید
از آن مسیر رد شود، نه با CSS پراکنده.

پوستهٔ React، موتور چیدمان و قرارداد اسکرول/Responsive در
[`docs/workspace-shell.md`](workspace-shell.md) آمده‌اند.

## ۱۱. آنچه تسک بعدی می‌تواند به آن تکیه کند

- mount یک‌بارهٔ کنترل‌شده + `unmount()` برای بازگرداندن صفحه به PHP
- theme، RTL و cache آمادهٔ گسترش (Task 03 فقط `design/theme.ts` را کامل می‌کند)
- لایهٔ API و QueryClient آمادهٔ استفاده در featureها
- Asset Loader مستقل از مسیر، که در Task بعد فقط شرط مسیر در `views.php` گسترش می‌یابد
