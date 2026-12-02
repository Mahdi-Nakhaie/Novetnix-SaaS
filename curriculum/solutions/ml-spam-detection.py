import json
import re
from collections import Counter
from pathlib import Path


def tokens(text):
    return re.findall(r'[a-z0-9]+', str(text).lower())


def solve(data):
    target = data['target']
    train, test = data['train'], data['test']
    vocabulary = {}
    for row in train:
        for word in tokens(row['text']):
            vocabulary.setdefault(word, len(vocabulary))

    def vector(text):
        counts = [0.0] * len(vocabulary)
        for word in tokens(text):
            index = vocabulary.get(word)
            if index is not None:
                counts[index] += 1.0
        return counts

    x = [vector(row['text']) for row in train]
    y = [row[target] for row in train]
    predictions = []
    for row in test:
        query = vector(row['text'])
        scores = []
        for index, counts in enumerate(x):
            dot = sum(a * b for a, b in zip(query, counts))
            norm = (sum(a * a for a in query) ** 0.5) * (sum(b * b for b in counts) ** 0.5)
            scores.append(dot / norm if norm else 0.0)
        nearest = sorted(range(len(x)), key=lambda i: -scores[i])[:7]
        predictions.append(Counter(y[i] for i in nearest).most_common(1)[0][0])
    return {'predictions': predictions}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
