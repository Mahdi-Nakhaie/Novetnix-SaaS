import './setup-dom';
import { window as testWindow } from './setup-dom';
import assert from 'node:assert/strict';
import test, { after } from 'node:test';
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { CacheProvider } from '@emotion/react';
import { ThemeProvider } from '@mui/material/styles';
import { QueryClientProvider, type QueryClient } from '@tanstack/react-query';
import { ApiClient } from '../src/api/client';
import { ApiClientProvider } from '../src/api/context';
import { createWorkspaceQueryClient } from '../src/api/queries';
import { createWorkspaceEmotionCache } from '../src/design/rtl';
import { createWorkspaceTheme } from '../src/design/theme';
import { ExplorerPanel } from '../src/explorer';
import { ToastProvider } from '../src/shared/components';
import { DocumentsProvider } from '../src/workspace/documents';

/**
 * The explorer, driven the way a reader drives it.
 *
 * These cases render the shipped panel against a stub that speaks the real
 * endpoints, then click, type and press keys. What they prove is behaviour and
 * contract: the request that leaves the panel, the state the reader sees, and
 * what is *not* offered when the server would refuse it. They cannot prove how
 * any of it looks — no browser is involved (see the delivery report).
 */

const cache = createWorkspaceEmotionCache('test-nonce');
const theme = createWorkspaceTheme('light');

after(() => {
  // Toasts schedule their own dismissals and a query keeps a collection timer;
  // closing the window releases every timer jsdom still owns.
  testWindow.close();
  // Every mounted root leaves a message channel behind (the scheduler's own),
  // and Node keeps the process alive while one is referenced. They are not a
  // leak in the product — a page owns one document — but a suite that mounts
  // twenty-five of them has to hand the channels back, or the runner waits
  // forever for work that will never arrive.
  const handles = (process as unknown as { _getActiveHandles?: () => unknown[] })._getActiveHandles?.() ?? [];
  for (const handle of handles) {
    const port = handle as { constructor?: { name?: string }; unref?: () => void };
    // Only message ports: the stdio sockets are how the runner prints its
    // results, and unref'ing those would cut the report off.
    if (port.constructor?.name === 'MessagePort' && typeof port.unref === 'function') port.unref();
  }
});

interface Recorded {
  readonly method: string;
  readonly url: string;
  readonly fields: Record<string, string>;
  readonly files: readonly string[];
}

interface Stub {
  readonly fetchImpl: typeof fetch;
  readonly calls: Recorded[];
  /** Replaced by a test that needs a refusal instead of the happy path. */
  postHandler: ((call: Recorded) => Response | null) | null;
  snapshot: Record<string, unknown>;
}

function base64(text: string): string {
  return Buffer.from(text, 'utf8').toString('base64');
}

function snapshot(overrides: Record<string, unknown> = {}): Record<string, unknown> {
  return {
    id: 12,
    revision: 3,
    title: 'پروژهٔ آزمون',
    files: {
      'main.py': { kind: 'file', data: base64('print(1)\n') },
      'notes.md': { kind: 'file', data: base64('# hi\n') },
      src: { kind: 'directory', data: '' },
      'src/util.py': { kind: 'file', data: base64('x = 1\n') },
    },
    dataset_paths: [],
    plan_status: { read_only: false, must_reduce: [] },
    projects: { open: 1, limit: 10 },
    ...overrides,
  };
}

function jsonResponse(payload: unknown, status = 200): Response {
  return new Response(JSON.stringify(payload), {
    status,
    headers: { 'Content-Type': 'application/json; charset=utf-8' },
  });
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
      const body = init?.body;
      const fields: Record<string, string> = {};
      const files: string[] = [];
      if (body instanceof FormData) {
        for (const [key, value] of body.entries()) {
          if (typeof value === 'string') fields[key] = value;
          else if (value instanceof File) files.push(value.name);
        }
      }
      const call: Recorded = { method, url, fields, files };
      calls.push(call);
      // The override speaks for writes only; reads always answer the snapshot,
      // so a test that stubs a refusal does not also lose the project it draws.
      if (method !== 'GET') {
        const custom = stub.postHandler?.(call) ?? null;
        if (custom !== null) return custom;
        const revision = Number(stub.snapshot['revision'] ?? 0) + 1;
        const payload = url.includes('/workspace/upload') ? { revision } : { revision, files: stub.snapshot['files'] };
        return jsonResponse(payload);
      }
      return jsonResponse(stub.snapshot);
    }) as unknown as typeof fetch,
  };
  return stub;
}

