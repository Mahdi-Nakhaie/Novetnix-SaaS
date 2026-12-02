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


def quantile(values, fraction):
    ordered = sorted(values)
    if not ordered:
        return 0.0
    position = (len(ordered) - 1) * fraction
    low = int(math.floor(position))
    high = min(low + 1, len(ordered) - 1)
    return ordered[low] + (ordered[high] - ordered[low]) * (position - low)


def solve(data):
    records = list(csv.DictReader(io.StringIO(data['csv'])))
    if not records:
        return {'error': 'empty_data'}
    values = [num(r['value']) for r in records]
    q1, q3 = quantile(values, 0.25), quantile(values, 0.75)
    spread = q3 - q1
    low, high = q1 - 1.5 * spread, q3 + 1.5 * spread
    flags = [i for i, v in enumerate(values) if v < low or v > high]
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ax.plot(values, color='#2f6f9f', linewidth=1)
    for index in flags:
        ax.scatter([index], [values[index]], color='#b5452f')
    ax.axhline(low, color='#888', linestyle='--')
    ax.axhline(high, color='#888', linestyle='--')
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    return {'points': len(values), 'outliers': len(flags), 'lower_fence': r3(low),
            'upper_fence': r3(high), 'outlier_indices': flags[:5]}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
