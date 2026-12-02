"""Assessment inputs for the second wave of catalogue projects.

The grader must stay dependency-free: it runs on the host interpreter, not in
the sandbox image, so every expected answer here is computed with the standard
library. Each builder receives a seeded `random.Random`, so the same project id
always produces the same splits and the same expected answers.

Two rules shape this module:

* The payload is the only thing the sandbox sees. Anything used to judge an
  answer — held-out labels, thresholds, the true top rule — lives in `expected`
  and never enters `request.json`.
* An unsupervised project is never handed its labels. Where a label column
  exists it is carried in `expected` for an independent score only, which is
  why `docs.csv` keeps its `topic` column out of the payload.
"""
import base64
import csv
import copy
import io
import json
import math
import re
import struct
import zlib
from collections import Counter, defaultdict
from pathlib import Path

ROOT = Path(__file__).resolve().parent
DATA = ROOT / 'data'


# ── shared helpers ──────────────────────────────────────────────────────────
def r3(value):
    return round(float(value) + 0.0, 3)


def rows(name):
    return list(csv.DictReader(io.StringIO((DATA / name).read_text(encoding='utf-8'))))


def dump(records, fields=None):
    fields = fields or list(records[0])
    stream = io.StringIO(newline='')
    writer = csv.DictWriter(stream, fieldnames=fields)
    writer.writeheader()
    writer.writerows(records)
    return stream.getvalue()


def is_number(value):
    try:
        float(value)
        return True
    except (TypeError, ValueError):
        return False


def num(value):
    try:
        return float(value)
    except (TypeError, ValueError):
        return 0.0


def mean(values):
    return sum(values) / len(values) if values else 0.0


def median(values):
    ordered = sorted(values)
    if not ordered:
        return 0.0
    middle = len(ordered) // 2
    return ordered[middle] if len(ordered) % 2 else (ordered[middle - 1] + ordered[middle]) / 2


def stdev(values):
    if len(values) < 2:
        return 0.0
    centre = mean(values)
    return math.sqrt(sum((v - centre) ** 2 for v in values) / (len(values) - 1))


def pearson(xs, ys):
    n = len(xs)
    if n < 2:
        return 0.0
    mx, my = mean(xs), mean(ys)
    numerator = sum((x - mx) * (y - my) for x, y in zip(xs, ys))
    denominator = math.sqrt(sum((x - mx) ** 2 for x in xs) * sum((y - my) ** 2 for y in ys))
    return numerator / denominator if denominator else 0.0


def quantile(values, fraction):
    ordered = sorted(values)
    if not ordered:
        return 0.0
    position = (len(ordered) - 1) * fraction
    low = int(math.floor(position))
    high = min(low + 1, len(ordered) - 1)
    return ordered[low] + (ordered[high] - ordered[low]) * (position - low)


def sample(records, count, rng):
    pool = records.copy()
    rng.shuffle(pool)
    return pool[:count]


EXACT = {}
MODEL = {}
FAMILY = {}
ARTIFACTS = {}
CHECKS = {}
CLUSTERING = {}
ANOMALY = {}
PCA = {}
RULES = {}


def exact(key, family='exact', artifacts=None):
    def register(builder):
        EXACT[key] = builder
        FAMILY[key] = family
        # One check per declared criterion, in the order the catalogue lists
        # them, so the panel never shows a verdict against the wrong sentence.
        CHECKS[key] = ['shape', 'ordinary', 'boundary'] + (['artifact'] if artifacts else [])
        if artifacts:
            ARTIFACTS[key] = artifacts
        return builder
    return register


# ══ Python — twelve projects ═══════════════════════════════════════════════
@exact('py-task-report')
def _(rng):
    def truth(data):
        tasks = data['tasks']
        if any(not isinstance(t.get('title'), str) or not isinstance(t.get('days_left'), int) for t in tasks):
            return {'error': 'invalid_task'}
        done = [t for t in tasks if t['done']]
        return {'total': len(tasks), 'done': len(done), 'open': len(tasks) - len(done),
                'overdue': [t['title'] for t in tasks if not t['done'] and t['days_left'] < 0]}

    ordinary = {'tasks': [
        {'title': 'گزارش هفتگی', 'done': True, 'days_left': 2},
        {'title': 'بازبینی کد', 'done': False, 'days_left': -3},
        {'title': 'تمرین آرایه', 'done': False, 'days_left': 5},
        {'title': 'جلسهٔ تیم', 'done': False, 'days_left': -1},
    ]}
    return [(ordinary, truth(ordinary)),
            ({'tasks': []}, truth({'tasks': []})),
            ({'tasks': [{'title': 'x', 'done': False, 'days_left': 0}]}, truth({'tasks': [{'title': 'x', 'done': False, 'days_left': 0}]})),
            ({'tasks': [{'title': 'x', 'done': False}]}, truth({'tasks': [{'title': 'x', 'done': False}]}))]


@exact('py-text-insights')
def _(rng):
    def truth(data):
        words = re.findall(r'[a-z0-9]+', str(data.get('text', '')).lower())
        return {'words': len(words), 'unique': len(set(words)),
                'longest': max((len(w) for w in words), default=0),
                'average_length': r3(mean([len(w) for w in words]))}

    texts = ['The quick brown fox jumps over the lazy dog near the river',
             'data data science python pandas numpy',
             'one']
    return [(t if isinstance(t, dict) else {'text': t}, truth({'text': t})) for t in texts] + [
        ({'text': ''}, truth({'text': ''})),
        ({'text': '   '}, truth({'text': '   '}))]