interface Mounted {
  readonly container: HTMLElement;
  readonly stub: Stub;
  readonly rerender: (projectId: number | null) => void;
}

function mount(stub: Stub, projectId: number | null = 12): Mounted {
  window.localStorage.clear();
  const container = document.createElement('div');
  document.body.appendChild(container);
  const root: Root = createRoot(container);
  const queryClient: QueryClient = createWorkspaceQueryClient();
  const client = new ApiClient({ csrfToken: 'csrf-value', fetchImpl: stub.fetchImpl });

  const render = (id: number | null): void => {
    act(() => {
      root.render(
        <CacheProvider value={cache}>
          <ThemeProvider theme={theme}>
            <QueryClientProvider client={queryClient}>
              <ApiClientProvider value={client}>
                <ToastProvider>
                  <DocumentsProvider>
                    <ExplorerPanel projectId={id} />
                  </DocumentsProvider>
                </ToastProvider>
              </ApiClientProvider>
            </QueryClientProvider>
          </ThemeProvider>
        </CacheProvider>,
      );
    });
  };
  render(projectId);

  // Exposed so a test can close the view in `finally`: a failure halfway through
  // must not leave a mounted tree and an open dialog behind for the next case.
  const close = (): void => {
    act(() => root.unmount());
    queryClient.clear();
    container.remove();
    document.body.innerHTML = '';
  };
  Object.defineProperty(container, '__close', { value: close });

  return { container, stub, rerender: (id) => render(id) };
}

/**
 * Runs a case against a freshly mounted panel and always tears it down.
 *
 * MUI keeps a closing dialog in the DOM until its transition ends, so a test
 * that leaves one open would hand the next case a `[role="dialog"]` it did not
 * open. Tearing down in `finally` is what keeps each case independent.
 */
async function withView(
  stub: Stub,
  run: (view: Mounted) => Promise<void>,
  projectId: number | null = 12,
): Promise<void> {
  const view = mount(stub, projectId);
  try {
    await ready(view);
    await run(view);
  } finally {
    (view.container as unknown as { __close: () => void }).__close();
  }
}

/** Lets the resolved fetch, React's re-render and any queued timer finish. */
async function settle(): Promise<void> {
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 0));
    await Promise.resolve();
    await Promise.resolve();
  });
}

/**
 * Waits for the panel to finish its first read.
 *
 * A resolved promise is not the same as a painted panel: the query observer
 * notifies on its own tick. Waiting for the loading sentence to go away is the
 * honest condition — it is true whichever of the four states the panel lands in.
 */
async function ready(view: Mounted): Promise<void> {
  await waitFor(
    () => !(view.container.textContent ?? '').includes('در حال خواندن'),
    'the project to load',
  );
}

/** Waits for a condition that depends on a transition or a toast timer. */
async function waitFor(check: () => boolean, label = 'condition', timeoutMs = 1200): Promise<void> {
  const started = Date.now();
  while (!check()) {
    if (Date.now() - started > timeoutMs) throw new Error(`timed out waiting for ${label}`);
    await act(async () => {
      await new Promise((resolve) => setTimeout(resolve, 20));
    });
  }
}

function click(element: Element | null | undefined): void {
  assert.ok(element, 'expected an element to click');
  act(() => {
    element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
  });
}

/** MUI's Select opens on pointer-down, not on click. */
function mouseDown(element: Element | null | undefined): void {
  assert.ok(element, 'expected an element to press');
  act(() => {
    element.dispatchEvent(new window.MouseEvent('mousedown', { bubbles: true, cancelable: true, button: 0 }));
  });
}

function press(element: Element, key: string, init: KeyboardEventInit = {}): void {
  act(() => {
    element.dispatchEvent(new window.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...init }));
  });
}

function type(input: Element | null | undefined, value: string): void {
  assert.ok(input instanceof window.HTMLInputElement, 'expected an input');
  const setter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value')?.set;
  act(() => {
    setter?.call(input, value);
    input.dispatchEvent(new window.Event('input', { bubbles: true }));
  });
}

function rows(container: HTMLElement): HTMLElement[] {
  return Array.from(container.querySelectorAll<HTMLElement>('[role="treeitem"]'));
}

