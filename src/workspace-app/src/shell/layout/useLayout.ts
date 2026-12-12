import { useCallback, useEffect, useMemo, useReducer, useRef, useState } from 'react';
import {
  clampDockHeight,
  clampSidebarWidth,
  dockRowHeight,
  INITIAL_LAYOUT,
  layoutReducer,
  parseLayout,
  sidebarColumnWidth,
  type DockTab,
  type LayoutAction,
  type LayoutState,
  type MobileView,
  type SideView,
} from './layout-state';

/**
 * The React binding for the layout model.
 *
 * Three things live here and nowhere else:
 *
 *  - persistence, in one namespaced key so a shell preference can never collide
 *    with the legacy workspace's `ws*` keys;
 *  - the measured height of the main column, which is what the dock is clamped
 *    against — not the viewport, because the header and the tab strip already
 *    took their share of it;
 *  - the phone keyboard: `visualViewport` reports the height the keys leave, and
 *    the shell shrinks to it instead of hiding its last rows behind them.
 */

const STORAGE_KEY = 'nvws.layout.v1';
/** Below this width the shell switches to one surface at a time. Matches the theme's `lg`. */
const NARROW_QUERY = '(max-width: 899px)';

function readStored(): LayoutState {
  if (typeof window === 'undefined') return INITIAL_LAYOUT;
  try {
    const raw = window.localStorage.getItem(STORAGE_KEY);
    if (raw === null) return INITIAL_LAYOUT;
    return parseLayout(JSON.parse(raw));
  } catch {
    // A blocked storage API or a corrupted value is not a reason to refuse to
    // render: the shell simply starts from its defaults.
    return INITIAL_LAYOUT;
  }
}

function writeStored(state: LayoutState): void {
  try {
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify(state));
  } catch {
    /* storage full or blocked: the session keeps working, it just forgets */
  }
}

export interface LayoutApi {
  readonly state: LayoutState;
  readonly narrow: boolean;
  /** Height in px the dock may occupy, measured from the main column. */
  readonly availableHeight: number;
  readonly dockHeight: string;
  readonly sidebarWidth: string;
  readonly dispatch: (action: LayoutAction) => void;
  readonly toggleSidebar: () => void;
  readonly toggleDock: () => void;
  readonly showSideView: (view: SideView) => void;
  readonly selectDockTab: (tab: DockTab) => void;
  readonly setMobileView: (view: MobileView) => void;
  readonly resizeSidebar: (width: number) => void;
  readonly resizeDock: (height: number) => void;
  /** Attach to the main column so its real height can be measured. */
  readonly mainRef: React.RefObject<HTMLDivElement | null>;
}

export function useLayout(): LayoutApi {
  const [state, dispatch] = useReducer(layoutReducer, undefined, readStored);
  const [narrow, setNarrow] = useState(false);
  const [availableHeight, setAvailableHeight] = useState(0);
  const mainRef = useRef<HTMLDivElement | null>(null);

  // Persist after the first paint, and only when something actually changed.
  const first = useRef(true);
  useEffect(() => {
    if (first.current) {
      first.current = false;
      return;
    }
    writeStored(state);
  }, [state]);

  // The narrow breakpoint is a media query, not a resize listener: it fires once
  // per crossing instead of on every pixel of a drag.
  useEffect(() => {
    if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return;
    const query = window.matchMedia(NARROW_QUERY);
    const sync = (): void => setNarrow(query.matches);
    sync();
    query.addEventListener('change', sync);
    return () => query.removeEventListener('change', sync);
  }, []);

  // The main column's own height, measured rather than assumed. A ResizeObserver
  // also catches the cases a window resize event misses: the dock opening, the
  // tab strip wrapping, a font finishing loading.
  useEffect(() => {
    const node = mainRef.current;
    if (node === null) return;
    const measure = (): void => setAvailableHeight(node.clientHeight);
    measure();
    if (typeof ResizeObserver === 'undefined') {
      window.addEventListener('resize', measure);
      return () => window.removeEventListener('resize', measure);
    }
    const observer = new ResizeObserver(measure);
    observer.observe(node);
    return () => observer.disconnect();
  }, []);

  const toggleSidebar = useCallback(() => dispatch({ type: 'toggle-sidebar' }), []);
  const toggleDock = useCallback(() => dispatch({ type: 'toggle-dock' }), []);
  const showSideView = useCallback((view: SideView) => dispatch({ type: 'show-side-view', view }), []);
  const selectDockTab = useCallback((tab: DockTab) => dispatch({ type: 'select-dock-tab', tab }), []);
  const setMobileView = useCallback((view: MobileView) => dispatch({ type: 'set-mobile-view', view }), []);
  const resizeSidebar = useCallback(
    (width: number) => dispatch({ type: 'set-sidebar-width', width: clampSidebarWidth(width, window.innerWidth) }),
    [],
  );
  const resizeDock = useCallback(
    (height: number) => dispatch({ type: 'set-dock-height', height: clampDockHeight(height, availableHeight) }),
    [availableHeight],
  );

  return useMemo<LayoutApi>(
    () => ({
      state,
      narrow,
      availableHeight,
      dockHeight: dockRowHeight(state, availableHeight),
      sidebarWidth: sidebarColumnWidth(state),
      dispatch,
      toggleSidebar,
      toggleDock,
      showSideView,
      selectDockTab,
      setMobileView,
      resizeSidebar,
      resizeDock,
      mainRef,
    }),
    [
      state,
      narrow,
      availableHeight,
      toggleSidebar,
      toggleDock,
      showSideView,
      selectDockTab,
      setMobileView,
      resizeSidebar,
      resizeDock,
    ],
  );
}

/**
 * Publishes the height the phone keyboard leaves, so the shell can end where the
 * keys begin.
 *
 * This replaces the legacy page's `--ws-visible` / `ws-typing` pair with the same
 * idea expressed once: while the keyboard covers part of the screen the shell
 * takes the visible height and marks itself as typing, and the bottom
 * navigation steps aside so it does not sit on the keys.
 */
export function useKeyboardViewport(target: React.RefObject<HTMLElement | null>): void {
  useEffect(() => {
    const view = window.visualViewport;
    if (view === null || view === undefined || target.current === null) return;
    const node = target.current;
    const sync = (): void => {
      const covered = window.innerHeight - view.height;
      const typing = covered > 120;
      node.dataset.keyboard = typing ? 'open' : 'closed';
      if (typing) node.style.setProperty('--nvws-visible', `${Math.round(view.height)}px`);
      else node.style.removeProperty('--nvws-visible');
    };
    sync();
    view.addEventListener('resize', sync);
    view.addEventListener('scroll', sync);
    return () => {
      view.removeEventListener('resize', sync);
      view.removeEventListener('scroll', sync);
    };
  }, [target]);
}
