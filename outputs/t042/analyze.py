#!/usr/bin/env python3
"""Structural QA for the two server-rendered workspace pages.

Checks tag nesting, duplicate ids, the presence of the T04.2 contracts, and
whether every pn-/ws- class used in the markup is actually styled. It reads the
rendered HTML only; it does not claim anything about pixels.
"""
import sys, re
from collections import Counter
from html.parser import HTMLParser

VOID = {'area','base','br','col','embed','hr','img','input','link','meta','param','source','track','wbr'}


class Stack(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.stack = []
        self.errors = []
        self.ids = []
        self.classes = Counter()
        self.tags = Counter()
        self.attrs = []

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        self.tags[tag] += 1
        self.attrs.append((tag, a))
        if 'id' in a:
            self.ids.append(a['id'])
        for c in (a.get('class') or '').split():
            self.classes[c] += 1
        if tag not in VOID:
            self.stack.append((tag, self.getpos()))

    def handle_startendtag(self, tag, attrs):
        a = dict(attrs)
        self.tags[tag] += 1
        self.attrs.append((tag, a))
        if 'id' in a:
            self.ids.append(a['id'])
        for c in (a.get('class') or '').split():
            self.classes[c] += 1

    def handle_endtag(self, tag):
        if tag in VOID:
            return
        if not self.stack:
            self.errors.append(f'unexpected </{tag}> at {self.getpos()}')
            return
        if self.stack[-1][0] != tag:
            self.errors.append(f'</{tag}> closes <{self.stack[-1][0]}> opened at {self.stack[-1][1]} (line {self.getpos()[0]})')
            # recover: pop until match
            for i in range(len(self.stack) - 1, -1, -1):
                if self.stack[i][0] == tag:
                    del self.stack[i:]
                    return
            return
        self.stack.pop()


def analyse(path, css):
    html = open(path, encoding='utf-8').read()
    p = Stack()
    p.feed(html)
    p.close()
    dups = [i for i, n in Counter(p.ids).items() if n > 1]
    unclosed = [(t, pos) for t, pos in p.stack]
    styled = set(re.findall(r'\.([A-Za-z][\w-]*)', css))
    unstyled = sorted(c for c in p.classes if (c.startswith('pn-') or c.startswith('ws-')) and c not in styled)
    print(f'== {path}')
    print(f'   elements={sum(p.tags.values())} ids={len(p.ids)} duplicate_ids={len(dups)}')
    print(f'   nesting_errors={len(p.errors)} unclosed={len(unclosed)}')
    return p, html, dups, unclosed, unstyled


css = open(sys.argv[1], encoding='utf-8').read()
for path in sys.argv[2:]:
    p, html, dups, unclosed, unstyled = analyse(path, css)
    for e in p.errors[:6]:
        print('   NEST', e)
    for t in unclosed[:6]:
        print('   OPEN', t)
    for d in dups[:6]:
        print('   DUP-ID', d)
    print('   unstyled classes:', ', '.join(unstyled) if unstyled else 'none')

# Contract checks on the challenges page.
ch = open(sys.argv[-1], encoding='utf-8').read()
checks = {
    'filter row is a sibling of the intro (full width)': '</div><div class="pn-challenge-filters"' in ch,
    'challenge search present': 'data-challenge-search' in ch,
    'three challenge selects present': ch.count('data-challenge-filter=') == 3,
    'reset control present': 'data-challenge-reset' in ch,
    'cards carry data-search': ch.count('data-search=') == ch.count('data-challenge '),
    'limit dialog present': 'data-limit-dialog' in ch and 'data-limit-fill' in ch,
    'limit dialog has a close control': 'data-limit-close' in ch,
    'empty state present': 'data-challenge-empty' in ch,
    'shared section head used': 'pn-projects__head' in ch,
    'no hardcoded quota figure in markup': '۳ از ۳' not in ch,
}
print('== challenges contracts')
for k, v in checks.items():
    print(('   PASS  ' if v else '   FAIL  ') + k)

pr = open(sys.argv[-2], encoding='utf-8').read()
pchecks = {
    'limit dialog present on projects': 'data-limit-dialog' in pr,
    'limit dialog only once': pr.count('data-limit-dialog') == 1,
    'library reset present': 'data-library-reset' in pr,
    'library save forms present': 'data-library-action' in pr,
}
print('== projects contracts')
for k, v in pchecks.items():
    print(('   PASS  ' if v else '   FAIL  ') + k)
