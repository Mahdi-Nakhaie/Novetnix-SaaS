import assert from 'node:assert/strict';
import test from 'node:test';
import {
  clampDockHeight,
  clampSidebarWidth,
  dockRowHeight,
  INITIAL_LAYOUT,
  LAYOUT_LIMITS,
  layoutReducer,
  maxDockHeight,
  parseLayout,
  sidebarColumnWidth,
  type LayoutState,
} from '../src/shell/layout/layout-state';

/**
 * The layout model, without a DOM.
 *
 * Every dimension the shell uses is decided by these functions, so this suite is
 * the geometry contract: a closed panel contributes nothing, an open one
 * contributes exactly what it was given, and no value can be pushed past the
 * point where the editor stops being usable.
 */

const state = (overrides: Partial<LayoutState> = {}): LayoutState => ({ ...INITIAL_LAYOUT, ...overrides });

test('the shell starts with the sidebar open and the dock closed', () => {
  assert.equal(INITIAL_LAYOUT.sidebarOpen, true);
  assert.equal(INITIAL_LAYOUT.dockOpen, false);
  assert.equal(dockRowHeight(INITIAL_LAYOUT, 800), '0px');
});

test('a closed dock contributes no row at all, so the editor takes it back', () => {
  assert.equal(dockRowHeight(state({ dockOpen: false }), 800), '0px');
  assert.equal(dockRowHeight(state({ dockOpen: true, dockHeight: 300 }), 800), '300px');
});

test('a closed sidebar contributes no column, and keeps its width for reopening', () => {
  const closed = state({ sidebarOpen: false, sidebarWidth: 320 });
  assert.equal(sidebarColumnWidth(closed), '0px');
  assert.equal(closed.sidebarWidth, 320);
  assert.equal(sidebarColumnWidth(state({ sidebarOpen: true, sidebarWidth: 320 })), '320px');
});

test('the dock can never be taller than the space the editor needs', () => {
  // A 500px main column: 500 - 200 leaves 300 for the dock.
  assert.equal(maxDockHeight(500), 300);
  assert.equal(clampDockHeight(600, 500), 300);
  // A short window still gives the dock its floor rather than a negative row.
  assert.equal(clampDockHeight(600, 260), LAYOUT_LIMITS.dockMin);
  assert.equal(clampDockHeight(10, 900), LAYOUT_LIMITS.dockMin);
});

test('the dock height is clamped when it is applied, not when it is stored', () => {
  // The stored preference may be anything; the rendered row is always usable.
  const tall = state({ dockOpen: true, dockHeight: 5000 });
  assert.equal(dockRowHeight(tall, 700), `${maxDockHeight(700)}px`);
});

test('an unmeasured column falls back to the default rather than to zero', () => {
  assert.equal(maxDockHeight(0), LAYOUT_LIMITS.dockDefault);
  assert.equal(dockRowHeight(state({ dockOpen: true }), 0), `${LAYOUT_LIMITS.dockDefault}px`);
});

test('the sidebar is capped at a third of a narrow window', () => {
  assert.equal(clampSidebarWidth(400, 1920), 400);
  assert.equal(clampSidebarWidth(400, 600), 200);
  assert.equal(clampSidebarWidth(50, 1920), LAYOUT_LIMITS.sidebarMin);
  assert.equal(clampSidebarWidth(Number.NaN, 1920), LAYOUT_LIMITS.sidebarMin);
});

test('toggling flips exactly one flag', () => {
  const closed = layoutReducer(state(), { type: 'toggle-sidebar' });
  assert.equal(closed.sidebarOpen, false);
  assert.equal(closed.dockOpen, false);
  const open = layoutReducer(closed, { type: 'toggle-dock' });
  assert.equal(open.dockOpen, true);
  assert.equal(open.sidebarOpen, false);
});

test('choosing a side view opens the sidebar', () => {
  const next = layoutReducer(state({ sidebarOpen: false, sideView: 'explorer' }), {
    type: 'show-side-view',
    view: 'search',
  });
  assert.equal(next.sideView, 'search');
  assert.equal(next.sidebarOpen, true);
});

test('choosing a dock tab opens the dock', () => {
  const next = layoutReducer(state({ dockOpen: false, dockTab: 'terminal' }), {
    type: 'select-dock-tab',
    tab: 'problems',
  });
  assert.equal(next.dockTab, 'problems');
  assert.equal(next.dockOpen, true);
});

test('an unchanged action returns the same object, so React can skip the render', () => {
  const current = state({ sidebarOpen: true, sidebarWidth: 300 });
  assert.equal(layoutReducer(current, { type: 'set-sidebar', open: true }), current);
  assert.equal(layoutReducer(current, { type: 'set-sidebar-width', width: 300 }), current);
  assert.equal(layoutReducer(current, { type: 'set-mobile-view', view: 'editor' }), current);
});

test('a stored layout is read back field by field', () => {
  const stored = parseLayout({
    sidebarOpen: false,
    sidebarWidth: 340,
    sideView: 'resources',
    dockOpen: true,
    dockHeight: 260,
    dockTab: 'output',
    mobileView: 'dock',
  });
  assert.deepEqual(stored, {
    sidebarOpen: false,
    sidebarWidth: 340,
    sideView: 'resources',
    dockOpen: true,
    dockHeight: 260,
    dockTab: 'output',
    mobileView: 'dock',
  });
});

test('a corrupt stored layout degrades to defaults instead of an empty shell', () => {
  assert.deepEqual(parseLayout(null), INITIAL_LAYOUT);
  assert.deepEqual(parseLayout('nonsense'), INITIAL_LAYOUT);
  assert.deepEqual(parseLayout([1, 2]), INITIAL_LAYOUT);
});

test('a bad field falls back alone, leaving the good ones intact', () => {
  const stored = parseLayout({
    sidebarOpen: 'yes',
    sidebarWidth: 9999,
    sideView: 'not-a-view',
    dockTab: 'terminal',
    dockHeight: -5,
  });
  assert.equal(stored.sidebarOpen, INITIAL_LAYOUT.sidebarOpen);
  assert.equal(stored.sidebarWidth, LAYOUT_LIMITS.sidebarMax);
  assert.equal(stored.sideView, INITIAL_LAYOUT.sideView);
  assert.equal(stored.dockTab, 'terminal');
  assert.equal(stored.dockHeight, LAYOUT_LIMITS.dockMin);
});
