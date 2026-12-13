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
import { NotebookPane } from '../src/notebook/NotebookPane';
import { DocumentsProvider } from '../src/workspace/documents';
import { RunProvider } from '../src/workspace/run-controller';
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
 * The notebook, driven the way a reader drives it.
 *
 * The stub speaks the real endpoints: the document, the save, the execute that
 * answers with a token, and the poll that answers with the cell's output. What
 * these cases prove is that the panel sends the document's own revision, runs
 * the cell the reader pressed, and draws what the runner returned — not a
 * simulated answer.
 */

const cache = createWorkspaceEmotionCache('test-nonce');
const theme = createWorkspaceTheme('light');

const CELL_A = '11111111-1111-4111-8111-111111111111';
const CELL_B = '22222222-2222-4222-8222-222222222222';

interface Recorded {
  readonly method: string;
  readonly url: string;
  readonly fields: Record<string, string>;
}

interface Stub {
  readonly fetchImpl: typeof fetch;
  readonly calls: Recorded[];
  postHandler: ((call: Recorded) => Response | null) | null;
  doc: Record<string, unknown>;
  output: Record<string, unknown>;
}

function json(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json; charset=utf-8' } });
}

function snapshot(): Record<string, unknown> {
  return {
    id: 12,
    revision: 3,
    title: 'پروژهٔ آزمون',
    files: { 'work.ipynb': { kind: 'file', data: '' } },
    dataset_paths: [],
  };
}

function doc(overrides: Record<string, unknown> = {}): Record<string, unknown> {
  return {
    project: 12,
    path: 'work.ipynb',
    revision: 4,
    kernel: { id: 'k-1', state: 'idle', execution_count: 0 },
    cells: [
      { id: CELL_A, type: 'code', source: 'x = 100\n' },
      { id: CELL_B, type: 'markdown', source: '# عنوان\n' },
    ],
    outputs: {},
    pending: null,
    outputs_limited: 60,
    max_cell_bytes: 32768,
    runner_ready: true,
    can_run: true,
    ...overrides,
  };
}

function createStub(): Stub {
  const calls: Recorded[] = [];
  const stub: Stub = {
    calls,
    postHandler: null,
    doc: doc(),
    output: {
      state: 'done',
      cell: CELL_A,
      output: { status: 'ok', stdout: '100\n', stderr: '', error: '', result: null, images: [], truncated: false },
      execution_count: 1,
    },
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
        if (url.startsWith('/workspace/data')) return json(snapshot());
        if (url.startsWith('/workspace/notebook-cell')) return json(stub.output);
        if (url.startsWith('/workspace/notebook')) return json(stub.doc);
        return json({});
      }
      const custom = stub.postHandler?.(call) ?? null;
      if (custom !== null) return custom;
      if (url.includes('/workspace/notebook-save')) return json({ saved: true, revision: Number(stub.doc['revision'] ?? 0) + 1, path: 'work.ipynb' });
      if (url.includes('/workspace/notebook-execute')) {
        return json({ cell: fields['cell'], token: 'tok-1', kernel: { id: 'k-1', state: 'busy', execution_count: 0 } }, 202);
      }
      if (url.includes('/workspace/notebook-warm')) return json({ kernel: { id: 'k-1', state: 'idle', execution_count: 0 } });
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
                  <RunProvider projectId={12}>
                    <NotebookPane projectId={12} path="work.ipynb" />
                  </RunProvider>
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
    await waitFor(() => !(view.container.textContent ?? '').includes('در حال خواندن'), 'the document to load');
    await run(view);
  } finally {
    (view.container as unknown as { __close: () => void }).__close();
  }
}

async function settle(): Promise<void> {
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 0));
  });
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

function click(element: Element | null | undefined): void {
  assert.ok(element, 'expected an element to click');
  act(() => {
    element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
  });
}

function cells(container: HTMLElement): HTMLElement[] {
  return Array.from(container.querySelectorAll<HTMLElement>('.nvnb-cell'));
}

function type(input: Element | null | undefined, value: string): void {
  assert.ok(input instanceof window.HTMLTextAreaElement, 'expected a cell textarea');
  const setter = Object.getOwnPropertyDescriptor(window.HTMLTextAreaElement.prototype, 'value')?.set;
  act(() => {
    setter?.call(input, value);
    input.dispatchEvent(new window.Event('input', { bubbles: true }));
  });
}

test('the document’s cells are drawn, code and prose apart', async () => {
  await withView(createStub(), async (view) => {
    assert.equal(cells(view.container).length, 2);
    assert.equal(cells(view.container)[0]?.dataset['type'], 'code');
    assert.equal(cells(view.container)[1]?.dataset['type'], 'markdown');
    // The markdown cell shows rendered prose, not its source.
    assert.match(view.container.textContent ?? '', /عنوان/);
    assert.equal(view.container.querySelectorAll('textarea.nvnb-cell__source').length, 1);
  });
});

