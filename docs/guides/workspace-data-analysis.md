---
id: workspace-data-analysis
title: تحلیل داده در میزکار
category: data
order: 10
description: خواندن داده از کتابخانهٔ دیتاست، پاک‌سازی با pandas و نمودار در نوتبوک.
audience: همهٔ کاربران
updated: 2026-12-02
verified_against: T09 (runner image probe + catalog datasets + workspace-datasets guide)
---

# تحلیل داده در میزکار

## ۱. داده از کجا می‌آید

سه مسیر واقعی وجود دارد:

1. **فایل پروژه**: فایل `CSV`، `JSON` یا `TXT` را در Explorer بالا بیاور یا با
   ترمینال بساز؛ کد با مسیر نسبی می‌خواند.
2. **کتابخانهٔ دیتاست**: تب «دیتاست» در پنل پایین، دیتاست عمومی را جست‌وجو و به
   پروژه اضافه می‌کند (پوشهٔ `datasets/`، فقط‌خواندنی).
3. **پروژه‌های آماده**: بیست پروژهٔ دستهٔ «تحلیل داده» با دیتاست همراه.

```python
import pandas as pd

frame = pd.read_csv('data.csv')
print(frame.shape)
frame.head()
```

آخرین عبارت یک سلول در نوتبوک نمایش داده می‌شود؛ `frame.head()` جدول را در
خروجی نشان می‌دهد.

## ۲. پاک‌سازی

```python
frame = frame.dropna(subset=['price'])
frame['price'] = pd.to_numeric(frame['price'], errors='coerce')
frame = frame.dropna()
```

## ۳. گروه‌بندی و خلاصه

```python
summary = frame.groupby('month')['amount'].sum().sort_values(ascending=False)
summary
```

## ۴. نمودار

```python
import matplotlib.pyplot as plt

summary.plot(kind='bar')
plt.title('Monthly amount')
plt.savefig('outputs/charts/monthly.png')
plt.show()
```

نمودار هم در خروجی سلول دیده می‌شود و هم در تب «نمودارها» پنل پایین.

## ۵. ذخیرهٔ نتیجه

```python
from pathlib import Path

out = Path('outputs/summary.csv')
out.parent.mkdir(parents=True, exist_ok=True)
summary.to_csv(out)
print('saved', out)
```

فایل‌های `datasets/` فقط‌خواندنی‌اند؛ خروجی را همیشه در مسیر دیگری بنویس.

## ۶. محدودیت‌ها

- دانلود داده در زمان اجرا ممکن نیست؛ شبکه در sandbox بسته است.
- حافظه و زمان اجرا سقف پلن را دارند؛ برای دادهٔ بزرگ‌تر از چند ده مگابایت از
  نمونه‌گیری یا `chunksize` استفاده کن.
- `openpyxl` برای فایل اکسل نصب است، ولی خواندن اکسل بزرگ کندتر از CSV است.

```python
for chunk in pd.read_csv('big.csv', chunksize=10000):
    ...
```

## ۷. پروژه‌ها روی نوتبوک باز می‌شوند

هر پروژهٔ دستهٔ **تحلیل داده** مستقیم روی نوتبوک `analysis.ipynb` باز می‌شود و
همان نوتبوک فایل حل پروژه است؛ `main.py` جداگانه‌ای ساخته نمی‌شود. قرارداد
پروژه (ورودی، خروجی، مراحل و معیارها) بالای نوتبوک آمده و کد تو در سلول
`solve(data)` نوشته می‌شود.

- `request.json` یک نمونهٔ تمرینی واقعی است تا قبل از ارزیابی خروجی را ببینی.
- سلول «اجرا و بررسی» کامنت `# noventix:runner` دارد و ارزیاب آن را جدا می‌کند.
- دکمهٔ **ارزیابی چالش** پیش از اجرا فایل نوتبوک را ذخیره می‌کند، همان تابع را روی
  داده‌های تازه اجرا می‌کند و در صورت برقراری همهٔ معیارها XP پروژه را ثبت می‌کند.

نموداری که پروژه در `outputs/charts/` ذخیره می‌کند در تب **نمودارها** و فایل
خروجی دیگر در تب **تصاویر** دیده می‌شود.
