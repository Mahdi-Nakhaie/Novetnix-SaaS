import json
import re
from pathlib import Path


def solve(data):
    terms = re.findall(r'[a-z0-9]+', str(data.get('query', '')).lower())
    scored = []
    for document in data['documents']:
        words = re.findall(r'[a-z0-9]+', str(document['text']).lower())
        score = sum(words.count(term) for term in set(terms))
        if score:
            scored.append({'id': document['id'], 'score': score})
    scored.sort(key=lambda item: (-item['score'], item['id']))
    return {'matches': scored, 'total': len(scored)}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
