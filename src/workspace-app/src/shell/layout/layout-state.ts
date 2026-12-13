/**
 * The layout model.
 *
 * One reducer owns every dimension and open/closed flag of the shell: sidebar
 * width, dock height, which panel is showing, and which surface a phone is on.
 * Nothing else may compute a size — a component reads the state and draws, and
 * the CSS reads the same numbers through custom properties. That is what keeps
 * two panels from disagreeing about how much room the editor has.
 *
 * The reducer is pure and free of React and the DOM so the whole geometry
 * contract can be tested without rendering anything.
 */

export type SideView = 'explorer' | 'search' | 'guide' | 'datasets' | 'resources';
export type DockTab = 'terminal' | 'output' | 'charts' | 'problems';
export type MobileView = 'editor' | 'sidebar' | 'dock';

export interface LayoutState {
  readonly sidebarOpen: boolean;
  /** Desktop width of the sidebar, in pixels. */
  readonly sidebarWidth: number;
  readonly sideView: SideView;
  readonly dockOpen: boolean;
  /** Height of the dock when open, in pixels. */
  readonly dockHeight: number;
  readonly dockTab: DockTab;
  /** Which surface a narrow screen shows. Ignored on desktop. */
  readonly mobileView: MobileView;
}

/** The rails the geometry is clamped to, in pixels. */
export const LAYOUT_LIMITS = {
  sidebarMin: 200,
  sidebarMax: 480,
  sidebarDefault: 300,
  dockMin: 140,
  dockDefault: 300,
  /** The editor must keep at least this much height when the dock is open. */
  mainMin: 200,
} as const;

export const INITIAL_LAYOUT: LayoutState = {
  sidebarOpen: true,
  sidebarWidth: LAYOUT_LIMITS.sidebarDefault,
  sideView: 'explorer',
  dockOpen: false,
  dockHeight: LAYOUT_LIMITS.dockDefault,
  dockTab: 'terminal',
  mobileView: 'editor',
};

export type LayoutAction =
  | { readonly type: 'toggle-sidebar' }
  | { readonly type: 'set-sidebar'; readonly open: boolean }
  | { readonly type: 'set-sidebar-width'; readonly width: number }
  | { readonly type: 'show-side-view'; readonly view: SideView }
  | { readonly type: 'toggle-dock' }
  | { readonly type: 'set-dock'; readonly open: boolean }
  | { readonly type: 'set-dock-height'; readonly height: number }
  | { readonly type: 'select-dock-tab'; readonly tab: DockTab }
  | { readonly type: 'set-mobile-view'; readonly view: MobileView }
  /** Restores a persisted state, already validated by the codec. */
  | { readonly type: 'hydrate'; readonly state: LayoutState };

function clamp(value: number, min: number, max: number): number {
  if (!Number.isFinite(value)) return min;
  return Math.min(max, Math.max(min, Math.round(value)));
}

/**
 * The tallest the dock may be without starving the editor. `available` is the
 * height the main column actually has, which is why the dock is clamped against
 * it rather than against a viewport guess: on a short laptop screen the same
 * 300px default would leave the editor two lines tall.
 */
export function maxDockHeight(available: number): number {
  if (!Number.isFinite(available) || available <= 0) return LAYOUT_LIMITS.dockDefault;
  return Math.max(LAYOUT_LIMITS.dockMin, available - LAYOUT_LIMITS.mainMin);
}

export function clampDockHeight(height: number, available: number): number {
  return clamp(height, LAYOUT_LIMITS.dockMin, maxDockHeight(available));
}

export function clampSidebarWidth(width: number, viewportWidth: number): number {
  // A narrow window cannot give the sidebar its desktop range; capping it at a
  // third of the width keeps the editor the larger half.
  const ceiling = Math.min(LAYOUT_LIMITS.sidebarMax, Math.max(LAYOUT_LIMITS.sidebarMin, Math.round(viewportWidth / 3)));
  return clamp(width, LAYOUT_LIMITS.sidebarMin, ceiling);
}

