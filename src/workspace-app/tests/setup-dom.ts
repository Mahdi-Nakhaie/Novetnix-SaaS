import { JSDOM } from 'jsdom';

/**
 * A DOM for the component tests.
 *
 * The design system's components render portals (dialogs, menus, the toast
 * stack), read media queries and move focus; none of that exists in a bare Node
 * process. This sets up jsdom once, before any component module is imported, and
 * fills the two browser APIs jsdom does not implement that MUI asks for.
 *
 * It is imported first by the component suite, which is why it is a separate file
 * and not a helper inside it: import order is the whole point.
 */

const dom = new JSDOM('<!doctype html><html lang="fa" dir="rtl"><head></head><body></body></html>', {
  url: 'https://noventix.test/',
  pretendToBeVisual: true,
});

const { window } = dom;

interface GlobalWithDom {
  window: Window & typeof globalThis;
  document: Document;
  navigator: Navigator;
  HTMLElement: typeof HTMLElement;
  Element: typeof Element;
  Node: typeof Node;
  DocumentFragment: typeof DocumentFragment;
  MutationObserver: typeof MutationObserver;
  getComputedStyle: typeof getComputedStyle;
  requestAnimationFrame: (callback: FrameRequestCallback) => number;
  cancelAnimationFrame: (handle: number) => void;
  IS_REACT_ACT_ENVIRONMENT: boolean;
  matchMedia: (query: string) => MediaQueryList;
  ResizeObserver: unknown;
}

const globals = globalThis as unknown as GlobalWithDom;
globals.window = window as unknown as Window & typeof globalThis;
globals.document = window.document;
globals.navigator = window.navigator;
globals.HTMLElement = window.HTMLElement;
globals.Element = window.Element;
globals.Node = window.Node;
globals.DocumentFragment = window.DocumentFragment;
globals.MutationObserver = window.MutationObserver;
globals.getComputedStyle = window.getComputedStyle.bind(window) as typeof getComputedStyle;
globals.requestAnimationFrame = (callback) => window.setTimeout(() => callback(Date.now()), 16);
globals.cancelAnimationFrame = (handle) => window.clearTimeout(handle);
// React refuses to batch updates outside an act() scope without this flag.
globals.IS_REACT_ACT_ENVIRONMENT = true;

// jsdom has neither of these, and MUI's responsive components call both.
window.matchMedia = ((query: string) => ({
  matches: false,
  media: query,
  onchange: null,
  addListener: () => undefined,
  removeListener: () => undefined,
  addEventListener: () => undefined,
  removeEventListener: () => undefined,
  dispatchEvent: () => false,
})) as unknown as typeof window.matchMedia;

globals.matchMedia = window.matchMedia;

class ResizeObserverStub {
  observe(): void {}
  unobserve(): void {}
  disconnect(): void {}
}
(globalThis as unknown as { ResizeObserver: unknown }).ResizeObserver = ResizeObserverStub;

export { dom, window };
