import csv
import io
import json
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


def solve(data):
    reader = csv.DictReader(io.StringIO(data['csv']))
    records = list(reader)
    fields = reader.fieldnames or []
    if not records:
        return {'error': 'empty_data'}
    seen, clean = set(), []
    for record in records:
        key = tuple(record[field] for field in fields)
        if key in seen or any(record[field].strip() == '' for field in fields):
            continue
        seen.add(key)
        clean.append(record)
    if not clean:
        return {'error': 'empty_after_clean'}
    revenue = sum(num(r['amount']) for r in clean)
    by_weekday = {}
    for record in clean:
        by_weekday[record['weekday']] = by_weekday.get(record['weekday'], 0.0) + num(record['amount'])
    top = sorted(by_weekday.items(), key=lambda item: (-item[1], item[0]))[0][0]
    stream = io.StringIO(newline='')
    writer = csv.DictWriter(stream, fieldnames=fields)
    writer.writeheader()
    writer.writerows(clean)
    Path('cleaned.csv').write_text(stream.getvalue(), encoding='utf-8')
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ordered = sorted(by_weekday.items())
    ax.bar([k for k, _ in ordered], [v for _, v in ordered], color='#2f8f5f')
    ax.set_title('Revenue by weekday')
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    report = '\n'.join([
        '# گزارش پایان‌به‌پایان فروش',
        '',
        '## پاک‌سازی',
        f'- سطرهای خام: {len(records)}',
        f'- سطرهای تمیز: {len(clean)}',
        '- سطرهای تکراری و سطرهای دارای خانهٔ خالی حذف شدند.',
        '',
        '## شاخص‌ها',
        f'- درآمد کل: {r3(revenue)}',
        f'- میانگین سفارش: {r3(revenue / len(clean))}',
        f'- پرترافیک‌ترین روز: {top}',
        '',
        '## خروجی',
        'فایل cleaned.csv دادهٔ پاک‌شده و chart.png توزیع درآمد را نشان می‌دهد.',
    ])
    Path('report.md').write_text(report, encoding='utf-8')
    return {'raw_rows': len(records), 'clean_rows': len(clean), 'revenue': r3(revenue),
            'top_weekday': top, 'average_order': r3(revenue / len(clean))}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
