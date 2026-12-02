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

    # Only the labelled part of the training split carries the answer; the rest
    # is unlabelled and is used to place the clusters, not to vote.
    labelled = [row for row in train if row.get(target) is not None]
    unlabelled = [row for row in train if row.get(target) is None]
    x = np.asarray([[value(row, name) for name in features] for row in train])
    xt = np.asarray([[value(row, name) for name in features] for row in test])
    scale = x.std(0)
    scale[scale == 0] = 1
    xs = x / scale
    xts = xt / scale
    labels = [row[target] for row in labelled]
    classes = sorted(set(labels), key=lambda v: float(v))
    # Seed one centroid per class from the labelled rows, then refine with all
    # training rows so the unlabelled majority shapes the boundary too.
    centroids = np.asarray([np.mean([xs[train.index(row)] for row in labelled if row[target] == label], axis=0)
                            for label in classes])
    for _ in range(25):
        assignment = np.argmin(((xs[:, None, :] - centroids[None, :, :]) ** 2).sum(2), axis=1)
        moved = []
        for index in range(len(classes)):
            members = xs[assignment == index]
            moved.append(members.mean(0) if len(members) else centroids[index])
        centroids = np.asarray(moved)
    predictions = []
    for row in xts:
        nearest = int(np.argmin(((centroids - row) ** 2).sum(1)))
        predictions.append(classes[nearest])
    return {'predictions': predictions}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
