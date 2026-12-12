import type { FileMap } from './types';

/**
 * The file tree, computed rather than stored.
 *
 * The backend keeps a flat manifest — a map from path to entry — because that is
 * what it can validate and save atomically. Everything hierarchical about it is
 * derived here, in pure functions with no React and no DOM, so the shape the
 * tree draws can be tested on its own and rebuilt on every render without a
 * second source of truth to keep in sync.
 *
 * Paths are ASCII by the server's own rule (`ws_path()` in src/workspace.php), so
 * ordering is plain byte order: deterministic, and identical in every locale.
 */

export type SortMode = 'name' | 'type';

/** What the row's icon and colour are chosen from. */
export type FileKind = 'py' | 'ipynb' | 'csv' | 'json' | 'md' | 'png' | 'txt' | 'pickle' | 'array' | 'file' | 'folder';

export interface TreeNode {
  readonly path: string;
  readonly name: string;
  readonly kind: 'file' | 'directory';
  /** 0 for a top-level entry. */
  readonly depth: number;
  /** True when the path is, or is inside, an imported dataset file. */
  readonly readOnly: boolean;
  readonly children: readonly TreeNode[];
}

export interface VisibleRow {
  readonly node: TreeNode;
  readonly depth: number;
  readonly expanded: boolean;
  /** 1-based position among its siblings, for `aria-posinset`. */
  readonly posInSet: number;
  readonly setSize: number;
}

export function parentPath(path: string): string {
  const cut = path.lastIndexOf('/');
  return cut === -1 ? '' : path.slice(0, cut);
}

export function baseName(path: string): string {
  const cut = path.lastIndexOf('/');
  return cut === -1 ? path : path.slice(cut + 1);
}

export function extensionOf(path: string): string {
  const name = baseName(path);
  const dot = name.lastIndexOf('.');
  return dot <= 0 ? '' : name.slice(dot + 1).toLowerCase();
}

/** True for the path itself and anything beneath it. */
export function isUnder(path: string, ancestor: string): boolean {
  if (ancestor === '') return true;
  return path === ancestor || path.startsWith(`${ancestor}/`);
}

export function joinPath(parent: string, name: string): string {
  return parent === '' ? name : `${parent}/${name}`;
}

/**
 * Whether a path may be written to.
 *
 * Dataset files are mounted into the project as references; the server refuses
 * to rename, move or delete them (`ws_op()`), so the tree must not offer those
 * operations either. The check walks the ancestors because a dataset may be a
 * whole folder (`datasets/<id>/…`) rather than a single file.
 */
export function isReadOnly(path: string, datasetPaths: ReadonlySet<string>): boolean {
  if (datasetPaths.size === 0) return false;
  let current = path;
  for (;;) {
    if (datasetPaths.has(current)) return true;
    const parent = parentPath(current);
    if (parent === '') return false;
    current = parent;
  }
}

export function fileKind(path: string, kind: 'file' | 'directory'): FileKind {
  if (kind === 'directory') return 'folder';
  switch (extensionOf(path)) {
    case 'py':
      return 'py';
    case 'ipynb':
      return 'ipynb';
    case 'csv':
      return 'csv';
    case 'json':
      return 'json';
    case 'md':
      return 'md';
    case 'png':
      return 'png';
    case 'txt':
      return 'txt';
    case 'pkl':
    case 'joblib':
      return 'pickle';
    case 'npy':
    case 'npz':
      return 'array';
    default:
      return 'file';
  }
}

interface Ordered {
  readonly path: string;
  readonly kind: 'file' | 'directory';
}

/** Folders first, then the chosen order. Shared by the draft and finished trees. */
function compareNodes(a: Ordered, b: Ordered, mode: SortMode): number {
  if (a.kind !== b.kind) return a.kind === 'directory' ? -1 : 1;
  if (mode === 'type' && a.kind === 'file') {
    const left = extensionOf(a.path);
    const right = extensionOf(b.path);
    if (left !== right) return left < right ? -1 : 1;
  }
  if (a.path === b.path) return 0;
  return a.path < b.path ? -1 : 1;
}

interface Draft {
  readonly path: string;
  readonly kind: 'file' | 'directory';
  readonly children: Draft[];
}

/**
 * Builds the tree from the flat manifest.
 *
 * Folders that are only implied by a path are drawn too. A dataset import lands
 * as `datasets/<id>/file.csv` without folder rows of its own, and a file must
 * never be hidden because the row for its parent does not exist.
 */
export function buildTree(
  files: FileMap,
  datasetPaths: ReadonlySet<string>,
  sortMode: SortMode = 'name',
): readonly TreeNode[] {
  const explicit = new Set(Object.keys(files));
  const wanted = new Set<string>(explicit);
  for (const path of explicit) {
    let parent = parentPath(path);
    while (parent !== '' && !wanted.has(parent)) {
      wanted.add(parent);
      parent = parentPath(parent);
    }
  }

  const drafts = new Map<string, Draft>();
  for (const path of wanted) {
    const entry = files[path];
    // A path that exists only as a prefix of another is a folder; one the
    // manifest names keeps the kind the server stored.
    const kind = entry === undefined ? 'directory' : entry.kind;
    drafts.set(path, { path, kind, children: [] });
  }

  const roots: Draft[] = [];
  for (const draft of drafts.values()) {
    const parent = parentPath(draft.path);
    const owner = parent === '' ? undefined : drafts.get(parent);
    if (owner === undefined) roots.push(draft);
    else owner.children.push(draft);
  }

  const finish = (draft: Draft, depth: number): TreeNode => {
    const children = draft.children
      .map((child) => finish(child, depth + 1))
      .sort((a, b) => compareNodes(a, b, sortMode));
    return {
      path: draft.path,
      name: baseName(draft.path),
      kind: draft.kind,
      depth,
      readOnly: isReadOnly(draft.path, datasetPaths),
      children,
    };
  };

  return roots.sort((a, b) => compareNodes(a, b, sortMode)).map((draft) => finish(draft, 0));
}

/**
 * The rows actually on screen, in drawing order.
 *
 * Flattening once — instead of nesting components that each decide whether to
 * render — is what makes the keyboard model simple: the tree is a list, and
 * "next row" is the next element of it.
 */
export function visibleRows(tree: readonly TreeNode[], collapsed: ReadonlySet<string>): readonly VisibleRow[] {
  const rows: VisibleRow[] = [];
  const walk = (nodes: readonly TreeNode[], depth: number): void => {
    nodes.forEach((node, index) => {
      const expanded = node.kind === 'directory' && !collapsed.has(node.path);
      rows.push({ node, depth, expanded, posInSet: index + 1, setSize: nodes.length });
      if (expanded) walk(node.children, depth + 1);
    });
  };
  walk(tree, 0);
  return rows;
}

/** Every folder path in the tree, for the "move to" picker. */
export function folderPaths(tree: readonly TreeNode[]): readonly string[] {
  const found: string[] = [];
  const walk = (nodes: readonly TreeNode[]): void => {
    for (const node of nodes) {
      if (node.kind !== 'directory') continue;
      found.push(node.path);
      walk(node.children);
    }
  };
  walk(tree);
  return found;
}

/** How many entries sit beneath a folder, for a delete confirmation. */
export function descendantCount(files: FileMap, path: string): number {
  let count = 0;
  for (const candidate of Object.keys(files)) {
    if (candidate !== path && isUnder(candidate, path)) count += 1;
  }
  return count;
}
