import { act, type ReactNode } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { CacheProvider } from '@emotion/react';
import { ThemeProvider } from '@mui/material/styles';
import { QueryClientProvider, type QueryClient } from '@tanstack/react-query';
import { ApiClient } from '../src/api/client';
import { ApiClientProvider } from '../src/api/context';
import { createWorkspaceQueryClient } from '../src/api/queries';
import { createWorkspaceEmotionCache } from '../src/design/rtl';
import { createWorkspaceTheme } from '../src/design/theme';
import { ToastProvider } from '../src/shared/components';

/**
 * The shared scaffolding for the Task 07 panel suites.
 *
 * Each suite still imports `./setup-dom` first — that import has to happen
 * before React's DOM renderer is loaded — and then uses this file for the parts
 * every panel test needs: a provider stack, a fetch stub that records what the
 * panel sent, and the few waits a transition needs in jsdom.
 */

const cache = createWorkspaceEmotionCache('test-nonce');
const theme = createWorkspaceTheme('light');

export interface Recorded {
  readonly method: string;
  readonly url: string;
  readonly fields: Readonly<Record<string, string>>;
}

export type Responder = (call: Recorded) => Response;

export interface Harness {
  readonly container: HTMLElement;
  readonly calls: readonly Recorded[];
  readonly queryClient: QueryClient;
  /** Mounts (or replaces) the tree under the provider stack. */
  render(node: ReactNode): void;
  /** Unmounts, clears the cache and removes the container. Always call it. */
  close(): void;
}

export function jsonResponse(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), {
    status,
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
  });
}

export function base64(text: string): string {
  return Buffer.from(text, 'utf8').toString('base64');
}

export function createHarness(respond: Responder): Harness {
  window.localStorage.clear();
  const container = document.createElement('div');
  document.body.appendChild(container);
  const root: Root = createRoot(container);
  const queryClient = createWorkspaceQueryClient();
  const calls: Recorded[] = [];

  const fetchImpl = (async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
    const fields: Record<string, string> = {};
    const body = init?.body;
    if (body instanceof FormData) {
      for (const [key, value] of body.entries()) if (typeof value === 'string') fields[key] = value;
    }
    const call: Recorded = { method: init?.method ?? 'GET', url: String(input), fields };
    calls.push(call);
    return respond(call);
  }) as unknown as typeof fetch;

  const client = new ApiClient({ csrfToken: 'csrf-value', fetchImpl });

  const render = (node: ReactNode): void => {
    act(() => {
      root.render(
        <CacheProvider value={cache}>
          <ThemeProvider theme={theme}>
            <QueryClientProvider client={queryClient}>
              <ApiClientProvider value={client}>
                <ToastProvider>{node}</ToastProvider>
              </ApiClientProvider>
            </QueryClientProvider>
          </ThemeProvider>
        </CacheProvider>,
      );
    });
  };

  return {
    container,
    calls,
    queryClient,
    render,
    close: () => {
      act(() => root.unmount());
      queryClient.clear();
      container.remove();
      document.body.innerHTML = '';
    },
  };
}

/** Lets a resolved fetch, React's re-render and any queued timer finish. */
export async function settle(): Promise<void> {
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 0));
    await Promise.resolve();
    await Promise.resolve();
  });
}

/** Waits for a condition that depends on a transition or a toast timer. */
export async function waitFor(check: () => boolean, label = 'condition', timeoutMs = 2000): Promise<void> {
  const started = Date.now();
  while (!check()) {
    if (Date.now() - started > timeoutMs) throw new Error(`timed out waiting for ${label}`);
    await act(async () => {
      await new Promise((resolve) => setTimeout(resolve, 20));
    });
  }
}

export function click(element: Element | null | undefined): void {
  if (element === null || element === undefined) throw new Error('expected an element to click');
  act(() => {
    element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
  });
}

/** Sets a controlled field's value the way the browser does. */
export function type(input: Element | null | undefined, value: string): void {
  if (input === null || input === undefined) throw new Error('expected an input to type into');
  const prototype =
    input instanceof window.HTMLTextAreaElement ? window.HTMLTextAreaElement.prototype : window.HTMLInputElement.prototype;
  const setter = Object.getOwnPropertyDescriptor(prototype, 'value')?.set;
  act(() => {
    setter?.call(input, value);
    input.dispatchEvent(new window.Event('input', { bubbles: true }));
  });
}

export function buttonByText(container: ParentNode, text: string): HTMLButtonElement {
  const found = Array.from(container.querySelectorAll('button')).find((button) => (button.textContent ?? '').trim() === text);
  if (found === undefined) throw new Error(`no button reading «${text}»`);
  return found;
}

/** Hands the scheduler's message channels back so the runner can exit. */
export function releaseHandles(): void {
  const handles = (process as unknown as { _getActiveHandles?: () => unknown[] })._getActiveHandles?.() ?? [];
  for (const handle of handles) {
    const port = handle as { constructor?: { name?: string }; unref?: () => void };
    if (port.constructor?.name === 'MessagePort' && typeof port.unref === 'function') port.unref();
  }
}
