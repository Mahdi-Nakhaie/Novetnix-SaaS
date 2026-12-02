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


def pearson(xs, ys):
    n = len(xs)
    if n < 2:
        return 0.0
    mx, my = mean(xs), mean(ys)
    numerator = sum((x - mx) * (y - my) for x, y in zip(xs, ys))
    denominator = math.sqrt(sum((x - mx) ** 2 for x in xs) * sum((y - my) ** 2 for y in ys))
    return numerator / denominator if denominator else 0.0


def solve(data):
    records = list(csv.DictReader(io.StringIO(data['csv'])))
    if not records:
        return {'error': 'empty_data'}
    fields = ['age', 'distance', 'stores', 'price']
    matrix = {}
    for left in fields:
        matrix[left] = {right: r3(pearson([num(r[left]) for r in records], [num(r[right]) for r in records]))
                        for right in fields}
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    image = ax.imshow([[matrix[a][b] for b in fields] for a in fields], cmap='coolwarm', vmin=-1, vmax=1)
    ax.set_xticks(range(len(fields)), fields)
    ax.set_yticks(range(len(fields)), fields)
    fig.colorbar(image, ax=ax)
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    return {'features': fields, 'correlation': matrix}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