function rowByPath(container: HTMLElement, path: string): HTMLElement {
  const found = rows(container).find((row) => row.dataset['path'] === path);
  assert.ok(found, `no row for ${path} (rows: ${rows(container).map((row) => row.dataset['path']).join(', ')})`);
  return found;
}

function dialog(): HTMLElement | null {
  return document.querySelector('[role="dialog"]');
}

function menuItems(): HTMLElement[] {
  return Array.from(document.querySelectorAll<HTMLElement>('[role="menuitem"]'));
}

function openContextMenu(container: HTMLElement, path: string): void {
  const row = rowByPath(container, path);
  act(() => {
    row.dispatchEvent(new window.MouseEvent('contextmenu', { bubbles: true, cancelable: true, clientX: 10, clientY: 10 }));
  });
}

async function openRowMenu(container: HTMLElement, path: string, item: string): Promise<void> {
  openContextMenu(container, path);
  await waitFor(() => menuItems().length > 0, 'the row menu');
  const found = menuItems().find((candidate) => (candidate.textContent ?? '').trim().startsWith(item));
  assert.ok(found, `no menu item "${item}" in: ${menuItems().map((candidate) => candidate.textContent).join(' | ')}`);
  click(found);
  await settle();
}

function toolbarButton(container: HTMLElement, label: string): HTMLElement {
  const found = container.querySelector<HTMLElement>(`.nvex__tools button[aria-label="${label}"]`);
  assert.ok(found, `no toolbar button "${label}"`);
  return found;
}

async function submitDialog(label: string): Promise<void> {
  const box = dialog();
  assert.ok(box, 'a dialog is open');
  const button = Array.from(box.querySelectorAll('button')).find((candidate) => (candidate.textContent ?? '').trim() === label);
  assert.ok(button, `no button "${label}" in the dialog`);
  click(button);
  await settle();
}

/** The single write the test expects, or a clear failure. */
function lastPost(stub: Stub, url = '/workspace/files'): Recorded {
  const found = stub.calls.filter((call) => call.url === url).at(-1);
  assert.ok(found, `no request to ${url}`);
  return found;
}

// --- reading the project ---------------------------------------------------

test('the project is read once and drawn as folders and files', async () => {
  await withView(createStub(snapshot()), async (view) => {
    const gets = view.stub.calls.filter((call) => call.method === 'GET');
    assert.equal(gets.length, 1, 'one read on mount, no duplicate request');
    assert.equal(gets[0]?.url, '/workspace/data?id=12');

    assert.deepEqual(
      rows(view.container).map((row) => row.dataset['path']),
      ['src', 'src/util.py', 'main.py', 'notes.md'],
    );
    // The folder is open by default, so its child is on screen.
    assert.equal(rowByPath(view.container, 'src').getAttribute('aria-expanded'), 'true');
    assert.match(view.container.textContent ?? '', /پروژهٔ آزمون/);
    assert.match(view.container.textContent ?? '', /۳ فایل/);
  });
});

test('a folder folds and unfolds, and its children leave the tree', async () => {
  await withView(createStub(snapshot()), async (view) => {
    click(rowByPath(view.container, 'src'));
    await settle();
    assert.equal(rowByPath(view.container, 'src').getAttribute('aria-expanded'), 'false');
    assert.equal(rows(view.container).some((row) => row.dataset['path'] === 'src/util.py'), false);

    click(rowByPath(view.container, 'src'));
    await settle();
    assert.equal(rowByPath(view.container, 'src').getAttribute('aria-expanded'), 'true');
    assert.equal(rows(view.container).some((row) => row.dataset['path'] === 'src/util.py'), true);
  });
});

test('selecting a file is reported on the row and in the panel footer', async () => {
  await withView(createStub(snapshot()), async (view) => {
    click(rowByPath(view.container, 'main.py'));
    await settle();

    assert.equal(rowByPath(view.container, 'main.py').getAttribute('aria-selected'), 'true');
    assert.equal(rowByPath(view.container, 'notes.md').getAttribute('aria-selected'), 'false');
    assert.match(view.container.querySelector('.nvex__foot')?.textContent ?? '', /main\.py/);
  });
});

// --- writing ---------------------------------------------------------------

