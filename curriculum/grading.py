import base64
import csv
import hashlib
import io
import json
import math
import random
import struct
import time
import zlib
from pathlib import Path

import assessment

ROOT = Path(__file__).resolve().parent


def version():
    return hashlib.sha256(b''.join((ROOT / name).read_bytes() for name in ('catalog.json', 'grading.py', 'assessment.py', 'data/manifest.json', 'beginner_cases.json'))).hexdigest()


def definitions():
    return json.loads((ROOT / 'catalog.json').read_text())


def pack(raw):
    if isinstance(raw, str):
        raw = raw.encode()
    return {'kind': 'file', 'data': base64.b64encode(raw).decode()}


def unpack(files, name):
    return base64.b64decode(files[name]['data'], validate=True)


def close(actual, expected):
    if isinstance(expected, dict):
        return isinstance(actual, dict) and actual.keys() == expected.keys() and all(close(actual[k], v) for k, v in expected.items())
    if isinstance(expected, list):
        return isinstance(actual, list) and len(actual) == len(expected) and all(close(a, b) for a, b in zip(actual, expected))
    if isinstance(expected, bool):
        return isinstance(actual, bool) and actual is expected
    if isinstance(expected, (int, float)):
        return type(actual) in (int, float) and math.isfinite(actual) and math.isclose(actual, expected, rel_tol=1e-5, abs_tol=1e-5)
    return actual == expected


def csv_text(rows):
    stream = io.StringIO(newline='')
    writer = csv.DictWriter(stream, fieldnames=list(rows[0]))
    writer.writeheader()
    writer.writerows(rows)
    return stream.getvalue()


def dataset(name):
    sources = json.loads((ROOT / 'data/manifest.json').read_text())
    source = next(s for s in sources if s['file'] == name)
    raw = (ROOT / 'data' / name).read_bytes()
    if hashlib.sha256(raw).hexdigest() != source['sha256']:
        raise ValueError('Dataset checksum mismatch')
    return list(csv.DictReader(io.StringIO(raw.decode())))


def sales_summary(rows):
    products, months = {}, {}
    for row in rows:
        amount = float(row['quantity']) * float(row['price'])
        products[row['product']] = products.get(row['product'], 0) + amount
        months[row['month']] = months.get(row['month'], 0) + amount
    return sum(products.values()), products, months


