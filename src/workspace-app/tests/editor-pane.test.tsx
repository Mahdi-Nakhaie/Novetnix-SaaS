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
import { ExplorerPanel } from '../src/explorer';
import { EditorPane } from '../src/editor/EditorPane';
import { DocumentsProvider } from '../src/workspace/documents';
import { RunProvider } from '../src/workspace/run-controller';
import { SettingsProvider } from '../src/settings/SettingsProvider';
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
 * The editor, and the explorer it is joined to.
 *
 * These cases drive the shipped components against a stub that speaks the real
 * endpoints. The first one is the point of the whole task: a file clicked in the
 * tree appears in the editor, with its real content, without a reload. The rest
 * pin what a save must send and what a refused save must not do.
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
  snapshot: Record<string, unknown>;
}

function b64(text: string): string {
  return Buffer.from(text, 'utf8').toString('base64');
}

function snapshot(overrides: Record<string, unknown> = {}): Record<string, unknown> {
  return {
    id: 12,
    revision: 5,
    title: 'پروژهٔ آزمون',
    files: {
      'main.py': { kind: 'file', data: b64('print("hello")\n') },
      'notes.md': { kind: 'file', data: b64('# note\n') },
      datasets: { kind: 'directory', data: '' },
      'datasets/rows.csv': { kind: 'file', data: b64('a,b\n') },
    },
    dataset_paths: ['datasets/rows.csv'],
    plan_status: { read_only: false, must_reduce: [] },
    ...overrides,
  };
}

function json(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json; charset=utf-8' } });
}

function createStub(initial: Record<string, unknown>): Stub {
  const calls: Recorded[] = [];
  const stub: Stub = {
    snapshot: initial,
    calls,
    postHandler: null,
    fetchImpl: (async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      const method = init?.method ?? 'GET';
      const fields: Record<string, string> = {};
      if (init?.body instanceof FormData) {
        for (const [key, value] of init.body.entries()) if (typeof value === 'string') fields[key] = value;
      }
      const call: Recorded = { method, url, fields };
      calls.push(call);
      if (method !== 'GET') {
        const custom = stub.postHandler?.(call) ?? null;
        if (custom !== null) return custom;
        if (url.includes('/workspace/save')) return json({ revision: Number(stub.snapshot['revision'] ?? 0) + 1 });
        if (url.includes('/workspace/run-state')) return json({ state: 'succeeded', stdout: '', stderr: '', exit_code: 0 });
        if (url.includes('/workspace/run')) return json({ local_id: 1 });
        return json({});
      }
      return json(stub.snapshot);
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
                <SettingsProvider initial={null}>
                <DocumentsProvider>
                  <RunProvider projectId={12}>
                    <div style={{ display: 'grid', gridTemplateColumns: '260px 1fr' }}>
                      <div id="tree">
                        <ExplorerPanel projectId={12} />
                      </div>
                      <div id="editor">
                        <EditorPane projectId={12} />
                      </div>
                    </div>
                  </RunProvider>
                </DocumentsProvider>
                </SettingsProvider>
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
    await ready(view);
    await run(view);
  } finally {
    (view.container as unknown as { __close: () => void }).__close();
  }
}

async function settle(): Promise<void> {
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 0));
    await Promise.resolve();
  });
}

async function ready(view: Mounted): Promise<void> {
  const started = Date.now();
  while ((view.container.textContent ?? '').includes('در حال خواندن')) {
    if (Date.now() - started > 1500) throw new Error('the project never loaded');
    await act(async () => {
      await new Promise((resolve) => setTimeout(resolve, 10));
    });
  }
}

