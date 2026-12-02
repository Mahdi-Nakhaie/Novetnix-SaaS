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


def mean(values):
    return sum(values) / len(values) if values else 0.0


def solve(data):
    records = list(csv.DictReader(io.StringIO(data['csv'])))
    if not records:
        return {'error': 'empty_data'}

    def band(value):
        return '<15' if value < 15 else ('15-22' if value <= 22 else '>22')

    groups = {}
    for record in records:
        groups.setdefault(band(num(record['rate'])), []).append(int(record['default']))
    rates = {k: r3(mean(v)) for k, v in sorted(groups.items())}
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ax.bar(list(rates), list(rates.values()), color='#b5452f')
    ax.set_title('Default rate by interest band')
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    return {'loans': len(records), 'default_rate': r3(mean([int(r['default']) for r in records])),
            'by_rate_band': rates, 'average_amount': r3(mean([num(r['amount']) for r in records]))}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
