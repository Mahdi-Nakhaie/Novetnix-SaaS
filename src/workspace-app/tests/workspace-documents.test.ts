import assert from 'node:assert/strict';
import test from 'node:test';
import {
  documentsReducer,
  EMPTY_DOCUMENTS,
  movePath,
  neighbourAfter,
  type DocumentsState,
} from '../src/workspace/documents';
import type { FileMap } from '../src/explorer/types';

/**
 * The document layer.
 *
 * Every rule the panels rely on lives in this reducer: one tab per path, a
 * closed tab handing its place to a neighbour, a renamed folder moving the tabs
 * under it, and a file that vanished keeping its unsaved text instead of
 * throwing it away. None of that needs a DOM.
 */

function file(): { kind: 'file'; data: string } {
  return { kind: 'file', data: '' };
}

function manifest(paths: readonly string[]): FileMap {
  const files: Record<string, { kind: 'file'; data: string }> = {};
  for (const path of paths) files[path] = file();
  return files;
}

function run(state: DocumentsState, ...actions: Parameters<typeof documentsReducer>[1][]): DocumentsState {
  return actions.reduce(documentsReducer, state);
}

test('opening the same file twice does not make a second tab', () => {
  const state = run(EMPTY_DOCUMENTS, { type: 'open', path: 'a.py' }, { type: 'open', path: 'a.py' });
  assert.deepEqual(state.tabs.map((tab) => tab.path), ['a.py']);
  assert.equal(state.active, 'a.py');
});

test('selecting a folder highlights it without opening a tab', () => {
  const state = run(EMPTY_DOCUMENTS, { type: 'select', path: 'src' });
  assert.equal(state.selected, 'src');
  assert.equal(state.tabs.length, 0);
  assert.equal(state.active, null);
});

test('closing the active tab hands the place to its neighbour', () => {
  const state = run(
    EMPTY_DOCUMENTS,
    { type: 'open', path: 'a.py' },
    { type: 'open', path: 'b.py' },
    { type: 'open', path: 'c.py' },
    { type: 'activate', path: 'b.py' },
    { type: 'close', path: 'b.py' },
  );
  assert.deepEqual(state.tabs.map((tab) => tab.path), ['a.py', 'c.py']);
  assert.equal(state.active, 'c.py', 'the next tab takes the place');

  const last = run(state, { type: 'activate', path: 'c.py' }, { type: 'close', path: 'c.py' });
  assert.equal(last.active, 'a.py', 'closing the last tab falls back to the previous one');

  const empty = run(last, { type: 'close', path: 'a.py' });
  assert.equal(empty.active, null);
  assert.equal(empty.tabs.length, 0);
});

test('closing a tab that is not active leaves the active one alone', () => {
  const state = run(
    EMPTY_DOCUMENTS,
    { type: 'open', path: 'a.py' },
    { type: 'open', path: 'b.py' },
    { type: 'activate', path: 'b.py' },
    { type: 'close', path: 'a.py' },
  );
  assert.equal(state.active, 'b.py');
});

test('closing a tab drops its buffer and its dirty mark', () => {
  const state = run(
    EMPTY_DOCUMENTS,
    { type: 'open', path: 'a.py' },
    { type: 'buffer', path: 'a.py', text: 'x = 1' },
    { type: 'close', path: 'a.py' },
  );
  assert.equal(state.buffers.size, 0);
  assert.equal(state.dirty.size, 0);
});

test('an edit marks the file dirty, and a save clears the mark', () => {
  const edited = run(EMPTY_DOCUMENTS, { type: 'open', path: 'a.py' }, { type: 'buffer', path: 'a.py', text: 'x = 1' });
  assert.equal(edited.dirty.has('a.py'), true);
  assert.equal(edited.buffers.get('a.py'), 'x = 1');

  const saved = run(edited, { type: 'saved', path: 'a.py', text: 'x = 1' });
  assert.equal(saved.dirty.has('a.py'), false);
  assert.equal(saved.buffers.get('a.py'), 'x = 1');
});

