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


# The program a notebook is graded as. Its cells are joined in order, the
# notebook's own runner cell is skipped (it would run the solution twice), and
# this tail calls `solve` exactly the way the catalogue's contract says.
NOTEBOOK_RUNNER_TAG = 'noventix-runner'
# The notebook document stores a cell's text, not its metadata, so the marker
# also lives in the cell itself: the runner cell must survive a save and still
# be skipped, or the solution would run twice for every case.
NOTEBOOK_RUNNER_MARK = '# noventix:runner'
NOTEBOOK_HARNESS = """

# --- noventix assessment ---
import json as _noventix_json
from pathlib import Path as _noventix_path

_noventix_result = solve(_noventix_json.loads(_noventix_path('request.json').read_text()))
_noventix_path('result.json').write_text(_noventix_json.dumps(_noventix_result, allow_nan=False))
"""


def notebook_source(files, path):
    """The Python program a saved notebook stands for, or None if unreadable.

    A notebook is the project's solution file for the three data subjects, so
    the assessment reads the same cells the learner ran. Cells are joined in
    document order; the runner cell is skipped by its in-cell marker (and by
    its tag on a notebook that still carries one), and IPython magics
    (`%matplotlib inline`) and shell escapes (`!pip ...`) are dropped because a
    plain script has no interpreter for them.
    """
    try:
        document = json.loads(unpack(files, path).decode('utf-8'))
    except (ValueError, KeyError, TypeError, UnicodeError):
        return None
    cells = document.get('cells') if isinstance(document, dict) else None
    if not isinstance(cells, list):
        return None
    parts = []
    for cell in cells:
        if not isinstance(cell, dict) or cell.get('cell_type') != 'code':
            continue
        metadata = cell.get('metadata')
        tags = metadata.get('tags') if isinstance(metadata, dict) else None
        if isinstance(tags, list) and NOTEBOOK_RUNNER_TAG in tags:
            continue
        source = cell.get('source')
        text = ''.join(source) if isinstance(source, list) else source if isinstance(source, str) else ''
        head = next((line.strip() for line in text.splitlines() if line.strip()), '')
        if head.startswith(NOTEBOOK_RUNNER_MARK):
            continue
        kept = [line for line in text.splitlines() if not line.lstrip().startswith(('%', '!'))]
        parts.append('\n'.join(kept))
    return '\n\n'.join(parts) + NOTEBOOK_HARNESS


def png_pixels(raw):
    """The header and the decoded pixels of a PNG, or None when it is broken."""
    if not raw.startswith(b'\x89PNG\r\n\x1a\n') or len(raw)>1_048_576:
        return None
    offset, compressed, dimensions, ended = 8, bytearray(), None, False
    while offset+12 <= len(raw):
        size = int.from_bytes(raw[offset:offset+4], 'big')
        kind = raw[offset+4:offset+8]
        content = raw[offset+8:offset+8+size]
        if offset+12+size > len(raw) or zlib.crc32(kind+content) & 0xffffffff != int.from_bytes(raw[offset+8+size:offset+12+size], 'big'):
            return None
        if kind == b'IHDR':
            if size != 13: return None
            width, height, depth, color, compression, filtering, interlace = struct.unpack('>IIBBBBB', content)
            if not (1 <= width <= 4096 and 1 <= height <= 4096 and depth == 8 and color in (0,2,4,6) and compression == filtering == interlace == 0):
                return None
            channels = {0: 1, 2: 3, 4: 2, 6: 4}[color]
            dimensions = width, height, channels
        elif kind == b'IDAT': compressed.extend(content)
        elif kind == b'IEND': ended = True; break
        offset += size+12
    if not ended or not dimensions: return None
    decoder = zlib.decompressobj()
    try:
        decoded = decoder.decompress(bytes(compressed), 8_000_001)
    except zlib.error:
        return None
    width, height, channels = dimensions
    if not decoder.eof or len(decoded) != height*(width*channels+1):
        return None
    return dimensions, decoded


def png_valid(raw):
    """A chart: a picture with real detail, in the size a rendered chart has."""
    parsed = png_pixels(raw)
    if parsed is None: return False
    (width, height, _), decoded = parsed
    return 320 <= width <= 1600 and 200 <= height <= 1200 and len(set(decoded)) > 8