@exact('py-contacts-dedupe')
def _(rng):
    def truth(data):
        contacts = data['contacts']
        if any(not isinstance(c.get('phone'), str) or not c.get('phone').strip() for c in contacts):
            return {'error': 'invalid_contact'}
        seen, unique, duplicates = set(), [], 0
        for contact in contacts:
            phone = re.sub(r'\D', '', contact['phone'])
            if phone in seen:
                duplicates += 1
                continue
            seen.add(phone)
            unique.append({'name': contact['name'], 'phone': phone})
        return {'unique': unique, 'duplicates': duplicates}

    ordinary = {'contacts': [
        {'name': 'سارا', 'phone': '0912 111 2233'},
        {'name': 'علی', 'phone': '09121112233'},
        {'name': 'مریم', 'phone': '(0935) 444-5566'},
        {'name': 'رضا', 'phone': '09354445566'},
    ]}
    return [(ordinary, truth(ordinary)),
            ({'contacts': []}, truth({'contacts': []})),
            ({'contacts': [{'name': 'x', 'phone': ''}]}, truth({'contacts': [{'name': 'x', 'phone': ''}]}))]


@exact('py-library-oop')
def _(rng):
    def truth(data):
        grace = int(data.get('grace', 7))
        fines, total, overdue = {}, 0.0, 0
        for loan in data['loans']:
            days = loan['days_out']
            if not isinstance(days, int) or days < 0:
                return {'error': 'invalid_days'}
            fine = r3(max(0, days - grace) * float(loan['daily_fine']))
            fines[loan['book']] = fine
            total += fine
            overdue += 1 if days > grace else 0
        return {'fines': fines, 'total': r3(total), 'overdue': overdue}

    ordinary = {'grace': 7, 'loans': [
        {'book': 'کیمیاگر', 'days_out': 10, 'daily_fine': 2000},
        {'book': 'شازده کوچولو', 'days_out': 7, 'daily_fine': 1500},
        {'book': 'بوف کور', 'days_out': 21, 'daily_fine': 1000},
    ]}
    return [(ordinary, truth(ordinary)),
            ({'grace': 7, 'loans': []}, truth({'grace': 7, 'loans': []})),
            ({'grace': 7, 'loans': [{'book': 'x', 'days_out': 0, 'daily_fine': 500}]},
             truth({'grace': 7, 'loans': [{'book': 'x', 'days_out': 0, 'daily_fine': 500}]})),
            ({'grace': 7, 'loans': [{'book': 'x', 'days_out': -2, 'daily_fine': 500}]},
             truth({'grace': 7, 'loans': [{'book': 'x', 'days_out': -2, 'daily_fine': 500}]}))]


@exact('py-budget-ledger')
def _(rng):
    def truth(data):
        income = expense = 0.0
        by_category = defaultdict(float)
        for entry in data['entries']:
            kind, amount = entry['kind'], float(entry['amount'])
            if kind not in ('income', 'expense'):
                return {'error': 'invalid_kind'}
            if kind == 'income':
                income += amount
                by_category[entry['category']] += amount
            else:
                expense += amount
                by_category[entry['category']] -= amount
        return {'income': r3(income), 'expense': r3(expense), 'balance': r3(income - expense),
                'by_category': {k: r3(v) for k, v in by_category.items()}}

    ordinary = {'entries': [
        {'kind': 'income', 'category': 'حقوق', 'amount': 1200},
        {'kind': 'expense', 'category': 'خانه', 'amount': 400},
        {'kind': 'expense', 'category': 'خانه', 'amount': 60},
        {'kind': 'income', 'category': 'پروژه', 'amount': 250},
    ]}
    return [(ordinary, truth(ordinary)),
            ({'entries': []}, truth({'entries': []})),
            ({'entries': [{'kind': 'expense', 'category': 'x', 'amount': 0}]},
             truth({'entries': [{'kind': 'expense', 'category': 'x', 'amount': 0}]})),
            ({'entries': [{'kind': 'transfer', 'category': 'x', 'amount': 5}]},
             truth({'entries': [{'kind': 'transfer', 'category': 'x', 'amount': 5}]}))]


@exact('py-inventory-alerts')
def _(rng):
    def truth(data):
        reorder, expiring, healthy = [], [], 0
        for item in data['items']:
            if int(item['stock']) < 0:
                return {'error': 'invalid_stock'}
            if int(item['stock']) <= int(item['reorder_point']):
                reorder.append(item['sku'])
            if 0 < int(item['days_to_expiry']) <= 7:
                expiring.append(item['sku'])
            if int(item['stock']) > int(item['reorder_point']) and int(item['days_to_expiry']) > 7:
                healthy += 1
        return {'reorder': sorted(reorder), 'expiring': sorted(expiring), 'healthy': healthy}

    ordinary = {'items': [
        {'sku': 'A-1', 'stock': 4, 'reorder_point': 10, 'days_to_expiry': 30},
        {'sku': 'B-2', 'stock': 40, 'reorder_point': 10, 'days_to_expiry': 3},
        {'sku': 'C-3', 'stock': 25, 'reorder_point': 5, 'days_to_expiry': 90},
        {'sku': 'D-4', 'stock': 5, 'reorder_point': 5, 'days_to_expiry': 7},
    ]}
    return [(ordinary, truth(ordinary)),
            ({'items': []}, truth({'items': []})),
            ({'items': [{'sku': 'z', 'stock': -1, 'reorder_point': 2, 'days_to_expiry': 1}]},
             truth({'items': [{'sku': 'z', 'stock': -1, 'reorder_point': 2, 'days_to_expiry': 1}]}))]


@exact('py-gradebook')
def _(rng):
    def truth(data):
        students, weights = data['students'], data['weights']
        if not students:
            return {'error': 'empty_students'}
        if r3(float(weights['homework']) + float(weights['exam'])) != 1.0:
            return {'error': 'invalid_weights'}
        final = {}
        for student in students:
            homework, exam = float(student['homework']), float(student['exam'])
            if not 0 <= homework <= 20 or not 0 <= exam <= 20:
                return {'error': 'invalid_score'}
            final[student['name']] = r3(homework * float(weights['homework']) + exam * float(weights['exam']))
        top = sorted(final.items(), key=lambda item: (-item[1], item[0]))[0][0]
        return {'final': final, 'top': top, 'average': r3(mean(list(final.values())))}

    ordinary = {'weights': {'homework': 0.4, 'exam': 0.6}, 'students': [
        {'name': 'سارا', 'homework': 18, 'exam': 16},
        {'name': 'علی', 'homework': 12, 'exam': 17},
        {'name': 'مریم', 'homework': 20, 'exam': 20},
    ]}
    return [(ordinary, truth(ordinary)),
            ({'weights': {'homework': 0.4, 'exam': 0.6}, 'students': []},
             truth({'weights': {'homework': 0.4, 'exam': 0.6}, 'students': []})),
            ({'weights': {'homework': 0.5, 'exam': 0.4}, 'students': [{'name': 'x', 'homework': 10, 'exam': 10}]},
             truth({'weights': {'homework': 0.5, 'exam': 0.4}, 'students': [{'name': 'x', 'homework': 10, 'exam': 10}]})),
            ({'weights': {'homework': 0.5, 'exam': 0.5}, 'students': [{'name': 'x', 'homework': 25, 'exam': 10}]},
             truth({'weights': {'homework': 0.5, 'exam': 0.5}, 'students': [{'name': 'x', 'homework': 25, 'exam': 10}]}))]


