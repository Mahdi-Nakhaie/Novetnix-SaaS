#!/usr/bin/env python3
"""Writes the work notebook every Machine Learning, Data Analysis and Image
Processing project opens on.

The notebook is the project's own file: the learner writes `solve(data)` there,
runs cells against the practice `request.json`, and presses «ارزیابی چالش» when
the answer is ready. It carries the task contract (input, output, steps,
criteria) and a skeleton — never a worked solution, because the solution is the
learner's job and the grader's held-out cases are what decide it.

Run after editing the catalogue:

    python3 tools/make_project_notebooks.py
"""
import json
import pathlib

ROOT = pathlib.Path(__file__).resolve().parents[1]
CATALOG = ROOT / 'curriculum/catalog.json'
STARTERS = ROOT / 'curriculum/starters'
NOTEBOOKS = {'Machine Learning': 'main.ipynb', 'Data Analysis': 'analysis.ipynb', 'Image Processing': 'image_processing.ipynb'}
# The picture projects hand the learner the one piece of plumbing that is not
# the exercise: turning the request's base64 picture into a Pillow image.
IMAGE_LOADER = """import base64
import io
import json
from pathlib import Path

from PIL import Image

def load(data):
    \"\"\"The case's picture: base64 in the request, or the sample file.\"\"\"
    if data.get('image'):
        return Image.open(io.BytesIO(base64.b64decode(data['image'])))
    return Image.open(data['image_path'])
"""
RUNNER_CELL = """# noventix:runner — این سلول را نگه دار؛ ارزیاب آن را از کد جدا می‌کند.
if __name__ == '__main__':
    result = solve(json.loads(Path('request.json').read_text()))
    Path('result.json').write_text(json.dumps(result, allow_nan=False))
    print(result)
"""


def lines(text):
    return text.splitlines(keepends=True)


def markdown(text):
    return {'cell_type': 'markdown', 'metadata': {}, 'source': lines(text)}


def code(text, tags=None):
    cell = {'cell_type': 'code', 'execution_count': None, 'metadata': {}, 'outputs': [], 'source': lines(text)}
    if tags:
        cell['metadata']['tags'] = tags
    return cell


def header(definition):
    steps = '\n'.join(f'{index}. {step}' for index, step in enumerate(definition['steps'], 1))
    criteria = '\n'.join(f'- {item}' for item in definition['criteria'])
    return f"""# {definition['title']}

{definition['description']}

**دادهٔ ورودی:** {definition['input']}

**خروجی:** {definition['output']}

## مراحل

{steps}

## معیارهای ارزیابی چالش

{criteria}

کد را در سلول‌های همین نوتبوک بنویس و با Ctrl+Enter (یا دکمهٔ اجرای سلول) اجرا کن.
`request.json` یک نمونهٔ تمرینی است تا خروجی را ببینی. وقتی آماده بودی، دکمهٔ
«ارزیابی چالش» را بزن؛ سرور همان تابع `solve` را روی داده‌های تازه و مستقل اجرا
می‌کند و امتیاز را فقط وقتی می‌دهد که همهٔ معیارها برقرار باشند.
"""


def notebook(definition, topic):
    cells = [markdown(header(definition))]
    if topic == 'Image Processing':
        cells.append(markdown('## تصویر ورودی\n\nاین سلول تصویر نمونه را باز می‌کند و در خروجی نشان می‌دهد؛ `solve` خودش تصویر را از `data` می‌خواند.\n'))
        cells.append(code(IMAGE_LOADER + "\nimage = load(json.loads(Path('request.json').read_text())) if Path('request.json').exists() else None\nimage\n"))
    else:
        cells.append(markdown('## دادهٔ تمرینی\n\n`request.json` ساختار ورودی را نشان می‌دهد؛ کلیدهای آن را ببین و سپس `solve` را کامل کن.\n'))
        cells.append(code("import json\nfrom pathlib import Path\n\ndata = json.loads(Path('request.json').read_text())\nprint('کلیدهای ورودی:', list(data))\n"))
    cells.append(markdown('## تابع حل\n\nخروجی این تابع همان چیزی است که `result.json` می‌شود؛ قرارداد خروجی را دقیقاً رعایت کن.\n'))
    docstring = definition['output'].replace('\\', '\\\\').replace('"""', "'''")
    cells.append(code(f"def solve(data):\n    \"\"\"{docstring}\"\"\"\n    raise NotImplementedError('این تابع را طبق مراحل کامل کن')\n"))
    cells.append(markdown('## اجرا و بررسی\n\nاین سلول خروجی را روی نمونهٔ تمرینی می‌سازد. برای ارزیابی نهایی، همین سلول را اجرا کن و بعد «ارزیابی چالش» را بزن.\n'))
    cells.append(code(RUNNER_CELL, tags=['noventix-runner']))
    return {
        'cells': cells,
        'metadata': {
            'kernelspec': {'display_name': 'Python 3', 'language': 'python', 'name': 'python3'},
            'language_info': {'name': 'python', 'version': '3.12'},
        },
        'nbformat': 4,
        'nbformat_minor': 5,
    }


def main():
    catalog = json.loads(CATALOG.read_text(encoding='utf-8'))
    written = 0
    for definition in catalog:
        topic = definition.get('topic')
        if topic not in NOTEBOOKS:
            # A Python project stays a single main.py; its assessment runs the
            # script, and a notebook there would be a second copy of the task.
            definition.pop('starter_notebook', None)
            continue
        path = NOTEBOOKS[topic]
        relative = f'starters/{definition["key"]}.ipynb'
        target = ROOT / 'curriculum' / relative
        target.write_text(json.dumps(notebook(definition, topic), ensure_ascii=False, indent=1) + '\n', encoding='utf-8')
        definition['starter_notebook'] = {'path': path, 'file': relative}
        # The notebook is the project's only solution file; a main.py next to it
        # would be graded instead of what the learner wrote in the notebook.
        definition.pop('starter_files', None)
        written += 1
    CATALOG.write_text(json.dumps(catalog, ensure_ascii=False, indent=1) + '\n', encoding='utf-8')
    print(f'{written} notebooks written')


if __name__ == '__main__':
    main()
