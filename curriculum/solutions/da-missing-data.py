import csv
import io
import json
from pathlib import Path


def r3(value):
    return round(float(value) + 0.0, 3)


def num(value):
    try:
        return float(value)
    except (TypeError, ValueError):
        return 0.0


def is_number(value):
    try:
        float(value)
        return True
    except (TypeError, ValueError):
        return False


def mean(values):
    return sum(values) / len(values) if values else 0.0


def solve(data):
    records = list(csv.DictReader(io.StringIO(data['csv'])))
    if not records:
        return {'error': 'empty_data'}
    fields = list(records[0])
    numeric = [field for field in fields if field != 'order_id'
               and all(is_number(r[field]) for r in records if r[field].strip() != '')]
    missing = sum(1 for r in records for field in numeric if r[field].strip() == '')
    filled = {}
    for field in numeric:
        present = [num(r[field]) for r in records if r[field].strip() != '']
        if not present:
            return {'error': 'all_missing'}
        filled[field] = r3(mean(present))
        for record in records:
            if record[field].strip() == '':
                record[field] = str(filled[field])
    stream = io.StringIO(newline='')
    writer = csv.DictWriter(stream, fieldnames=fields)
    writer.writeheader()
    writer.writerows(records)
    Path('cleaned.csv').write_text(stream.getvalue(), encoding='utf-8')
    return {'missing_before': missing, 'filled': filled, 'missing_after': 0}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
