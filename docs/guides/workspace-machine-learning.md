---
id: workspace-machine-learning
title: یادگیری ماشین در میزکار
category: ml
order: 10
description: کتابخانه‌های نصب‌شده، مسیر آموزشی شبکهٔ عصبی با NumPy و مرز واقعی محیط اجرا.
audience: همهٔ کاربران
updated: 2026-12-02
verified_against: T09 (runner image probe + XOR training run inside noventix/python-runner)
---

# یادگیری ماشین در میزکار

## ۱. چه چیزی نصب است

محیط اجرا این کتابخانه‌ها را از پیش دارد و نیازی به نصب نیست:

| کتابخانه | نسخه | کاربرد |
| --- | --- | --- |
| NumPy | 2.2.3 | آرایه و محاسبات عددی |
| pandas | 2.2.3 | داده جدولی |
| SciPy | 1.15.2 | محاسبات علمی |
| scikit-learn | 1.6.1 | مدل‌های آماده و سنجه‌ها |
| matplotlib | 3.10.1 | نمودار |
| seaborn | 0.13.2 | نمودار آماری |
| joblib | 1.4.2 | ذخیره و بازخوانی مدل |
| SymPy | 1.13.3 | ریاضی نمادین |
| NetworkX | 3.4.2 | گراف |
| openpyxl | 3.1.5 | فایل اکسل |
| Pillow | 13.0.0 | تصویر |

فهرست کامل و دقیق را همیشه می‌توانی با `pip list` در ترمینال یا با اجرای
`import` در نوتبوک ببینی.

## ۲. مرز واقعی محیط

- **TensorFlow و PyTorch نصب نیستند** و به‌خاطر حجم و مصرف حافظه در این محیط
  ایزوله قرار نگرفته‌اند. نصب اینترنتی هم ممکن نیست.
- **GPU وجود ندارد**؛ همه‌چیز روی CPU اجرا می‌شود.
- **ONNX Runtime نصب نیست**؛ برای مدل‌های سبک هم مزیت عملی کافی نداشت.
- دانلود دیتاست در زمان اجرا ممکن نیست؛ داده از کتابخانهٔ دیتاست یا فایل
  پروژه می‌آید.

مدل‌ها باید با دادهٔ کوچک و متوسط کار کنند. یک جنگل تصادفی روی چند هزار سطر
در چند ثانیه آموزش می‌بیند؛ مدل سنگین‌تر از سقف زمان و حافظهٔ پلن رد می‌شود.

## ۳. مسیر آموزشی شبکهٔ عصبی با NumPy

برای فهمیدن اینکه شبکهٔ عصبی *چطور* یاد می‌گیرد، لازم نیست TensorFlow نصب
باشد. این نمونهٔ کامل، XOR را با یک لایهٔ پنهان یاد می‌گیرد و در همین محیط
اجرا شده است:

```python
import numpy as np

rng = np.random.default_rng(1)
X = np.array([[0, 0], [0, 1], [1, 0], [1, 1]], dtype=float)
y = np.array([[0], [1], [1], [0]], dtype=float)   # XOR

def sigmoid(z):
    return 1 / (1 + np.exp(-z))

hidden_units, learning_rate, epochs = 4, 1.2, 4000
W1, W2 = rng.normal(size=(2, hidden_units)), rng.normal(size=(hidden_units, 1))
B1, B2 = np.zeros((1, hidden_units)), np.zeros((1, 1))

for epoch in range(epochs):
    hidden = sigmoid(X @ W1 + B1)          # forward
    output = sigmoid(hidden @ W2 + B2)
    error = output - y
    grad_out = error * output * (1 - output)
    grad_hidden = (grad_out @ W2.T) * hidden * (1 - hidden)
    W2 -= learning_rate * (hidden.T @ grad_out) / len(X)   # backpropagation
    B2 -= learning_rate * grad_out.mean(axis=0, keepdims=True)
    W1 -= learning_rate * (X.T @ grad_hidden) / len(X)
    B1 -= learning_rate * grad_hidden.mean(axis=0, keepdims=True)

predicted = sigmoid(sigmoid(X @ W1 + B1) @ W2 + B2)
print('loss:', round(float(np.mean((predicted - y) ** 2)), 4))
print('predictions:', [round(float(v), 3) for v in predicted.ravel()])
```