async function waitFor(check: () => boolean, label: string, timeoutMs = 1500): Promise<void> {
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

function type(input: Element | null | undefined, value: string): void {
  assert.ok(input instanceof window.HTMLTextAreaElement, 'expected the code textarea');
  const setter = Object.getOwnPropertyDescriptor(window.HTMLTextAreaElement.prototype, 'value')?.set;
  act(() => {
    setter?.call(input, value);
    input.dispatchEvent(new window.Event('input', { bubbles: true }));
  });
}

function row(container: HTMLElement, path: string): HTMLElement {
  const found = Array.from(container.querySelectorAll<HTMLElement>('[role="treeitem"]')).find((candidate) => candidate.dataset['path'] === path);
  assert.ok(
    found,
    `no tree row for ${path} (rows: ${Array.from(container.querySelectorAll<HTMLElement>('[role="treeitem"]'))
      .map((candidate) => candidate.dataset['path'])
      .join(', ')})`,
  );
  return found;
}

function editor(container: HTMLElement): HTMLTextAreaElement {
  const area = container.querySelector<HTMLTextAreaElement>('#editor textarea');
  assert.ok(area, 'the editor textarea rendered');
  return area;
}

function saveCalls(stub: Stub): readonly Recorded[] {
  return stub.calls.filter((call) => call.url === '/workspace/save');
}

// --- the integration this task is about -----------------------------------

test('a file clicked in the tree opens in the editor with its real content', async () => {
  await withView(createStub(snapshot()), async (view) => {
    click(row(view.container, 'main.py'));
    await settle();

    const area = editor(view.container);
    assert.equal(area.value, 'print("hello")\n');
    assert.equal(area.readOnly, false);
    // The shell's tab strip is fed by the same layer, so the tab exists too.
    assert.ok(view.container.querySelector('.nvex-row[aria-selected="true"]'), 'the tree marks the open file');
  });
});

test('switching files keeps one tab each and shows the other file’s text', async () => {
  await withView(createStub(snapshot()), async (view) => {
    click(row(view.container, 'main.py'));
    await settle();
    click(row(view.container, 'notes.md'));
    await settle();
    assert.equal(editor(view.container).value, '# note\n');

    click(row(view.container, 'main.py'));
    await settle();
    assert.equal(editor(view.container).value, 'print("hello")\n');
    assert.equal(saveCalls(view.stub).length, 0, 'opening a file is not a save');
  });
});

test('editing marks the file unsaved, and Ctrl+S sends the revision and the new text', async () => {
  await withView(createStub(snapshot()), async (view) => {
    click(row(view.container, 'main.py'));
    await settle();
    type(editor(view.container), 'print("changed")\n');
    await settle();
    assert.match(view.container.querySelector('#editor')?.textContent ?? '', /ذخیره‌نشده/);

    act(() => {
      window.dispatchEvent(new window.KeyboardEvent('keydown', { key: 's', ctrlKey: true, bubbles: true }));
    });
    await waitFor(() => saveCalls(view.stub).length === 1, 'the save request');

    const call = saveCalls(view.stub)[0];
    assert.ok(call);
    assert.equal(call.fields['id'], '12');
    assert.equal(call.fields['revision'], '5', 'the revision the server last returned');
    const manifest = JSON.parse(call.fields['files'] ?? '{}') as Record<string, { kind: string; data: string }>;
    assert.equal(Buffer.from(manifest['main.py']?.data ?? '', 'base64').toString('utf8'), 'print("changed")\n');
    // Every other file travels unchanged: the endpoint saves a whole manifest.
    assert.equal(Buffer.from(manifest['notes.md']?.data ?? '', 'base64').toString('utf8'), '# note\n');

    await waitFor(() => (view.container.querySelector('#editor')?.textContent ?? '').includes('ذخیره‌شده'), 'the saved state');
  });
});

test('a second Ctrl+S without an edit sends nothing', async () => {
  await withView(createStub(snapshot()), async (view) => {
    click(row(view.container, 'main.py'));
    await settle();
    type(editor(view.container), 'x = 1\n');
    await settle();
    act(() => {
      window.dispatchEvent(new window.KeyboardEvent('keydown', { key: 's', ctrlKey: true, bubbles: true }));
    });
    await waitFor(() => saveCalls(view.stub).length === 1, 'the first save');
    act(() => {
      window.dispatchEvent(new window.KeyboardEvent('keydown', { key: 's', ctrlKey: true, bubbles: true }));
    });
    await settle();
    assert.equal(saveCalls(view.stub).length, 1, 'a clean file is not written again');
  });
});

test('a conflict is reported, offers a reload, and is never retried', async () => {
  const stub = createStub(snapshot());
  stub.postHandler = (call) =>
    call.url === '/workspace/save'
      ? json({ error: 'پروژه در تب دیگری تغییر کرده؛ پیش از تغییر دوباره باز کنید.', conflict: true, revision: 9 }, 409)
      : null;

  await withView(stub, async (view) => {
    click(row(view.container, 'main.py'));
    await settle();
    type(editor(view.container), 'x = 2\n');
    await settle();
    act(() => {
      window.dispatchEvent(new window.KeyboardEvent('keydown', { key: 's', ctrlKey: true, bubbles: true }));
    });
    await waitFor(() => (view.container.textContent ?? '').includes('تب دیگری'), 'the conflict banner');

    assert.equal(saveCalls(stub).length, 1, 'a refused write is not repeated');
    assert.ok(view.container.querySelector('[role="alert"]'), 'the conflict is announced');
    const reload = Array.from(view.container.querySelectorAll('button')).find((button) => (button.textContent ?? '').includes('بازخوانی از سرور'));
    assert.ok(reload, 'a way to read the server’s copy is offered');
  });
});

test('a dataset file opens read-only', async () => {
  await withView(createStub(snapshot()), async (view) => {
    click(row(view.container, 'datasets/rows.csv'));
    await settle();
    const area = editor(view.container);
    assert.equal(area.readOnly, true);
    assert.match(view.container.querySelector('#editor')?.textContent ?? '', /فقط‌خواندنی/);
  });
});

test('a binary file is not opened as text', async () => {
  const base = snapshot();
  const files = { ...(base['files'] as Record<string, unknown>), 'model.pkl': { kind: 'file', data: '' } };
  const stub = createStub(snapshot({ files }));
  await withView(stub, async (view) => {
    click(row(view.container, 'model.pkl'));
    await settle();
    assert.match(view.container.querySelector('#editor')?.textContent ?? '', /این فایل متنی نیست/);
  });
});

test('with nothing open the editor invites the reader to choose a file', async () => {
  await withView(createStub(snapshot()), async (view) => {
    assert.match(view.container.querySelector('#editor')?.textContent ?? '', /فایلی باز نیست/);
  });
});
