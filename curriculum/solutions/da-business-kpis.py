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
    spend = sum(num(r['spend']) for r in records)
    conversions = sum(int(r['conversions']) for r in records)
    by_channel = {}
    for record in records:
        spend_c, conversions_c = by_channel.get(record['channel'], (0.0, 0))
        by_channel[record['channel']] = (spend_c + num(record['spend']), conversions_c + int(record['conversions']))
    costs = {k: r3(v[0] / v[1] if v[1] else 0) for k, v in sorted(by_channel.items())}
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ax.bar(list(costs), list(costs.values()), color='#4b6fae')
    ax.set_title('Cost per conversion by channel')
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    return {'campaigns': len(records), 'spend': r3(spend), 'conversions': conversions,
            'cost_per_conversion': r3(spend / conversions if conversions else 0),
            'by_channel': costs}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
