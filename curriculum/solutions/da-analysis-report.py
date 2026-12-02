import csv
import io
import json
import math
from pathlib import Path

import matplotlib
matplotlib.use('Agg')
import matplotlib.pyplot as plt


def r3(value):
    return round(float(value) + 0.0, 3)


def num(value):
    try:
        return float(value)
    except (TypeError, ValueError):
        return 0.0


def mean(values):
    return sum(values) / len(values) if values else 0.0


def pearson(xs, ys):
    n = len(xs)
    if n < 2:
        return 0.0
    mx, my = mean(xs), mean(ys)
    numerator = sum((x - mx) * (y - my) for x, y in zip(xs, ys))
    denominator = math.sqrt(sum((x - mx) ** 2 for x in xs) * sum((y - my) ** 2 for y in ys))
    return numerator / denominator if denominator else 0.0


def solve(data):
    records = list(csv.DictReader(io.StringIO(data['csv'])))
    if not records:
        return {'error': 'empty_data'}
    final = [num(r['final_score']) for r in records]
    attendance = [num(r['attendance']) for r in records]
    pass_rate = sum(1 for v in final if v >= 10) / len(final)
    correlation = pearson(attendance, final)
    recommendation = 'raise_attendance' if pass_rate < 0.8 else 'maintain'
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ax.scatter(attendance, final, color='#2f6f9f')
    ax.set_xlabel('Attendance')
    ax.set_ylabel('Final score')
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    report = '\n'.join([
        '# تحلیل نتیجهٔ دانش‌آموزان',
        '',
        '## خلاصه',
        f'- تعداد دانش‌آموزان: {len(records)}',
        f'- میانگین نمرهٔ نهایی: {r3(mean(final))}',
        f'- نرخ قبولی: {r3(pass_rate)}',
        f'- همبستگی حضور و نمرهٔ نهایی: {r3(correlation)}',
        '',
        '## پیشنهاد',
        'نرخ قبولی زیر حد مطلوب است؛ افزایش حضور در کلاس بیشترین اثر را دارد.'
        if recommendation == 'raise_attendance' else
        'نرخ قبولی در حد مطلوب است؛ روند فعلی را حفظ کنید.',
        '',
        '## داده',
        'شاخص‌ها از ستون‌های حضور و نمرهٔ نهایی همان جدول ورودی محاسبه شده‌اند.',
    ])
    Path('report.md').write_text(report, encoding='utf-8')
    return {'students': len(records), 'mean_final': r3(mean(final)), 'pass_rate': r3(pass_rate),
            'correlation_attendance_final': r3(correlation), 'recommendation': recommendation}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
