import json
from collections import Counter
from pathlib import Path


def solve(data):
    baskets = data['baskets']
    minimum = float(data['min_support'])
    pairs = Counter()
    for basket in baskets:
        for left in basket:
            for right in basket:
                if left != right:
                    pairs[(left, right)] += 1
    total = len(baskets)
    antecedent_counts = Counter()
    for basket in baskets:
        for item in set(basket):
            antecedent_counts[item] += 1
    rules = []
    for (antecedent, consequent), count in pairs.items():
        support = count / total if total else 0.0
        if support + 1e-12 < minimum:
            continue
        rules.append({'antecedent': antecedent, 'consequent': consequent,
                      'support': round(support, 3),
                      'confidence': round(count / antecedent_counts[antecedent], 3)})
    rules.sort(key=lambda rule: (-rule['support'], -rule['confidence'], rule['antecedent'], rule['consequent']))
    return {'rules': rules}


if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
