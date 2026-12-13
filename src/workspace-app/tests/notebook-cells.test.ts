import assert from 'node:assert/strict';
import test from 'node:test';
import {
  cellIssues,
  cellsEqual,
  insertCell,
  isCellId,
  MAX_CELL_BYTES,
  moveCell,
  newCellId,
  removeCell,
  retypeCell,
  runnableFrom,
  updateSource,
  type NotebookCell,
} from '../src/notebook/cells';

/**
 * The notebook document's edits.
 *
 * Each one is a pure list transformation, which is what makes "the cell I
 * pressed is the cell that ran" testable without a kernel: the queue is derived
 * from the same list the reader sees.
 */

function cell(id: string, type: 'code' | 'markdown' = 'code', source = ''): NotebookCell {
  return { id, type, source };
}

const A = '11111111-1111-4111-8111-111111111111';
const B = '22222222-2222-4222-8222-222222222222';
const C = '33333333-3333-4333-8333-333333333333';

test('a generated id is one the server accepts', () => {
  const id = newCellId();
  assert.equal(isCellId(id), true);
  assert.equal(id.length, 36);
  assert.notEqual(newCellId(), newCellId(), 'two cells never share an id');
});

test('a new cell lands after the one it was asked to follow', () => {
  const cells = [cell(A), cell(B)];
  const next = insertCell(cells, A, 'code', 'x = 1');
  assert.equal(next.length, 3);
  assert.equal(next[1]?.source, 'x = 1');
  assert.equal(next[0]?.id, A);
  assert.equal(next[2]?.id, B);
});

test('with no anchor the cell is added at the top', () => {
  const next = insertCell([cell(A)], null, 'markdown', '# title');
  assert.equal(next[0]?.type, 'markdown');
  assert.equal(next[1]?.id, A);
});

test('an unknown anchor appends instead of losing the cell', () => {
  const next = insertCell([cell(A)], 'not-there', 'code', 'y');
  assert.equal(next.length, 2);
  assert.equal(next[1]?.source, 'y');
});

test('removing a cell removes exactly that one', () => {
  const next = removeCell([cell(A), cell(B), cell(C)], B);
  assert.deepEqual(next.map((entry) => entry.id), [A, C]);
});

test('moving swaps with the neighbour and refuses to leave the list', () => {
  const cells = [cell(A), cell(B), cell(C)];
  assert.deepEqual(moveCell(cells, B, -1).map((entry) => entry.id), [B, A, C]);
  assert.deepEqual(moveCell(cells, B, 1).map((entry) => entry.id), [A, C, B]);
  assert.deepEqual(moveCell(cells, A, -1).map((entry) => entry.id), [A, B, C], 'the first cell has nowhere to go');
  assert.deepEqual(moveCell(cells, C, 1).map((entry) => entry.id), [A, B, C], 'and the last one either');
});

test('changing the type keeps the text', () => {
  const next = retypeCell([cell(A, 'code', 'x = 1')], A, 'markdown');
  assert.equal(next[0]?.type, 'markdown');
  assert.equal(next[0]?.source, 'x = 1', 'a reader who explains their code does not lose it');
});

test('editing a cell changes only that cell', () => {
  const next = updateSource([cell(A, 'code', 'a'), cell(B, 'code', 'b')], B, 'changed');
  assert.equal(next[0]?.source, 'a');
  assert.equal(next[1]?.source, 'changed');
});

test('run-from-here is the code cells from that one onward', () => {
  const cells = [cell(A, 'code'), cell(B, 'markdown'), cell(C, 'code')];
  assert.deepEqual(runnableFrom(cells, A), [A, C], 'markdown cells are skipped');
  assert.deepEqual(runnableFrom(cells, B), [C]);
  assert.deepEqual(runnableFrom(cells, C), [C]);
  assert.deepEqual(runnableFrom(cells, 'missing'), []);
});

test('two documents are equal only when every cell matches', () => {
  assert.equal(cellsEqual([cell(A, 'code', 'x')], [cell(A, 'code', 'x')]), true);
  assert.equal(cellsEqual([cell(A, 'code', 'x')], [cell(A, 'code', 'y')]), false);
  assert.equal(cellsEqual([cell(A)], [cell(A), cell(B)]), false);
  assert.equal(cellsEqual([cell(A)], [cell(B)]), false);
  assert.equal(cellsEqual([cell(A, 'code')], [cell(A, 'markdown')]), false);
});

test('an oversized cell is reported before the save is attempted', () => {
  const big = 'x'.repeat(MAX_CELL_BYTES + 1);
  const issues = cellIssues([cell(A, 'code', big), cell(B, 'code', 'ok')]);
  assert.equal(issues.length, 1);
  assert.equal(issues[0]?.index, 0);
  assert.match(issues[0]?.message ?? '', /کیلوبایت/);
});

test('a malformed id is reported, and a valid document has no issues', () => {
  assert.equal(cellIssues([cell(A), cell(B)]).length, 0);
  const issues = cellIssues([cell('not-a-uuid')]);
  assert.equal(issues.length, 1);
  assert.match(issues[0]?.message ?? '', /شناسه/);
});
