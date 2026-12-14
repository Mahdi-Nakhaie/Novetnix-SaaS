import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import test from 'node:test';

/**
 * The layout contract, read from the stylesheet that ships.
 *
 * The dock overlapping the editor was a structural defect, not a cosmetic one:
 * the legacy sheet put the dock in the editor's own grid cell and pinned it to
 * the bottom with `align-self: end`. These cases read the shell's own stylesheet
 * and fail if that shape comes back — a new `position`, a negative margin, or a
 * dock row that no longer takes its height from the layout state.
 */

const css = readFileSync(new URL('../src/shell/shell.css', import.meta.url), 'utf8');

/** The stylesheet without comments. */
const clean = css.replace(/\/\*[\s\S]*?\*\//g, '');

interface CssRule {
  readonly selectors: readonly string[];
  readonly body: string;
}

/**
 * The top-level rules of the sheet, selector by selector.
 *
 * A plain `indexOf` would find `.nvws-sidebar` inside
 * `.nvws-shell[data-sidebar='closed'] .nvws-sidebar`, which is a different rule;
 * splitting the preludes into their comma-separated selectors is what makes the
 * lookup mean "this rule applies to this element".
 */
const rules: readonly CssRule[] = (() => {
  const found: CssRule[] = [];
  let depth = 0;
  let bodyStart = 0;
  for (let index = 0; index < clean.length; index += 1) {
    const char = clean[index];
    if (char === '{') {
      if (depth === 0) {
        bodyStart = index + 1;
        const prelude = clean.slice(0, index);
        const lastBreak = Math.max(prelude.lastIndexOf('}'), prelude.lastIndexOf(';'));
        const selectors = prelude
          .slice(lastBreak + 1)
          .split(',')
          .map((selector) => selector.trim())
          .filter((selector) => selector !== '' && !selector.startsWith('@'));
        if (selectors.length > 0) found.push({ selectors, body: '' });
      }
      depth += 1;
    } else if (char === '}') {
      depth -= 1;
      if (depth === 0) {
        const last = found[found.length - 1];
        if (last !== undefined && last.body === '') {
          found[found.length - 1] = { selectors: last.selectors, body: clean.slice(bodyStart, index) };
        }
      }
    }
  }
  return found;
})();

/** The declarations of one rule, by an exact selector. */
function rule(selector: string): string {
  const found = rules.find((candidate) => candidate.selectors.includes(selector));
  assert.ok(found !== undefined, `rule not found: ${selector}`);
  return found.body;
}

test('the main column has five rows and the dock owns one of them', () => {
  const main = rule('.nvws-main');
  assert.match(main, /grid-template-rows:\s*auto auto minmax\(0, 1fr\) var\(--nvws-dock-h\) auto/);
});

test('the dock takes its height from the layout state, not from a guess', () => {
  const shell = rule('.nvws-shell');
  assert.match(shell, /--nvws-dock-h:\s*0px/);
  assert.match(rule('.nvws-main'), /var\(--nvws-dock-h\)/);
});

test('a closed dock is removed from the grid, so its space goes back to the editor', () => {
  const closed = rule(".nvws-shell[data-dock='closed'] .nvws-dock");
  assert.match(closed, /display:\s*none/);
});

test('the dock is never positioned over the content', () => {
  const dock = rule('.nvws-dock');
  assert.doesNotMatch(dock, /position:\s*(absolute|fixed)/);
  assert.doesNotMatch(dock, /align-self/);
  assert.doesNotMatch(dock, /margin-block-end:\s*-/);
  assert.doesNotMatch(dock, /z-index/);
});

test('every grid track that can be squeezed declares its own floor', () => {
  for (const selector of ['.nvws-body', '.nvws-main', '.nvws-sidebar', '.nvws-content', '.nvws-dock']) {
    const body = rule(selector);
    assert.match(body, /min-block-size:\s*0/, `${selector} needs min-block-size: 0`);
    assert.match(body, /min-inline-size:\s*0/, `${selector} needs min-inline-size: 0`);
  }
});

test('the content region owns exactly one scroll', () => {
  const content = rule('.nvws-content');
  assert.match(content, /overflow:\s*auto/);
  assert.match(content, /overscroll-behavior:\s*contain/);
  // No fixed height: the region is sized by its grid row, not by a number. The
  // floor is exactly zero, which is what lets the grid row decide.
  assert.doesNotMatch(content, /block-size:\s*\d+px/);
  assert.match(content, /min-block-size:\s*0/);
  assert.doesNotMatch(content, /min-block-size:\s*\d+px/);
});

test('the sidebar body is the single scroller of that panel', () => {
  assert.match(rule('.nvws-sidebar'), /overflow:\s*hidden/);
  assert.match(rule('.nvws-sidebar__body'), /overflow:\s*auto/);
});

test('the shell is one screen tall and never scrolls the document', () => {
  const shell = rule('.nvws-shell');
  assert.match(shell, /block-size:\s*var\(--nvws-visible, 100dvh\)/);
  assert.match(shell, /overflow:\s*hidden/);
  assert.match(shell, /overflow-x:\s*clip/);
});

test('the panel body hands its height to the shell and stops scrolling itself', () => {
  const body = rule('body.is-panel .panel-body:has(> .nvws-shell)');
  assert.match(body, /block-size:\s*var\(--nvws-visible, 100dvh\)/);
  assert.match(body, /overflow:\s*hidden/);
  assert.match(body, /overscroll-behavior:\s*none/);
});

test('a phone shows one surface at a time and gives each the whole screen', () => {
  const narrow = css.slice(css.indexOf('@media (max-width: 899px)'));
  assert.match(narrow, /\.nvws-body\s*\{[^}]*grid-template-columns:\s*minmax\(0, 1fr\)/);
  assert.match(narrow, /\.nvws-sidebar\s*\{[^}]*position:\s*fixed/);
  assert.match(narrow, /\.nvws-dock\s*\{[^}]*position:\s*fixed/);
  assert.match(narrow, /\.nvws-shell\[data-mobile='editor'\] \.nvws-dock/);
});

test('the bottom bar steps aside while the keyboard is open', () => {
  assert.match(css, /\[data-keyboard='open'\] \.nvws-mobilebar\s*\{[^}]*display:\s*none/);
  assert.match(css, /\[data-keyboard='open'\]\s*\{[^}]*--nvws-visible/);
});

test('the rail is a horizontal strip on a phone and a column on desktop', () => {
  const narrow = css.slice(css.indexOf('@media (max-width: 899px)'));
  assert.match(narrow, /\.nvws-rail\s*\{[^}]*flex-direction:\s*row/);
  assert.match(rule('.nvws-rail'), /flex-direction:\s*column/);
});

test('the desktop header is hidden only on a narrow screen', () => {
  const narrow = css.slice(css.indexOf('@media (max-width: 899px)'));
  assert.match(narrow, /\.nvws-header\s*\{[^}]*display:\s*none/);
  assert.match(rule('.nvws-header'), /display:\s*flex/);
});

test('motion is removed for anyone who asks', () => {
  assert.match(css, /prefers-reduced-motion: reduce/);
});

test('every rule is namespaced to the shell', () => {
  // Only the one documented exception may touch an element outside the shell:
  // the panel body that gives it its height.
  const allowed = 'body.is-panel .panel-body:has(> .nvws-shell)';
  const preludes: string[] = [];
  let depth = 0;
  let start = 0;
  for (let index = 0; index < clean.length; index += 1) {
    const char = clean[index];
    if (char === '{') {
      if (depth === 0) {
        const prelude = clean.slice(start, index).trim();
        if (prelude !== '') preludes.push(prelude);
      }
      depth += 1;
    } else if (char === '}') {
      depth = Math.max(0, depth - 1);
      if (depth === 0) start = index + 1;
    }
  }
  const selectors = preludes
    .filter((prelude) => !prelude.startsWith('@'))
    .flatMap((prelude) => prelude.split(','))
    .map((selector) => selector.trim())
    .filter((selector) => selector !== '');
  const foreign = selectors.filter((selector) => !selector.includes('.nvws-') && selector !== allowed);
  assert.deepEqual(foreign, [], `these rules reach outside the shell: ${foreign.join(' | ')}`);
});
