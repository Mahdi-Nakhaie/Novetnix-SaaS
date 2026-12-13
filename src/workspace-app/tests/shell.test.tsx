import './setup-dom';
import assert from 'node:assert/strict';
import test from 'node:test';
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
import { ToastProvider } from '../src/shared/components';
import { WorkspaceShell } from '../src/shell/WorkspaceShell';
import type { WorkspaceBootstrap } from '../src/shared/bootstrap';

/**
 * The shell, rendered.
 *
 * These cases drive the shipped shell in a real DOM: they click the controls a
 * reader clicks, press the shortcuts, and read the state the shell publishes on
 * its own element — the attributes the stylesheet keys off. A layout change that
 * stops the dock from taking a row, or a toggle that stops reaching the sidebar,
 * fails here.
 */

const cache = createWorkspaceEmotionCache('test-nonce');
const theme = createWorkspaceTheme('light');

const BOOTSTRAP: WorkspaceBootstrap = {
  view: 'shell',
  projectId: 12,
  csrf: 'token',
  nonce: 'nonce-value',
  plan: 'pro',
  capabilities: {
    editor: 'full',
    terminal: true,
    execution: true,
    history: true,
    projects: 50,
    multi_file: true,
    versions: true,
    concurrency: 4,
    run_per_5h: 2000,
  },
  editor: { plan: 'pro', tier: 'professional', features: [], unavailable: [], settings: null },
  limits: { file: 1048576, project: 5242880, projects: 50 },
  assetBase: '/assets/ws/',
};

/** The project the shell is attached to, as `GET /workspace/data` answers it. */
const SNAPSHOT = {
  id: 12,
  revision: 3,
  title: 'پروژهٔ آزمون',
  files: { 'main.py': { kind: 'file', data: '' } },
  dataset_paths: [],
};

function stubClient(): ApiClient {
  const fetchImpl = (async () =>
    new Response(JSON.stringify(SNAPSHOT), {
      status: 200,
      headers: { 'Content-Type': 'application/json; charset=utf-8' },
    })) as unknown as typeof fetch;
  return new ApiClient({ csrfToken: 'token', fetchImpl });
}

function mount(): {
  root: Root;
  container: HTMLElement;
  shell: () => HTMLElement;
  queryClient: QueryClient;
} {
  // The shell remembers its layout; a test that closes a panel must not decide
  // what the next test opens with.
  window.localStorage.clear();
  const container = document.createElement('div');
  document.body.appendChild(container);
  const root = createRoot(container);
  // The shell mounts the real explorer, which reads the project through the
  // shared client — so the test provides the same providers the page does
  // instead of a shell that only works when its sidebar is empty.
  const queryClient = createWorkspaceQueryClient();
  act(() => {
    root.render(
      <CacheProvider value={cache}>
        <ThemeProvider theme={theme}>
          <QueryClientProvider client={queryClient}>
            <ApiClientProvider value={stubClient()}>
              <ToastProvider>
                <WorkspaceShell bootstrap={BOOTSTRAP} />
              </ToastProvider>
            </ApiClientProvider>
          </QueryClientProvider>
        </ThemeProvider>
      </CacheProvider>,
    );
  });
  const shell = (): HTMLElement => {
    const node = container.querySelector('.nvws-shell');
    assert.ok(node instanceof HTMLElement, 'the shell rendered');
    return node;
  };
  return { root, container, shell, queryClient };
}

function unmount(root: Root, container: HTMLElement, queryClient?: QueryClient): void {
  act(() => root.unmount());
  queryClient?.clear();
  container.remove();
}

function click(element: Element | null): void {
  assert.ok(element, 'expected an element to click');
  act(() => {
    element.dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  });
}

function press(key: string, ctrl = true): void {
  act(() => {
    window.dispatchEvent(new window.KeyboardEvent('keydown', { key, ctrlKey: ctrl, bubbles: true }));
  });
}

test('the shell renders every region the layout is made of', () => {
  const { root, container, shell, queryClient } = mount();
  const node = shell();
  // The tab strip appears with the first document; with nothing open the
  // content region is what carries the frame's second row.
  for (const region of ['.nvws-header', '.nvws-body', '.nvws-rail', '.nvws-sidebar', '.nvws-main', '.nvws-content', '.nvws-status']) {
    assert.ok(node.querySelector(region), `missing region: ${region}`);
  }
  // The dock exists in the tree but its row is closed; the stylesheet is what
  // removes it, and the state attribute is what the stylesheet reads.
  assert.equal(node.getAttribute('data-dock'), 'closed');
  assert.equal(node.getAttribute('data-sidebar'), 'open');
  unmount(root, container, queryClient);
});

