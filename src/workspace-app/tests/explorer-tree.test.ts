import assert from 'node:assert/strict';
import test from 'node:test';
import {
  baseName,
  buildTree,
  descendantCount,
  extensionOf,
  fileKind,
  folderPaths,
  isReadOnly,
  isUnder,
  joinPath,
  parentPath,
  visibleRows,
} from '../src/explorer/tree';
import type { FileMap } from '../src/explorer/types';

/**
 * The tree model.
 *
 * Everything hierarchical about a project is derived from the flat manifest the
 * server stores, so this is where a mistake would be invisible in the UI and
 * expensive in behaviour: a hidden file, a folder drawn twice, a rename that
 * moves the wrong children. No DOM is involved.
 */

function file(data = 'x'): { kind: 'file'; data: string } {
  return { kind: 'file', data: Buffer.from(data).toString('base64') };
}

function dir(): { kind: 'directory'; data: string } {
  return { kind: 'directory', data: '' };
}

function manifest(paths: ReadonlyArray<readonly [string, 'file' | 'directory']>): FileMap {
  const files: Record<string, { kind: 'file' | 'directory'; data: string }> = {};
  for (const [path, kind] of paths) files[path] = kind === 'directory' ? dir() : file();
  return files;
}

const NONE: ReadonlySet<string> = new Set<string>();

test('paths are split the way the server stores them', () => {
  assert.equal(parentPath('main.py'), '');
  assert.equal(parentPath('src/lib/util.py'), 'src/lib');
  assert.equal(baseName('src/lib/util.py'), 'util.py');
  assert.equal(baseName('main.py'), 'main.py');
  assert.equal(joinPath('', 'main.py'), 'main.py');
  assert.equal(joinPath('src', 'main.py'), 'src/main.py');
});

test('an extension is lowercase, and a dotfile has none', () => {
  assert.equal(extensionOf('src/App.PY'), 'py');
  assert.equal(extensionOf('data.tar.gz'), 'gz');
  assert.equal(extensionOf('Makefile'), '');
  assert.equal(extensionOf('src/.hidden'), '');
});

test('"under" covers the path itself and its children, and nothing else', () => {
  assert.equal(isUnder('src/main.py', 'src'), true);
  assert.equal(isUnder('src', 'src'), true);
  assert.equal(isUnder('src2/main.py', 'src'), false);
  assert.equal(isUnder('anything', ''), true);
});

test('a flat manifest becomes a tree with folders first', () => {
  const files = manifest([
    ['main.py', 'file'],
    ['src/util.py', 'file'],
    ['src/lib/deep.py', 'file'],
    ['README.md', 'file'],
  ]);
  const tree = buildTree(files, NONE);

  assert.deepEqual(
    tree.map((node) => `${node.name}:${node.kind}`),
    // Byte order, the way the server's ASCII paths sort: `README.md` before
    // `main.py`, because an uppercase letter comes first.
    ['src:directory', 'README.md:file', 'main.py:file'],
  );
  const src = tree[0];
  assert.ok(src);
  assert.deepEqual(src.children.map((node) => node.name), ['lib', 'util.py']);
  assert.equal(src.children[0]?.depth, 1);
  assert.equal(src.children[0]?.children[0]?.depth, 2);
});

test('a folder that is only implied by a path is still drawn', () => {
  // A dataset import lands as datasets/<id>/file.csv with no folder rows.
  const files = manifest([['datasets/abc/rows.csv', 'file']]);
  const tree = buildTree(files, new Set(['datasets/abc/rows.csv']));

  assert.equal(tree.length, 1);
  assert.equal(tree[0]?.path, 'datasets');
  assert.equal(tree[0]?.kind, 'directory');
  assert.equal(tree[0]?.children[0]?.path, 'datasets/abc');
  assert.equal(tree[0]?.children[0]?.children[0]?.path, 'datasets/abc/rows.csv');
});

