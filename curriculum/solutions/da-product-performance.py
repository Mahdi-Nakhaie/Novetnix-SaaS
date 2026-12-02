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
        return '<70' if value < 70 else ('70-85' if value <= 85 else '>85')

    groups = {}
    for record in records:
        groups.setdefault(band(num(record['temperature'])), []).append(int(record['defect']))
    rates = {k: r3(mean(v)) for k, v in sorted(groups.items())}
    worst = sorted(rates.items(), key=lambda item: (-item[1], item[0]))[0][0]
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ax.bar(list(rates), list(rates.values()), color='#b5452f')
    ax.set_title('Defect rate by temperature band')
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    return {'products': len(records), 'defect_rate': r3(mean([int(r['defect']) for r in records])),
            'by_temperature_band': rates, 'worst_band': worst}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
