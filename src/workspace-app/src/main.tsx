import { StrictMode } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import './app/workspace-app.css';
import { WorkspaceApp } from './app/WorkspaceApp';
import { ApiClient } from './api/client';
import { createWorkspaceQueryClient } from './api/queries';
import { AppProviders } from './providers/AppProviders';
import { BootstrapError, readBootstrap } from './shared/bootstrap';

/**
 * Mounting, and only mounting.
 *
 * The app owns one element on a server-rendered page and nothing else. It never
 * touches the panel shell, never claims a route, and never runs on a page that
 * did not ask for it: the entry looks for its own node and returns quietly when
 * the node is not there.
 */

const ROOT_ID = 'ws-root';
/** Marks the node so a second module instance cannot mount over the first. */
const MOUNTED_FLAG = 'wsAppMounted';

let mounted: Root | null = null;

function renderFallback(element: HTMLElement, message: string): void {
  // Plain text, not React: this path runs when the app itself could not start.
  const paragraph = document.createElement('p');
  paragraph.className = 'wsf-fallback';
  paragraph.textContent = message;
  element.replaceChildren(paragraph);
}

export function mount(element: HTMLElement): void {
  if (element.dataset[MOUNTED_FLAG] === 'true' || mounted !== null) return;

  let bootstrap;
  try {
    bootstrap = readBootstrap(element);
  } catch (error) {
    const message =
      error instanceof BootstrapError
        ? error.message
        : 'اطلاعات راه‌اندازی صفحه خوانده نشد؛ صفحه را دوباره بارگذاری کنید.';
    renderFallback(element, message);
    return;
  }

  element.dataset[MOUNTED_FLAG] = 'true';
  const client = new ApiClient({ csrfToken: bootstrap.csrf });
  const queryClient = createWorkspaceQueryClient();
  const root = createRoot(element);
  mounted = root;
  root.render(
    <StrictMode>
      <AppProviders nonce={bootstrap.nonce} client={client} queryClient={queryClient}>
        <WorkspaceApp bootstrap={bootstrap} />
      </AppProviders>
    </StrictMode>,
  );
}

/** Controlled teardown, so a later task can hand the page back to PHP intact. */
export function unmount(): void {
  mounted?.unmount();
  mounted = null;
  document.getElementById(ROOT_ID)?.removeAttribute('data-ws-app-mounted');
}

function start(): void {
  const element = document.getElementById(ROOT_ID);
  // Not this page: nothing to do, and nothing to report.
  if (!(element instanceof HTMLElement)) return;
  mount(element);
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', start, { once: true });
} else {
  start();
}
