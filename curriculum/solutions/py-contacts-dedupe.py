import json
import re
from pathlib import Path


def solve(data):
    contacts = data['contacts']
    if any(not isinstance(c.get('phone'), str) or not c.get('phone').strip() for c in contacts):
        return {'error': 'invalid_contact'}
    seen, unique, duplicates = set(), [], 0
    for contact in contacts:
        phone = re.sub(r'\D', '', contact['phone'])
        if phone in seen:
            duplicates += 1
            continue
        seen.add(phone)
        unique.append({'name': contact['name'], 'phone': phone})
    return {'unique': unique, 'duplicates': duplicates}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
