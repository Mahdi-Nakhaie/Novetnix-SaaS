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
    spend, orders = {}, {}
    for record in records:
        spend[record['customer_id']] = spend.get(record['customer_id'], 0.0) + num(record['amount'])
        orders[record['customer_id']] = orders.get(record['customer_id'], 0) + 1
    revenue = sum(spend.values())
    top = sorted(spend.items(), key=lambda item: (-item[1], int(item[0])))[0][0]
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ax.hist(list(spend.values()), bins=12, color='#4b6fae')
    ax.set_title('Spend per customer')
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    return {'customers': len(spend), 'orders': len(records), 'revenue': r3(revenue),
            'average_order': r3(revenue / len(records)), 'top_customer': int(top),
            'repeat_customers': sum(1 for count in orders.values() if count > 1)}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
