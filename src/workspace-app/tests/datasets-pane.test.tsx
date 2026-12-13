import './setup-dom';
import { window as testWindow } from './setup-dom';
import assert from 'node:assert/strict';
import test, { after } from 'node:test';
import { DatasetPane } from '../src/datasets/DatasetPane';
import { ExplorerPanel } from '../src/explorer';
import { DocumentsProvider } from '../src/workspace/documents';
import { buttonByText, click, createHarness, jsonResponse, releaseHandles, settle, type, waitFor } from './harness';

/**
 * The dataset library.
 *
 * These cases drive the shipped panel against a stub that speaks the real
 * endpoints. They pin what the panel sends, what it shows while the import
 * moves, and what it refuses to offer — the compatibility decision itself is
 * the server's, and the panel only renders what it was told.
 */

after(() => {
  testWindow.close();
  releaseHandles();
});

const SEARCH = {
  datasets: [
    {
      id: 'owner/flowers',
      description: 'عکس‌های گل برای تمرین دسته‌بندی',
      source: 'hub',
      formats: ['csv'],
      license: 'cc-by-4.0',
      access: 'public',
      compatible: true,
      importable_files: 2,
      importable_bytes: 2048,
    },
  ],
  next: null,
};

const DETAIL = {
  id: 'owner/flowers',
  description: 'عکس‌های گل برای تمرین دسته‌بندی',
  source: 'hub',
  formats: ['csv'],
  license: 'cc-by-4.0',
  access: 'public',
  compatible: true,
  importable_files: 2,
  importable_bytes: 2048,
  revision: 'rev1',
  files: [
    { path: 'train.csv', size: 1024, hash: 'a', algorithm: 'sha256' },
    { path: 'test.csv', size: 1024, hash: 'b', algorithm: 'sha256' },
  ],
  limits: { file_bytes: 1048576, import_bytes: 2097152, files: 10, seconds: 120 },
  notice: '',
};

function job(state: string, overrides: Record<string, unknown> = {}): Record<string, unknown> {
  return {
    id: 'job-1',
    project_id: 12,
    dataset_id: 'owner/flowers',
    revision: 'rev1',
    state,
    bytes: 1024,
    completed_files: state === 'succeeded' ? 2 : 0,
    file_count: 2,
    error: null,
    metadata: {},
    directory: 'datasets/job-1',
    ...overrides,
  };
}

function searchField(container: HTMLElement): HTMLInputElement {
  // Scoped to the library: the explorer beside it has a search field of its
  // own, and typing into that one would never reach this panel.
  const input = container.querySelector('.nvds input[type="search"]');
  assert.ok(input instanceof window.HTMLInputElement, 'the search field rendered');
  return input;
}

function checkboxFor(container: HTMLElement, path: string): HTMLInputElement {
  const input = container.querySelector(`input[type="checkbox"][aria-label="انتخاب ${path}"]`);
  assert.ok(input instanceof window.HTMLInputElement, `the checkbox for ${path} rendered`);
  return input;
}

test('a search lists what the server marked compatible, and opening one shows its files', async () => {
  const harness = createHarness((call) => {
    if (call.url.startsWith('/workspace/datasets-state')) return jsonResponse({ imports: [] });
    if (call.url.startsWith('/workspace/datasets-search')) return jsonResponse(SEARCH);
    if (call.url.startsWith('/workspace/datasets-detail')) return jsonResponse(DETAIL);
    return jsonResponse({});
  });
  try {
    harness.render(<DatasetPane projectId={12} />);
    await settle();

    type(searchField(harness.container), 'flowers');
    click(buttonByText(harness.container, 'جست‌وجو'));
    await waitFor(() => (harness.container.textContent ?? '').includes('owner/flowers'), 'the result');

    const search = harness.calls.find((call) => call.url.startsWith('/workspace/datasets-search'));
    assert.ok(search, 'the search reached the server');
    assert.ok(search.url.includes('id=12'), 'the search names the project');
    assert.ok(search.url.includes('q=flowers'), 'the search carries the query');

    click(harness.container.querySelector('.nvds__result'));
    await waitFor(() => (harness.container.textContent ?? '').includes('train.csv'), 'the file list');

    const detail = harness.calls.find((call) => call.url.startsWith('/workspace/datasets-detail'));
    assert.ok(detail, 'the detail request was made');
    assert.ok(detail.url.includes('dataset=owner%2Fflowers'), 'the dataset id is encoded in the query');
  } finally {
    harness.close();
  }
});

