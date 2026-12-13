import assert from 'node:assert/strict';
import test from 'node:test';
import { parseInline, parseMarkdown } from '../src/notebook/markdown';

/**
 * The notebook's markdown.
 *
 * It parses into data, not HTML, so these cases check the two things that
 * matter: the constructs the reader is promised, and the link schemes that are
 * refused. Nothing here can execute markup, which is the point.
 */

test('a heading keeps its level and its text', () => {
  const blocks = parseMarkdown('# Title\n\n### Deep');
  assert.equal(blocks[0]?.kind, 'heading');
  if (blocks[0]?.kind === 'heading') {
    assert.equal(blocks[0].level, 1);
    assert.equal(blocks[0].spans[0]?.kind, 'text');
  }
  const deep = blocks[1];
  assert.equal(deep?.kind, 'heading');
  if (deep?.kind === 'heading') assert.equal(deep.level, 3);
});

test('paragraphs split on blank lines and keep their order', () => {
  const blocks = parseMarkdown('one\n\ntwo');
  assert.deepEqual(blocks.map((block) => block.kind), ['paragraph', 'paragraph']);
});

test('consecutive dash lines become one list', () => {
  const blocks = parseMarkdown('- a\n- b\n* c');
  assert.equal(blocks.length, 1);
  assert.equal(blocks[0]?.kind, 'list');
  if (blocks[0]?.kind === 'list') assert.equal(blocks[0].items.length, 3);
});

test('a fenced block is code, and its content is not parsed', () => {
  const blocks = parseMarkdown('```python\nprint("# not a heading")\n```');
  assert.equal(blocks.length, 1);
  assert.equal(blocks[0]?.kind, 'code');
  if (blocks[0]?.kind === 'code') assert.equal(blocks[0].text, 'print("# not a heading")');
});

test('an unclosed fence still shows its content', () => {
  const blocks = parseMarkdown('```\nstill code');
  assert.equal(blocks[0]?.kind, 'code');
  if (blocks[0]?.kind === 'code') assert.equal(blocks[0].text, 'still code');
});

test('inline code, bold and italic become spans', () => {
  const spans = parseInline('a `b` **c** *d*');
  assert.deepEqual(spans.map((span) => span.kind), ['text', 'code', 'text', 'strong', 'text', 'em']);
});

test('an http link is kept, and a javascript one is shown as text', () => {
  const safe = parseInline('[site](https://example.test)');
  assert.equal(safe[0]?.kind, 'link');
  if (safe[0]?.kind === 'link') assert.equal(safe[0].href, 'https://example.test');

  const unsafe = parseInline('[x](javascript:alert(1))');
  assert.equal(unsafe[0]?.kind, 'text', 'a scheme the page cannot follow stays as written');
});

test('a mailto link is kept', () => {
  const spans = parseInline('[mail](mailto:a@b.test)');
  assert.equal(spans[0]?.kind, 'link');
});

test('empty prose produces no blocks, which the renderer turns into a hint', () => {
  assert.deepEqual(parseMarkdown(''), []);
  assert.deepEqual(parseMarkdown('   \n\n  '), []);
});
