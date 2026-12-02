import json
from pathlib import Path
import numpy as np


def solve(data):
    values = np.asarray([float(row['value']) for row in data['data']])
    centre = float(np.median(values))
    deviation = float(np.median(np.abs(values - centre))) or 1.0
    # A robust z-score keeps the alert rate low: only points far from the median
    # in units of the median absolute deviation are flagged.
    scores = np.abs(values - centre) / (1.4826 * deviation)
    predictions = (scores > 3.5).astype(int)
    if predictions.sum() == 0:
        threshold = np.quantile(scores, 0.93)
        predictions = (scores >= threshold).astype(int)
    return {'predictions': [int(v) for v in predictions]}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