test('a new file is created in the selected folder, with the revision on screen', async () => {
  await withView(createStub(snapshot()), async (view) => {
    click(rowByPath(view.container, 'src'));
    await settle();
    click(toolbarButton(view.container, 'فایل جدید'));
    await settle();
    assert.ok(dialog(), 'the create dialog opens');

    type(dialog()?.querySelector('input'), 'new.py');
    await settle();
    await submitDialog('ساخت');

    const post = lastPost(view.stub);
    assert.equal(post.fields['operation'], 'file');
    assert.equal(post.fields['parent'], 'src');
    assert.equal(post.fields['path'], 'new.py');
    assert.equal(post.fields['revision'], '3', 'the revision the server last returned');
    assert.equal(post.fields['csrf'], 'csrf-value');
    await waitFor(() => dialog() === null, 'the dialog to close');
  });
});

test('a new folder is created at the project root when nothing is selected', async () => {
  await withView(createStub(snapshot()), async (view) => {
    click(toolbarButton(view.container, 'پوشهٔ جدید'));
    await settle();
    type(dialog()?.querySelector('input'), 'docs');
    await settle();
    await submitDialog('ساخت');

    const post = lastPost(view.stub);
    assert.equal(post.fields['operation'], 'folder');
    assert.equal(post.fields['parent'], '');
    assert.equal(post.fields['path'], 'docs');
  });
});

test('renaming a file sends the new name as the target path in the same folder', async () => {
  await withView(createStub(snapshot()), async (view) => {
    await openRowMenu(view.container, 'src/util.py', 'تغییر نام');
    type(dialog()?.querySelector('input'), 'helpers.py');
    await settle();
    await submitDialog('ذخیرهٔ نام');

    const post = lastPost(view.stub);
    assert.equal(post.fields['operation'], 'rename');
    assert.equal(post.fields['path'], 'src/util.py');
    assert.equal(post.fields['target'], 'src/helpers.py');
  });
});

test('renaming a folder moves the folder itself, not each child', async () => {
  await withView(createStub(snapshot()), async (view) => {
    await openRowMenu(view.container, 'src', 'تغییر نام');
    type(dialog()?.querySelector('input'), 'lib');
    await settle();
    await submitDialog('ذخیرهٔ نام');

    const post = lastPost(view.stub);
    assert.equal(post.fields['operation'], 'rename');
    assert.equal(post.fields['path'], 'src');
    assert.equal(post.fields['target'], 'lib');
  });
});

test('deleting a file asks first, naming the file', async () => {
  await withView(createStub(snapshot()), async (view) => {
    await openRowMenu(view.container, 'notes.md', 'حذف');
    const box = dialog();
    assert.ok(box);
    assert.match(box.textContent ?? '', /notes\.md/);
    await submitDialog('حذف');

    const post = lastPost(view.stub);
    assert.equal(post.fields['operation'], 'delete');
    assert.equal(post.fields['path'], 'notes.md');
    // An explicit "0" is what the handler reads as "not recursive"; the flag is
    // never inferred from the entry's kind on the server.
    assert.equal(post.fields['recursive'], '0');
  });
});

test('deleting a folder states how many entries go with it and sends the flag', async () => {
  await withView(createStub(snapshot()), async (view) => {
    await openRowMenu(view.container, 'src', 'حذف');
    assert.match(dialog()?.textContent ?? '', /۱/, 'the confirmation names the count');
    await submitDialog('حذف');

    const post = lastPost(view.stub);
    assert.equal(post.fields['operation'], 'delete');
    assert.equal(post.fields['recursive'], '1');
  });
});

test('moving from the menu is the same operation a drop would send', async () => {
  await withView(createStub(snapshot()), async (view) => {
    await openRowMenu(view.container, 'notes.md', 'انتقال');
    const select = dialog()?.querySelector('[role="combobox"]');
    mouseDown(select);
    await waitFor(() => document.querySelectorAll('[role="option"]').length > 0, 'the destination list');
    const option = Array.from(document.querySelectorAll('[role="option"]')).find((item) => (item.textContent ?? '').includes('src'));
    assert.ok(option, 'the folder is offered as a destination');
    click(option);
    await settle();
    await submitDialog('انتقال');

    const post = lastPost(view.stub);
    assert.equal(post.fields['operation'], 'move');
    assert.equal(post.fields['parent'], 'src');
    assert.equal(post.fields['path'], 'notes.md');
  });
});

