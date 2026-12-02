import json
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
    features = [name for name in rows[0]]
    x = np.asarray([[float(row[name]) for name in features] for row in rows])
    scale = x.std(0)
    scale[scale == 0] = 1
    best = None
    for seed in range(5):
        labels = kmeans(x / scale, int(data['k']), seed)
        if best is None or len(set(labels.tolist())) > len(set(best.tolist())):
            best = labels
    return {'predictions': [int(v) for v in best]}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
