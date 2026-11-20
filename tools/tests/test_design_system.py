#!/usr/bin/env python3
"""Checks the design system as shipped, not as intended.

Run:  python3 tools/tests/test_design_system.py [--strict]

What it verifies:
  1. Every token the stylesheets consume is defined somewhere they load.
  2. The brand colours are exactly the approved four.
  3. No component rule hardcodes a colour instead of using a token.
  4. Both light and dark themes define the same semantic set.
  5. Every font file referenced by @font-face exists on disk.
  6. Focus-visible, reduced-motion and touch-target rules survive.
  7. The panel and admin both load the design system before their own sheet.
"""
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
ASSETS = os.path.join(ROOT, 'public', 'assets')
DS = os.path.join(ASSETS, 'design-system.css')
PANEL = os.path.join(ASSETS, 'panel.css')
ADMIN = os.path.join(ASSETS, 'admin.css')
VIEWS = os.path.join(ROOT, 'src', 'views.php')

BRAND = {'#6A0DAD': 'purple', '#708090': 'slate', '#B8860B': 'gold', '#F5F5F5': 'page'}

passed = failed = 0


def ok(msg):
    global passed
    passed += 1
    print('  ok  ' + msg)


def bad(msg):
    global failed
    failed += 1
    print('  FAIL ' + msg)


def check(cond, msg):
    ok(msg) if cond else bad(msg)


def read(path):
    with open(path, encoding='utf-8') as handle:
        return handle.read()


def strip_comments(css):
    return re.sub(r'/\*.*?\*/', '', css, flags=re.S)


