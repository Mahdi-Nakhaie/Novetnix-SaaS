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


def silhouette(x, labels):
    groups = {label: x[labels == label] for label in set(labels.tolist())}
    if len(groups) < 2:
        return -1.0
    scores = []
    for row, label in zip(x, labels.tolist()):
        own = groups[label]
        if len(own) < 2:
            scores.append(0.0)
            continue
        a = np.sqrt(((own - row) ** 2).sum(1)).sum() / (len(own) - 1)
        b = min(np.sqrt(((members - row) ** 2).sum(1)).mean() for name, members in groups.items() if name != label)
        scores.append((b - a) / max(a, b) if max(a, b) else 0.0)
    return float(np.mean(scores))


def solve(data):
    rows = data['data']
    features = list(rows[0])
    x = np.asarray([[float(row[name]) for name in features] for row in rows])
    scale = x.std(0)
    scale[scale == 0] = 1
    x = x / scale
    best, best_score = None, -2.0
    for k in range(2, 6):
        for seed in range(5):
            labels = kmeans(x, k, seed)
            counts = np.bincount(labels)
            if (counts[counts > 0] / len(labels)).min() < 0.05:
                continue
            score = silhouette(x, labels)
            if score > best_score:
                best, best_score = labels, score
    if best is None:
        best = kmeans(x, 2, 0)
    return {'predictions': [int(v) for v in best]}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