def cases(key, seed):
    rng = random.Random(seed)
    beginner = json.loads((ROOT / 'beginner_cases.json').read_text())
    if key in beginner:
        examples = beginner[key]
        rng.shuffle(examples)
        return examples
    # The second wave of projects declares its own inputs; each builder is
    # seeded, so one project id always meets the same splits.
    if key in assessment.EXACT:
        return assessment.EXACT[key](rng)
    if key in assessment.MODEL:
        return assessment.model_cases(key, rng)
    if key in assessment.CLUSTERING:
        return assessment.clustering_cases(key, rng)
    if key in assessment.PCA:
        return assessment.pca_cases(key, rng)
    if key in assessment.ANOMALY:
        return assessment.anomaly_cases(key, rng)
    if key in assessment.RULES:
        return assessment.rules_cases(key, rng)
    ml_aliases = {
        'calculator': ('housing.csv', 'price', 'regression'),
        'grades': ('iris.csv', 'species', 'classification'),
        'sales': ('diabetes.csv', 'class', 'classification'),
        'cleaning': ('sentiment.csv', 'label', 'classification'),
        'advanced-sales': ('flights.csv', 'arr_delay', 'regression'),
    }
    if key in ml_aliases:
        name, target, role = ml_aliases[key]
        rows = dataset(name)
        features = [k for k in rows[0] if k != target and k != 'date']
        result = []
        for _ in range(2):
            groups = {}
            if role == 'classification':
                for row in rows: groups.setdefault(row[target], []).append(row)
            else: groups['all'] = rows
            train, test = [], []
            for group in groups.values():
                group = group.copy(); rng.shuffle(group); cut = int(len(group)*0.75)
                train.extend(group[:cut]); test.extend(group[cut:])
            rng.shuffle(train); rng.shuffle(test)
            def value(k, v): return v if k in ('text','species') else float(v)
            training = [{k: value(k,r[k]) for k in features+[target]} for r in train]
            testing = [{k: value(k,r[k]) for k in features} for r in test]
            result.append(({'train': training, 'test': testing, 'features': features, 'target': target}, [value(target,r[target]) for r in test]))
        return result
    if key == 'weather':
        rows = dataset('weather.csv')
        result = []
        for start in (0, 120):
            train_rows, test_rows = rows[start:start+500], rows[start+500:start+560]
            training = [{'day_index': float(start+i), 'condition': {'clear':0.0,'cloudy':1.0,'rain':2.0}.get(r['condition'],0.0), 'temperature': float(r['temperature'])} for i,r in enumerate(train_rows)]
            testing = [{'day_index': float(start+500+i), 'condition': {'clear':0.0,'cloudy':1.0,'rain':2.0}.get(r['condition'],0.0)} for i,r in enumerate(test_rows)]
            result.append(({'train':training,'test':testing,'features':['day_index','condition'],'target':'temperature'}, [float(r['temperature']) for r in test_rows]))
        return result
    if key == 'calculator':
        a, b = rng.randint(-100, 100), rng.randint(1, 99)
        return [({'a': a, 'b': b, 'operator': op}, {'value': value}) for op, value in [('+', a+b), ('-', a-b), ('*', a*b), ('/', a/b)]] + [({'a': 7, 'b': 0, 'operator': '/'}, {'error': 'division_by_zero'}), ({'a': 1, 'b': 2, 'operator': '?'}, {'error': 'invalid_operator'})]
    if key == 'grades':
        grades = [rng.randrange(0, 41)/2 for _ in range(12)] + [10]
        passed = sum(g >= 10 for g in grades)
        return [({'grades': grades}, {'mean': sum(grades)/len(grades), 'min': min(grades), 'max': max(grades), 'passed': passed, 'failed': len(grades)-passed}), ({'grades': []}, {'error': 'empty_grades'}), ({'grades': [21]}, {'error': 'invalid_grade'}), ({'grades': [0, 10, 20]}, {'mean': 10, 'min': 0, 'max': 20, 'passed': 2, 'failed': 1})]
    if key in ('sales', 'advanced-sales'):
        result = []
        for count in (1, 14):
            rows = [{'product': rng.choice(['book','pen','bag']), 'quantity': rng.randrange(0, 9), 'price': rng.randrange(1, 200)/2, 'month': rng.choice(['2026-01','2026-02','2026-03'])} for _ in range(count)]
            total, products, months = sales_summary(rows)
            expected = {'total': total, 'by_product': products} if key == 'sales' else {'total': total, 'by_month': months, 'orders': count, 'average_order': total/count}
            result.append(({'csv': csv_text(rows)}, expected))
        if key == 'sales':
            result += [({'csv': 'product,quantity,price,month\n'}, {'error': 'empty_data'}), ({'csv': 'product,quantity,price,month\nbook,-1,5,2026-01\n'}, {'error': 'invalid_row'}), ({'csv': 'product,quantity,price,month\nbook,no,5,2026-01\n'}, {'error': 'invalid_row'})]
        return result
    if key == 'cleaning':
        a, b = rng.randint(10, 40), rng.randint(50, 90)
        rows = [{'name':'A','age':a,'score':b}, {'name':'B','age':'','score':b+10}, {'name':'C','age':a+10,'score':''}]
        return [({'csv': csv_text(rows)}, {'missing_before': 2, 'means': {'age': a+5, 'score': b+5}}), ({'csv': 'name,age,score\nA,,5\nB,,7\n'}, {'error': 'all_missing'}), ({'csv': 'name,age,score\nA,20,10\nB,30,20\n'}, {'missing_before': 0, 'means': {'age':25,'score':15}})]
    if key == 'weather':
        rows = dataset('weather.csv')
        start = rng.randrange(len(rows)-10)
        result = []
        for sample in (rows[start:start+8], rows[start:start+1]):
            values = [float(r['temperature']) for r in sample]
            result.append(({'csv':csv_text(sample)}, {'mean':sum(values)/len(values),'min':min(values),'max':max(values),'changes':[b-a for a,b in zip(values,values[1:])]}))
        return result
    names = {'housing':('housing.csv','price'), 'iris':('iris.csv','species'), 'diabetes':('diabetes.csv','class'), 'flights':('flights.csv','arr_delay'), 'sentiment':('sentiment.csv','label'), 'pipeline':('housing.csv','price')}
    name, target = names[key]
    rows = dataset(name)
    features = [k for k in rows[0] if k != target and k != 'date']
    result = []
    for _ in range(2):
        groups = {}
        if key in ('iris','diabetes','sentiment'):
            for row in rows:
                groups.setdefault(row[target], []).append(row)
        else:
            groups['all'] = rows
        train, test = [], []
        for group in groups.values():
            group = group.copy(); rng.shuffle(group)
            cut = int(len(group)*0.75)
            train.extend(group[:cut]); test.extend(group[cut:])
        rng.shuffle(train); rng.shuffle(test)
        def value(k, v):
            return v if k in ('text','species') else float(v)
        training = [{k: value(k,r[k]) for k in features+[target]} for r in train]
        testing = [{k: value(k,r[k]) for k in features} for r in test]
        if key == 'pipeline':
            for row in training+testing:
                if rng.random() < 0.1:
                    row[rng.choice(features)] = None
        expected = [value(target,r[target]) for r in test]
        result.append(({'train': training, 'test': testing, 'features': features, 'target': target}, expected))
    return result


def png_valid(raw):
    if not raw.startswith(b'\x89PNG\r\n\x1a\n') or len(raw)>1_048_576:
        return False
    offset, compressed, dimensions, ended = 8, bytearray(), None, False
    while offset+12 <= len(raw):
        size = int.from_bytes(raw[offset:offset+4], 'big')
        kind = raw[offset+4:offset+8]
        content = raw[offset+8:offset+8+size]
        if offset+12+size > len(raw) or zlib.crc32(kind+content) & 0xffffffff != int.from_bytes(raw[offset+8+size:offset+12+size], 'big'):
            return False
        if kind == b'IHDR':
            if size != 13: return False
            width, height, depth, color, compression, filtering, interlace = struct.unpack('>IIBBBBB', content)
            if not (320 <= width <= 1600 and 200 <= height <= 1200 and depth == 8 and color in (2,6) and compression == filtering == interlace == 0): return False
            dimensions = width, height, 3 if color == 2 else 4
        elif kind == b'IDAT': compressed.extend(content)
        elif kind == b'IEND': ended = True; break
        offset += size+12
    if not ended or not dimensions: return False
    decoder = zlib.decompressobj()
    decoded = decoder.decompress(bytes(compressed), 8_000_001)
    width, height, channels = dimensions
    return decoder.eof and len(decoded) == height*(width*channels+1) and len(set(decoded))>8


