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


def median(values):
    ordered = sorted(values)
    if not ordered:
        return 0.0
    middle = len(ordered) // 2
    return ordered[middle] if len(ordered) % 2 else (ordered[middle - 1] + ordered[middle]) / 2


def stdev(values):
    if len(values) < 2:
        return 0.0
    centre = mean(values)
    return math.sqrt(sum((v - centre) ** 2 for v in values) / (len(values) - 1))


def solve(data):
    records = list(csv.DictReader(io.StringIO(data['csv'])))
    if not records:
        return {'error': 'empty_data'}
    columns = {}
    for field in ('level', 'salary', 'tenure'):
        values = [num(r[field]) for r in records]
        columns[field] = {'mean': r3(mean(values)), 'median': r3(median(values)), 'std': r3(stdev(values))}
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ax.boxplot([[num(r[field]) for r in records] for field in ('level', 'salary', 'tenure')], positions=[1, 2, 3])
    ax.set_xticks([1, 2, 3], ['level', 'salary', 'tenure'])
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    return {'count': len(records), 'columns': columns}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
