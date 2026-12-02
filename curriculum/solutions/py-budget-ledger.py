import json
from pathlib import Path


def r3(value):
    return round(float(value) + 0.0, 3)


def solve(data):
    income = expense = 0.0
    by_category = {}
    for entry in data['entries']:
        kind, amount = entry['kind'], float(entry['amount'])
        if kind not in ('income', 'expense'):
            return {'error': 'invalid_kind'}
        if kind == 'income':
            income += amount
            by_category[entry['category']] = by_category.get(entry['category'], 0.0) + amount
        else:
            expense += amount
            by_category[entry['category']] = by_category.get(entry['category'], 0.0) - amount
    return {'income': r3(income), 'expense': r3(expense), 'balance': r3(income - expense),
            'by_category': {k: r3(v) for k, v in by_category.items()}}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