def png_image_valid(raw):
    """A picture a project produced: any size and any content the reader chose."""
    return png_pixels(raw) is not None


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
    """Whether a case exercises an empty, missing, zero or invalid input."""
    if isinstance(expected, dict) and 'error' in expected:
        return True
    return boundary_value(payload)


def boundary_value(value):
    """An edge the project has to answer for, not ordinary data that happens to be small.

    A negative number is data: a sub-zero temperature, an overdue task, a loss.
    Only a missing value, an empty collection, an empty text or a zero — the
    shapes that make a division or a range meaningless — count as an edge, so a
    project whose ordinary split happens to contain a negative number is still
    graded on its ordinary arithmetic instead of being filed under boundaries.
    """
    if value is None:
        return True
    if isinstance(value, str):
        return value.strip() == ''
    if isinstance(value, bool):
        return False
    if isinstance(value, (int, float)):
        return value == 0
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


def _failure(runs, index, message, hint=''):
    verdict = {'passed': False, 'detail': 'ورودی ' + fa(index + 1) + ': ' + message, 'execution_state': runs[index][2]['state']}
    if hint:
        verdict['hint'] = hint
    return verdict


# ── readable differences ───────────────────────────────────────────────────
# A failed criterion says what was compared and what came back, not "the output
# is wrong". The first difference is enough: a report that lists every leaf of
# a wrong table is noise, and the learner fixes one thing at a time anyway.
def _short(value, limit=48):
    try:
        text = json.dumps(value, ensure_ascii=False, allow_nan=False)
    except (TypeError, ValueError):
        text = repr(value)
    text = ' '.join(text.split())
    return text if len(text) <= limit else text[:limit - 1] + '…'


def _join(path, key):
    return key if not path else path + '.' + key


def contract_problem(actual, expected, path='خروجی'):
    """Why the answer does not have the promised shape, naming the first field that differs."""
    if isinstance(expected, dict):
        if not isinstance(actual, dict):
            return '«' + path + '» باید شیء باشد و ' + _type_name(actual) + ' است.'
        missing = [key for key in expected if key not in actual]
        if missing:
            return 'کلید «' + _join(path, missing[0]) + '» در خروجی نیست.'
        extra = [key for key in actual if key not in expected]
        if extra:
            return 'کلید ناخواستهٔ «' + _join(path, extra[0]) + '» در خروجی هست.'
        for key, value in expected.items():
            issue = contract_problem(actual[key], value, _join(path, key))
            if issue:
                return issue
        return ''
    if isinstance(expected, list):
        if not isinstance(actual, list):
            return '«' + path + '» باید فهرست باشد و ' + _type_name(actual) + ' است.'
        if len(actual) != len(expected):
            return 'تعداد اعضای «' + path + '» باید ' + fa(len(expected)) + ' باشد و ' + fa(len(actual)) + ' است.'
        for index, (item, want) in enumerate(zip(actual, expected)):
            issue = contract_problem(item, want, path + '[' + fa(index + 1) + ']')
            if issue:
                return issue
        return ''
    if isinstance(expected, bool):
        return '' if isinstance(actual, bool) else '«' + path + '» باید درست/نادرست باشد و ' + _type_name(actual) + ' است.'
    if isinstance(expected, (int, float)):
        return '' if type(actual) in (int, float) and math.isfinite(actual) else '«' + path + '» باید عدد متناهی باشد و ' + _type_name(actual) + ' است.'
    if expected is None:
        return '' if actual is None else '«' + path + '» باید null باشد و ' + _short(actual) + ' است.'
    return '' if isinstance(actual, str) else '«' + path + '» باید متن باشد و ' + _type_name(actual) + ' است.'


def _type_name(value):
    if value is None:
        return 'null'
    if isinstance(value, bool):
        return 'درست/نادرست'
    if isinstance(value, (int, float)):
        return 'عدد'
    if isinstance(value, str):
        return 'متن'
    if isinstance(value, list):
        return 'فهرست'
    if isinstance(value, dict):
        return 'شیء'
    return type(value).__name__