test('a renamed folder moves the tabs under it, with their buffers', () => {
  const state = run(
    EMPTY_DOCUMENTS,
    { type: 'open', path: 'src/a.py' },
    { type: 'open', path: 'src/lib/b.py' },
    { type: 'open', path: 'main.py' },
    { type: 'buffer', path: 'src/lib/b.py', text: 'b = 2' },
    { type: 'activate', path: 'src/lib/b.py' },
    { type: 'rename-prefix', from: 'src', to: 'app' },
  );
  assert.deepEqual(state.tabs.map((tab) => tab.path), ['app/a.py', 'app/lib/b.py', 'main.py']);
  assert.equal(state.active, 'app/lib/b.py');
  assert.equal(state.buffers.get('app/lib/b.py'), 'b = 2');
  assert.equal(state.dirty.has('app/lib/b.py'), true);
  // A path that is not under the renamed folder keeps its name.
  assert.equal(state.buffers.has('src/lib/b.py'), false);
});

test('movePath only moves the path itself or its children', () => {
  assert.equal(movePath('src', 'src', 'lib'), 'lib');
  assert.equal(movePath('src/a.py', 'src', 'lib'), 'lib/a.py');
  assert.equal(movePath('src2/a.py', 'src', 'lib'), null);
  assert.equal(movePath('main.py', 'src', 'lib'), null);
});

test('a vanished file with no unsaved text is closed', () => {
  const state = run(
    EMPTY_DOCUMENTS,
    { type: 'open', path: 'a.py' },
    { type: 'open', path: 'b.py' },
    { type: 'reconcile', files: manifest(['b.py']) },
  );
  assert.deepEqual(state.tabs.map((tab) => tab.path), ['b.py']);
  assert.equal(state.active, 'b.py');
});

test('a vanished file with unsaved text is kept and marked missing', () => {
  const state = run(
    EMPTY_DOCUMENTS,
    { type: 'open', path: 'a.py' },
    { type: 'buffer', path: 'a.py', text: 'unsaved' },
    { type: 'reconcile', files: manifest([]) },
  );
  assert.deepEqual(state.tabs.map((tab) => tab.path), ['a.py']);
  assert.equal(state.tabs[0]?.missing, true);
  assert.equal(state.buffers.get('a.py'), 'unsaved', 'the reader’s text is not thrown away');
});

test('a file that comes back stops being missing', () => {
  const missing = run(
    EMPTY_DOCUMENTS,
    { type: 'open', path: 'a.py' },
    { type: 'buffer', path: 'a.py', text: 'unsaved' },
    { type: 'reconcile', files: manifest([]) },
  );
  const back = run(missing, { type: 'reconcile', files: manifest(['a.py']) });
  assert.equal(back.tabs[0]?.missing, false);
});

test('reconciling an unchanged manifest returns the same state', () => {
  const state = run(EMPTY_DOCUMENTS, { type: 'open', path: 'a.py' });
  const again = documentsReducer(state, { type: 'reconcile', files: manifest(['a.py']) });
  assert.equal(again, state, 'no re-render when nothing changed');
});

test('close-others keeps exactly the named tab', () => {
  const state = run(
    EMPTY_DOCUMENTS,
    { type: 'open', path: 'a.py' },
    { type: 'open', path: 'b.py' },
    { type: 'open', path: 'c.py' },
    { type: 'buffer', path: 'a.py', text: 'x' },
    { type: 'close-others', path: 'b.py' },
  );
  assert.deepEqual(state.tabs.map((tab) => tab.path), ['b.py']);
  assert.equal(state.active, 'b.py');
  assert.equal(state.buffers.size, 0, 'the other tabs’ buffers go with them');
});

test('neighbourAfter is the next tab, or the previous when the last one closes', () => {
  assert.equal(neighbourAfter(['a', 'b', 'c'], 'b', 'b'), 'c');
  assert.equal(neighbourAfter(['a', 'b', 'c'], 'c', 'c'), 'b');
  assert.equal(neighbourAfter(['a'], 'a', 'a'), null);
  assert.equal(neighbourAfter(['a', 'b'], 'a', 'b'), 'b', 'closing a background tab changes nothing');
});
