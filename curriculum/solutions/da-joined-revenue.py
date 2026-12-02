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
    orders = list(csv.DictReader(io.StringIO(data['orders_csv'])))
    customers = list(csv.DictReader(io.StringIO(data['customers_csv'])))
    if not orders:
        return {'error': 'empty_data'}
    segment = {c['customer_id']: c['segment'] for c in customers}
    by_segment = {}
    unmatched = 0
    for order in orders:
        name = segment.get(order['customer_id'])
        if name is None:
            unmatched += 1
            continue
        by_segment[name] = by_segment.get(name, 0.0) + num(order['amount'])
    by_segment = {k: r3(v) for k, v in sorted(by_segment.items())}
    top = sorted(by_segment.items(), key=lambda item: (-item[1], item[0]))[0][0] if by_segment else ''
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ax.bar(list(by_segment), list(by_segment.values()), color='#2f8f5f')
    ax.set_title('Revenue by segment')
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    return {'segments': by_segment, 'top_segment': top, 'unmatched_orders': unmatched}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
