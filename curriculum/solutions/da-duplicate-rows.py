import csv
import io
import json
from pathlib import Path


def solve(data):
    reader = csv.DictReader(io.StringIO(data['csv']))
    records = list(reader)
    fields = reader.fieldnames or []
    if not records:
        return {'error': 'empty_data'}
    seen, kept = set(), []
    for record in records:
        key = tuple(record[field] for field in fields)
        if key not in seen:
            seen.add(key)
            kept.append(record)
    stream = io.StringIO(newline='')
    writer = csv.DictWriter(stream, fieldnames=fields)
    writer.writeheader()
    writer.writerows(kept)
    Path('cleaned.csv').write_text(stream.getvalue(), encoding='utf-8')
    return {'rows_before': len(records), 'duplicates_removed': len(records) - len(kept), 'rows_after': len(kept)}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
