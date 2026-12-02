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
    records = list(csv.DictReader(io.StringIO(data['csv'])))
    if not records:
        return {'error': 'empty_data'}
    revenue = sum(num(r['revenue']) for r in records)
    orders = sum(int(r['orders']) for r in records)
    by_region = {}
    for record in records:
        by_region[record['region']] = by_region.get(record['region'], 0.0) + num(record['revenue'])
    by_region = {k: r3(v) for k, v in sorted(by_region.items())}
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ax.bar(list(by_region), list(by_region.values()), color='#2f6f9f')
    ax.set_title('Revenue by region')
    ax.set_ylabel('Revenue')
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    return {'stores': len(records), 'revenue': r3(revenue), 'orders': orders,
            'average_order': r3(revenue / orders), 'by_region': by_region}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
