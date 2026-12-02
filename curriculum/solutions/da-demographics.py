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
    population = sum(int(r['population']) for r in records)
    literacy = sum(int(r['population']) * num(r['literacy_rate']) for r in records) / population
    income = sum(int(r['population']) * num(r['income_index']) for r in records) / population
    top = sorted(records, key=lambda r: (-int(r['population']), r['region_id']))[0]['region_id']
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ordered = sorted(records, key=lambda r: -int(r['population']))
    ax.bar([r['region_id'] for r in ordered], [int(r['population']) for r in ordered], color='#4b6fae')
    ax.set_title('Population by region')
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    return {'regions': len(records), 'population': population, 'weighted_literacy': r3(literacy),
            'weighted_income': r3(income), 'top_region': top}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