test('importing sends the chosen files, follows the job, and reports success', async () => {
  const harness = createHarness((call) => {
    if (call.url.startsWith('/workspace/datasets-state')) return jsonResponse({ imports: [] });
    if (call.url.startsWith('/workspace/datasets-search')) return jsonResponse(SEARCH);
    if (call.url.startsWith('/workspace/datasets-detail')) return jsonResponse(DETAIL);
    if (call.url === '/workspace/datasets-begin') return jsonResponse(job('downloading'), 202);
    if (call.url === '/workspace/datasets-step') return jsonResponse(job('succeeded'));
    return jsonResponse({});
  });
  try {
    harness.render(<DatasetPane projectId={12} />);
    await settle();
    type(searchField(harness.container), 'flowers');
    click(buttonByText(harness.container, 'جست‌وجو'));
    await waitFor(() => (harness.container.textContent ?? '').includes('owner/flowers'), 'the result');
    click(harness.container.querySelector('.nvds__result'));
    await waitFor(() => (harness.container.textContent ?? '').includes('train.csv'), 'the file list');

    click(checkboxFor(harness.container, 'train.csv'));
    click(buttonByText(harness.container, 'افزودن به پروژه'));
    await waitFor(() => (document.body.textContent ?? '').includes('دیتاست به پروژه اضافه شد'), 'the success toast');

    const begin = harness.calls.find((call) => call.url === '/workspace/datasets-begin');
    assert.ok(begin, 'the import was started');
    assert.equal(begin.fields['id'], '12');
    assert.equal(begin.fields['dataset'], 'owner/flowers');
    assert.equal(begin.fields['dataset_revision'], 'rev1');
    assert.equal(begin.fields['selected_files'], '["train.csv"]', 'only the chosen file is sent');
    assert.equal(begin.fields['csrf'], 'csrf-value');

    const step = harness.calls.find((call) => call.url === '/workspace/datasets-step');
    assert.ok(step, 'the job was stepped');
    assert.equal(step.fields['import_id'], 'job-1');
  } finally {
    harness.close();
  }
});

test('an import that the server already finished is adopted without a second step', async () => {
  const harness = createHarness((call) => {
    if (call.url.startsWith('/workspace/datasets-state')) return jsonResponse({ imports: [] });
    if (call.url.startsWith('/workspace/datasets-search')) return jsonResponse(SEARCH);
    if (call.url.startsWith('/workspace/datasets-detail')) return jsonResponse(DETAIL);
    if (call.url === '/workspace/datasets-begin') return jsonResponse(job('succeeded'), 202);
    return jsonResponse({});
  });
  try {
    harness.render(<DatasetPane projectId={12} />);
    await settle();
    type(searchField(harness.container), 'flowers');
    click(buttonByText(harness.container, 'جست‌وجو'));
    await waitFor(() => (harness.container.textContent ?? '').includes('owner/flowers'), 'the result');
    click(harness.container.querySelector('.nvds__result'));
    await waitFor(() => (harness.container.textContent ?? '').includes('train.csv'), 'the file list');
    click(checkboxFor(harness.container, 'train.csv'));
    click(buttonByText(harness.container, 'افزودن به پروژه'));
    await waitFor(() => (document.body.textContent ?? '').includes('دیتاست به پروژه اضافه شد'), 'the success toast');

    assert.equal(harness.calls.filter((call) => call.url === '/workspace/datasets-step').length, 0, 'no step was needed');
  } finally {
    harness.close();
  }
});

