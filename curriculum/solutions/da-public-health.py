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
        return '<30' if value < 30 else ('30-50' if value <= 50 else '>50')

    groups = {}
    for record in records:
        groups.setdefault(band(num(record['age'])), []).append(int(record['risk']))
    rates = {k: r3(mean(v)) for k, v in sorted(groups.items())}
    highest = sorted(rates.items(), key=lambda item: (-item[1], item[0]))[0][0]
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ax.bar(list(rates), list(rates.values()), color='#b5452f')
    ax.set_title('Risk rate by age band')
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    return {'patients': len(records), 'risk_rate': r3(mean([int(r['risk']) for r in records])),
            'by_age_band': rates, 'highest_band': highest}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
