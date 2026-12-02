import json
import math
import re
from pathlib import Path
import numpy as np


def kmeans(x, k, seed=0):
    rng = np.random.default_rng(seed)
    centroids = [x[rng.integers(len(x))]]
    while len(centroids) < k:
        distances = np.min([((x - c) ** 2).sum(1) for c in centroids], axis=0)
        total = distances.sum()
        index = int(rng.choice(len(x), p=distances / total)) if total else int(rng.integers(len(x)))
        centroids.append(x[index])
    centroids = np.asarray(centroids)
    labels = np.zeros(len(x), dtype=int)
    for _ in range(50):
        labels = np.argmin(((x[:, None, :] - centroids[None, :, :]) ** 2).sum(2), axis=1)
        moved = np.asarray([x[labels == i].mean(0) if (labels == i).any() else centroids[i] for i in range(k)])
        if np.allclose(moved, centroids):
            break
        centroids = moved
    return labels


def solve(data):
    rows = data['data']
    documents = [re.findall(r'[a-z0-9]+', str(row['text']).lower()) for row in rows]
    vocabulary = sorted({word for document in documents for word in document})
    index = {word: i for i, word in enumerate(vocabulary)}
    frequency = np.zeros(len(vocabulary))
    for document in documents:
        for word in document:
            frequency[index[word]] += 1
    idf = np.log((1 + len(documents)) / (1 + frequency)) + 1
    x = np.zeros((len(documents), len(vocabulary)))
    for row, document in enumerate(documents):
        for word in document:
            x[row, index[word]] += 1
        x[row] *= idf
        norm = np.linalg.norm(x[row])
        if norm:
            x[row] /= norm
    best = None
    for seed in range(8):
        labels = kmeans(x, int(data['k']), seed)
        if best is None or len(set(labels.tolist())) > len(set(best.tolist())):
            best = labels
    return {'predictions': [int(v) for v in best]}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
