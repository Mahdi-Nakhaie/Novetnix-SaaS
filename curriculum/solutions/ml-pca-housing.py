import json
from pathlib import Path
import numpy as np


def solve(data):
    rows = data['data']
    features = list(data['features'])
    x = np.asarray([[float(row[name]) for name in features] for row in rows])
    centre = x.mean(0)
    scale = x.std(0)
    scale[scale == 0] = 1
    standard = (x - centre) / scale
    covariance = np.cov(standard, rowvar=False)
    values, vectors = np.linalg.eigh(covariance)
    order = np.argsort(values)[::-1]
    values, vectors = values[order], vectors[:, order]
    components = vectors[:, :int(data['components'])].T
    explained = (values[:int(data['components'])] / values.sum()).tolist()
    return {'components': components.tolist(), 'explained': explained}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