خروجی همین اجرا: `loss: 0.0017` و پیش‌بینی‌های `[0.033, 0.96, 0.961, 0.05]`،
یعنی شبکه XOR را یاد گرفته است.

## ۴. اجزایی که در همین نمونه می‌بینی

| مفهوم | کجای کد |
| --- | --- |
| نورون و وزن | `W1` و `B1` |
| تابع فعال‌سازی | `sigmoid` |
| انتشار رو به جلو | `hidden` و `output` |
| تابع خطا | `error` و `mean squared error` |
| گرادیان کاهشی | خطوط `-=` |
| انتشار رو به عقب | `grad_out` و `grad_hidden` |
| لایهٔ متراکم | ضرب ماتریسی `X @ W1` |

## ۵. مدل آماده با scikit-learn

برای کار واقعی، مدل آماده کوتاه‌تر و پایدارتر است:

```python
from sklearn.ensemble import RandomForestClassifier
from sklearn.model_selection import train_test_split
from sklearn.metrics import accuracy_score

model = RandomForestClassifier(n_estimators=100, random_state=0)
model.fit(X_train, y_train)
print('accuracy:', accuracy_score(y_test, model.predict(X_test)))
```

## ۶. ذخیرهٔ مدل

```python
import joblib

joblib.dump(model, 'model.joblib')
loaded = joblib.load('model.joblib')
print(loaded.predict(X_test[:5]))
```

## ۷. نمودار در نوتبوک

```python
import matplotlib.pyplot as plt

plt.plot([1, 2, 3], [2, 4, 3])
plt.title('Sample Chart')
plt.show()
```

نمودار در خروجی سلول نمایش داده می‌شود و در `outputs/charts/` هم ذخیره می‌گردد.

## ۸. پروژه‌ها روی نوتبوک باز می‌شوند

هر پروژهٔ دستهٔ **یادگیری ماشین** مستقیم روی نوتبوک `main.ipynb` باز می‌شود و
همان نوتبوک فایل حل پروژه است؛ `main.py` جداگانه‌ای ساخته نمی‌شود. نوتبوک
**خالی** تحویل داده می‌شود: قرارداد پروژه (ورودی، خروجی، مراحل و معیارها) در صفحهٔ
خود پروژه است و نوتبوک جای نوشتن کد است، نه نسخهٔ دوم راهنما یا راهنمای قدم‌به‌قدم.

1. صفحهٔ پروژه را بخوان و نمونهٔ ورودی `request.json` را باز کن.
2. در نوتبوک تابع `solve(data)` را تعریف کن و سلول‌ها را با Ctrl+Enter اجرا کن.
3. وقتی خروجی روی نمونهٔ تمرینی درست شد، **ارزیابی چالش** را بزن.

ارزیاب سلول‌های کد نوتبوک را — بدون سلولی که با کامنت `# noventix:runner`
علامت خورده — به یک برنامهٔ پایتون تبدیل می‌کند و `solve` را روی تقسیم‌های تازه و مستقل اجرا
می‌کند. اگر پروژه‌ات را پیش از این تغییر ساخته بودی، اولین باری که بازش کنی نوتبوک
به آن اضافه می‌شود و کدی که در `main.py` نوشته بودی به سلول آن منتقل می‌شود. برچسب و دادهٔ آزمون هیچ‌وقت به sandbox نمی‌روند و امتیاز فقط وقتی ثبت
می‌شود که همهٔ معیارها برقرار باشند. دکمهٔ ارزیابی پیش از اجرا فایل نوتبوک را
خودکار ذخیره می‌کند؛ ارزیاب همان فایل ذخیره‌شده را می‌خواند، پس نتیجه و امتیاز روی
همان کدی است که در نوتبوک دیده می‌شود.
