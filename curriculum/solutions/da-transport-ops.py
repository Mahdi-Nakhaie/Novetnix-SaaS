import csv
import io
import json
from pathlib import Path

import matplotlib
matplotlib.use('Agg')
import matplotlib.pyplot as plt


def r3(value):
    return round(float(value) + 0.0, 3)


def num(value):
    try:
        return float(value)
    except (TypeError, ValueError):
        return 0.0


def mean(values):
    return sum(values) / len(values) if values else 0.0


def solve(data):
    records = list(csv.DictReader(io.StringIO(data['csv'])))
    if not records:
        return {'error': 'empty_data'}
    by_hour = {}
    for record in records:
        by_hour.setdefault(int(record['hour']), []).append(num(record['vehicles']))
    profile = {str(h): r3(mean(v)) for h, v in sorted(by_hour.items())}
    peak = max(profile.items(), key=lambda item: (item[1], item[0]))[0]
    dry = [num(r['vehicles']) for r in records if num(r['rain_mm']) == 0]
    wet = [num(r['vehicles']) for r in records if num(r['rain_mm']) > 0]
    fig, ax = plt.subplots(figsize=(6.4, 4.8))
    ax.bar(list(profile), list(profile.values()), color='#2f6f9f')
    ax.set_title('Vehicles by hour')
    fig.tight_layout()
    fig.savefig('chart.png', dpi=100)
    plt.close(fig)
    return {'records': len(records), 'by_hour': profile, 'peak_hour': int(peak),
            'rain_effect': r3(mean(dry) - mean(wet) if dry and wet else 0)}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, ensure_ascii=False, allow_nan=False))
    print(result)