REGRESSION_KEYS = {'housing', 'flights', 'pipeline', 'calculator', 'advanced-sales', 'weather'}
CLASSIFICATION_KEYS = {'iris', 'diabetes', 'sentiment', 'grades', 'sales', 'cleaning'}
MODEL_KEYS = REGRESSION_KEYS | CLASSIFICATION_KEYS
MAE_LIMITS = {'housing': 8, 'flights': 15, 'pipeline': 9, 'calculator': 8, 'advanced-sales': 15, 'weather': 5}
SCORE_LIMITS = {'iris': 0.85, 'diabetes': 0.80, 'sentiment': 0.72, 'grades': 0.85, 'sales': 0.80, 'cleaning': 0.72}
# The second-wave model projects carry their own dataset, target and threshold,
# so the same three criteria apply without a second copy of the rules.
for _key, _spec in assessment.MODEL.items():
    if _spec['role'] == 'regression':
        REGRESSION_KEYS.add(_key)
        MAE_LIMITS[_key] = _spec['limit']
    else:
        CLASSIFICATION_KEYS.add(_key)
        SCORE_LIMITS[_key] = _spec['limit']
MODEL_KEYS = REGRESSION_KEYS | CLASSIFICATION_KEYS
STATE_FA = {'succeeded': 'موفق', 'failed': 'ناموفق', 'program_error': 'خطای برنامه', 'timeout': 'مهلت تمام شد',
            'memory_limit': 'سقف حافظه', 'cpu_limit': 'سقف پردازنده', 'output_limit': 'سقف خروجی',
            'artifact_limit': 'سقف فایل خروجی', 'dependency_error': 'خطای وابستگی', 'cancelled': 'متوقف شد',
            'infrastructure_error': 'خطای زیرساخت'}
DIGITS = str.maketrans('0123456789', '۰۱۲۳۴۵۶۷۸۹')


def fa(value):
    return str(value).translate(DIGITS)


def shape(actual, expected):
    """The contracted shape: same keys and same value types, whatever the values."""
    if isinstance(expected, dict):
        return isinstance(actual, dict) and actual.keys() == expected.keys() and all(shape(actual[k], v) for k, v in expected.items())
    if isinstance(expected, list):
        return isinstance(actual, list) and len(actual) == len(expected) and all(shape(a, b) for a, b in zip(actual, expected))
    if isinstance(expected, bool):
        return isinstance(actual, bool)
    if isinstance(expected, (int, float)):
        return type(actual) in (int, float) and math.isfinite(actual)
    if expected is None:
        return actual is None
    return isinstance(actual, str)


def predictions_problem(actual, expected, classification):
    """Why the answer does not have the contracted prediction shape, or '' when it does."""
    if not isinstance(actual, dict) or set(actual) != {'predictions'}:
        return 'نتیجه باید فقط کلید predictions داشته باشد.'
    predictions = actual['predictions']
    if not isinstance(predictions, list):
        return 'predictions باید فهرست باشد.'
    if len(predictions) != len(expected):
        return 'تعداد پیش‌بینی‌ها ' + fa(len(predictions)) + ' است و باید ' + fa(len(expected)) + ' باشد.'
    if classification:
        labels = set(expected)
        if any(type(v) not in (int, float, str) or v not in labels for v in predictions):
            return 'برچسبی در خروجی از کلاس‌های مجاز نیست.'
    elif any(type(v) not in (int, float) or not math.isfinite(v) for v in predictions):
        return 'مقداری در خروجی عددی و متناهی نیست.'
    return ''


def metric(key, actual, expected):
    """The accuracy rule for one split: (passed, why)."""
    predictions = actual['predictions']
    if key in REGRESSION_KEYS:
        mae = sum(abs(a - b) for a, b in zip(predictions, expected)) / len(expected)
        limit = MAE_LIMITS[key]
        return mae <= limit, 'MAE این تقسیم ' + fa(round(mae, 2)) + ' شد و حد پذیرش ' + fa(limit) + ' است.'
    accuracy = sum(a == b for a, b in zip(predictions, expected)) / len(expected)
    scores = []
    for label in set(expected):
        tp = sum(a == b == label for a, b in zip(predictions, expected))
        fp = sum(a == label and b != label for a, b in zip(predictions, expected))
        fn = sum(a != label and b == label for a, b in zip(predictions, expected))
        scores.append(2 * tp / (2 * tp + fp + fn) if 2 * tp + fp + fn else 0)
    f1 = sum(scores) / len(scores)
    limit = SCORE_LIMITS[key]
    return min(accuracy, f1) >= limit, 'accuracy ' + fa(round(accuracy, 2)) + ' و macro-F1 ' + fa(round(f1, 2)) + ' شد و حد پذیرش ' + fa(limit) + ' است.'


