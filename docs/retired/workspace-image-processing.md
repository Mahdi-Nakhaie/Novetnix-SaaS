---
id: workspace-image-processing
title: پردازش تصویر با Pillow
category: retired
order: 10
description: باز کردن، تغییر اندازه، برش، خاکستری‌کردن و فیلتر تصویر با Pillow داخل میزکار.
audience: همهٔ کاربران
updated: 2026-12-02
verified_against: T09 (runner image probe + tests-kernel/test_terminal + catalog 106)
---

# پردازش تصویر با Pillow

## ۱. Pillow در میزکار آماده است

کتابخانهٔ تصویر **Pillow** از قبل در محیط اجرا نصب است (نسخهٔ `13.0.0`). نیازی
به نصب چیزی نیست و نصب اینترنتی هم در محیط ایزوله ممکن نیست.

```python
from PIL import Image, ImageFilter, ImageEnhance

print(Image.__version__ if hasattr(Image, '__version__') else 'Pillow آماده است')
```

قالب‌هایی که می‌توانی در پروژه نگه داری: `PNG`، `JPEG`، `WebP` و `BMP`. فایل
تصویری مثل هر فایل دیگری در Explorer دیده می‌شود و پیش‌نمایشش در ویرایشگر باز
می‌شود.

## ۲. مسیرهای پیشنهادی پروژه

پروژه‌های تصویری از این ساختار استفاده می‌کنند:

```text
inputs/images/     تصویر اصلی تو (ورودی)
outputs/images/    خروجی‌های ویرایش‌شده
outputs/charts/    نمودارهای ذخیره‌شده
```

- تصویر اصلی را **بازنویسی نکن**؛ همیشه خروجی را در مسیر تازه ذخیره کن.
- Explorer هر دو پوشه را نشان می‌دهد و تب **تصاویر** در پنل پایین هر دو را
  فهرست می‌کند.

## ۳. باز کردن و ذخیره

```python
from pathlib import Path
from PIL import Image

image = Image.open('inputs/images/sample.png')
print(image.size, image.mode)

out = Path('outputs/images/result.png')
out.parent.mkdir(parents=True, exist_ok=True)
image.save(out)
```

## ۴. تغییر اندازه

```python
resized = image.resize((120, 90), Image.LANCZOS)

# حفظ نسبت ابعاد
width = 180
height = round(image.height * width / image.width)
kept = image.resize((width, height), Image.LANCZOS)
```

## ۵. برش و چرخش

```python
cropped = image.crop((30, 25, 210, 155))       # left, top, right, bottom
rotated = cropped.rotate(90, expand=True)       # expand ابعاد را درست نگه می‌دارد
```

کادر برش باید داخل تصویر باشد؛ کادر بیرون از تصویر خطا می‌دهد.

## ۶. خاکستری کردن

```python
gray = image.convert('L')
print(gray.mode, gray.size)
```

تبدیل به `L` با فرمول روشنایی انجام می‌شود، نه با میانگین سادهٔ سه کانال.

## ۷. روشنایی، کنتراست و شارپنس

```python
brighter = ImageEnhance.Brightness(image).enhance(1.6)
contrasted = ImageEnhance.Contrast(brighter).enhance(1.3)
sharpened = ImageEnhance.Sharpness(contrasted).enhance(1.5)
```

ضریب `1.0` یعنی بدون تغییر. مقدار صفر یا منفی برای روشنایی در پروژه‌های آموزشی
به‌عنوان ورودی نامعتبر رد می‌شود.

## ۸. فیلترها

```python
blurred = image.filter(ImageFilter.BLUR)
sharp = blurred.filter(ImageFilter.SHARPEN)
edges = sharp.filter(ImageFilter.EDGE_ENHANCE)
```

ترتیب فیلترها روی نتیجه اثر دارد؛ تار قبل از شارپ اعمال می‌شود.

## ۹. پردازش دسته‌ای

```python
from pathlib import Path

sources = sorted(Path('inputs/images').glob('*.png'))
out_dir = Path('outputs/images')
out_dir.mkdir(parents=True, exist_ok=True)

for index, path in enumerate(sources, 1):
    with Image.open(path) as item:
        thumb = item.convert('RGB').resize((80, 80), Image.LANCZOS)
    thumb.save(out_dir / f'thumb-{index}.png')
```

## ۱۰. نمایش تصویر در نوتبوک

آخرین عبارت یک سلول که یک تصویر Pillow باشد، به‌صورت **تصویر واقعی** در خروجی
سلول نمایش داده می‌شود:

```python
from PIL import Image
Image.open('inputs/images/sample.png')
```

برای نمایش صریح هم می‌توانی از `display` استفاده کنی:

```python
from PIL import Image
from IPython.display import display

display(Image.open('inputs/images/sample.png'))
```

`display` فقط تصویر می‌پذیرد. اگر شیء دیگری بدهی، خطای روشن می‌گیری به‌جای اینکه
خروجی بی‌صدا حذف شود.

> این `IPython.display` بخش کوچکی است که همین میزکار برای تصویر فراهم می‌کند؛
> IPython کامل نصب نیست و سایر کلاس‌های آن در دسترس نیستند.

## ۱۱. پروژه‌های آماده

شش پروژهٔ دستهٔ **پردازش تصویر** در کتابخانهٔ پروژه‌ها هست: تغییر اندازه، برش و
چرخش، خاکستری، روشنایی و کیفیت، فیلترها و پردازش دسته‌ای. هر پروژه مستقیم روی
نوتبوک `image_processing.ipynb` باز می‌شود و فایل حل همان نوتبوک است؛ `main.py`
جداگانه‌ای وجود ندارد.

نوتبوک سه بخش دارد:

1. **تصویر ورودی** — تصویر نمونه را باز می‌کند و در خروجی نشان می‌دهد.
2. **تابع حل** — `solve(data)` را خودت کامل می‌کنی؛ خروجی‌اش همان `result.json` است.
3. **اجرا و بررسی** — روی `request.json` تمرینی اجرا می‌شود.

کد را در سلول تابع بنویس، سلول‌ها را با Ctrl+Enter اجرا کن و وقتی خروجی درست شد
دکمهٔ **ارزیابی چالش** را بزن. پیش از اجرا فایل نوتبوک خودکار ذخیره می‌شود و
سرور همان تابع را روی داده‌های تازه و مستقل اجرا می‌کند؛ اگر همهٔ معیارها برقرار باشند، XP پروژه ثبت می‌شود. سلول «اجرا و بررسی»
با کامنت `# noventix:runner` علامت خورده و ارزیاب آن را جدا می‌کند تا تابع دوبار
اجرا نشود. این کامنت را حذف نکن. خط‌های جادویی `%` و فرمان‌های `!` هنگام ارزیابی کنار گذاشته می‌شوند،
چون ارزیاب کد را به‌صورت یک برنامهٔ پایتون اجرا می‌کند.

## ۱۲. خطاهای رایج

| خطا | معنا | کار |
|---|---|---|
| `FileNotFoundError` | مسیر تصویر غلط است | مسیر را از Explorer کپی کن؛ مسیر نسبی به ریشهٔ پروژه است |
| `UnidentifiedImageError` | فایل تصویر معتبر نیست | پسوند و محتوای فایل را بررسی کن |
| `ValueError: Unknown resampling filter` | نام فیلتر اشتباه است | از `Image.LANCZOS` استفاده کن |
| `KeyError` در `save` | پسوند خروجی پشتیبانی نمی‌شود | خروجی را `.png` یا `.jpg` ذخیره کن |
