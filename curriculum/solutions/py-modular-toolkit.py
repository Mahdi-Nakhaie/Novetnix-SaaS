import json
from pathlib import Path


def r3(value):
    return round(float(value) + 0.0, 3)


def solve(data):
    records = data['records']
    if any(float(record['amount']) < 0 for record in records):
        return {'error': 'invalid_amount'}
    by_region = {}
    for record in records:
        by_region[record['region']] = by_region.get(record['region'], 0.0) + float(record['amount'])
    total = sum(by_region.values())
    top = sorted(by_region.items(), key=lambda item: (-item[1], item[0]))[0][0] if by_region else ''
    return {'count': len(records), 'total': r3(total),
            'by_region': {k: r3(v) for k, v in sorted(by_region.items())}, 'top_region': top}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