test('a drop onto a folder is the documented move operation', async () => {
  await withView(createStub(snapshot()), async (view) => {
    const source = rowByPath(view.container, 'notes.md');
    const target = rowByPath(view.container, 'src');
    const dataTransfer = {
      effectAllowed: 'move',
      dropEffect: 'move',
      getData: () => 'notes.md',
      setData: () => undefined,
    };
    act(() => {
      source.dispatchEvent(Object.assign(new window.Event('dragstart', { bubbles: true }), { dataTransfer }));
    });
    await settle();
    act(() => {
      target.dispatchEvent(Object.assign(new window.Event('dragover', { bubbles: true, cancelable: true }), { dataTransfer }));
    });
    act(() => {
      target.dispatchEvent(Object.assign(new window.Event('drop', { bubbles: true, cancelable: true }), { dataTransfer }));
    });
    await settle();

    const post = lastPost(view.stub);
    assert.equal(post.fields['operation'], 'move');
    assert.equal(post.fields['parent'], 'src');
    assert.equal(post.fields['path'], 'notes.md');
  });
});

test('an upload posts the chosen files and re-reads the project', async () => {
  await withView(createStub(snapshot()), async (view) => {
    const input = view.container.querySelector<HTMLInputElement>('input[type="file"]');
    assert.ok(input);
    Object.defineProperty(input, 'files', { value: [new File(['print(2)'], 'extra.py')], configurable: true });
    act(() => {
      input.dispatchEvent(new window.Event('change', { bubbles: true }));
    });
    await settle();

    const post = lastPost(view.stub, '/workspace/upload');
    assert.equal(post.fields['id'], '12');
    assert.equal(post.fields['revision'], '3');
    assert.deepEqual(post.files, ['extra.py']);
    // The upload answers with a revision only, so the manifest is read again.
    assert.equal(view.stub.calls.filter((call) => call.method === 'GET').length, 2);
  });
});

test('a refused upload keeps the server sentence and changes nothing', async () => {
  const stub = createStub(snapshot());
  stub.postHandler = (call) =>
    call.url === '/workspace/upload'
      ? jsonResponse({ error: 'حجم فایل از سقف پلن شما بیشتر است؛ حداکثر ۱ مگابایت.' }, 422)
      : null;

  await withView(stub, async (view) => {
    const input = view.container.querySelector<HTMLInputElement>('input[type="file"]');
    assert.ok(input);
    Object.defineProperty(input, 'files', { value: [new File(['x'], 'big.csv')], configurable: true });
    act(() => {
      input.dispatchEvent(new window.Event('change', { bubbles: true }));
    });
    await settle();

    await waitFor(() => (document.body.textContent ?? '').includes('سقف پلن'), 'the refusal to be shown');
    assert.equal(rows(view.container).length, 4, 'the tree is untouched');
  });
});

test('archiving the project asks first, names it, and leaves an honest state', async () => {
  const stub = createStub(snapshot());
  await withView(stub, async (view) => {
    click(view.container.querySelector('.nvex__head button[aria-label="عملیات بیشتر پروژه"]'));
    await waitFor(() => menuItems().length > 0, 'the project menu');
    const item = menuItems().find((candidate) => (candidate.textContent ?? '').includes('سطل بازیافت'));
    assert.ok(item, 'the archive action is in the project menu');
    click(item);
    await waitFor(() => dialog() !== null, 'the confirmation');

    // The confirmation names the project, so the reader knows what is moving.
    assert.match(dialog()?.textContent ?? '', /پروژهٔ آزمون/);
    await submitDialog('انتقال به سطل بازیافت');

    const post = lastPost(stub, '/workspace/delete');
    assert.equal(post.fields['id'], '12');
    assert.equal(post.fields['revision'], '3');
    // The project is gone from the active set: the panel says so instead of
    // showing a tree for something that is no longer there.
    await waitFor(() => (view.container.textContent ?? '').includes('سطل بازیافت است'), 'the archived state');
    assert.equal(rows(view.container).length, 0);
  });
});

// --- what the interface must not offer -------------------------------------

