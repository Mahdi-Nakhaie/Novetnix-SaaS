#!/usr/bin/env python3
"""Writes a runnable practice request for the projects whose catalogue example
is a sentence rather than data.

A notebook is where the learner runs code before pressing «ارزیابی چالش», so
its `request.json` has to be a real payload. The grader's own case builders are
the honest source: the same shape the assessment sends, from a fixed seed, with
no expected answer attached. Nothing here is graded — the held-out cases are
built per run and never leave the grader.

    python3 tools/make_practice_requests.py
"""
import json
import pathlib
import sys

ROOT = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'curriculum'))
import grading  # noqa: E402

# Projects whose `example.input` is a description ("housing.csv با ستون price")
# instead of a payload the learner can run. Everything else already ships a real
# example, and the picture projects read their sample file by path.
KEYS = ['calculator', 'grades', 'sales', 'cleaning', 'advanced-sales', 'weather']
LIMIT = 60


def shrink(value):
    """A practice split, not a full one: the notebook stays readable."""
    if isinstance(value, list) and len(value) > LIMIT:
        return value[:LIMIT]
    if isinstance(value, dict):
        return {key: shrink(item) for key, item in value.items()}
    return value


def main():
    target = ROOT / 'curriculum/data/practice'
    target.mkdir(parents=True, exist_ok=True)
    for key in KEYS:
        payload = grading.cases(key, 0)[0][0]
        path = target / f'{key}.json'
        path.write_text(json.dumps(shrink(payload), ensure_ascii=False, indent=1) + '\n', encoding='utf-8')
        print(key, path.stat().st_size, 'bytes')


if __name__ == '__main__':
    main()
