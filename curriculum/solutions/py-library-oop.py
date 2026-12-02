import json
from pathlib import Path


def r3(value):
    return round(float(value) + 0.0, 3)


def solve(data):
    grace = int(data.get('grace', 7))
    fines, total, overdue = {}, 0.0, 0
    for loan in data['loans']:
        days = loan['days_out']
        if not isinstance(days, int) or days < 0:
            return {'error': 'invalid_days'}
        fine = r3(max(0, days - grace) * float(loan['daily_fine']))
        fines[loan['book']] = fine
        total += fine
        overdue += 1 if days > grace else 0
    return {'fines': fines, 'total': r3(total), 'overdue': overdue}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
