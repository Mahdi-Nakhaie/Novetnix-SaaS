import json
from pathlib import Path


def solve(data):
    reorder, expiring, healthy = [], [], 0
    for item in data['items']:
        if int(item['stock']) < 0:
            return {'error': 'invalid_stock'}
        if int(item['stock']) <= int(item['reorder_point']):
            reorder.append(item['sku'])
        if 0 < int(item['days_to_expiry']) <= 7:
            expiring.append(item['sku'])
        if int(item['stock']) > int(item['reorder_point']) and int(item['days_to_expiry']) > 7:
            healthy += 1
    return {'reorder': sorted(reorder), 'expiring': sorted(expiring), 'healthy': healthy}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