test('a dataset file offers download but not rename, move or delete', async () => {
  const stub = createStub(
    snapshot({
      files: {
        'main.py': { kind: 'file', data: base64('print(1)\n') },
        datasets: { kind: 'directory', data: '' },
        'datasets/a.csv': { kind: 'file', data: base64('a,b\n') },
      },
      dataset_paths: ['datasets/a.csv'],
    }),
  );

  await withView(stub, async (view) => {
    assert.match(rowByPath(view.container, 'datasets/a.csv').textContent ?? '', /فقط‌خواندنی/);

    openContextMenu(view.container, 'datasets/a.csv');
    await waitFor(() => menuItems().length > 0, 'the row menu');

    const byLabel = (label: string): HTMLElement => {
      const found = menuItems().find((item) => (item.textContent ?? '').trim().startsWith(label));
      assert.ok(found, `no menu item "${label}"`);
      return found;
    };
    assert.equal(byLabel('تغییر نام').getAttribute('aria-disabled'), 'true');
    assert.equal(byLabel('حذف').getAttribute('aria-disabled'), 'true');
    assert.equal(byLabel('انتقال').getAttribute('aria-disabled'), 'true');

    const download = byLabel('دانلود');
    assert.equal(download.getAttribute('aria-disabled'), null, 'a read-only file can still be downloaded');
    assert.equal(download.getAttribute('href'), '/workspace/download?id=12&file=datasets%2Fa.csv');

    // The reason is on screen, not only implied by a greyed-out row.
    assert.match(document.body.textContent ?? '', /فقط‌خواندنی است/);
  });
});

test('a read-only dataset cannot even start a drag', async () => {
  const stub = createStub(
    snapshot({ files: { 'datasets/a.csv': { kind: 'file', data: '' } }, dataset_paths: ['datasets/a.csv'] }),
  );
  await withView(stub, async (view) => {
    assert.equal(rowByPath(view.container, 'datasets/a.csv').getAttribute('draggable'), 'false');
    assert.equal(rowByPath(view.container, 'datasets').getAttribute('draggable'), 'true');
  });
});

// --- failures ---------------------------------------------------------------

test('a conflict says so, offers a refresh, and is not retried', async () => {
  const stub = createStub(snapshot());
  stub.postHandler = (call) =>
    call.url === '/workspace/files'
      ? jsonResponse({ error: 'پروژه در تب دیگری تغییر کرده؛ پیش از تغییر دوباره باز کنید.', conflict: true, revision: 9 }, 409)
      : null;

  await withView(stub, async (view) => {
    click(toolbarButton(view.container, 'فایل جدید'));
    await settle();
    type(dialog()?.querySelector('input'), 'new.py');
    await settle();
    await submitDialog('ساخت');

    await waitFor(() => (view.container.textContent ?? '').includes('تب دیگری'), 'the conflict banner');
    assert.ok(view.container.querySelector('[role="alert"]'), 'the conflict is announced');
    assert.equal(stub.calls.filter((call) => call.url === '/workspace/files').length, 1, 'a refused write is not repeated');
    // The dialog stays open so the reader can retry deliberately, after refreshing.
    assert.ok(dialog());
  });
});

test('an expired session is reported as a session problem, not a bad file', async () => {
  const stub = createStub(snapshot());
  stub.postHandler = () =>
    new Response('درخواست نامعتبر است. صفحه را دوباره بارگذاری کنید.', {
      status: 419,
      headers: { 'Content-Type': 'text/plain; charset=utf-8' },
    });

  await withView(stub, async (view) => {
    click(toolbarButton(view.container, 'فایل جدید'));
    await settle();
    type(dialog()?.querySelector('input'), 'new.py');
    await settle();
    await submitDialog('ساخت');

    await waitFor(() => (dialog()?.textContent ?? '').includes('نشست'), 'the session message in the dialog');
  });
});

test('a project that cannot be read shows the error state with a retry', async () => {
  const stub: Stub = {
    ...createStub(snapshot()),
    fetchImpl: (async () => jsonResponse({ error: 'پروژه پیدا نشد.' }, 404)) as unknown as typeof fetch,
  };
  await withView(stub, async (view) => {
    assert.match(view.container.textContent ?? '', /فایل‌ها خوانده نشد/);
    assert.match(view.container.textContent ?? '', /پیدا نشد/);
    const retry = Array.from(view.container.querySelectorAll('button')).find((button) =>
      (button.textContent ?? '').includes('تلاش دوباره'),
    );
    assert.ok(retry, 'a retry is offered');
  });
});

test('a response that is not JSON is reported, not drawn', async () => {
  const stub: Stub = {
    ...createStub(snapshot()),
    fetchImpl: (async () =>
      new Response('<html>login</html>', { status: 200, headers: { 'Content-Type': 'text/html' } })) as unknown as typeof fetch,
  };
  await withView(stub, async (view) => {
    assert.match(view.container.textContent ?? '', /فایل‌ها خوانده نشد/);
  });
});

// --- empty, and the boundary between projects -------------------------------

