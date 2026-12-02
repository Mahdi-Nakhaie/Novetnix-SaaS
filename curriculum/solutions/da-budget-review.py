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
    income = sum(num(r['amount']) for r in records if r['kind'] == 'income')
    expense = sum(num(r['amount']) for r in records if r['kind'] == 'expense')
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ax.bar(['income', 'expense'], [income, expense], color=['#2f8f5f', '#b5452f'])
    ax.set_title('Budget review')
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    return {'income': r3(income), 'expense': r3(expense), 'balance': r3(income - expense),
            'savings_rate': r3((income - expense) / income if income else 0)}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
