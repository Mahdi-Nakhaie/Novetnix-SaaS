import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import test from 'node:test';

/**
 * The explorer's layout contract, read from the stylesheet that ships.
 *
 * The explorer sits inside the sidebar, which is inside the shell's grid. The
 * way that nesting fails is always the same: the panel brings its own scrollbar
 * on top of the one the sidebar already has, and the tree ends up in a box that
 * scrolls inside a box that scrolls. These cases fail if that shape comes back.
 */

const css = readFileSync(new URL('../src/explorer/explorer.css', import.meta.url), 'utf8');
const shellCss = readFileSync(new URL('../src/shell/shell.css', import.meta.url), 'utf8');
const clean = css.replace(/\/\*[\s\S]*?\*\//g, '');

interface CssRule {
  readonly selectors: readonly string[];
  readonly body: string;
}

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

function rule(selector: string): string {
  const found = rules.find((candidate) => candidate.selectors.includes(selector));
  assert.ok(found !== undefined, `rule not found: ${selector}`);
  return found.body;
}

test('the panel fills what it is given and never scrolls itself', () => {
  const panel = rule('.nvex');
  assert.match(panel, /display:\s*flex/);
  assert.match(panel, /flex-direction:\s*column/);
  assert.match(panel, /block-size:\s*100%/);
  assert.match(panel, /min-block-size:\s*0/);
  assert.match(panel, /overflow:\s*hidden/);
  // A fixed height here would fight the grid row that sizes the sidebar.
  assert.doesNotMatch(panel, /block-size:\s*\d+px/);
});

test('exactly one element in the panel scrolls, and it is the tree', () => {
  assert.match(rule('.nvex__body'), /overflow:\s*auto/);
  assert.match(rule('.nvex__body'), /min-block-size:\s*0/);
  assert.match(rule('.nvex__body'), /overscroll-behavior:\s*contain/);
  // The head, the toolbar and the footer keep their natural height instead.
  for (const selector of ['.nvex__head', '.nvex__tools', '.nvex__foot']) {
    const body = rule(selector);
    assert.match(body, /flex:\s*0 0 auto/, `${selector} must not stretch`);
    assert.doesNotMatch(body, /overflow:\s*(auto|scroll)/, `${selector} must not scroll`);
  }
});

test('the sidebar hands its scroll to the panel instead of keeping a second one', () => {
  // The body still scrolls for every other panel; the override is scoped to the
  // explorer by `:has()`, so no other panel loses its scroller.
  assert.match(shellCss, /\.nvws-sidebar__body:has\(> \.nvex\)\s*\{[^}]*overflow:\s*hidden/);
  assert.match(shellCss, /\.nvws-sidebar__body\s*\{[^}]*overflow:\s*auto/);
});

test('a long name is truncated in place rather than wrapping the row', () => {
  const name = rule('.nvex-row__name');
  assert.match(name, /overflow:\s*hidden/);
  assert.match(name, /text-overflow:\s*ellipsis/);
  assert.match(name, /white-space:\s*nowrap/);
  // Without a zero floor a flex item refuses to shrink and the ellipsis never
  // appears; that is the bug this line prevents.
  assert.match(name, /min-inline-size:\s*0/);
  // The row itself must not wrap either.
  assert.match(rule('.nvex-row'), /white-space:\s*nowrap/);
  assert.match(rule('.nvex-row'), /min-inline-size:\s*0/);
});

test('the indentation is logical, so it follows the reading direction', () => {
  // The component sets `padding-inline-start` per row; the sheet must not pin
  // the indent to a physical side.
  const row = rule('.nvex-row');
  assert.doesNotMatch(row, /padding-left:/);
  assert.doesNotMatch(row, /padding-right:/);
  assert.match(row, /padding-inline-end:/);
});

test('focus is visible, and selection is not colour alone', () => {
  assert.match(rule('.nvex-row:focus-visible'), /outline:\s*2px solid/);
  assert.match(rule(".nvex-row[aria-selected='true']"), /background:/);
  // A drop target gets a border as well as a tint.
  assert.match(rule(".nvex-row[data-drop='true']"), /box-shadow:\s*inset/);
});

test('a finger gets a bigger row than a cursor does', () => {
  assert.match(css, /@media \(pointer: coarse\)/);
  assert.match(css, /@media \(pointer: coarse\)\s*\{[^}]*\.nvex-row\s*\{[^}]*min-block-size:\s*4[0-9]px/);
  assert.match(rule('.nvex-row'), /min-block-size:\s*3[0-9]px/);
});

test('motion is removed for anyone who asks', () => {
  assert.match(css, /prefers-reduced-motion: reduce/);
});

test('every rule is namespaced to the explorer', () => {
  const selectors = rules.flatMap((entry) => entry.selectors);
  const foreign = selectors.filter((selector) => !selector.includes('.nvex'));
  assert.deepEqual(foreign, [], `these rules reach outside the explorer: ${foreign.join(' | ')}`);
});

test('the tree is a list, not a stack of nested scrollers', () => {
  const tree = rule('.nvex-tree');
  assert.match(tree, /list-style:\s*none/);
  // A tree row may not own a scrollbar of its own.
  assert.doesNotMatch(rule('.nvex-row'), /overflow:\s*(auto|scroll)/);
});
