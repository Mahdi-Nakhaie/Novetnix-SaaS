import csv
import io
import json
from pathlib import Path


def r3(value):
    return round(float(value) + 0.0, 3)


def solve(data):
    reader = csv.DictReader(io.StringIO(data['csv']))
    records = list(reader)
    index, columns, value = data['index'], data['columns'], data['value']
    for column in (index, columns, value):
        if column not in (reader.fieldnames or []):
            return {'error': 'missing_column'}
    pivot = {}
    for record in records:
        inner = pivot.setdefault(record[index], {})
        inner[record[columns]] = inner.get(record[columns], 0.0) + float(record[value])
    return {'pivot': {k: {c: r3(v) for c, v in sorted(inner.items())} for k, inner in sorted(pivot.items())}}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