@exact('py-csv-pivot')
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        index, columns, value = data['index'], data['columns'], data['value']
        header = list(csv.DictReader(io.StringIO(data['csv'])).fieldnames or [])
        for column in (index, columns, value):
            if column not in header:
                return {'error': 'missing_column'}
        pivot = defaultdict(lambda: defaultdict(float))
        for record in records:
            pivot[record[index]][record[columns]] += float(record[value])
        return {'pivot': {k: {c: r3(v) for c, v in sorted(inner.items())} for k, inner in sorted(pivot.items())}}

    base = [{'region': 'north', 'month': '1', 'amount': 10}, {'region': 'north', 'month': '2', 'amount': 5},
            {'region': 'south', 'month': '1', 'amount': 7}, {'region': 'south', 'month': '1', 'amount': 3}]
    ordinary = {'csv': dump(base), 'index': 'region', 'columns': 'month', 'value': 'amount'}
    empty = {'csv': 'region,month,amount\n', 'index': 'region', 'columns': 'month', 'value': 'amount'}
    missing = {'csv': dump(base), 'index': 'region', 'columns': 'week', 'value': 'amount'}
    return [(ordinary, truth(ordinary)), (empty, truth(empty)), (missing, truth(missing))]


@exact('py-expression-engine')
def _(rng):
    def truth(data):
        tokens = re.findall(r'\d+\.?\d*|[()+\-*/]', str(data.get('expression', '')).replace(' ', ''))
        compact = str(data.get('expression', '')).replace(' ', '')
        if ''.join(tokens) != compact or not tokens:
            return {'error': 'invalid_expression'}
        position = [0]

        def peek():
            return tokens[position[0]] if position[0] < len(tokens) else None

        def take():
            position[0] += 1
            return tokens[position[0] - 1]

        def expression():
            value = term()
            while peek() in ('+', '-'):
                value = value + term() if take() == '+' else value - term()
            return value

        def term():
            value = factor()
            while peek() in ('*', '/'):
                operator = take()
                right = factor()
                if operator == '/' and right == 0:
                    raise ZeroDivisionError
                value = value * right if operator == '*' else value / right
            return value

        def factor():
            token = take()
            if token == '-':
                return -factor()
            if token == '(':
                value = expression()
                if take() != ')':
                    raise ValueError
                return value
            if token in ('+', ')', None):
                raise ValueError
            return float(token)

        try:
            value = expression()
        except ZeroDivisionError:
            return {'error': 'division_by_zero'}
        except (ValueError, IndexError):
            return {'error': 'invalid_expression'}
        if position[0] != len(tokens):
            return {'error': 'invalid_expression'}
        return {'value': r3(value)}

    return [({'expression': '3 + 4 * (2 - 1)'}, truth({'expression': '3 + 4 * (2 - 1)'})),
            ({'expression': '10 / 4 - -1'}, truth({'expression': '10 / 4 - -1'})),
            ({'expression': '1 / 0'}, truth({'expression': '1 / 0'})),
            ({'expression': '3 +'}, truth({'expression': '3 +'})),
            ({'expression': ''}, truth({'expression': ''}))]


@exact('py-local-index')
def _(rng):
    def truth(data):
        terms = re.findall(r'[a-z0-9]+', str(data.get('query', '')).lower())
        scored = []
        for document in data['documents']:
            words = re.findall(r'[a-z0-9]+', str(document['text']).lower())
            score = sum(words.count(term) for term in set(terms))
            if score:
                scored.append({'id': document['id'], 'score': score})
        scored.sort(key=lambda item: (-item['score'], item['id']))
        return {'matches': scored, 'total': len(scored)}

    documents = [{'id': 3, 'text': 'alpha beta gamma alpha'}, {'id': 1, 'text': 'beta only'},
                 {'id': 2, 'text': 'alpha delta'}]
    query = {'documents': documents, 'query': 'alpha beta'}
    empty = {'documents': documents, 'query': ''}
    return [(query, truth(query)), (empty, truth(empty)),
            ({'documents': [], 'query': 'alpha'}, truth({'documents': [], 'query': 'alpha'}))]


@exact('py-text-adventure')
def _(rng):
    def truth(data):
        # The simulation mutates the rooms it walks through, so it works on a
        # copy: the payload handed to the sandbox must stay exactly as written.
        rooms = copy.deepcopy(data['rooms'])
        if data['start'] not in rooms:
            return {'error': 'unknown_room'}
        room, inventory, steps = data['start'], [], 0
        for command in data['commands']:
            parts = command.strip().split()
            if not parts:
                continue
            if parts[0] == 'go' and len(parts) == 2 and parts[1] in rooms[room]['exits']:
                room = rooms[room]['exits'][parts[1]]
                steps += 1
            elif parts[0] == 'take' and len(parts) == 2 and parts[1] in rooms[room]['items']:
                rooms[room]['items'].remove(parts[1])
                inventory.append(parts[1])
                steps += 1
            elif parts[0] == 'drop' and len(parts) == 2 and parts[1] in inventory:
                inventory.remove(parts[1])
                rooms[room]['items'].append(parts[1])
                steps += 1
            elif parts[0] == 'look':
                steps += 1
        return {'final_room': room, 'inventory': inventory, 'steps': steps}

    def world():
        return {'start': 'hall', 'rooms': {
            'hall': {'description': 'تالار', 'exits': {'north': 'library'}, 'items': ['key']},
            'library': {'description': 'کتابخانه', 'exits': {'south': 'hall'}, 'items': ['book']}}}

    commands = ['take key', 'go north', 'take book', 'dance', 'go south', 'drop key', 'look']
    ordinary = world()
    ordinary['commands'] = commands
    empty = world()
    empty['commands'] = []
    unknown = world()
    unknown['start'] = 'cellar'
    unknown['commands'] = ['look']
    return [(ordinary, truth(ordinary)), (empty, truth(empty)), (unknown, truth(unknown))]