def value_problem(actual, expected, path='خروجی'):
    """The first leaf whose value differs: what was expected and what came back."""
    if isinstance(expected, dict) and isinstance(actual, dict):
        for key, value in expected.items():
            if key in actual:
                issue = value_problem(actual[key], value, _join(path, key))
                if issue:
                    return issue
        return ''
    if isinstance(expected, list) and isinstance(actual, list) and len(actual) == len(expected):
        for index, (item, want) in enumerate(zip(actual, expected)):
            issue = value_problem(item, want, path + '[' + fa(index + 1) + ']')
            if issue:
                return issue
        return ''
    if isinstance(expected, bool):
        return '' if actual is expected else '«' + path + '» باید ' + _short(expected) + ' باشد و ' + _short(actual) + ' است.'
    if isinstance(expected, (int, float)):
        if type(actual) in (int, float) and math.isfinite(actual) and math.isclose(actual, expected, rel_tol=1e-5, abs_tol=1e-5):
            return ''
        return '«' + path + '» باید ' + _short(round(float(expected), 4)) + ' باشد و ' + _short(actual) + ' است.'
    return '' if actual == expected else '«' + path + '» باید ' + _short(expected) + ' باشد و ' + _short(actual) + ' است.'


SHAPE_HINT = 'کلیدها، ترتیب فهرست‌ها و نوع مقدارهای خروجی را دقیقاً با قرارداد چالش یکی کن.'
VALUE_HINT = 'همین فیلد را برای ورودی گزارش‌شده دوباره حساب کن؛ خروجی باید با پاسخ درست برابر باشد، نه با نمونهٔ راهنما.'
EDGE_HINT = 'ورودی نامعتبر را تشخیص بده و به‌جای محاسبهٔ اشتباه، خطای خواسته‌شده در صورت مسئله را برگردان.'


def model_criteria(key, runs, total):
    """The catalogue criteria of a machine-learning challenge, evaluated in order."""
    classification = key in CLASSIFICATION_KEYS
    out = []
    problem = None
    for index, (payload, expected, run, actual) in enumerate(runs):
        if run['state'] != 'succeeded':
            problem = _failure(runs, index, 'اجرای برنامه با وضعیت «' + STATE_FA.get(run['state'], 'ناموفق') + '» پایان یافت.', 'پیام خطای پایتون را در Output بخوان و اجرا را تا رسیدن به result.json درست کن.')
            break
        if actual is None:
            problem = _failure(runs, index, 'فایل result.json ساخته نشد یا خوانده نشد.', 'predictions را با json.dump در result.json بنویس.')
            break
        issue = predictions_problem(actual, expected, classification)
        if issue:
            problem = _failure(runs, index, issue, 'برای هر سطر test دقیقاً یک پیش‌بینی تولید کن و ستون هدف را از ویژگی‌های ورودی جدا نگه دار.')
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
        verdict = {'passed': passed, 'detail': 'تقسیم ' + fa(index + 1) + ': ' + detail, 'execution_state': run['state']}
        if not passed:
            verdict['hint'] = 'مدل را فقط روی train آموزش بده و پیش‌بینی را روی test بساز؛ تقسیم‌ها مستقل‌اند و پاسخ درست همراه کد فرستاده نمی‌شود.'
        out.append(verdict)
        if not passed:
            return _pending(out, total)
    if assessment.FAMILY.get(key) == 'pipeline':
        payload, expected, run, actual = runs[0]
        passed, detail = model_reconstruction(payload, actual, run['files'])
        verdict = {'passed': passed, 'detail': detail, 'execution_state': run['state']}
        if not passed:
            verdict['hint'] = 'model.json را با همان پنج کلید median، mean، scale، coef و intercept بنویس و پیش‌بینی را با همان پارامترها بساز.'
        out.append(verdict)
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
            issue = artifact_problem(kind, runs[0][2].get('files', {}), runs[0][1], name)
            if issue:
                break
        out.append({'passed': not issue,
                    'detail': issue or 'خروجی‌های وعده‌داده‌شده («' + '»، «'.join(n for n, _ in required) + '») معتبرند.',
                    'execution_state': runs[0][2]['state']})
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