test('a dataset file is read-only, and so is everything beneath a dataset folder', () => {
  const files = manifest([
    ['main.py', 'file'],
    ['datasets/abc/rows.csv', 'file'],
    ['datasets/abc', 'directory'],
  ]);
  const datasets = new Set(['datasets/abc/rows.csv']);
  const tree = buildTree(files, datasets);

  assert.equal(tree.find((node) => node.path === 'main.py')?.readOnly, false);
  const folder = tree.find((node) => node.path === 'datasets');
  assert.equal(folder?.readOnly, false, 'the parent of a dataset file is still writable');
  const inner = folder?.children[0];
  assert.equal(inner?.path, 'datasets/abc');
  assert.equal(inner?.children[0]?.readOnly, true);

  assert.equal(isReadOnly('datasets/abc/rows.csv', datasets), true);
  assert.equal(isReadOnly('datasets/abc/rows.csv/inside', datasets), true);
  assert.equal(isReadOnly('datasets/abc/other.csv', datasets), false);
});

test('sorting by type groups extensions, and folders still come first', () => {
  const files = manifest([
    ['b.py', 'file'],
    ['a.csv', 'file'],
    ['z.txt', 'file'],
    ['folder/x', 'file'],
  ]);
  const byType = buildTree(files, NONE, 'type');
  assert.deepEqual(
    byType.map((node) => node.name),
    ['folder', 'a.csv', 'b.py', 'z.txt'],
  );
  const byName = buildTree(files, NONE, 'name');
  assert.deepEqual(
    byName.map((node) => node.name),
    ['folder', 'a.csv', 'b.py', 'z.txt'],
  );
});

test('a collapsed folder hides its subtree, and the row counts stay right', () => {
  const files = manifest([
    ['a/one.py', 'file'],
    ['a/two.py', 'file'],
    ['b/three.py', 'file'],
  ]);
  const tree = buildTree(files, NONE);

  const expanded = visibleRows(tree, new Set<string>());
  assert.deepEqual(
    expanded.map((row) => row.node.path),
    ['a', 'a/one.py', 'a/two.py', 'b', 'b/three.py'],
  );
  assert.equal(expanded[0]?.expanded, true);
  assert.equal(expanded[0]?.setSize, 2);
  assert.equal(expanded[0]?.posInSet, 1);
  assert.equal(expanded[1]?.depth, 1);

  const folded = visibleRows(tree, new Set(['a']));
  assert.deepEqual(
    folded.map((row) => row.node.path),
    ['a', 'b', 'b/three.py'],
  );
  assert.equal(folded[0]?.expanded, false);
  // The siblings of the folded row keep their own numbering.
  assert.equal(folded[1]?.posInSet, 2);
  assert.equal(folded[1]?.setSize, 2);
});

test('a delete counts what would go with a folder', () => {
  const files = manifest([
    ['src/a.py', 'file'],
    ['src/lib/b.py', 'file'],
    ['src/lib', 'directory'],
    ['src', 'directory'],
    ['other.py', 'file'],
  ]);
  assert.equal(descendantCount(files, 'src'), 3);
  assert.equal(descendantCount(files, 'src/lib'), 1);
  assert.equal(descendantCount(files, 'other.py'), 0);
});

test('the move picker lists every folder and no file', () => {
  const files = manifest([
    ['src/lib/a.py', 'file'],
    ['docs/readme.md', 'file'],
  ]);
  assert.deepEqual(folderPaths(buildTree(files, NONE)), ['docs', 'src', 'src/lib']);
});

test('the file kind follows the extension the server allows', () => {
  assert.equal(fileKind('a.py', 'file'), 'py');
  assert.equal(fileKind('a.ipynb', 'file'), 'ipynb');
  assert.equal(fileKind('a.CSV', 'file'), 'csv');
  assert.equal(fileKind('a.pkl', 'file'), 'pickle');
  assert.equal(fileKind('a.joblib', 'file'), 'pickle');
  assert.equal(fileKind('a.npz', 'file'), 'array');
  assert.equal(fileKind('a.png', 'file'), 'png');
  assert.equal(fileKind('a.unknown', 'file'), 'file');
  assert.equal(fileKind('src', 'directory'), 'folder');
});

test('an empty project produces an empty tree, not a placeholder row', () => {
  assert.deepEqual(buildTree({}, NONE), []);
  assert.deepEqual(visibleRows([], new Set<string>()), []);
});
