import json
import re
from pathlib import Path


def r3(value):
    return round(float(value) + 0.0, 3)


def solve(data):
    words = re.findall(r'[a-z0-9]+', str(data.get('text', '')).lower())
    lengths = [len(w) for w in words]
    return {'words': len(words), 'unique': len(set(words)),
            'longest': max(lengths, default=0),
            'average_length': r3(sum(lengths) / len(lengths) if lengths else 0)}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
