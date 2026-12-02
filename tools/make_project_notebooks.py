#!/usr/bin/env python3
"""Writes the empty work notebook a Machine Learning or Data Analysis project
opens on.

The notebook is the project's own solution file: the learner writes the
challenge's code there, cell by cell, and presses «ارزیابی چالش» when it is
ready. It ships empty on purpose — the task's description, steps, input,
output and criteria are the project's page, and the notebook is not a second
copy of them. Nothing in it is a tutorial, a step-by-step or a worked answer.

Run after editing the catalogue:

    python3 tools/make_project_notebooks.py
"""
import json
import pathlib
import uuid

ROOT = pathlib.Path(__file__).resolve().parents[1]
CATALOG = ROOT / 'curriculum/catalog.json'
NOTEBOOKS = {'Machine Learning': 'main.ipynb', 'Data Analysis': 'analysis.ipynb'}


def notebook():
    # One empty code cell so the surface has somewhere to type. It is a real
    # cell of the document: the learner edits it, splits it, or adds more.
    return {
        'cells': [{'cell_type': 'code', 'execution_count': None, 'id': uuid.uuid4().hex[:8],
                   'metadata': {}, 'outputs': [], 'source': []}],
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
            # A Python project stays a single main.py; a notebook there would be
            # a second solution file the assessment never reads.
            definition.pop('starter_notebook', None)
            continue
        relative = f'starters/{definition["key"]}.ipynb'
        target = ROOT / 'curriculum' / relative
        target.write_text(json.dumps(notebook(), ensure_ascii=False, indent=1) + '\n', encoding='utf-8')
        definition['starter_notebook'] = {'path': NOTEBOOKS[topic], 'file': relative}
        definition.pop('starter_files', None)
        written += 1
    CATALOG.write_text(json.dumps(catalog, ensure_ascii=False, indent=1) + '\n', encoding='utf-8')
    print(f'{written} empty notebooks written')


if __name__ == '__main__':
    main()