export function layoutReducer(state: LayoutState, action: LayoutAction): LayoutState {
  switch (action.type) {
    case 'hydrate':
      return action.state;
    case 'toggle-sidebar':
      return { ...state, sidebarOpen: !state.sidebarOpen };
    case 'set-sidebar':
      return state.sidebarOpen === action.open ? state : { ...state, sidebarOpen: action.open };
    case 'set-sidebar-width': {
      const sidebarWidth = clamp(action.width, LAYOUT_LIMITS.sidebarMin, LAYOUT_LIMITS.sidebarMax);
      return sidebarWidth === state.sidebarWidth ? state : { ...state, sidebarWidth };
    }
    case 'show-side-view':
      // Choosing a panel while the sidebar is closed opens it: a click that
      // appears to do nothing is worse than one that changes two things.
      return { ...state, sideView: action.view, sidebarOpen: true };
    case 'toggle-dock':
      return { ...state, dockOpen: !state.dockOpen };
    case 'set-dock':
      return state.dockOpen === action.open ? state : { ...state, dockOpen: action.open };
    case 'set-dock-height': {
      const dockHeight = clamp(action.height, LAYOUT_LIMITS.dockMin, Number.MAX_SAFE_INTEGER);
      return dockHeight === state.dockHeight ? state : { ...state, dockHeight };
    }
    case 'select-dock-tab':
      // Selecting a tab from the rail or the keyboard opens the dock, for the
      // same reason as the sidebar above.
      return { ...state, dockTab: action.tab, dockOpen: true };
    case 'set-mobile-view':
      return state.mobileView === action.view ? state : { ...state, mobileView: action.view };
  }
}

/**
 * The value the CSS variable `--nvws-dock-h` receives.
 *
 * A closed dock is `0px`, not a hidden overlay: the row collapses and the
 * editor's own row takes the space back. This is the whole fix for the legacy
 * dock that painted over the code.
 */
export function dockRowHeight(state: LayoutState, available: number): string {
  if (!state.dockOpen) return '0px';
  return `${clampDockHeight(state.dockHeight, available)}px`;
}

/** The value `--nvws-sidebar-w` receives. A closed sidebar keeps its width for reopening. */
export function sidebarColumnWidth(state: LayoutState): string {
  return state.sidebarOpen ? `${state.sidebarWidth}px` : '0px';
}

const SIDE_VIEWS: readonly SideView[] = ['explorer', 'search', 'guide', 'datasets', 'resources'];
const DOCK_TABS: readonly DockTab[] = ['terminal', 'output', 'charts', 'problems'];
const MOBILE_VIEWS: readonly MobileView[] = ['editor', 'sidebar', 'dock'];

/**
 * Reads a persisted layout.
 *
 * Storage is input from the browser and can hold anything: a half-written
 * object, a value from an older build, or nothing at all. Every field is checked
 * on its own and a bad one falls back to its default, so a corrupt key degrades
 * to "the defaults for the fields it broke" instead of an empty shell.
 */
export function parseLayout(raw: unknown): LayoutState {
  if (typeof raw !== 'object' || raw === null) return INITIAL_LAYOUT;
  const record = raw as Record<string, unknown>;
  const bool = (key: keyof LayoutState, fallback: boolean): boolean => {
    const value = record[key];
    return typeof value === 'boolean' ? value : fallback;
  };
  const number = (key: keyof LayoutState, fallback: number, min: number, max: number): number => {
    const value = record[key];
    return typeof value === 'number' && Number.isFinite(value) ? clamp(value, min, max) : fallback;
  };
  const oneOf = <T extends string>(key: keyof LayoutState, allowed: readonly T[], fallback: T): T => {
    const value = record[key];
    return typeof value === 'string' && (allowed as readonly string[]).includes(value) ? (value as T) : fallback;
  };

  return {
    sidebarOpen: bool('sidebarOpen', INITIAL_LAYOUT.sidebarOpen),
    sidebarWidth: number('sidebarWidth', INITIAL_LAYOUT.sidebarWidth, LAYOUT_LIMITS.sidebarMin, LAYOUT_LIMITS.sidebarMax),
    sideView: oneOf('sideView', SIDE_VIEWS, INITIAL_LAYOUT.sideView),
    dockOpen: bool('dockOpen', INITIAL_LAYOUT.dockOpen),
    dockHeight: number('dockHeight', INITIAL_LAYOUT.dockHeight, LAYOUT_LIMITS.dockMin, Number.MAX_SAFE_INTEGER),
    dockTab: oneOf('dockTab', DOCK_TABS, INITIAL_LAYOUT.dockTab),
    mobileView: oneOf('mobileView', MOBILE_VIEWS, INITIAL_LAYOUT.mobileView),
  };
}
