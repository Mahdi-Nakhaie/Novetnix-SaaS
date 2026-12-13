import './setup-dom';
import { window as testWindow } from './setup-dom';
import assert from 'node:assert/strict';
import test, { after } from 'node:test';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { CacheProvider } from '@emotion/react';
import { ThemeProvider } from '@mui/material/styles';
import { QueryClientProvider, type QueryClient } from '@tanstack/react-query';
import { ApiClient } from '../src/api/client';
import { ApiClientProvider } from '../src/api/context';
import { createWorkspaceQueryClient } from '../src/api/queries';
import { createWorkspaceEmotionCache } from '../src/design/rtl';
import { createWorkspaceTheme } from '../src/design/theme';
import { TerminalPane } from '../src/terminal/TerminalPane';
import { DocumentsProvider } from '../src/workspace/documents';
import { ToastProvider } from '../src/shared/components';

after(() => {
  testWindow.close();
  // Every mounted root leaves a message channel behind; the suite hands them
  // back so the runner is not kept alive by work that will never arrive.
  const handles = (process as unknown as { _getActiveHandles?: () => unknown[] })._getActiveHandles?.() ?? [];
  for (const handle of handles) {
    const port = handle as { constructor?: { name?: string }; unref?: () => void };
    if (port.constructor?.name === 'MessagePort' && typeof port.unref === 'function') port.unref();
  }
});

/**
 * The terminal, driven against the real endpoints.
 *
 * A command is a run: the panel opens a session, submits the command with that
 * session, follows the job, and prints what the runner reported. These cases
 * pin that sequence — and that a command with no session, or a runner that is
 * down, is refused with a sentence rather than an invented output.
 */

const cache = createWorkspaceEmotionCache('test-nonce');
const theme = createWorkspaceTheme('light');

interface Recorded {
  readonly method: string;
  readonly url: string;
  readonly fields: Record<string, string>;
}

interface Stub {
  readonly fetchImpl: typeof fetch;
  readonly calls: Recorded[];
  postHandler: ((call: Recorded) => Response | null) | null;
  runState: Record<string, unknown>;
}

function json(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json; charset=utf-8' } });
}

function createStub(): Stub {
  const calls: Recorded[] = [];
  const stub: Stub = {
    calls,
    postHandler: null,
    runState: { state: 'succeeded', stdout: 'hello\n', stderr: '', exit_code: 0, local_id: 1, usage: { elapsed_seconds: 1 } },
    fetchImpl: (async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      const method = init?.method ?? 'GET';
      const fields: Record<string, string> = {};
      if (init?.body instanceof FormData) {
        for (const [key, value] of init.body.entries()) if (typeof value === 'string') fields[key] = value;
      }
      const call: Recorded = { method, url, fields };
      calls.push(call);
      if (method === 'GET') {
        if (url.startsWith('/workspace/data')) {
          return json({ id: 12, revision: 3, title: 'p', files: {}, dataset_paths: [] });
        }
        if (url.startsWith('/workspace/run-state')) return json(stub.runState);
        return json({});
      }
      const custom = stub.postHandler?.(call) ?? null;
      if (custom !== null) return custom;
      if (url.includes('/workspace/terminal-open')) {
        return json({ id: 'sess-1', state: 'open', commands: 0, remaining: 5, cwd: '', policy: { enabled: true, full: true, seconds: 30, commands: 5 } }, 201);
      }
      if (url.includes('/workspace/terminal-state') || url.includes('/workspace/terminal-close')) {
        return json({ id: 'sess-1', state: 'open', commands: 1, remaining: 4, cwd: '', policy: { enabled: true } });
      }
      if (url.includes('/workspace/run')) return json({ local_id: 1 }, 202);
      if (url.includes('/workspace/cancel')) return json({ state: 'cancelled', local_id: 1, stdout: '', stderr: '' });
      return json({});
    }) as unknown as typeof fetch,
  };
  return stub;
}

interface Mounted {
  readonly container: HTMLElement;
  readonly stub: Stub;
}

function mount(stub: Stub): Mounted {
  window.localStorage.clear();
  const container = document.createElement('div');
  document.body.appendChild(container);
  const root = createRoot(container);
  const queryClient: QueryClient = createWorkspaceQueryClient();
  const client = new ApiClient({ csrfToken: 'csrf-value', fetchImpl: stub.fetchImpl });

  act(() => {
    root.render(
      <CacheProvider value={cache}>
        <ThemeProvider theme={theme}>
          <QueryClientProvider client={queryClient}>
            <ApiClientProvider value={client}>
              <ToastProvider>
                <DocumentsProvider>
                  <TerminalPane projectId={12} />
                </DocumentsProvider>
              </ToastProvider>
            </ApiClientProvider>
          </QueryClientProvider>
        </ThemeProvider>
      </CacheProvider>,
    );
  });

  const close = (): void => {
    act(() => root.unmount());
    queryClient.clear();
    container.remove();
    document.body.innerHTML = '';
  };
  Object.defineProperty(container, '__close', { value: close });
  return { container, stub };
}

