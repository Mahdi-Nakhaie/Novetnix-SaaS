import { createContext, useContext, useMemo, useReducer, type ReactNode } from 'react';
import type { FileMap } from '../explorer/types';

/**
 * The documents the workspace has open.
 *
 * Task 05 kept "which file is selected" inside the explorer, which was right
 * while the explorer was the only surface with an opinion. Now the editor draws
 * the same fact and the two must not disagree, so ownership moves here — to one
 * small layer that holds exactly what the panels share and nothing else:
 *
 *  - which tabs are open and which one is active,
 *  - the text of each open file that has been edited but not saved,
 *  - which of those differ from the server's copy.
 *
 * It deliberately does not hold the project. The file list, the revision and
 * the dataset paths stay in the query cache, where every write already updates
 * them; a second copy here would be a second thing to keep in step.
 *
 * The state is a pure reducer so every rule below — a closed tab hands its place
 * to a neighbour, a vanished file keeps its unsaved text, a renamed folder moves
 * the tabs under it — can be tested without rendering anything.
 */

export interface OpenDocument {
  readonly path: string;
  /**
   * The path is no longer in the project. The tab stays while it holds unsaved
   * text, so the reader's work is not thrown away; the editor shows it
   * read-only with a way to recover or close it.
   */
  readonly missing: boolean;
}

export interface DocumentsState {
  readonly selected: string | null;
  readonly tabs: readonly OpenDocument[];
  readonly active: string | null;
  readonly buffers: ReadonlyMap<string, string>;
  readonly dirty: ReadonlySet<string>;
}

export const EMPTY_DOCUMENTS: DocumentsState = {
  selected: null,
  tabs: [],
  active: null,
  buffers: new Map(),
  dirty: new Set(),
};

export type DocumentsAction =
  | { readonly type: 'select'; readonly path: string | null }
  | { readonly type: 'open'; readonly path: string }
  | { readonly type: 'activate'; readonly path: string }
  | { readonly type: 'close'; readonly path: string }
  | { readonly type: 'close-others'; readonly path: string }
  | { readonly type: 'buffer'; readonly path: string; readonly text: string }
  | { readonly type: 'saved'; readonly path: string; readonly text: string }
  | { readonly type: 'discard'; readonly path: string }
  | { readonly type: 'rename-prefix'; readonly from: string; readonly to: string }
  | { readonly type: 'reconcile'; readonly files: FileMap };

/** Which tab becomes active after `closed` leaves, given the order it was in. */
export function neighbourAfter(tabs: readonly string[], closed: string, active: string | null): string | null {
  if (active !== closed) return active;
  const at = tabs.indexOf(closed);
  const rest = tabs.filter((path) => path !== closed);
  if (rest.length === 0) return null;
  // The tab that takes the closed one's place: the next one, or the previous
  // when the last tab was closed.
  const index = Math.min(Math.max(at, 0), rest.length - 1);
  return rest[index] ?? null;
}

function withTab(state: DocumentsState, path: string, missing = false): readonly OpenDocument[] {
  const existing = state.tabs.find((tab) => tab.path === path);
  if (existing === undefined) return [...state.tabs, { path, missing }];
  if (existing.missing === missing) return state.tabs;
  return state.tabs.map((tab) => (tab.path === path ? { ...tab, missing } : tab));
}

function withoutBuffer(state: DocumentsState, path: string): Pick<DocumentsState, 'buffers' | 'dirty'> {
  const hasBuffer = state.buffers.has(path);
  const isDirty = state.dirty.has(path);
  if (!hasBuffer && !isDirty) return { buffers: state.buffers, dirty: state.dirty };
  const buffers = new Map(state.buffers);
  buffers.delete(path);
  const dirty = new Set(state.dirty);
  dirty.delete(path);
  return { buffers, dirty };
}

/** Moves every path under `from` to the same place under `to`. */
export function movePath(path: string, from: string, to: string): string | null {
  if (path === from) return to;
  if (path.startsWith(`${from}/`)) return to + path.slice(from.length);
  return null;
}

