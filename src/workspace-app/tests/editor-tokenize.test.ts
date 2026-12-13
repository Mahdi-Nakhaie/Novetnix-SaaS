import assert from 'node:assert/strict';
import test from 'node:test';
import { countLines, gutter, indentFor, outdentFor, tokenize } from '../src/editor/tokenize';

/**
 * The editor's colouring, as data.
 *
 * The tokenizer is the one part of the editor that decides what the reader sees
 * on top of the textarea, so a mistake here is visible on every file. It is pure
 * and takes no DOM, which is why it can be pinned exactly: the text is never
 * changed, only classified.
 */

/** The tokens joined back together must always be the source. */
function roundTrip(source: string): string {
  return tokenize(source, { brackets: true })
    .map((token) => token.text)
    .join('');
}

test('the tokenizer never changes the text it classifies', () => {
  const samples = [
    '',
    'print(1)\n',
    '# a comment\nx = "text" + 1\n',
    'def f(a, b):\n    return a + b\n',
    '@decorator\nclass C:\n    pass\n',
    'x = """multi\nline\nstring"""\n',
    'y = [1, 2, {"a": (3)}]\n',
    'value = 0xFF + 1_000 + 3.5e-2\n',
  ];
  for (const sample of samples) assert.equal(roundTrip(sample), sample, sample);
});

test('keywords, builtins, numbers and strings get their own class', () => {
  const tokens = tokenize('def f(): return print(42, "x")');
  const of = (text: string): string | undefined => tokens.find((token) => token.text === text)?.cls;
  assert.equal(of('def'), 'keyword');
  assert.equal(of('return'), 'keyword');
  assert.equal(of('print'), 'builtin');
  assert.equal(of('42'), 'number');
  assert.equal(of('"x"'), 'string');
  // Plain runs are merged, so the function name arrives inside one of them
  // rather than as a token of its own.
  assert.ok(tokens.some((token) => token.cls === 'plain' && token.text.includes('f')));
});

test('a comment runs to the end of its line and not past it', () => {
  const tokens = tokenize('# note\nx = 1');
  assert.equal(tokens[0]?.cls, 'comment');
  assert.equal(tokens[0]?.text, '# note');
  // The newline is plain, and the next line is code again.
  assert.ok(tokens.some((token) => token.cls === 'plain' && token.text.includes('x')));
});

test('a hash inside a string is not a comment', () => {
  const tokens = tokenize('url = "https://example.test/#anchor"');
  assert.ok(tokens.some((token) => token.cls === 'string' && token.text.includes('#anchor')));
  assert.ok(!tokens.some((token) => token.cls === 'comment'));
});

test('all three quote forms are strings, including the triple one', () => {
  for (const source of ['a = "x"', "a = 'x'", 'a = """x\ny"""', "a = '''x\ny'''", 'a = f"{x}"']) {
    const tokens = tokenize(source);
    assert.ok(tokens.some((token) => token.cls === 'string'), source);
  }
});

test('an unterminated string stays a string to the end of the line', () => {
  // Python itself refuses this, but the editor must still colour what is typed
  // instead of flickering on every keystroke.
  const tokens = tokenize('x = "unterminated');
  assert.equal(tokens[tokens.length - 1]?.cls, 'string');
  assert.equal(tokens[tokens.length - 1]?.text, '"unterminated');
});

test('adjacent plain runs are merged into one token', () => {
  const tokens = tokenize('abc');
  assert.equal(tokens.length, 1);
  assert.equal(tokens[0]?.cls, 'plain');
  assert.equal(tokens[0]?.text, 'abc');
});

test('brackets rotate through four colours and close on the right one', () => {
  const tokens = tokenize('([{}])', { brackets: true });
  const classes = tokens.map((token) => token.cls);
  assert.equal(classes[0], 'bracket-1');
  assert.equal(classes[1], 'bracket-2');
  assert.equal(classes[2], 'bracket-3');
  assert.equal(classes[3], 'bracket-3');
  assert.equal(classes[4], 'bracket-2');
  assert.equal(classes[5], 'bracket-1');
});

test('brackets are left plain when colouring is off', () => {
  const tokens = tokenize('()', { brackets: false });
  assert.deepEqual(tokens.map((token) => token.cls), ['plain']);
});

test('the gutter counts every line, including a trailing empty one', () => {
  assert.equal(countLines(''), 1);
  assert.equal(countLines('a'), 1);
  assert.equal(countLines('a\n'), 2);
  assert.deepEqual(gutter(3), [1, 2, 3]);
  // A file always has at least one row, so the gutter is never empty.
  assert.deepEqual(gutter(0), [1]);
});

test('Tab completes the indent to the next stop instead of always adding a unit', () => {
  const atStart = indentFor('', 0, 4);
  assert.equal(atStart.text, '    ');
  assert.equal(atStart.caret, 4);

  // Two spaces of leading whitespace already exist: two more reach the stop.
  const partial = indentFor('  x', 2, 4);
  assert.equal(partial.text, '    x');
  assert.equal(partial.caret, 4);

  // A caret after code gets a full unit.
  const afterCode = indentFor('x', 1, 4);
  assert.equal(afterCode.text, 'x    ');
  assert.equal(afterCode.caret, 5);
});

test('Shift+Tab removes up to one indent unit and keeps the caret sensible', () => {
  const outdented = outdentFor('    x', 6, 4);
  assert.equal(outdented.text, 'x');
  assert.equal(outdented.caret, 2);

  // A line with less than a unit loses only what it has.
  const partial = outdentFor('  x', 2, 4);
  assert.equal(partial.text, 'x');

  // A line with no leading space is untouched.
  const untouched = outdentFor('x', 1, 4);
  assert.equal(untouched.text, 'x');
  assert.equal(untouched.caret, 1);
});