def model_reconstruction(payload, actual, files):
    try:
        model = json.loads(unpack(files, 'model.json'))
    except (ValueError, KeyError, TypeError, zlib.error):
        return False, 'فایل model.json خوانده نشد.'
    if not isinstance(model, dict) or set(model) != {'median', 'mean', 'scale', 'coef', 'intercept'}:
        return False, 'ساختار model.json با قرارداد برابر نیست.'
    count = len(payload['features'])
    for field in ('median', 'mean', 'scale', 'coef'):
        values = model[field]
        if not isinstance(values, list) or len(values) != count or any(type(v) not in (int, float) or not math.isfinite(v) for v in values):
            return False, 'ستون ' + field + ' در model.json با تعداد ویژگی‌ها برابر نیست.'
    if type(model['intercept']) not in (int, float) or not math.isfinite(model['intercept']) or any(v <= 0 for v in model['scale']):
        return False, 'intercept یا scale در model.json معتبر نیست.'
    restored = []
    for row in payload['test']:
        values = [model['median'][i] if row[k] is None else row[k] for i, k in enumerate(payload['features'])]
        restored.append(sum((v - model['mean'][i]) / model['scale'][i] * model['coef'][i] for i, v in enumerate(values)) + model['intercept'])
    if not isinstance(actual, dict) or not isinstance(actual.get('predictions'), list) or not close(actual['predictions'], restored):
        return False, 'پیش‌بینی بازسازی‌شده از model.json با result.json برابر نیست.'
    return True, 'model.json بدون اجرای pickle بازسازی شد و با result.json برابر است.'


def boundary(payload, expected):
    """Whether a case exercises an empty, zero, negative or invalid input."""
    if isinstance(expected, dict) and 'error' in expected:
        return True
    return boundary_value(payload)


def boundary_value(value):
    if isinstance(value, str):
        return value.strip() == ''
    if isinstance(value, bool):
        return False
    if isinstance(value, (int, float)):
        return value <= 0
    if isinstance(value, list):
        return len(value) == 0 or any(boundary_value(item) for item in value)
    if isinstance(value, dict):
        if len(value) == 0:
            return True
        # A CSV that carries only its header has no rows to compute over.
        if isinstance(value.get('csv'), str) and len([line for line in value['csv'].splitlines() if line.strip()]) <= 1:
            return True
        return any(boundary_value(item) for item in value.values())
    return False


def _pending(out, total):
    while len(out) < total:
        out.append({'passed': None, 'detail': '', 'execution_state': 'pending'})
    return out[:total]


def _failure(runs, index, message):
    return {'passed': False, 'detail': 'ورودی ' + fa(index + 1) + ': ' + message, 'execution_state': runs[index][2]['state']}


def model_criteria(key, runs, total):
    """The catalogue criteria of a machine-learning challenge, evaluated in order."""
    classification = key in CLASSIFICATION_KEYS
    out = []
    problem = None
    for index, (payload, expected, run, actual) in enumerate(runs):
        if run['state'] != 'succeeded':
            problem = _failure(runs, index, 'اجرای برنامه با وضعیت «' + STATE_FA.get(run['state'], 'ناموفق') + '» پایان یافت.')
            break
        if actual is None:
            problem = _failure(runs, index, 'فایل result.json ساخته نشد یا خوانده نشد.')
            break
        issue = predictions_problem(actual, expected, classification)
        if issue:
            problem = _failure(runs, index, issue)
            break
    if problem:
        out.append(problem)
        return _pending(out, total)
    out.append({'passed': True, 'detail': 'خروجی همهٔ تقسیم‌ها ساختار قرارداد را دارد.', 'execution_state': 'succeeded'})
    for index in range(2):
        if index >= len(runs):
            out.append({'passed': False, 'detail': 'تقسیم آزمون اجرا نشد.', 'execution_state': 'cancelled'})
            return _pending(out, total)
        payload, expected, run, actual = runs[index]
        passed, detail = metric(key, actual, expected)
        out.append({'passed': passed, 'detail': 'تقسیم ' + fa(index + 1) + ': ' + detail, 'execution_state': run['state']})
        if not passed:
            return _pending(out, total)
    if assessment.FAMILY.get(key) == 'pipeline':
        payload, expected, run, actual = runs[0]
        passed, detail = model_reconstruction(payload, actual, run['files'])
        out.append({'passed': passed, 'detail': detail, 'execution_state': run['state']})
        if not passed:
            return _pending(out, total)
    return _pending(out, total)


def model_artifact_criteria(key, runs, total):
    """A model project whose criteria also promise a rendered chart."""
    out = model_criteria(key, runs, 3)
    if len(out) == 3 and all(verdict['passed'] is True for verdict in out):
        required = assessment.ARTIFACTS.get(key, [])
        issue = ''
        for name, kind in required:
            issue = artifact_problem(kind, runs[0][2].get('files', {}), runs[0][1])
            if issue:
                break
        out.append({'passed': not issue,
                    'detail': issue or 'خروجی‌های وعده‌داده‌شده («' + '»، «'.join(n for n, _ in required) + '») معتبرند.',
                    'execution_state': runs[0][2]['state']})
    return _pending(out, total)


