import json
from collections import Counter
from pathlib import Path
import numpy as np


def solve(data):
    features, target = data['features'], data['target']
    train, test = data['train'], data['test']

    def value(row, name):
        try:
            return float(row.get(name, 0) or 0)
        except (ValueError, TypeError):
            return 0.0

    x = np.asarray([[value(row, name) for name in features] for row in train])
    xt = np.asarray([[value(row, name) for name in features] for row in test])
    y = [row[target] for row in train]
    center = x.mean(0)
    scale = x.std(0)
    scale[scale == 0] = 1
    xs = (x - center) / scale
    xts = (xt - center) / scale
    classes = sorted(set(y), key=lambda v: float(v))
    # Two weak learners: a nearest-centroid vote and a k-nearest-neighbour vote.
    centroids = np.asarray([xs[[i for i, label in enumerate(y) if label == cls]].mean(0) for cls in classes])
    predictions = []
    for row in xts:
        centroid_vote = classes[int(np.argmin(((centroids - row) ** 2).sum(1)))]
        distances = ((xs - row) ** 2).sum(1)
        nearest = np.argsort(distances)[:9]
        neighbour_vote = Counter(y[i] for i in nearest).most_common(1)[0][0]
        predictions.append(centroid_vote if centroid_vote == neighbour_vote else neighbour_vote)
    return {'predictions': predictions}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
