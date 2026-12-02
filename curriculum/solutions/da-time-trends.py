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
    if len(records) < 8:
        return {'error': 'insufficient_data'}
    values = [num(r['consumption']) for r in records]
    window = [r3(mean(values[i:i + 7])) for i in range(5)]
    half = len(values) // 2
    trend = 'up' if mean(values[half:]) >= mean(values[:half]) else 'down'
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ax.plot(values, color='#2f6f9f', linewidth=1)
    ax.plot(range(6, 6 + len(window)), window, color='#b5452f', linewidth=2)
    ax.set_title('Consumption and 7-day moving average')
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    return {'days': len(records), 'mean_consumption': r3(mean(values)), 'trend': trend,
            'moving_average_7': window}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