def artifact_problem(kind, files, expected, name='chart.png'):
    if kind in ('png', 'image'):
        raw = files.get(name, {}).get('data')
        if raw is None:
            return 'فایل ' + name + ' ساخته نشد.'
        valid = png_image_valid if kind == 'image' else png_valid
        if not valid(base64.b64decode(raw, validate=True)):
            return name + (' تصویر PNG معتبر نیست.' if kind == 'image' else ' تصویر PNG معتبر با ابعاد مجاز نیست.')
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
                return stop(_failure(runs, index, 'اجرای برنامه با وضعیت «' + STATE_FA.get(run['state'], 'ناموفق') + '» پایان یافت.', 'پیام خطای پایتون را در Output بخوان و اجرا را تا رسیدن به result.json درست کن.'))
            if actual is None:
                return stop(_failure(runs, index, 'فایل result.json ساخته نشد یا خوانده نشد.', 'نتیجه را با json.dump در فایل result.json بنویس؛ چاپ در ترمینال جای آن را نمی‌گیرد.'))
            issue = contract_problem(actual, expected)
            if issue:
                return stop(_failure(runs, index, issue, SHAPE_HINT))
        out.append({'passed': True, 'detail': 'خروجی همهٔ ورودی‌ها ساختار قرارداد را دارد.', 'execution_state': 'succeeded'})
    if 'ordinary' in plan:
        ordinary = [item for item in enumerate(runs) if not boundary(item[1][0], item[1][1])]
        if not ordinary:
            return stop({'passed': False, 'detail': 'این معیار ورودی عادی برای آزمون ندارد؛ تعریف چالش ناقص است.', 'execution_state': 'succeeded'})
        for index, (payload, expected, run, actual) in ordinary:
            if not close(actual, expected):
                return stop(_failure(runs, index, value_problem(actual, expected) or 'مقدارهای خروجی با پاسخ درست برابر نیست.', VALUE_HINT))
        out.append({'passed': True, 'detail': 'محاسبهٔ همهٔ ورودی‌های عادی درست است.', 'execution_state': 'succeeded'})
    if 'boundary' in plan:
        edge = [item for item in enumerate(runs) if boundary(item[1][0], item[1][1])]
        if not edge:
            return stop({'passed': False, 'detail': 'این معیار ورودی مرزی برای آزمون ندارد؛ تعریف چالش ناقص است.', 'execution_state': 'succeeded'})
        for index, (payload, expected, run, actual) in edge:
            if not close(actual, expected):
                return stop(_failure(runs, index, value_problem(actual, expected) or 'حالت مرزی یا ورودی نامعتبر درست مدیریت نشد.', EDGE_HINT))
        out.append({'passed': True, 'detail': 'حالت‌های مرزی و ورودی نامعتبر درست مدیریت شدند.', 'execution_state': 'succeeded'})
    if 'artifact' in plan:
        required = assessment.ARTIFACTS.get(key, [])
        for name, kind in required:
            issue = artifact_problem(kind, runs[0][2].get('files', {}), runs[0][1], name)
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
            out.append(_failure(runs, index, 'کیفیت خوشه‌بندی کافی نیست (' + label + ' ' + fa(round(score, 3)) + ').', 'ویژگی‌ها را قبل از محاسبهٔ فاصله مقیاس کن و تعداد خوشه را با k داده‌شده هماهنگ نگه دار.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'کیفیت خوشه‌بندی هر تقسیم: ' + '، '.join(details) + '.', 'execution_state': 'succeeded'})
    for index, (payload, expected, run, actual) in enumerate(runs):
        counts = {}
        for label in actual['predictions']:
            counts[label] = counts.get(label, 0) + 1
        share = min(counts.values()) / len(actual['predictions'])
        if not 2 <= len(counts) <= expected['max_k'] or share < 0.05:
            out.append(_failure(runs, index, 'خوشه‌ها نامتوازن یا خارج از بازهٔ مجازند.', 'هیچ نمونه‌ای نباید بی‌برچسب بماند و هیچ خوشه‌ای نباید تقریباً خالی باشد.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'هیچ خوشه‌ای خالی یا ناچیز نیست.', 'execution_state': 'succeeded'})
    return _pending(out, total)


def pca_criteria(key, runs, total):
    out = []
    for index, (payload, expected, run, actual) in enumerate(runs):
        if run['state'] != 'succeeded':
            out.append(_failure(runs, index, 'اجرای برنامه با وضعیت «' + STATE_FA.get(run['state'], 'ناموفق') + '» پایان یافت.', 'پیام خطای پایتون را در Output بخوان.'))
            return _pending(out, total)
        if actual is None:
            out.append(_failure(runs, index, 'فایل result.json ساخته نشد یا خوانده نشد.', 'components و explained را با json.dump در result.json بنویس.'))
            return _pending(out, total)
        components, explained = actual.get('components'), actual.get('explained')
        width = len(expected['features'])
        if set(actual) != {'components', 'explained'} or not isinstance(components, list) or not isinstance(explained, list) \
                or len(components) != expected['components'] or len(explained) != expected['components'] \
                or any(not isinstance(row, list) or len(row) != width or any(type(v) not in (int, float) for v in row) for row in components) \
                or any(type(v) not in (int, float) or not 0 < v <= 1 for v in explained):
            out.append(_failure(runs, index, 'ساختار explained و components با قرارداد برابر نیست.', SHAPE_HINT))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'خروجی تحلیل مؤلفه‌های اصلی ساختار درست را دارد.', 'execution_state': 'succeeded'})
    # The components have to be the data's own principal directions, not any
    # orthonormal pair: the grader recomputes the correlation matrix, its
    # eigenvalues and its top-k subspace, and compares the subspace (which is
    # blind to the sign each solver picks) and the variance shares.
    for index, (payload, expected, run, actual) in enumerate(runs):
        truth = _principal_axes(payload, expected['features'], expected['components'])
        if truth is None:
            continue
        ratios, projector = truth
        covered = sum(actual['explained'])
        if covered < expected['coverage']:
            out.append(_failure(runs, index, 'مجموع واریانس توجیه‌شده ' + fa(round(covered, 3)) + ' است و حداقل ' + fa(expected['coverage']) + ' لازم است.'))
            return _pending(out, total)
        drift = max(abs(given - want) for given, want in zip(actual['explained'], ratios))
        if drift > 0.02:
            out.append(_failure(runs, index, 'سهم واریانس گزارش‌شده با سهم واقعی مؤلفه‌های اصلی برابر نیست (اختلاف تا ' + fa(round(drift, 3)) + ').', 'سهم هر مؤلفه را از نسبت مقدار ویژهٔ همان مؤلفه به مجموع مقدارهای ویژه حساب کن.'))
            return _pending(out, total)
        distance = _subspace_distance(actual['components'], projector)
        if distance > 0.05:
            out.append(_failure(runs, index, 'مؤلفه‌های گزارش‌شده زیرفضای مؤلفه‌های اصلی همین داده نیستند.', 'بردارهای ویژهٔ ماتریس کوواریانس را به ترتیب نزولی مقدار ویژه بردار؛ یک جفت بردار یکهٔ دلخواه جواب نیست.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'مؤلفه‌ها همان جهت‌های اصلی داده‌اند و سهم واریانس گزارش‌شده با سهم واقعی برابر است.', 'execution_state': 'succeeded'})
    for index, (payload, expected, run, actual) in enumerate(runs):
        rows_ = actual['components']
        norms = [math.sqrt(sum(v * v for v in row)) for row in rows_]
        dots = [abs(sum(a * b for a, b in zip(rows_[i], rows_[j])))
                for i in range(len(rows_)) for j in range(i + 1, len(rows_))]
        if any(abs(n - 1) > 0.02 for n in norms) or any(d > 0.02 for d in dots):
            out.append(_failure(runs, index, 'مؤلفه‌ها یکه و متعامد نیستند.', 'هر مؤلفه را بر طولش تقسیم کن؛ دو مؤلفه نباید هم‌جهت باشند.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'مؤلفه‌ها یکه و متعامدند.', 'execution_state': 'succeeded'})
    return _pending(out, total)


def _standardised(records, features):
    """The z-scored feature matrix the PCA contract asks for."""
    matrix = [[float(row[name]) for name in features] for row in records]
    width = len(features)
    columns = [[row[c] for row in matrix] for c in range(width)]
    centres = [sum(column) / len(column) for column in columns]
    spreads = [math.sqrt(sum((value - centre) ** 2 for value in column) / len(column)) or 1.0
               for column, centre in zip(columns, centres)]
    return [[(row[c] - centres[c]) / spreads[c] for c in range(width)] for row in matrix]


def _eigen_symmetric(matrix):
    """Eigenvalues and eigenvectors of a small symmetric matrix, by Jacobi rotations."""
    size = len(matrix)
    work = [row[:] for row in matrix]
    vectors = [[1.0 if i == j else 0.0 for j in range(size)] for i in range(size)]
    for _ in range(100):
        off = math.sqrt(sum(work[i][j] ** 2 for i in range(size) for j in range(size) if i != j))
        if off < 1e-12:
            break
        for p in range(size - 1):
            for q in range(p + 1, size):
                if abs(work[p][q]) < 1e-15:
                    continue
                theta = (work[q][q] - work[p][p]) / (2 * work[p][q])
                turn = (1.0 if theta >= 0 else -1.0) / (abs(theta) + math.sqrt(theta * theta + 1))
                cosine = 1 / math.sqrt(turn * turn + 1)
                sine = turn * cosine
                for k in range(size):
                    left, right = work[k][p], work[k][q]
                    work[k][p], work[k][q] = cosine * left - sine * right, sine * left + cosine * right
                for k in range(size):
                    top, bottom = work[p][k], work[q][k]
                    work[p][k], work[q][k] = cosine * top - sine * bottom, sine * top + cosine * bottom
                for k in range(size):
                    left, right = vectors[k][p], vectors[k][q]
                    vectors[k][p], vectors[k][q] = cosine * left - sine * right, sine * left + cosine * right
    return [work[i][i] for i in range(size)], [[vectors[i][j] for i in range(size)] for j in range(size)]


def _principal_axes(payload, features, count):
    """The true variance shares and the projector onto the top-k principal subspace."""
    records = payload.get('data') or []
    if len(records) < 2:
        return None
    matrix = _standardised(records, features)
    width = len(features)
    covariance = [[sum(row[i] * row[j] for row in matrix) / (len(matrix) - 1) for j in range(width)] for i in range(width)]
    values, vectors = _eigen_symmetric(covariance)
    order = sorted(range(width), key=lambda index: values[index], reverse=True)
    total = sum(values[index] for index in order)
    if total <= 0:
        return None
    ratios = [values[index] / total for index in order[:count]]
    return ratios, [vectors[index] for index in order[:count]]


def _subspace_distance(components, projector):
    """How far two orthonormal frames are apart, ignoring the sign of each vector."""
    return math.sqrt(sum((sum(a * b for a, b in zip(given, truth)) ** 2 - (1.0 if i == j else 0.0)) ** 2
                         for i, given in enumerate(components) for j, truth in enumerate(projector)))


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
            out.append(_failure(runs, index, 'برچسب ناهنجاری باید صفر یا یک باشد.', 'برای هر نمونه فقط ۰ (عادی) یا ۱ (ناهنجار) برگردان.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'خروجی برای هر نمونه یک برچسب صفر یا یک دارد.', 'execution_state': 'succeeded'})
    for index, (payload, expected, run, actual) in enumerate(runs):
        predicted, truth = actual['predictions'], expected['labels']
        tp = sum(1 for a, b in zip(predicted, truth) if a == 1 and b == 1)
        fp = sum(1 for a, b in zip(predicted, truth) if a == 1 and b == 0)
        fn = sum(1 for a, b in zip(predicted, truth) if a == 0 and b == 1)
        f1 = 2 * tp / (2 * tp + fp + fn) if 2 * tp + fp + fn else 0.0
        if f1 < expected['f1']:
            out.append(_failure(runs, index, 'F1 ناهنجاری ' + fa(round(f1, 3)) + ' است و حداقل ' + fa(expected['f1']) + ' لازم است.', 'آستانه را طوری انتخاب کن که هم ناهنجاری‌ها پیدا شوند و هم هشدارها محدود بمانند.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'ناهنجاری‌ها با F1 کافی شناسایی شدند.', 'execution_state': 'succeeded'})
    for index, (payload, expected, run, actual) in enumerate(runs):
        rate = sum(actual['predictions']) / len(actual['predictions'])
        if rate > expected['rate']:
            out.append(_failure(runs, index, 'نرخ هشدار ' + fa(round(rate, 3)) + ' از سقف ' + fa(expected['rate']) + ' بیشتر است.', 'آستانهٔ هشدار را بالاتر ببر تا فقط نمونه‌های دور از الگوی عادی علامت بخورند.'))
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
            out.append(_failure(runs, index, 'قاعدهٔ غالب با support و confidence درست گزارش نشد.', 'support و confidence را از روی همان سبدهای درخواست حساب کن، نه از نمونهٔ راهنما.'))
            return _pending(out, total)
    out.append({'passed': True, 'detail': 'قاعدهٔ غالب با پشتیبانی و اطمینان درست گزارش شد.', 'execution_state': 'succeeded'})
    for index, (payload, expected, run, actual) in enumerate(runs):
        if any(not 0 <= rule['support'] <= 1 or not 0 <= rule['confidence'] <= 1 for rule in actual['rules']) \
                or any(rule['support'] < payload['min_support'] - 0.02 for rule in actual['rules']):
            out.append(_failure(runs, index, 'قاعده‌ای خارج از بازهٔ مجاز یا زیر آستانهٔ پشتیبانی گزارش شد.', 'قاعده‌های زیر min_support را حذف کن و support و confidence را بین صفر و یک نگه دار.'))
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

    def refusal(message, hint):
        """A run the project's own file never allowed: the report still names the criteria.

        The first criterion carries the reason and the rest stay unproven, so the
        panel shows the same challenge list it shows for any other failure
        instead of an empty report.
        """
        checks = [{'id': 'c1', 'order': 1, 'name': criteria[0], 'passed': False,
                   'execution_state': 'program_error', 'detail': message, 'hint': hint}]
        checks += [{'id': 'c' + str(index + 2), 'order': index + 2, 'name': name,
                    'passed': None, 'execution_state': 'pending', 'detail': ''}
                   for index, name in enumerate(criteria[1:])]
        return {'state': 'program_error', 'stdout': '', 'stderr': message, 'files': {},
                'assessment': {'key': spec['key'], 'version': spec['version'], 'passed': False,
                               'met': 0, 'total': len(checks), 'checks': checks}}

    # A project whose catalogue entry declares a notebook is graded on that
    # notebook, never on a main.py that may not even exist. An unreadable
    # notebook is a real error the learner can fix, not an infrastructure one.
    notebook = definition.get('starter_notebook') or {}
    notebook_path = notebook.get('path') if isinstance(notebook, dict) else None
    program = None
    if isinstance(notebook_path, str) and notebook_path:
        if notebook_path not in job['files']:
            return refusal('فایل نوتبوک پروژه پیدا نشد؛ آن را ذخیره کن و دوباره ارزیابی کن.',
                           'نوتبوک پروژه (' + notebook_path + ') را باز کن، سلول‌ها را ذخیره کن و دوباره ارزیابی را بزن.')
        program = notebook_source(job['files'], notebook_path)
        if program is None:
            return refusal('فایل نوتبوک قابل خواندن نیست؛ آن را ذخیره کن و دوباره ارزیابی کن.',
                           'فایل نوتبوک باید JSON معتبر با فهرست cells باشد؛ آن را از پنل باز و ذخیره کن.')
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
        if program is not None:
            # The notebook's program takes the main.py slot; a helper module the
            # learner added next to it still travels into the sandbox.
            files['main.py'] = pack(program)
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
               'passed': verdict['passed'], 'execution_state': verdict['execution_state'], 'detail': verdict['detail'],
               **({'hint': verdict['hint']} if verdict.get('hint') else {})}
              for index, verdict in enumerate(verdicts)]
    # The share of the challenge's own criteria that were proven, not a score
    # invented from the failed one: a criterion after a failure stays unproven.
    met = sum(1 for check in checks if check['passed'] is True)
    return {'state': 'succeeded', 'stdout': (last or {}).get('stdout', ''), 'stderr': (last or {}).get('stderr', ''),
            'files': {k: v for k, v in (last or {}).get('files', {}).items()
                      # The image projects write into the workspace's own image
                      # folder; those files are the proof the criteria check.
                      if k in ('result.json', 'chart.png', 'cleaned.csv', 'model.json', 'report.md')
                      or k.startswith('outputs/images/')},
            'assessment': {'key': spec['key'], 'version': spec['version'],
                           'passed': bool(checks) and all(check['passed'] is True for check in checks),
                           'met': met, 'total': len(checks), 'checks': checks}}