test('the toolbar toggle closes the sidebar and its attribute follows', () => {
  const { root, container, shell, queryClient } = mount();
  const toggle = container.querySelector('[aria-label="بستن نوار کناری"]');
  click(toggle);
  assert.equal(shell().getAttribute('data-sidebar'), 'closed');
  assert.equal(container.querySelector('.nvws-sidebar'), null, 'a closed sidebar is not in the layout');
  unmount(root, container, queryClient);
});

test('opening the dock gives it a row and its tab strip', () => {
  const { root, container, shell, queryClient } = mount();
  click(container.querySelector('[aria-label="باز کردن پنل پایین"]'));
  assert.equal(shell().getAttribute('data-dock'), 'open');
  const dock = container.querySelector('.nvws-dock');
  assert.ok(dock, 'the dock is rendered once it is open');
  const tabs = dock.querySelectorAll('[role="tab"]');
  assert.equal(tabs.length, 4, 'the four dock panes are listed');
  const labels = [...tabs].map((tab) => tab.textContent);
  assert.ok(labels.includes('نمودارها'), 'the chart gallery is one of them');
  unmount(root, container, queryClient);
});

test('the rail moves the sidebar between panels and reports which is pressed', () => {
  const { root, container, queryClient } = mount();
  const search = container.querySelector('.nvws-rail [aria-label="جست‌وجو"]');
  click(search);
  assert.equal(search?.getAttribute('aria-pressed'), 'true');
  const title = container.querySelector('.nvws-sidebar__head h2');
  assert.match(title?.textContent ?? '', /جست‌وجو در پروژه/);
  // The search panel is still a slot: it names the task that brings it.
  assert.match(container.querySelector('.nvws-sidebar__body')?.textContent ?? '', /Task 06/);
  unmount(root, container, queryClient);
});

test('Ctrl+B toggles the sidebar and Ctrl+` the dock', () => {
  const { root, container, shell, queryClient } = mount();
  press('b');
  assert.equal(shell().getAttribute('data-sidebar'), 'closed');
  press('b');
  assert.equal(shell().getAttribute('data-sidebar'), 'open');
  press('`');
  assert.equal(shell().getAttribute('data-dock'), 'open');
  unmount(root, container, queryClient);
});

test('a shortcut without the modifier is left alone', () => {
  const { root, container, shell, queryClient } = mount();
  press('b', false);
  assert.equal(shell().getAttribute('data-sidebar'), 'open');
  unmount(root, container, queryClient);
});

test('the dock pane follows the tab that is chosen', () => {
  const { root, container, queryClient } = mount();
  click(container.querySelector('[aria-label="باز کردن پنل پایین"]'));
  const problems = Array.from(container.querySelectorAll('.nvws-dock [role="tab"]')).find(
    (tab) => tab.textContent === 'مشکلات',
  );
  click(problems ?? null);
  // The problems pane reports the run the workspace is following; with no run
  // it says so instead of showing an empty box.
  const body = container.querySelector('.nvws-dock__body');
  assert.match(body?.textContent ?? '', /مشکلی گزارش نشد/);
  unmount(root, container, queryClient);
});

test('the status bar reports the dimensions the layout actually holds', () => {
  const { root, container, queryClient } = mount();
  const text = container.querySelector('.nvws-status')?.textContent ?? '';
  assert.match(text, /dock closed/);
  assert.match(text, /sidebar 300px/);
  click(container.querySelector('[aria-label="باز کردن پنل پایین"]'));
  assert.match(container.querySelector('.nvws-status')?.textContent ?? '', /dock 300px/);
  unmount(root, container, queryClient);
});

test('a closed panel is not in the tree, so nothing inside it can take focus', () => {
  const { root, container, shell, queryClient } = mount();
  click(container.querySelector('[aria-label="بستن نوار کناری"]'));
  assert.equal(shell().getAttribute('data-sidebar'), 'closed');
  assert.equal(container.querySelectorAll('.nvws-sidebar').length, 0);
  unmount(root, container, queryClient);
});

test('the sidebar handle is a keyboard control with a stated range', () => {
  const { root, container, queryClient } = mount();
  const handle = container.querySelector('[role="separator"]');
  assert.ok(handle);
  assert.equal(handle.getAttribute('aria-valuemin'), '200');
  assert.equal(handle.getAttribute('aria-valuemax'), '480');
  assert.equal(handle.getAttribute('aria-valuenow'), '300');
  act(() => {
    handle.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'ArrowLeft', bubbles: true }));
  });
  assert.equal(container.querySelector('[role="separator"]')?.getAttribute('aria-valuenow'), '316');
  unmount(root, container, queryClient);
});
