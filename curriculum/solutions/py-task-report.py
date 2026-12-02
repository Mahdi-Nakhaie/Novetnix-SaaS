import json
from pathlib import Path


def solve(data):
    tasks = data['tasks']
    if any(not isinstance(t.get('title'), str) or not isinstance(t.get('days_left'), int) for t in tasks):
        return {'error': 'invalid_task'}
    done = [t for t in tasks if t['done']]
    return {'total': len(tasks), 'done': len(done), 'open': len(tasks) - len(done),
            'overdue': [t['title'] for t in tasks if not t['done'] and t['days_left'] < 0]}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
