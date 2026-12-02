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


def mean(values):
    return sum(values) / len(values) if values else 0.0


def stdev(values):
    if len(values) < 2:
        return 0.0
    centre = mean(values)
    return math.sqrt(sum((v - centre) ** 2 for v in values) / (len(values) - 1))


def solve(data):
    records = list(csv.DictReader(io.StringIO(data['csv'])))
    if not records:
        return {'error': 'empty_data'}
    values = [num(r['final_score']) for r in records]
    low, high = min(values), max(values)
    span = (high - low) or 1.0
    counts = [0] * 5
    for value in values:
        counts[min(4, int((value - low) / span * 5))] += 1
    centre = mean(values)
    spread = stdev(values)
    skew = 0.0 if not spread else mean([((v - centre) / spread) ** 3 for v in values])
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ax.bar(range(5), counts, color='#4b6fae')
    ax.set_title('Score distribution')
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    return {'bins': 5, 'counts': counts, 'mean': r3(centre), 'skew': r3(skew)}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