async function withView(stub: Stub, run: (view: Mounted) => Promise<void>): Promise<void> {
  const view = mount(stub);
  try {
    await waitFor(() => stub.calls.some((call) => call.url.includes('/workspace/terminal-open')), 'the session to open');
    await run(view);
  } finally {
    (view.container as unknown as { __close: () => void }).__close();
  }
}

async function waitFor(check: () => boolean, label: string, timeoutMs = 2000): Promise<void> {
  const started = Date.now();
  while (!check()) {
    if (Date.now() - started > timeoutMs) throw new Error(`timed out waiting for ${label}`);
    await act(async () => {
      await new Promise((resolve) => setTimeout(resolve, 15));
    });
  }
}

function input(container: HTMLElement): HTMLInputElement {
  const field = container.querySelector<HTMLInputElement>('.nvterm__input');
  assert.ok(field, 'the command field rendered');
  return field;
}

function type(element: HTMLInputElement, value: string): void {
  const setter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value')?.set;
  act(() => {
    setter?.call(element, value);
    element.dispatchEvent(new window.Event('input', { bubbles: true }));
  });
}

function submit(container: HTMLElement): void {
  const form = container.querySelector('.nvterm__form');
  assert.ok(form, 'the command form rendered');
  act(() => {
    form.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
  });
}

test('the panel opens a session when it appears', async () => {
  await withView(createStub(), async (view) => {
    const open = view.stub.calls.find((call) => call.url.includes('/workspace/terminal-open'));
    assert.equal(open?.fields['id'], '12');
    assert.match(view.container.textContent ?? '', /متصل/);
  });
});

test('a command is submitted as a run on this session, and its output is printed', async () => {
  await withView(createStub(), async (view) => {
    type(input(view.container), 'echo hello');
    submit(view.container);

    await waitFor(() => view.stub.calls.some((call) => call.url === '/workspace/run'), 'the run request');
    const run = view.stub.calls.find((call) => call.url === '/workspace/run');
    assert.equal(run?.fields['terminal_command'], 'echo hello');
    assert.equal(run?.fields['terminal_session'], 'sess-1');
    assert.match(run?.fields['request_key'] ?? '', /^[a-f0-9-]{36}$/, 'the server requires a UUID');

    // The command itself is echoed in the log…
    assert.match(view.container.textContent ?? '', /\$ echo hello/);
    // …and the answer arrives as its own chunk, with the exit line after it.
    await waitFor(() => view.container.querySelector('.nvterm__chunk[data-kind="out"]') !== null, 'the output chunk');
    assert.match(view.container.querySelector('.nvterm__chunk[data-kind="out"]')?.textContent ?? '', /hello/);
    await waitFor(() => (view.container.textContent ?? '').includes('exit 0'), 'the exit line');
  });
});

test('a command that fails shows its stderr and its non-zero exit code', async () => {
  const stub = createStub();
  stub.runState = { state: 'program_error', stdout: '', stderr: 'cat: missing: No such file', exit_code: 1, local_id: 1 };
  await withView(stub, async (view) => {
    type(input(view.container), 'cat missing');
    submit(view.container);
    await waitFor(() => (view.container.textContent ?? '').includes('No such file'), 'the error');
    assert.match(view.container.textContent ?? '', /exit 1/);
  });
});

test('a runner that refuses the command reports the server’s sentence', async () => {
  const stub = createStub();
  stub.postHandler = (call) =>
    call.url === '/workspace/run' ? json({ error: 'سرویس اجرا این درخواست را نپذیرفت.', code: 'invalid_request' }, 422) : null;

  await withView(stub, async (view) => {
    type(input(view.container), 'bad');
    submit(view.container);
    await waitFor(() => (view.container.textContent ?? '').includes('نپذیرفت'), 'the refusal');
  });
});

test('a session the server closed is not shown as connected', async () => {
  const stub = createStub();
  stub.postHandler = (call) =>
    call.url.includes('/workspace/terminal-open') ? json({ error: 'ترمینال در پلن فعلی شما فعال نیست.' }, 422) : null;

  const view = mount(stub);
  try {
    await waitFor(() => (view.container.textContent ?? '').includes('فعال نیست'), 'the refusal');
    assert.equal(input(view.container).disabled, true, 'the command field stays closed');
  } finally {
    (view.container as unknown as { __close: () => void }).__close();
  }
});

test('history walks back through the commands that were run', async () => {
  await withView(createStub(), async (view) => {
    for (const command of ['echo one', 'echo two']) {
      type(input(view.container), command);
      submit(view.container);
      await waitFor(() => !input(view.container).disabled, `the end of ${command}`);
    }
    const field = input(view.container);
    act(() => {
      field.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'ArrowUp', bubbles: true }));
    });
    assert.equal(field.value, 'echo two');
    act(() => {
      field.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'ArrowUp', bubbles: true }));
    });
    assert.equal(field.value, 'echo one');
  });
});