def main():
    ds = read(DS)
    clean_ds = strip_comments(ds)
    panel = strip_comments(read(PANEL))
    admin = strip_comments(read(ADMIN)) if os.path.exists(ADMIN) else ''
    views = read(VIEWS)

    print('design system file')
    check(os.path.exists(DS), 'design-system.css exists')
    defined = set(re.findall(r'(--nv-[a-z0-9-]+)\s*:', clean_ds))
    check(len(defined) > 80, 'defines a substantial token set (%d tokens)' % len(defined))

    print('\nbrand colours')
    for hexv, name in BRAND.items():
        found = re.search(r'--nv-%s:\s*%s' % ('purple' if name == 'purple' else
                                             'slate' if name == 'slate' else
                                             'gold' if name == 'gold' else 'bg', hexv), ds, re.I)
        check(bool(found), 'brand %s is %s' % (name, hexv))

    print('\nevery consumed token is defined')
    missing = set()
    for source, label in ((panel, 'panel.css'), (clean_ds, 'design-system.css')):
        for token in set(re.findall(r'var\(\s*(--nv-[a-z0-9-]+)', source)):
            if token not in defined:
                missing.add((label, token))
    for label, token in sorted(missing):
        bad('%s uses undefined %s' % (label, token))
    if not missing:
        ok('no stylesheet references an undefined --nv-* token (%d checked)' % len(defined))

    print('\ndark theme parity')
    dark_block = re.search(r'\[data-theme="dark"\]\s*\{(.*?)\}', clean_ds, re.S)
    check(bool(dark_block), 'a dark theme block exists')
    if dark_block:
        dark = set(re.findall(r'(--nv-[a-z0-9-]+)\s*:', dark_block.group(1)))
        root_blocks = re.findall(r':root\s*\{(.*?)\}', clean_ds, re.S)
        light = set()
        for block in root_blocks:
            light |= set(re.findall(r'(--nv-[a-z0-9-]+)\s*:', block))
        # Colour roles only: --nv-text-measure is a sizing token that shares
        # the prefix and must not be demanded of the dark theme.
        semantic = {t for t in light if (t.startswith('--nv-surface') or t.startswith('--nv-border')
                    or t == '--nv-bg' or (t.startswith('--nv-text') and t != '--nv-text-measure'))}
        uncovered = semantic - dark
        check(not uncovered, 'dark theme overrides every surface/text role%s' %
              ('' if not uncovered else ': ' + ', '.join(sorted(uncovered))))

    print('\nno hardcoded colours in primitive components')
    culprits = []
    # Only the design-system file is held to the strict rule; page sheets are
    # checked for brand-colour drift instead, below.
    for block in re.finditer(r'\.nv-[a-z0-9_-]+[^{]*\{([^}]*)\}', clean_ds):
        body = block.group(1)
        for hexv in re.findall(r'#(?:[0-9a-fA-F]{3,8})\b', body):
            if hexv.upper() in ('#FFF', '#FFFFFF'):
                continue  # text on a filled primary button
            culprits.append((block.group(0).split('{')[0].strip()[:40], hexv))
    for selector, hexv in culprits[:10]:
        bad('component %s hardcodes %s' % (selector, hexv))
    if not culprits:
        ok('components use tokens rather than literal colours')

    print('\npage sheets defer to tokens')
    page_brand = set(re.findall(r'#(?:6A0DAD|708090|B8860B|F5F5F5)\b', panel + admin, re.I))
    check(not page_brand, 'panel/admin do not restate a brand colour%s' %
          ('' if not page_brand else ': ' + ', '.join(sorted(page_brand))))

    print('\nfonts')
    fonts = re.findall(r'@font-face\{[^}]*url\(([^)]+)\)', clean_ds)
    check(bool(fonts), 'font faces are declared (%d)' % len(fonts))
    for path in fonts:
        full = os.path.join(ASSETS, path.strip('\'"'))
        check(os.path.exists(full), 'font file present: %s' % path)

    print('\naccessibility guarantees')
    check(':focus-visible' in clean_ds, 'focus-visible styling exists')
    check('prefers-reduced-motion' in clean_ds, 'reduced-motion is respected')
    check('forced-colors' in clean_ds or 'forced-color-adjust' in clean_ds, 'high-contrast mode handled')
    check('pointer:coarse' in clean_ds, 'touch targets are enlarged on coarse pointers')
    check('nv-sr-only' in clean_ds, 'a screen-reader-only utility exists')

    print('\nwiring')
    check('design-system.css' in views, 'views.php loads the design system')
    ds_pos = views.find('design-system.css')
    panel_pos = views.find('panel.css?v=')
    admin_pos = views.find('admin.css?v=')
    if ds_pos >= 0 and panel_pos >= 0:
        check(ds_pos < panel_pos, 'the design system loads before panel.css')
    if ds_pos >= 0 and admin_pos >= 0:
        check(ds_pos < admin_pos, 'the design system loads before admin.css')

    print('\ncomponent coverage')
    required = ['nv-btn', 'nv-card', 'nv-input', 'nv-select', 'nv-textarea', 'nv-choice',
                'nv-switch', 'nv-badge', 'nv-alert', 'nv-empty', 'nv-skeleton',
                'nv-tabs', 'nv-tab', 'nv-crumbs', 'nv-pagination', 'nv-table',
                'nv-modal', 'nv-tooltip', 'nv-progress', 'nv-ring', 'nv-metric']
    have = set(re.findall(r'\.(nv-[a-z0-9_-]+)', clean_ds))
    lacking = [name for name in required if name not in have]
    check(not lacking, 'all required components are defined%s' %
          ('' if not lacking else ': missing ' + ', '.join(lacking)))

    states = ['hover', 'focus-visible', 'disabled', 'aria-busy', 'aria-invalid']
    spanning = [state for state in states if state in clean_ds]
    check(len(spanning) >= 4, 'interaction states defined: %s' % ', '.join(spanning))

    print('\n----------------------------------------')
    print('%d passed, %d failed' % (passed, failed))
    if failed:
        print('DESIGN SYSTEM CHECKS FAILED')
        return 1
    print('ALL DESIGN SYSTEM CHECKS PASSED')
    return 0


if __name__ == '__main__':
    sys.exit(main())