export function documentsReducer(state: DocumentsState, action: DocumentsAction): DocumentsState {
  switch (action.type) {
    case 'select': {
      // Selecting a folder is not opening it: the tree marks it, the editor
      // keeps showing its own document.
      if (action.path === null) return state.selected === null ? state : { ...state, selected: null };
      return { ...state, selected: action.path };
    }
    case 'open': {
      const tabs = withTab(state, action.path);
      return {
        ...state,
        tabs,
        active: action.path,
        selected: action.path,
      };
    }
    case 'activate':
      return { ...state, active: action.path, selected: action.path };
    case 'close': {
      const paths = state.tabs.map((tab) => tab.path);
      if (!paths.includes(action.path)) return state;
      return {
        ...state,
        tabs: state.tabs.filter((tab) => tab.path !== action.path),
        active: neighbourAfter(paths, action.path, state.active),
        selected: state.selected === action.path ? null : state.selected,
        ...withoutBuffer(state, action.path),
      };
    }
    case 'close-others': {
      const keep = state.tabs.find((tab) => tab.path === action.path);
      if (keep === undefined) return state;
      const text = state.buffers.get(action.path);
      const buffers = new Map<string, string>();
      if (text !== undefined) buffers.set(action.path, text);
      const dirty = new Set<string>();
      if (state.dirty.has(action.path)) dirty.add(action.path);
      return { selected: action.path, tabs: [keep], active: action.path, buffers, dirty };
    }
    case 'buffer': {
      const buffers = new Map(state.buffers);
      buffers.set(action.path, action.text);
      const dirty = state.dirty.has(action.path) ? state.dirty : new Set(state.dirty).add(action.path);
      return { ...state, buffers, dirty };
    }
    case 'saved': {
      const buffers = new Map(state.buffers);
      buffers.set(action.path, action.text);
      const dirty = new Set(state.dirty);
      dirty.delete(action.path);
      return { ...state, buffers, dirty };
    }
    case 'discard':
      return { ...state, ...withoutBuffer(state, action.path) };
    case 'rename-prefix': {
      const moved = (path: string): string => movePath(path, action.from, action.to) ?? path;
      const buffers = new Map<string, string>();
      for (const [path, text] of state.buffers) buffers.set(moved(path), text);
      const dirty = new Set<string>();
      for (const path of state.dirty) dirty.add(moved(path));
      return {
        selected: state.selected === null ? null : moved(state.selected),
        tabs: state.tabs.map((tab) => ({ ...tab, path: moved(tab.path) })),
        active: state.active === null ? null : moved(state.active),
        buffers,
        dirty,
      };
    }
    case 'reconcile': {
      const exists = (path: string): boolean => action.files[path]?.kind === 'file';
      const tabs: OpenDocument[] = [];
      let dropped = false;
      for (const tab of state.tabs) {
        if (exists(tab.path)) {
          tabs.push(tab.missing ? { path: tab.path, missing: false } : tab);
          continue;
        }
        // A path that vanished is closed when it holds nothing unsaved, and
        // marked missing when it does: the reader's text is never dropped
        // silently.
        if (state.dirty.has(tab.path)) {
          tabs.push(tab.missing ? tab : { path: tab.path, missing: true });
        } else {
          dropped = true;
        }
      }
      if (!dropped && tabs.every((tab, index) => tab === state.tabs[index])) return state;
      const paths = tabs.map((tab) => tab.path);
      let active = state.active;
      if (active !== null && !paths.includes(active)) {
        active = paths[paths.length - 1] ?? null;
      }
      const buffers = new Map<string, string>();
      for (const [path, text] of state.buffers) {
        // A dropped tab's buffer goes with it; a missing tab's stays.
        if (exists(path) || paths.includes(path)) buffers.set(path, text);
      }
      const dirty = new Set<string>();
      for (const path of state.dirty) if (exists(path) || paths.includes(path)) dirty.add(path);
      const selected =
        state.selected !== null && !exists(state.selected) && !paths.includes(state.selected) ? null : state.selected;
      return { selected, tabs, active, buffers, dirty };
    }
  }
}

export interface DocumentsApi {
  readonly state: DocumentsState;
  /** Explorer selection: highlights, and opens a file. */
  select: (path: string | null) => void;
  open: (path: string) => void;
  activate: (path: string) => void;
  close: (path: string) => void;
  closeOthers: (path: string) => void;
  setBuffer: (path: string, text: string) => void;
  markSaved: (path: string, text: string) => void;
  discard: (path: string) => void;
  renamePrefix: (from: string, to: string) => void;
  reconcile: (files: FileMap) => void;
}

const DocumentsContext = createContext<DocumentsApi | null>(null);

export function useDocuments(): DocumentsApi {
  const api = useContext(DocumentsContext);
  if (api === null) throw new Error('useDocuments() must be used inside <WorkspaceShell>.');
  return api;
}

export function DocumentsProvider({ children }: { children: ReactNode }) {
  const [state, dispatch] = useReducer(documentsReducer, EMPTY_DOCUMENTS);
  const api = useMemo<DocumentsApi>(
    () => ({
      state,
      select: (path) => dispatch({ type: 'select', path }),
      open: (path) => dispatch({ type: 'open', path }),
      activate: (path) => dispatch({ type: 'activate', path }),
      close: (path) => dispatch({ type: 'close', path }),
      closeOthers: (path) => dispatch({ type: 'close-others', path }),
      setBuffer: (path, text) => dispatch({ type: 'buffer', path, text }),
      markSaved: (path, text) => dispatch({ type: 'saved', path, text }),
      discard: (path) => dispatch({ type: 'discard', path }),
      renamePrefix: (from, to) => dispatch({ type: 'rename-prefix', from, to }),
      reconcile: (files) => dispatch({ type: 'reconcile', files }),
    }),
    [state],
  );
  return <DocumentsContext.Provider value={api}>{children}</DocumentsContext.Provider>;
}