@exact('py-modular-toolkit')
def _(rng):
    def truth(data):
        records = data['records']
        if any(float(record['amount']) < 0 for record in records):
            return {'error': 'invalid_amount'}
        by_region = defaultdict(float)
        for record in records:
            by_region[record['region']] += float(record['amount'])
        total = sum(by_region.values())
        top = sorted(by_region.items(), key=lambda item: (-item[1], item[0]))[0][0] if by_region else ''
        return {'count': len(records), 'total': r3(total),
                'by_region': {k: r3(v) for k, v in sorted(by_region.items())}, 'top_region': top}

    ordinary = {'records': [{'name': 'a', 'amount': 10, 'region': 'north'},
                            {'name': 'b', 'amount': 5, 'region': 'south'},
                            {'name': 'c', 'amount': 7, 'region': 'north'}]}
    return [(ordinary, truth(ordinary)),
            ({'records': []}, truth({'records': []})),
            ({'records': [{'name': 'x', 'amount': -1, 'region': 'n'}]},
             truth({'records': [{'name': 'x', 'amount': -1, 'region': 'n'}]}))]


# ══ Data Analysis — twenty projects ═════════════════════════════════════════
def _slice(name, count, rng, fields=None):
    return dump(sample(rows(name), count, rng), fields)


@exact('da-sales-report', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        revenue = sum(num(r['revenue']) for r in records)
        orders = sum(int(r['orders']) for r in records)
        by_region = defaultdict(float)
        for record in records:
            by_region[record['region']] += num(record['revenue'])
        return {'stores': len(records), 'revenue': r3(revenue), 'orders': orders,
                'average_order': r3(revenue / orders), 'by_region': {k: r3(v) for k, v in sorted(by_region.items())}}

    good = {'csv': _slice('retail.csv', 30, rng)}
    empty = {'csv': 'store_id,region,revenue,orders,returns\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-budget-review', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        income = sum(num(r['amount']) for r in records if r['kind'] == 'income')
        expense = sum(num(r['amount']) for r in records if r['kind'] == 'expense')
        return {'income': r3(income), 'expense': r3(expense), 'balance': r3(income - expense),
                'savings_rate': r3((income - expense) / income if income else 0)}

    good = {'csv': _slice('budget.csv', 24, rng)}
    empty = {'csv': 'date,kind,category,amount\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-customer-behavior', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        spend = defaultdict(float)
        for record in records:
            spend[record['customer_id']] += num(record['amount'])
        revenue = sum(spend.values())
        top = sorted(spend.items(), key=lambda item: (-item[1], int(item[0])))[0][0]
        return {'customers': len(spend), 'orders': len(records), 'revenue': r3(revenue),
                'average_order': r3(revenue / len(records)), 'top_customer': int(top),
                'repeat_customers': sum(1 for count in Counter(r['customer_id'] for r in records).values() if count > 1)}

    good = {'csv': _slice('transactions.csv', 60, rng)}
    empty = {'csv': 'order_id,customer_id,amount,items,weekday,month\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-study-outcomes', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        study = [num(r['study_hours']) for r in records]
        final = [num(r['final_score']) for r in records]
        return {'students': len(records), 'mean_final': r3(mean(final)),
                'correlation_study_final': r3(pearson(study, final)),
                'pass_rate': r3(sum(1 for v in final if v >= 10) / len(final))}

    good = {'csv': _slice('students.csv', 40, rng)}
    empty = {'csv': 'student_id,study_hours,attendance,prior_score,final_score\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-product-performance', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def band(value):
        return '<70' if value < 70 else ('70-85' if value <= 85 else '>85')

    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        groups = defaultdict(list)
        for record in records:
            groups[band(num(record['temperature']))].append(int(record['defect']))
        rates = {k: r3(mean(v)) for k, v in sorted(groups.items())}
        worst = sorted(rates.items(), key=lambda item: (-item[1], item[0]))[0][0]
        return {'products': len(records), 'defect_rate': r3(mean([int(r['defect']) for r in records])),
                'by_temperature_band': rates, 'worst_band': worst}

    good = {'csv': _slice('products.csv', 50, rng)}
    empty = {'csv': 'product_id,temperature,pressure,vibration,humidity,defect\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-time-trends', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if len(records) < 8:
            return {'error': 'insufficient_data'}
        values = [num(r['consumption']) for r in records]
        window = [r3(mean(values[i:i + 7])) for i in range(5)]
        half = len(values) // 2
        trend = 'up' if mean(values[half:]) >= mean(values[:half]) else 'down'
        return {'days': len(records), 'mean_consumption': r3(mean(values)), 'trend': trend,
                'moving_average_7': window}

    good = {'csv': _slice('energy.csv', 40, rng)}
    short = {'csv': 'date,consumption,temperature,is_weekend\n2026-01-01,1,1,0\n2026-01-02,2,1,0\n'}
    return [(good, truth(good)), (short, truth(short))]


@exact('da-missing-data', family='artifact', artifacts=[('cleaned.csv', 'clean')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        fields = list(records[0])
        # Only columns that are numeric wherever they are present can be filled
        # with a mean; a text column with a blank cell is left alone.
        numeric = [field for field in fields if field != 'order_id'
                   and all(is_number(r[field]) for r in records if r[field].strip() != '')]
        missing = sum(1 for r in records for field in numeric if r[field].strip() == '')
        filled = {}
        for field in numeric:
            present = [num(r[field]) for r in records if r[field].strip() != '']
            if not present:
                return {'error': 'all_missing'}
            filled[field] = r3(mean(present))
        return {'missing_before': missing, 'filled': filled, 'missing_after': 0}

    source = sample(rows('transactions.csv'), 24, rng)
    for index, record in enumerate(source):
        if index % 4 == 1:
            record['amount'] = ''
        if index % 6 == 2:
            record['items'] = ''
    good = {'csv': dump(source)}
    all_missing = {'csv': 'order_id,customer_id,amount,items,weekday,month\n1,5,,2,mon,1\n2,6,,3,tue,1\n'}
    return [(good, truth(good)), (all_missing, truth(all_missing))]


@exact('da-duplicate-rows', family='artifact', artifacts=[('cleaned.csv', 'clean')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        seen, kept = set(), 0
        for record in records:
            key = tuple(record[field] for field in records[0])
            if key not in seen:
                seen.add(key)
                kept += 1
        return {'rows_before': len(records), 'duplicates_removed': len(records) - kept, 'rows_after': kept}

    source = sample(rows('transactions.csv'), 20, rng)
    doubled = source + source[:6]
    good = {'csv': dump(doubled)}
    empty = {'csv': 'order_id,customer_id,amount,items,weekday,month\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-outlier-audit', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        values = [num(r['value']) for r in records]
        q1, q3 = quantile(values, 0.25), quantile(values, 0.75)
        spread = q3 - q1
        low, high = q1 - 1.5 * spread, q3 + 1.5 * spread
        flags = [i for i, v in enumerate(values) if v < low or v > high]
        return {'points': len(values), 'outliers': len(flags), 'lower_fence': r3(low),
                'upper_fence': r3(high), 'outlier_indices': flags[:5]}

    good = {'csv': _slice('sensors.csv', 60, rng)}
    empty = {'csv': 'timestamp,value,anomaly\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-descriptive-stats', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        columns = {}
        for field in ('level', 'salary', 'tenure'):
            values = [num(r[field]) for r in records]
            columns[field] = {'mean': r3(mean(values)), 'median': r3(median(values)), 'std': r3(stdev(values))}
        return {'count': len(records), 'columns': columns}

    good = {'csv': _slice('employees.csv', 40, rng)}
    empty = {'csv': 'employee_id,department,level,salary,tenure\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-distribution-shape', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        values = [num(r['final_score']) for r in records]
        low, high = min(values), max(values)
        span = (high - low) or 1.0
        counts = [0] * 5
        for value in values:
            counts[min(4, int((value - low) / span * 5))] += 1
        centre = mean(values)
        spread = stdev(values)
        skew = 0.0 if not spread else mean([((v - centre) / spread) ** 3 for v in values])
        return {'bins': 5, 'counts': counts, 'mean': r3(centre), 'skew': r3(skew)}

    good = {'csv': _slice('students.csv', 40, rng)}
    empty = {'csv': 'student_id,study_hours,attendance,prior_score,final_score\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-correlation-map', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        fields = ['age', 'distance', 'stores', 'price']
        matrix = {}
        for left in fields:
            matrix[left] = {right: r3(pearson([num(r[left]) for r in records], [num(r[right]) for r in records]))
                            for right in fields}
        return {'features': fields, 'correlation': matrix}

    good = {'csv': _slice('housing.csv', 40, rng)}
    empty = {'csv': 'date,age,distance,stores,latitude,longitude,price\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-joined-revenue', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def truth(data):
        orders = list(csv.DictReader(io.StringIO(data['orders_csv'])))
        customers = list(csv.DictReader(io.StringIO(data['customers_csv'])))
        if not orders:
            return {'error': 'empty_data'}
        segment = {c['customer_id']: c['segment'] for c in customers}
        by_segment = defaultdict(float)
        unmatched = 0
        for order in orders:
            name = segment.get(order['customer_id'])
            if name is None:
                unmatched += 1
                continue
            by_segment[name] += num(order['amount'])
        top = sorted(by_segment.items(), key=lambda item: (-item[1], item[0]))[0][0] if by_segment else ''
        return {'segments': {k: r3(v) for k, v in sorted(by_segment.items())}, 'top_segment': top,
                'unmatched_orders': unmatched}

    orders = sample(rows('transactions.csv'), 40, rng)
    customers = sample(rows('customers.csv'), 30, rng)
    good = {'orders_csv': dump(orders), 'customers_csv': dump(customers)}
    empty = {'orders_csv': 'order_id,customer_id,amount,items,weekday,month\n', 'customers_csv': dump(customers)}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-business-kpis', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        spend = sum(num(r['spend']) for r in records)
        conversions = sum(int(r['conversions']) for r in records)
        by_channel = defaultdict(lambda: [0.0, 0])
        for record in records:
            by_channel[record['channel']][0] += num(record['spend'])
            by_channel[record['channel']][1] += int(record['conversions'])
        return {'campaigns': len(records), 'spend': r3(spend), 'conversions': conversions,
                'cost_per_conversion': r3(spend / conversions if conversions else 0),
                'by_channel': {k: r3(v[0] / v[1] if v[1] else 0) for k, v in sorted(by_channel.items())}}

    good = {'csv': _slice('marketing.csv', 40, rng)}
    empty = {'csv': 'campaign_id,channel,spend,conversions\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-transport-ops', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        by_hour = defaultdict(list)
        for record in records:
            by_hour[int(record['hour'])].append(num(record['vehicles']))
        profile = {str(h): r3(mean(v)) for h, v in sorted(by_hour.items())}
        peak = max(profile.items(), key=lambda item: (item[1], item[0]))[0]
        dry = [num(r['vehicles']) for r in records if num(r['rain_mm']) == 0]
        wet = [num(r['vehicles']) for r in records if num(r['rain_mm']) > 0]
        return {'records': len(records), 'by_hour': profile, 'peak_hour': int(peak),
                'rain_effect': r3(mean(dry) - mean(wet) if dry and wet else 0)}

    good = {'csv': _slice('traffic.csv', 48, rng)}
    empty = {'csv': 'date,hour,vehicles,rain_mm\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-public-health', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def band(value):
        return '<30' if value < 30 else ('30-50' if value <= 50 else '>50')

    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        groups = defaultdict(list)
        for record in records:
            groups[band(num(record['age']))].append(int(record['risk']))
        rates = {k: r3(mean(v)) for k, v in sorted(groups.items())}
        highest = sorted(rates.items(), key=lambda item: (-item[1], item[0]))[0][0]
        return {'patients': len(records), 'risk_rate': r3(mean([int(r['risk']) for r in records])),
                'by_age_band': rates, 'highest_band': highest}

    good = {'csv': _slice('health.csv', 50, rng)}
    empty = {'csv': 'patient_id,age,bmi,glucose,smoker,risk\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-demographics', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        population = sum(int(r['population']) for r in records)
        literacy = sum(int(r['population']) * num(r['literacy_rate']) for r in records) / population
        income = sum(int(r['population']) * num(r['income_index']) for r in records) / population
        top = sorted(records, key=lambda r: (-int(r['population']), r['region_id']))[0]['region_id']
        return {'regions': len(records), 'population': population, 'weighted_literacy': r3(literacy),
                'weighted_income': r3(income), 'top_region': top}

    good = {'csv': _slice('demographics.csv', 40, rng)}
    empty = {'csv': 'region_id,region,population,literacy_rate,income_index\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-finance-risk', family='artifact', artifacts=[('chart.png', 'png')])
def _(rng):
    def band(value):
        return '<15' if value < 15 else ('15-22' if value <= 22 else '>22')

    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        groups = defaultdict(list)
        for record in records:
            groups[band(num(record['rate']))].append(int(record['default']))
        return {'loans': len(records), 'default_rate': r3(mean([int(r['default']) for r in records])),
                'by_rate_band': {k: r3(mean(v)) for k, v in sorted(groups.items())},
                'average_amount': r3(mean([num(r['amount']) for r in records]))}

    good = {'csv': _slice('loans.csv', 50, rng)}
    empty = {'csv': 'loan_id,amount,term,rate,income,default\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-analysis-report', family='artifact', artifacts=[('chart.png', 'png'), ('report.md', 'markdown')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        final = [num(r['final_score']) for r in records]
        attendance = [num(r['attendance']) for r in records]
        pass_rate = sum(1 for v in final if v >= 10) / len(final)
        return {'students': len(records), 'mean_final': r3(mean(final)), 'pass_rate': r3(pass_rate),
                'correlation_attendance_final': r3(pearson(attendance, final)),
                'recommendation': 'raise_attendance' if pass_rate < 0.8 else 'maintain'}

    good = {'csv': _slice('students.csv', 40, rng)}
    empty = {'csv': 'student_id,study_hours,attendance,prior_score,final_score\n'}
    return [(good, truth(good)), (empty, truth(empty))]


@exact('da-end-to-end', family='artifact',
       artifacts=[('chart.png', 'png'), ('cleaned.csv', 'clean'), ('report.md', 'markdown')])
def _(rng):
    def truth(data):
        records = list(csv.DictReader(io.StringIO(data['csv'])))
        if not records:
            return {'error': 'empty_data'}
        seen, clean = set(), []
        for record in records:
            key = tuple(record[f] for f in records[0])
            if key in seen or any(record[f].strip() == '' for f in records[0]):
                continue
            seen.add(key)
            clean.append(record)
        if not clean:
            return {'error': 'empty_after_clean'}
        revenue = sum(num(r['amount']) for r in clean)
        by_weekday = defaultdict(float)
        for record in clean:
            by_weekday[record['weekday']] += num(record['amount'])
        top = sorted(by_weekday.items(), key=lambda item: (-item[1], item[0]))[0][0]
        return {'raw_rows': len(records), 'clean_rows': len(clean), 'revenue': r3(revenue),
                'top_weekday': top, 'average_order': r3(revenue / len(clean))}

    source = sample(rows('transactions.csv'), 36, rng)
    for index, record in enumerate(source):
        if index % 7 == 3:
            record['amount'] = ''
    doubled = source + source[:5]
    good = {'csv': dump(doubled)}
    empty = {'csv': 'order_id,customer_id,amount,items,weekday,month\n'}
    return [(good, truth(good)), (empty, truth(empty))]


# ══ Machine Learning — twenty projects ══════════════════════════════════════
MODEL.update({
    'ml-score-regression': {'dataset': 'students.csv', 'target': 'final_score', 'role': 'regression', 'limit': 3.0},
    'ml-churn-classification': {'dataset': 'churn.csv', 'target': 'churned', 'role': 'classification', 'limit': 0.72},
    'ml-spam-detection': {'dataset': 'messages.csv', 'target': 'label', 'role': 'classification', 'limit': 0.75, 'text': 'text'},
    'ml-loan-default': {'dataset': 'loans.csv', 'target': 'default', 'role': 'classification', 'limit': 0.72},
    'ml-product-quality': {'dataset': 'products.csv', 'target': 'defect', 'role': 'classification', 'limit': 0.72},
    'ml-demand-forecast': {'dataset': 'energy.csv', 'target': 'consumption', 'role': 'regression', 'limit': 45.0},
    'ml-health-classification': {'dataset': 'health.csv', 'target': 'risk', 'role': 'classification', 'limit': 0.72},
    'ml-salary-regression': {'dataset': 'employees.csv', 'target': 'salary', 'role': 'regression', 'limit': 8.0},
    'ml-semi-supervised': {'dataset': 'churn.csv', 'target': 'churned', 'role': 'classification', 'limit': 0.70, 'labeled': 0.15},
    'ml-ensemble': {'dataset': 'health.csv', 'target': 'risk', 'role': 'classification', 'limit': 0.72},
    'ml-feature-selection': {'dataset': 'students.csv', 'target': 'final_score', 'role': 'regression', 'limit': 3.0},
    'ml-full-pipeline': {'dataset': 'housing.csv', 'target': 'price', 'role': 'regression', 'limit': 9.0, 'holes': 0.12},
})
for _key in MODEL:
    FAMILY[_key] = 'pipeline' if _key == 'ml-full-pipeline' else 'supervised'
# The first-wave pipeline project predates this table and still needs its
# model.json reconstruction checked as a fourth criterion.
FAMILY['pipeline'] = 'pipeline'

CLUSTERING.update({
    # Thresholds sit well above what a random assignment scores (about zero)
    # and below what a straightforward k-means reaches on these fixtures.
    'ml-customer-segments': {'dataset': 'churn.csv', 'features': ['tenure', 'monthly_charges', 'support_calls', 'contract_months'], 'k': 3, 'silhouette': 0.15},
    'ml-product-clusters': {'dataset': 'products.csv', 'features': ['temperature', 'pressure', 'vibration', 'humidity'], 'k': 3, 'silhouette': 0.14},
    'ml-doc-clusters': {'dataset': 'docs.csv', 'text': 'text', 'label': 'topic', 'k': 4, 'ari': 0.40},
    'ml-cluster-compare': {'dataset': 'students.csv', 'features': ['study_hours', 'attendance', 'prior_score'], 'k': 3, 'silhouette': 0.18},
    'ml-unlabeled-structure': {'dataset': 'transactions.csv', 'features': ['amount', 'items', 'month'], 'k': None, 'silhouette': 0.20},
})
for _key in CLUSTERING:
    FAMILY[_key] = 'clustering'

PCA['ml-pca-housing'] = {'dataset': 'housing.csv', 'features': ['age', 'distance', 'stores', 'price'], 'components': 2, 'coverage': 0.70}
FAMILY['ml-pca-housing'] = 'pca'

ANOMALY['ml-anomaly-machines'] = {'dataset': 'sensors.csv', 'value': 'value', 'label': 'anomaly', 'f1': 0.60, 'rate': 0.15}
FAMILY['ml-anomaly-machines'] = 'anomaly'

RULES['ml-basket-rules'] = {'dataset': 'basket.csv', 'min_support': 0.10}
FAMILY['ml-basket-rules'] = 'rules'

# Two first-wave projects already promise a chart in their criteria, so that
# promise is now checked instead of being taken on trust. They are regression
# projects, so the three model criteria run first and the chart is the fourth.
for _key in ('advanced-sales', 'weather'):
    FAMILY[_key] = 'model+artifact'
    ARTIFACTS[_key] = [('chart.png', 'png')]


def _numeric_features(records, target, drop=()):
    first = records[0]
    # An identifier is not a feature: it would let a model memorise rows.
    return [name for name in first if name != target and name not in drop and not name.endswith('_id')
            and is_number(first[name])]


def model_cases(key, rng):
    spec = MODEL[key]
    records = rows(spec['dataset'])
    target = spec['target']
    if spec.get('text'):
        features = [spec['text']]
    else:
        features = _numeric_features(records, target, drop=('date',))
    result = []
    for _ in range(2):
        groups = defaultdict(list)
        if spec['role'] == 'classification':
            for record in records:
                groups[record[target]].append(record)
        else:
            groups['all'] = records
        train, test = [], []
        for group in groups.values():
            pool = group.copy()
            rng.shuffle(pool)
            cut = int(len(pool) * 0.75)
            train.extend(pool[:cut])
            test.extend(pool[cut:])
        rng.shuffle(train)
        rng.shuffle(test)
        if spec.get('holes'):
            for record in train + test:
                if rng.random() < spec['holes']:
                    record[rng.choice(features)] = None
        training = []
        for record in train:
            row = {name: (record[name] if name in features and not is_number(record[name]) else num(record[name]))
                   for name in features + [target]}
            row[target] = num(record[target]) if is_number(record[target]) else record[target]
            training.append(row)
        if spec.get('labeled'):
            keep = max(2, int(len(training) * spec['labeled']))
            rng.shuffle(training)
            for index, row in enumerate(training):
                if index >= keep:
                    row[target] = None
        testing = [{name: (record[name] if not is_number(record[name]) else num(record[name])) for name in features}
                   for record in test]
        expected = [num(record[target]) if is_number(record[target]) else record[target] for record in test]
        payload = {'train': training, 'test': testing, 'features': features, 'target': target}
        if spec.get('holes'):
            payload['missing_policy'] = 'median'
        result.append((payload, expected))
    return result


def clustering_cases(key, rng):
    spec = CLUSTERING[key]
    records = rows(spec['dataset'])
    result = []
    for _ in range(2):
        pool = records.copy()
        rng.shuffle(pool)
        chosen = pool[:120]
        if spec.get('text'):
            data = [{'text': record[spec['text']]} for record in chosen]
            expected = {'k': spec['k'], 'labels': [record[spec['label']] for record in chosen]}
        else:
            data = [{name: num(record[name]) for name in spec['features']} for record in chosen]
            expected = {'k': spec['k'], 'labels': None}
        expected['features'] = spec.get('features') or []
        expected['threshold'] = spec.get('silhouette')
        expected['ari'] = spec.get('ari')
        expected['min_k'] = 2
        expected['max_k'] = 5
        result.append(({'data': data, 'k': spec['k']}, expected))
    return result


def pca_cases(key, rng):
    spec = PCA[key]
    records = rows(spec['dataset'])
    result = []
    for _ in range(2):
        pool = records.copy()
        rng.shuffle(pool)
        data = [{name: num(record[name]) for name in spec['features']} for record in pool[:100]]
        result.append(({'data': data, 'components': spec['components'], 'features': spec['features']},
                       {'features': spec['features'], 'components': spec['components'], 'coverage': spec['coverage']}))
    return result


def anomaly_cases(key, rng):
    spec = ANOMALY[key]
    records = rows(spec['dataset'])
    result = []
    for _ in range(2):
        pool = records.copy()
        rng.shuffle(pool)
        chosen = pool[:150]
        result.append(({'data': [{'value': num(record[spec['value']])} for record in chosen]},
                       {'labels': [int(record[spec['label']]) for record in chosen], 'f1': spec['f1'], 'rate': spec['rate']}))
    return result


def rules_cases(key, rng):
    spec = RULES[key]
    records = rows(spec['dataset'])
    result = []
    for _ in range(2):
        pool = records.copy()
        rng.shuffle(pool)
        baskets = [record['items'].split('|') for record in pool[:120]]
        pairs = Counter()
        for basket in baskets:
            for left in basket:
                for right in basket:
                    if left != right:
                        pairs[(left, right)] += 1
        (antecedent, consequent), count = max(pairs.items(), key=lambda item: (item[1], item[0]))
        support = count / len(baskets)
        antecedent_count = sum(1 for basket in baskets if antecedent in basket)
        result.append(({'baskets': baskets, 'min_support': spec['min_support']},
                       {'top': {'antecedent': antecedent, 'consequent': consequent,
                                'support': r3(support), 'confidence': r3(count / antecedent_count)}}))
    return result


# ── image processing ───────────────────────────────────────────────────────
# Every image case ships a solid-colour PNG built here with zlib, so the grader
# never needs Pillow and the expected answer is arithmetic the standard library
# can state exactly: Pillow's resize and crop keep the size it was given, its
# RGB→L conversion is the rounded ITU-R 601-2 luma, and brightness multiplies
# each channel and truncates.
def _png_bytes(width, height, colour):
    rows = b''.join(b'\x00' + bytes(colour) * width for _ in range(height))

    def chunk(kind, body):
        return (struct.pack('>I', len(body)) + kind + body
                + struct.pack('>I', zlib.crc32(kind + body) & 0xffffffff))

    return (b'\x89PNG\r\n\x1a\n'
            + chunk(b'IHDR', struct.pack('>IIBBBBB', width, height, 8, 2, 0, 0, 0))
            + chunk(b'IDAT', zlib.compress(rows, 9))
            + chunk(b'IEND', b''))


def _encoded(width, height, colour):
    return base64.b64encode(_png_bytes(width, height, colour)).decode('ascii')


def _luma(colour):
    return round(0.299 * colour[0] + 0.587 * colour[1] + 0.114 * colour[2])


def _bright(colour, factor):
    return [min(255, int(channel * factor)) for channel in colour]


@exact('img-resize', artifacts=[('outputs/images/resized.png', 'image')])
def image_resize(rng):
    image = _encoded(120, 90, (40, 120, 200))
    return [
        ({'image': image, 'width': 60, 'height': 45}, {'width': 60, 'height': 45, 'mode': 'RGB'}),
        ({'image': image, 'width': 30, 'height': 30}, {'width': 30, 'height': 30, 'mode': 'RGB'}),
        ({'image': image, 'width': 0, 'height': 20}, {'error': 'invalid_size'}),
    ]


@exact('img-crop-rotate', artifacts=[('outputs/images/cropped.png', 'image')])
def image_crop_rotate(rng):
    image = _encoded(100, 80, (30, 90, 160))
    return [
        ({'image': image, 'box': [10, 10, 60, 50], 'angle': 90}, {'width': 40, 'height': 50, 'mode': 'RGB'}),
        ({'image': image, 'box': [0, 0, 100, 80], 'angle': 0}, {'width': 100, 'height': 80, 'mode': 'RGB'}),
        ({'image': image, 'box': [10, 10, 200, 200], 'angle': 0}, {'error': 'invalid_box'}),
    ]


@exact('img-grayscale', artifacts=[('outputs/images/grayscale.png', 'image')])
def image_grayscale(rng):
    return [
        ({'image': _encoded(64, 48, (60, 90, 120))}, {'width': 64, 'height': 48, 'mode': 'L', 'mean': _luma((60, 90, 120))}),
        ({'image': _encoded(20, 20, (200, 40, 80))}, {'width': 20, 'height': 20, 'mode': 'L', 'mean': _luma((200, 40, 80))}),
        ({'image': ''}, {'error': 'invalid_image'}),
    ]


@exact('img-enhance', artifacts=[('outputs/images/enhanced.png', 'image')])
def image_enhance(rng):
    colour = (120, 80, 40)
    return [
        ({'image': _encoded(80, 60, colour), 'brightness': 0.5},
         {'width': 80, 'height': 60, 'mode': 'RGB', 'pixel': _bright(colour, 0.5)}),
        ({'image': _encoded(40, 40, colour), 'brightness': 1.5},
         {'width': 40, 'height': 40, 'mode': 'RGB', 'pixel': _bright(colour, 1.5)}),
        ({'image': _encoded(20, 20, colour), 'brightness': 0}, {'error': 'invalid_factor'}),
    ]


@exact('img-filters', artifacts=[('outputs/images/filtered.png', 'image')])
def image_filters(rng):
    return [
        ({'image': _encoded(90, 70, (70, 110, 150)), 'blur': True, 'sharpen': True},
         {'width': 90, 'height': 70, 'mode': 'RGB', 'applied': ['blur', 'sharpen']}),
        ({'image': _encoded(50, 50, (70, 110, 150)), 'blur': True, 'sharpen': False},
         {'width': 50, 'height': 50, 'mode': 'RGB', 'applied': ['blur']}),
        ({'image': _encoded(50, 50, (70, 110, 150)), 'blur': False, 'sharpen': False}, {'error': 'no_filter'}),
    ]


@exact('img-batch', artifacts=[('outputs/images/batch-1.png', 'image')])
def image_batch(rng):
    first, second = _encoded(40, 30, (10, 60, 110)), _encoded(60, 20, (110, 60, 10))
    return [
        ({'images': [first, second], 'size': [20, 20], 'format': 'JPEG'},
         {'count': 2, 'width': 20, 'height': 20, 'format': 'JPEG'}),
        ({'images': [first], 'size': [40, 40], 'format': 'PNG'},
         {'count': 1, 'width': 40, 'height': 40, 'format': 'PNG'}),
        ({'images': [], 'size': [10, 10], 'format': 'PNG'}, {'error': 'empty_batch'}),
    ]
