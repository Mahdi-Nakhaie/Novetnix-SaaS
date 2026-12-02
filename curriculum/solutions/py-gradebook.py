import json
from pathlib import Path


def r3(value):
    return round(float(value) + 0.0, 3)


def solve(data):
    students, weights = data['students'], data['weights']
    if not students:
        return {'error': 'empty_students'}
    if r3(float(weights['homework']) + float(weights['exam'])) != 1.0:
        return {'error': 'invalid_weights'}
    final = {}
    for student in students:
        homework, exam = float(student['homework']), float(student['exam'])
        if not 0 <= homework <= 20 or not 0 <= exam <= 20:
            return {'error': 'invalid_score'}
        final[student['name']] = r3(homework * float(weights['homework']) + exam * float(weights['exam']))
    top = sorted(final.items(), key=lambda item: (-item[1], item[0]))[0][0]
    return {'final': final, 'top': top, 'average': r3(sum(final.values()) / len(final))}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