test('the file tree is refreshed after an import, so the new files appear', async () => {
  const snapshot = {
    id: 12,
    revision: 4,
    title: 'پروژهٔ آزمون',
    files: { 'main.py': { kind: 'file', data: Buffer.from('print(1)\n').toString('base64') } },
    dataset_paths: [],
    plan_status: { read_only: false, must_reduce: [] },
    projects: { open: 1, limit: 10 },
  };
  const harness = createHarness((call) => {
    // `/workspace/datasets-…` also starts with `/workspace/data`, so the
    // snapshot is matched by its query string rather than by prefix.
    if (call.url.startsWith('/workspace/data?')) return jsonResponse(snapshot);
    if (call.url.startsWith('/workspace/datasets-state')) return jsonResponse({ imports: [] });
    if (call.url.startsWith('/workspace/datasets-search')) return jsonResponse(SEARCH);
    if (call.url.startsWith('/workspace/datasets-detail')) return jsonResponse(DETAIL);
    if (call.url === '/workspace/datasets-begin') return jsonResponse(job('downloading'), 202);
    if (call.url === '/workspace/datasets-step') return jsonResponse(job('succeeded'));
    return jsonResponse({});
  });
  const reads = (): number => harness.calls.filter((call) => call.url.startsWith('/workspace/data?')).length;
  try {
    harness.render(
      <DocumentsProvider>
        <ExplorerPanel projectId={12} />
        <DatasetPane projectId={12} />
      </DocumentsProvider>,
    );
    await waitFor(() => reads() >= 1, 'the project to load');
    const before = reads();

    type(searchField(harness.container), 'flowers');
    click(buttonByText(harness.container, 'جست‌وجو'));
    await settle();
    await waitFor(() => (harness.container.textContent ?? '').includes('owner/flowers'), 'the result');
    click(harness.container.querySelector('.nvds__result'));
    await waitFor(() => (harness.container.textContent ?? '').includes('train.csv'), 'the file list');
    click(checkboxFor(harness.container, 'train.csv'));
    click(buttonByText(harness.container, 'افزودن به پروژه'));
    await waitFor(() => (document.body.textContent ?? '').includes('دیتاست به پروژه اضافه شد'), 'the success toast');
    await waitFor(() => reads() > before, 'the project to be read again');
  } finally {
    harness.close();
  }
});

test('a query shorter than two characters is refused before it is sent', async () => {
  const harness = createHarness(() => jsonResponse({ imports: [] }));
  try {
    harness.render(<DatasetPane projectId={12} />);
    await settle();
    type(searchField(harness.container), 'a');
    click(buttonByText(harness.container, 'جست‌وجو'));
    await settle();

    assert.ok((harness.container.textContent ?? '').includes('دست‌کم ۲ نویسه'), 'the reason is shown');
    assert.equal(harness.calls.filter((call) => call.url.startsWith('/workspace/datasets-search')).length, 0, 'nothing was sent');
  } finally {
    harness.close();
  }
});

test('a refused import shows the server’s own reason and starts nothing', async () => {
  const harness = createHarness((call) => {
    if (call.url.startsWith('/workspace/datasets-state')) return jsonResponse({ imports: [] });
    if (call.url.startsWith('/workspace/datasets-search')) return jsonResponse(SEARCH);
    if (call.url.startsWith('/workspace/datasets-detail')) return jsonResponse(DETAIL);
    if (call.url === '/workspace/datasets-begin') return jsonResponse({ error: 'سقف حجم پروژه پر است.', code: 'project_limit' }, 403);
    return jsonResponse({});
  });
  try {
    harness.render(<DatasetPane projectId={12} />);
    await settle();
    type(searchField(harness.container), 'flowers');
    click(buttonByText(harness.container, 'جست‌وجو'));
    await waitFor(() => (harness.container.textContent ?? '').includes('owner/flowers'), 'the result');
    click(harness.container.querySelector('.nvds__result'));
    await waitFor(() => (harness.container.textContent ?? '').includes('train.csv'), 'the file list');
    click(checkboxFor(harness.container, 'train.csv'));
    click(buttonByText(harness.container, 'افزودن به پروژه'));
    await waitFor(() => (harness.container.textContent ?? '').includes('سقف حجم پروژه پر است'), 'the refusal');

    assert.equal(harness.calls.filter((call) => call.url === '/workspace/datasets-step').length, 0, 'no step ran');
  } finally {
    harness.close();
  }
});

test('with no project open the panel says what a dataset needs', () => {
  const harness = createHarness(() => jsonResponse({}));
  try {
    harness.render(<DatasetPane projectId={null} />);
    assert.ok((harness.container.textContent ?? '').includes('پروژه‌ای انتخاب نشده'));
    assert.equal(harness.calls.length, 0, 'no request is made without a project');
  } finally {
    harness.close();
  }
});