test('an empty project explains itself and offers the first file', async () => {
  await withView(createStub(snapshot({ files: {} })), async (view) => {
    assert.match(view.container.textContent ?? '', /هنوز فایلی در این پروژه نیست/);
    const action = Array.from(view.container.querySelectorAll('button')).find((button) =>
      (button.textContent ?? '').includes('ساخت فایل'),
    );
    click(action);
    await settle();
    assert.ok(dialog(), 'the empty state leads straight to the create dialog');
  });
});

test('a page without a project says so instead of showing an empty tree', async () => {
  const stub = createStub(snapshot());
  await withView(
    stub,
    async (view) => {
      assert.match(view.container.textContent ?? '', /پروژه‌ای انتخاب نشده/);
      assert.equal(stub.calls.length, 0, 'no project means no request');
    },
    null,
  );
});

test('switching projects reads the new one and keeps nothing of the old', async () => {
  const stub = createStub(snapshot());
  await withView(stub, async (view) => {
    assert.ok(rowByPath(view.container, 'main.py'));

    stub.snapshot = snapshot({ id: 13, revision: 1, title: 'پروژهٔ دوم', files: { 'other.py': { kind: 'file', data: '' } } });
    view.rerender(13);
    await ready(view);

    assert.equal(rows(view.container).some((row) => row.dataset['path'] === 'main.py'), false);
    assert.ok(rowByPath(view.container, 'other.py'));
    assert.match(view.container.textContent ?? '', /پروژهٔ دوم/);
    assert.equal(stub.calls.filter((call) => call.method === 'GET').at(-1)?.url, '/workspace/data?id=13');
  });
});

// --- keyboard ---------------------------------------------------------------

test('the tree is one tab stop and the arrows move inside it', async () => {
  await withView(createStub(snapshot()), async (view) => {
    const tabbable = rows(view.container).filter((row) => row.getAttribute('tabindex') === '0');
    assert.equal(tabbable.length, 1, 'exactly one row is in the tab order');
    assert.equal(tabbable[0]?.dataset['path'], 'src');

    const tree = view.container.querySelector('[role="tree"]');
    assert.ok(tree);
    press(tree, 'ArrowDown');
    await settle();
    assert.equal(rows(view.container).filter((row) => row.getAttribute('tabindex') === '0')[0]?.dataset['path'], 'src/util.py');
    assert.equal(rowByPath(view.container, 'src/util.py').getAttribute('aria-selected'), 'true');

    press(tree, 'End');
    await settle();
    assert.equal(rows(view.container).filter((row) => row.getAttribute('tabindex') === '0')[0]?.dataset['path'], 'notes.md');

    press(tree, 'Home');
    await settle();
    assert.equal(rows(view.container).filter((row) => row.getAttribute('tabindex') === '0')[0]?.dataset['path'], 'src');
  });
});

test('the keyboard opens and closes a folder with the reading-direction arrows', async () => {
  await withView(createStub(snapshot()), async (view) => {
    const tree = view.container.querySelector('[role="tree"]');
    assert.ok(tree);
    // The page is right-to-left, so the branch folds toward the right and opens
    // toward the left — the ARIA tree pattern's own rule for RTL.
    press(tree, 'ArrowRight');
    await settle();
    assert.equal(rowByPath(view.container, 'src').getAttribute('aria-expanded'), 'false');
    assert.equal(rows(view.container).some((row) => row.dataset['path'] === 'src/util.py'), false);

    press(tree, 'ArrowLeft');
    await settle();
    assert.equal(rowByPath(view.container, 'src').getAttribute('aria-expanded'), 'true');
    assert.equal(rows(view.container).some((row) => row.dataset['path'] === 'src/util.py'), true);

    // Opening an already-open folder walks into it.
    press(tree, 'ArrowLeft');
    await settle();
    assert.equal(rows(view.container).filter((row) => row.getAttribute('tabindex') === '0')[0]?.dataset['path'], 'src/util.py');
  });
});

test('a menu opens from the keyboard and Escape closes it', async () => {
  await withView(createStub(snapshot()), async (view) => {
    const tree = view.container.querySelector('[role="tree"]');
    assert.ok(tree);
    press(tree, 'ContextMenu');
    await waitFor(() => menuItems().length > 0, 'the menu to open');

    press(document.activeElement ?? tree, 'Escape');
    await waitFor(() => menuItems().length === 0, 'Escape to close the menu');
  });
});