def beginner_criteria(key, runs, total):
    """The catalogue criteria of a beginner challenge, evaluated in order."""
    out = []
    problem = None
    for index, (payload, expected, run, actual) in enumerate(runs):
        if run['state'] != 'succeeded':
            problem = _failure(runs, index, 'اجرای برنامه با وضعیت «' + STATE_FA.get(run['state'], 'ناموفق') + '» پایان یافت.')
            break
        if actual is None:
            problem = _failure(runs, index, 'فایل result.json ساخته نشد یا خوانده نشد.')
            break
        if not shape(actual, expected):
            problem = _failure(runs, index, 'ساختار یا نوع خروجی با قرارداد برابر نیست.')
            break
    if problem:
        out.append(problem)
        return _pending(out, total)
    out.append({'passed': True, 'detail': 'خروجی همهٔ ورودی‌ها ساختار قرارداد را دارد.', 'execution_state': 'succeeded'})
    ordinary = [item for item in enumerate(runs) if not boundary(item[1][0], item[1][1])]
    edge = [item for item in enumerate(runs) if boundary(item[1][0], item[1][1])]
    for index, (payload, expected, run, actual) in ordinary:
        if not close(actual, expected):
            out.append(_failure(runs, index, 'مقدارهای خروجی با پاسخ درست برابر نیست.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'محاسبهٔ همهٔ ورودی‌های عادی درست است.', 'execution_state': 'succeeded'})
    for index, (payload, expected, run, actual) in edge:
        if not close(actual, expected):
            out.append(_failure(runs, index, 'حالت مرزی یا ورودی نامعتبر درست مدیریت نشد.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'حالت‌های مرزی و ورودی نامعتبر درست مدیریت شدند.', 'execution_state': 'succeeded'})
    return _pending(out, total)


# ── artifact checks ────────────────────────────────────────────────────────
def markdown_valid(raw):
    """A report has to say something, not just exist."""
    try:
        text = raw.decode('utf-8')
    except UnicodeDecodeError:
        return False
    return len(text.strip()) >= 200 and '##' in text and len(text.split()) >= 30


def cleaned_csv_problem(raw, expected):
    """Why cleaned.csv does not match what the project promised, or ''."""
    try:
        records = list(csv.DictReader(io.StringIO(raw.decode('utf-8'))))
    except (UnicodeDecodeError, csv.Error):
        return 'cleaned.csv خوانده نشد.'
    if not records:
        return 'cleaned.csv هیچ سطری ندارد.'
    if any(cell.strip() == '' for record in records for cell in record.values()):
        return 'cleaned.csv هنوز خانهٔ خالی دارد.'
    if 'rows_after' in expected and len(records) != expected['rows_after']:
        return 'cleaned.csv ' + fa(len(records)) + ' سطر دارد و باید ' + fa(expected['rows_after']) + ' سطر باشد.'
    return ''


def artifact_problem(kind, files, expected):
    if kind == 'png':
        raw = files.get('chart.png', {}).get('data')
        if raw is None:
            return 'فایل chart.png ساخته نشد.'
        if not png_valid(base64.b64decode(raw, validate=True)):
            return 'chart.png تصویر PNG معتبر با ابعاد مجاز نیست.'
        return ''
    if kind == 'markdown':
        raw = files.get('report.md', {}).get('data')
        if raw is None:
            return 'فایل report.md ساخته نشد.'
        return '' if markdown_valid(base64.b64decode(raw, validate=True)) else 'report.md گزارش کوتاه یا ناقص است.'
    if kind == 'clean':
        raw = files.get('cleaned.csv', {}).get('data')
        if raw is None:
            return 'فایل cleaned.csv ساخته نشد.'
        return cleaned_csv_problem(base64.b64decode(raw, validate=True), expected)
    return 'نوع خروجی ناشناخته است.'


def exact_criteria(key, runs, total):
    """The declared checks, in order, stopping at the first one that fails."""
    plan = assessment.CHECKS.get(key) or ['shape', 'ordinary', 'boundary']
    out = []

    def stop(verdict):
        out.append(verdict)
        return _pending(out, total)

    if 'shape' in plan:
        for index, (payload, expected, run, actual) in enumerate(runs):
            if run['state'] != 'succeeded':
                return stop(_failure(runs, index, 'اجرای برنامه با وضعیت «' + STATE_FA.get(run['state'], 'ناموفق') + '» پایان یافت.'))
            if actual is None:
                return stop(_failure(runs, index, 'فایل result.json ساخته نشد یا خوانده نشد.'))
            if not shape(actual, expected):
                return stop(_failure(runs, index, 'ساختار یا نوع خروجی با قرارداد برابر نیست.'))
        out.append({'passed': True, 'detail': 'خروجی همهٔ ورودی‌ها ساختار قرارداد را دارد.', 'execution_state': 'succeeded'})
    if 'ordinary' in plan:
        ordinary = [item for item in enumerate(runs) if not boundary(item[1][0], item[1][1])]
        for index, (payload, expected, run, actual) in ordinary:
            if not close(actual, expected):
                return stop(_failure(runs, index, 'مقدارهای خروجی با پاسخ درست برابر نیست.'))
        out.append({'passed': True, 'detail': 'محاسبهٔ همهٔ ورودی‌های عادی درست است.', 'execution_state': 'succeeded'})
    if 'boundary' in plan:
        edge = [item for item in enumerate(runs) if boundary(item[1][0], item[1][1])]
        for index, (payload, expected, run, actual) in edge:
            if not close(actual, expected):
                return stop(_failure(runs, index, 'حالت مرزی یا ورودی نامعتبر درست مدیریت نشد.'))
        out.append({'passed': True, 'detail': 'حالت‌های مرزی و ورودی نامعتبر درست مدیریت شدند.', 'execution_state': 'succeeded'})
    if 'artifact' in plan:
        required = assessment.ARTIFACTS.get(key, [])
        for name, kind in required:
            issue = artifact_problem(kind, runs[0][2].get('files', {}), runs[0][1])
            if issue:
                return stop({'passed': False, 'detail': issue, 'execution_state': runs[0][2]['state']})
        out.append({'passed': True,
                    'detail': 'همهٔ خروجی‌های وعده‌داده‌شده («' + '»، «'.join(n for n, _ in required) + '») معتبرند.',
                    'execution_state': 'succeeded'})
    return _pending(out, total)


# ── label-free quality measures, standard library only ─────────────────────
def _distance(left, right):
    return math.sqrt(sum((a - b) ** 2 for a, b in zip(left, right)))


def _normalized(vectors):
    if not vectors:
        return []
    width = len(vectors[0])
    scales = []
    for column in range(width):
        values = [row[column] for row in vectors]
        centre = sum(values) / len(values)
        spread = math.sqrt(sum((v - centre) ** 2 for v in values) / max(1, len(values) - 1)) or 1.0
        scales.append((centre, spread))
    return [[(row[c] - scales[c][0]) / scales[c][1] for c in range(width)] for row in vectors]


def silhouette(vectors, labels):
    groups = {}
    for vector, label in zip(vectors, labels):
        groups.setdefault(label, []).append(vector)
    if len(groups) < 2:
        return -1.0
    scores = []
    for vector, label in zip(vectors, labels):
        own = groups[label]
        if len(own) < 2:
            scores.append(0.0)
            continue
        a = sum(_distance(vector, other) for other in own) / (len(own) - 1)
        b = min(sum(_distance(vector, other) for other in members) / len(members)
                for name, members in groups.items() if name != label)
        scores.append((b - a) / max(a, b) if max(a, b) else 0.0)
    return sum(scores) / len(scores)


def adjusted_rand(truth, predicted):
    """Rand index corrected for chance, so a lucky split cannot pass."""
    pairs = {}
    for left in range(len(truth)):
        for right in range(left + 1, len(truth)):
            key = (truth[left] == truth[right], predicted[left] == predicted[right])
            pairs[key] = pairs.get(key, 0) + 1
    same_true = sum(1 for i in range(len(truth)) for j in range(i + 1, len(truth)) if truth[i] == truth[j])
    same_pred = sum(1 for i in range(len(predicted)) for j in range(i + 1, len(predicted)) if predicted[i] == predicted[j])
    total = len(truth) * (len(truth) - 1) / 2
    if not total:
        return 0.0
    both = pairs.get((True, True), 0)
    expected = same_true * same_pred / total
    maximum = (same_true + same_pred) / 2
    return (both - expected) / (maximum - expected) if maximum != expected else 0.0


def _labels_problem(actual, count):
    if not isinstance(actual, dict) or set(actual) != {'predictions'}:
        return 'نتیجه باید فقط کلید predictions داشته باشد.'
    predictions = actual['predictions']
    if not isinstance(predictions, list) or len(predictions) != count:
        return 'predictions باید فهرستی با ' + fa(count) + ' برچسب باشد.'
    if any(type(v) not in (int, str) for v in predictions):
        return 'برچسب‌ها باید عدد یا متن باشند.'
    return ''


def clustering_criteria(key, runs, total):
    out = []
    for index, (payload, expected, run, actual) in enumerate(runs):
        if run['state'] != 'succeeded':
            out.append(_failure(runs, index, 'اجرای برنامه با وضعیت «' + STATE_FA.get(run['state'], 'ناموفق') + '» پایان یافت.'))
            return _pending(out, total)
        if actual is None:
            out.append(_failure(runs, index, 'فایل result.json ساخته نشد یا خوانده نشد.'))
            return _pending(out, total)
        issue = _labels_problem(actual, len(payload['data']))
        if issue:
            out.append(_failure(runs, index, issue))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'خروجی هر تقسیم یک برچسب برای هر نمونه دارد.', 'execution_state': 'succeeded'})
    details = []
    for index, (payload, expected, run, actual) in enumerate(runs):
        labels = actual['predictions']
        if expected.get('ari') is not None:
            score = adjusted_rand(expected['labels'], labels)
            passed, label = score >= expected['ari'], 'ARI'
        else:
            vectors = _normalized([[float(row[name]) for name in expected['features']] for row in payload['data']])
            score = silhouette(vectors, labels)
            passed, label = score >= expected['threshold'], 'silhouette'
        details.append(label + ' ' + fa(round(score, 3)))
        if not passed:
            out.append(_failure(runs, index, 'کیفیت خوشه‌بندی کافی نیست (' + label + ' ' + fa(round(score, 3)) + ').'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'کیفیت خوشه‌بندی هر تقسیم: ' + '، '.join(details) + '.', 'execution_state': 'succeeded'})
    for index, (payload, expected, run, actual) in enumerate(runs):
        counts = {}
        for label in actual['predictions']:
            counts[label] = counts.get(label, 0) + 1
        share = min(counts.values()) / len(actual['predictions'])
        if not 2 <= len(counts) <= expected['max_k'] or share < 0.05:
            out.append(_failure(runs, index, 'خوشه‌ها نامتوازن یا خارج از بازهٔ مجازند.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'هیچ خوشه‌ای خالی یا ناچیز نیست.', 'execution_state': 'succeeded'})
    return _pending(out, total)


def pca_criteria(key, runs, total):
    out = []
    for index, (payload, expected, run, actual) in enumerate(runs):
        if run['state'] != 'succeeded':
            out.append(_failure(runs, index, 'اجرای برنامه با وضعیت «' + STATE_FA.get(run['state'], 'ناموفق') + '» پایان یافت.'))
            return _pending(out, total)
        if actual is None:
            out.append(_failure(runs, index, 'فایل result.json ساخته نشد یا خوانده نشد.'))
            return _pending(out, total)
        components, explained = actual.get('components'), actual.get('explained')
        width = len(expected['features'])
        if set(actual) != {'components', 'explained'} or not isinstance(components, list) or not isinstance(explained, list) \
                or len(components) != expected['components'] or len(explained) != expected['components'] \
                or any(not isinstance(row, list) or len(row) != width or any(type(v) not in (int, float) for v in row) for row in components) \
                or any(type(v) not in (int, float) or not 0 < v <= 1 for v in explained):
            out.append(_failure(runs, index, 'ساختار explained و components با قرارداد برابر نیست.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'خروجی تحلیل مؤلفه‌های اصلی ساختار درست را دارد.', 'execution_state': 'succeeded'})
    for index, (payload, expected, run, actual) in enumerate(runs):
        covered = sum(actual['explained'])
        if covered < expected['coverage']:
            out.append(_failure(runs, index, 'مجموع واریانس توجیه‌شده ' + fa(round(covered, 3)) + ' است و حداقل ' + fa(expected['coverage']) + ' لازم است.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'مؤلفه‌ها به‌اندازهٔ کافی از واریانس داده را نگه می‌دارند.', 'execution_state': 'succeeded'})
    for index, (payload, expected, run, actual) in enumerate(runs):
        rows_ = actual['components']
        norms = [math.sqrt(sum(v * v for v in row)) for row in rows_]
        dots = [abs(sum(a * b for a, b in zip(rows_[i], rows_[j])))
                for i in range(len(rows_)) for j in range(i + 1, len(rows_))]
        if any(abs(n - 1) > 0.02 for n in norms) or any(d > 0.02 for d in dots):
            out.append(_failure(runs, index, 'مؤلفه‌ها یکه و متعامد نیستند.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'مؤلفه‌ها یکه و متعامدند.', 'execution_state': 'succeeded'})
    return _pending(out, total)


def anomaly_criteria(key, runs, total):
    out = []
    for index, (payload, expected, run, actual) in enumerate(runs):
        if run['state'] != 'succeeded':
            out.append(_failure(runs, index, 'اجرای برنامه با وضعیت «' + STATE_FA.get(run['state'], 'ناموفق') + '» پایان یافت.'))
            return _pending(out, total)
        if actual is None:
            out.append(_failure(runs, index, 'فایل result.json ساخته نشد یا خوانده نشد.'))
            return _pending(out, total)
        issue = _labels_problem(actual, len(payload['data']))
        if issue:
            out.append(_failure(runs, index, issue))
            return _pending(out, total)
        if any(v not in (0, 1) for v in actual['predictions']):
            out.append(_failure(runs, index, 'برچسب ناهنجاری باید صفر یا یک باشد.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'خروجی برای هر نمونه یک برچسب صفر یا یک دارد.', 'execution_state': 'succeeded'})
    for index, (payload, expected, run, actual) in enumerate(runs):
        predicted, truth = actual['predictions'], expected['labels']
        tp = sum(1 for a, b in zip(predicted, truth) if a == 1 and b == 1)
        fp = sum(1 for a, b in zip(predicted, truth) if a == 1 and b == 0)
        fn = sum(1 for a, b in zip(predicted, truth) if a == 0 and b == 1)
        f1 = 2 * tp / (2 * tp + fp + fn) if 2 * tp + fp + fn else 0.0
        if f1 < expected['f1']:
            out.append(_failure(runs, index, 'F1 ناهنجاری ' + fa(round(f1, 3)) + ' است و حداقل ' + fa(expected['f1']) + ' لازم است.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'ناهنجاری‌ها با F1 کافی شناسایی شدند.', 'execution_state': 'succeeded'})
    for index, (payload, expected, run, actual) in enumerate(runs):
        rate = sum(actual['predictions']) / len(actual['predictions'])
        if rate > expected['rate']:
            out.append(_failure(runs, index, 'نرخ هشدار ' + fa(round(rate, 3)) + ' از سقف ' + fa(expected['rate']) + ' بیشتر است.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'هشدارها به بخش کوچکی از داده محدود ماندند.', 'execution_state': 'succeeded'})
    return _pending(out, total)


def rules_criteria(key, runs, total):
    out = []
    for index, (payload, expected, run, actual) in enumerate(runs):
        if run['state'] != 'succeeded':
            out.append(_failure(runs, index, 'اجرای برنامه با وضعیت «' + STATE_FA.get(run['state'], 'ناموفق') + '» پایان یافت.'))
            return _pending(out, total)
        if actual is None:
            out.append(_failure(runs, index, 'فایل result.json ساخته نشد یا خوانده نشد.'))
            return _pending(out, total)
        rules = actual.get('rules') if isinstance(actual, dict) else None
        if not isinstance(rules, list) or not rules or any(
                not isinstance(rule, dict) or set(rule) != {'antecedent', 'consequent', 'support', 'confidence'}
                or not isinstance(rule['antecedent'], str) or not isinstance(rule['consequent'], str)
                or type(rule['support']) not in (int, float) or type(rule['confidence']) not in (int, float)
                for rule in rules):
            out.append(_failure(runs, index, 'قواعد خروجی ساختار موردانتظار را ندارند.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'هر قاعده پیش‌ایند، نتیجه، support و confidence دارد.', 'execution_state': 'succeeded'})
    for index, (payload, expected, run, actual) in enumerate(runs):
        top = expected['top']
        match = next((rule for rule in actual['rules']
                      if rule['antecedent'] == top['antecedent'] and rule['consequent'] == top['consequent']), None)
        if not match or abs(match['support'] - top['support']) > 0.02 or abs(match['confidence'] - top['confidence']) > 0.02:
            out.append(_failure(runs, index, 'قاعدهٔ غالب با support و confidence درست گزارش نشد.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'قاعدهٔ غالب با پشتیبانی و اطمینان درست گزارش شد.', 'execution_state': 'succeeded'})
    for index, (payload, expected, run, actual) in enumerate(runs):
        if any(not 0 <= rule['support'] <= 1 or not 0 <= rule['confidence'] <= 1 for rule in actual['rules']) \
                or any(rule['support'] < payload['min_support'] - 0.02 for rule in actual['rules']):
            out.append(_failure(runs, index, 'قاعده‌ای خارج از بازهٔ مجاز یا زیر آستانهٔ پشتیبانی گزارش شد.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'همهٔ قواعد در بازهٔ معتبر و بالای آستانهٔ پشتیبانی‌اند.', 'execution_state': 'succeeded'})
    return _pending(out, total)


def validate(key, payload, actual, expected, files):
    """One case, one boolean: the check a caller made before criteria were named."""
    family = assessment.FAMILY.get(key)
    if family in ('supervised', 'pipeline'):
        if predictions_problem(actual, expected, key in CLASSIFICATION_KEYS):
            return False
        if not metric(key, actual, expected)[0]:
            return False
        if family == 'pipeline' and not model_reconstruction(payload, actual, files)[0]:
            return False
        return True
    if family in ('clustering', 'anomaly'):
        return not _labels_problem(actual, len(payload.get('data', expected.get('labels', []))))
    if family == 'pca':
        return isinstance(actual, dict) and set(actual) == {'components', 'explained'}
    if family == 'rules':
        return isinstance(actual, dict) and isinstance(actual.get('rules'), list)
    return close(actual, expected)


EVALUATORS = {
    'exact': lambda key, runs, total: exact_criteria(key, runs, total),
    'artifact': lambda key, runs, total: exact_criteria(key, runs, total),
    'supervised': lambda key, runs, total: model_criteria(key, runs, total),
    'pipeline': lambda key, runs, total: model_criteria(key, runs, total),
    'model+artifact': lambda key, runs, total: model_artifact_criteria(key, runs, total),
    'clustering': lambda key, runs, total: clustering_criteria(key, runs, total),
    'pca': lambda key, runs, total: pca_criteria(key, runs, total),
    'anomaly': lambda key, runs, total: anomaly_criteria(key, runs, total),
    'rules': lambda key, runs, total: rules_criteria(key, runs, total),
}


def grade(job, execute, image, cancelled):
    spec = job['assessment']
    if spec['version'] != version():
        return {'state': 'infrastructure_error', 'stdout': '', 'stderr': 'Curriculum version mismatch.', 'files': {}}
    definition = next(item for item in definitions() if item['key'] == spec['key'])
    criteria = definition['criteria']
    seed = int(hashlib.sha256(job['id'].encode()).hexdigest()[:16], 16)
    started = time.monotonic()
    runs, last = [], None
    for payload, expected in cases(spec['key'], seed):
        if cancelled():
            return {'state': 'cancelled', 'stdout': '', 'stderr': '', 'files': {}}
        if time.monotonic() - started > 120:
            return {'state': 'timeout', 'stdout': '', 'stderr': 'Assessment time budget exceeded.', 'files': {}}
        # Every module of a multi-file project runs, but data still arrives
        # through request.json, so a dataset file never has to be shipped into
        # the sandbox and the held-out answer never leaves the grader.
        files = {k: v for k, v in job['files'].items()
                 if k == 'requirements.txt' or (k.endswith('.py') and v.get('kind') == 'file')}
        files['request.json'] = pack(json.dumps(payload, allow_nan=False))
        # Expectations, holdout labels and verdict logic never enter the sandbox.
        run = execute({**job, 'files': files, 'entrypoint': 'main.py'}, image, lambda: cancelled() or time.monotonic() - started > 120)
        last = run
        if run['state'] in ('infrastructure_error', 'cancelled'):
            return run
        actual = None
        if run['state'] == 'succeeded':
            try:
                actual = json.loads(unpack(run['files'], 'result.json'))
            except (ValueError, KeyError, TypeError, OverflowError, ZeroDivisionError, zlib.error, UnicodeError):
                actual = None
        runs.append((payload, expected, run, actual))
        # The first criterion needs a readable answer from every split, so a run
        # that already failed cannot be rescued by spending the sandbox on the
        # splits after it.
        if actual is None:
            break
    evaluate = EVALUATORS[assessment.FAMILY.get(spec['key'], 'supervised' if spec['key'] in MODEL_KEYS else 'exact')]
    verdicts = evaluate(spec['key'], runs, len(criteria))
    checks = [{'id': 'c' + str(index + 1), 'order': index + 1, 'name': criteria[index],
               'passed': verdict['passed'], 'execution_state': verdict['execution_state'], 'detail': verdict['detail']}
              for index, verdict in enumerate(verdicts)]
    return {'state': 'succeeded', 'stdout': (last or {}).get('stdout', ''), 'stderr': (last or {}).get('stderr', ''),
            'files': {k: v for k, v in (last or {}).get('files', {}).items()
                      if k in ('result.json', 'chart.png', 'cleaned.csv', 'model.json', 'report.md')},
            'assessment': {'key': spec['key'], 'version': spec['version'],
                           'passed': bool(checks) and all(check['passed'] is True for check in checks), 'checks': checks}}