test('the kernel state the server reports is the one on screen', async () => {
  await withView(createStub(), async (view) => {
    assert.match(view.container.textContent ?? '', /هسته: آماده/);
  });
});

test('adding a cell grows the document and saves it', async () => {
  const stub = createStub();
  await withView(stub, async (view) => {
    click(view.container.querySelector('[aria-label="سلول کد جدید"]'));
    await settle();
    assert.equal(cells(view.container).length, 3);
    await waitFor(() => stub.calls.some((call) => call.url.includes('/workspace/notebook-save')), 'the autosave');
    const save = stub.calls.find((call) => call.url.includes('/workspace/notebook-save'));
    assert.equal(save?.fields['revision'], '4', 'the document’s own revision');
    assert.equal(save?.fields['document'], 'work.ipynb');
    const payload = JSON.parse(save?.fields['cells'] ?? '[]') as unknown[];
    assert.equal(payload.length, 3);
  });
});

test('running a cell sends that cell’s own text and draws the runner’s answer', async () => {
  const stub = createStub();
  await withView(stub, async (view) => {
    const runButton = cells(view.container)[0]?.querySelector('[aria-label="اجرای این سلول"]');
    click(runButton);
    await waitFor(() => stub.calls.some((call) => call.url.includes('/workspace/notebook-execute')), 'the execute request');

    const execute = stub.calls.find((call) => call.url.includes('/workspace/notebook-execute'));
    assert.equal(execute?.fields['cell'], CELL_A);
    assert.equal(execute?.fields['code'], 'x = 100\n');
    assert.equal(execute?.fields['document'], 'work.ipynb');

    await waitFor(() => (view.container.textContent ?? '').includes('100'), 'the output');
    assert.equal(view.container.querySelector('.nvnb-out')?.getAttribute('data-status'), 'ok');
  });
});

test('an error from the runner is shown as an error, not as success', async () => {
  const stub = createStub();
  stub.output = {
    state: 'done',
    cell: CELL_A,
    output: { status: 'error', stdout: '', stderr: 'NameError: name "y" is not defined', error: '', result: null, images: [], truncated: false },
    execution_count: 1,
  };
  await withView(stub, async (view) => {
    click(cells(view.container)[0]?.querySelector('[aria-label="اجرای این سلول"]'));
    await waitFor(() => (view.container.textContent ?? '').includes('NameError'), 'the error text');
    assert.equal(view.container.querySelector('.nvnb-out')?.getAttribute('data-status'), 'error');
  });
});

test('a cell that is running says so while the poll has not answered', async () => {
  const stub = createStub();
  // The first poll reports "running"; the panel must show that, not a result.
  stub.output = { state: 'running', cell: CELL_A };
  await withView(stub, async (view) => {
    click(cells(view.container)[0]?.querySelector('[aria-label="اجرای این سلول"]'));
    await waitFor(() => (view.container.textContent ?? '').includes('در حال اجرا'), 'the running state');
  });
});

test('a stale revision is reported and autosave stops instead of overwriting', async () => {
  const stub = createStub();
  stub.postHandler = (call) =>
    call.url.includes('/workspace/notebook-save')
      ? json({ error: 'نوتبوک در جای دیگری تغییر کرده است؛ صفحه را تازه کنید.', code: 'notebook_conflict' }, 409)
      : null;

  await withView(stub, async (view) => {
    const area = view.container.querySelector('textarea.nvnb-cell__source');
    type(area, 'y = 2\n');
    await waitFor(() => (view.container.textContent ?? '').includes('تعارض نسخه'), 'the conflict chip');
    const saves = stub.calls.filter((call) => call.url.includes('/workspace/notebook-save')).length;
    // Another edit must not trigger a second write after the conflict.
    type(view.container.querySelector('textarea.nvnb-cell__source'), 'y = 3\n');
    await new Promise((resolve) => setTimeout(resolve, 1400));
    assert.equal(stub.calls.filter((call) => call.url.includes('/workspace/notebook-save')).length, saves);
  });
});

test('without execution rights the panel says so and disables running', async () => {
  const stub = createStub();
  stub.doc = doc({ can_run: false });
  await withView(stub, async (view) => {
    assert.match(view.container.textContent ?? '', /اجرای کد در پلن شما فعال نیست/);
    const runButton = cells(view.container)[0]?.querySelector<HTMLButtonElement>('[aria-label="اجرای این سلول"]');
    assert.equal(runButton?.disabled, true);
  });
});

test('a runner that is not reachable is reported instead of faked', async () => {
  const stub = createStub();
  stub.doc = doc({ runner_ready: false });
  await withView(stub, async (view) => {
    assert.match(view.container.textContent ?? '', /موتور اجرای ایزوله در دسترس نیست/);
  });
});
