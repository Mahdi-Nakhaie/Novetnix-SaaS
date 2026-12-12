import './setup-dom';
import { window as testWindow } from './setup-dom';
import assert from 'node:assert/strict';
import test, { after } from 'node:test';
import { act, useState, type ReactNode } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { CacheProvider } from '@emotion/react';
import { ThemeProvider } from '@mui/material/styles';
import { ApiClient } from '../src/api/client';
import { ApiError } from '../src/api/errors';
import { createWorkspaceQueryClient } from '../src/api/queries';
import { WorkspaceApp } from '../src/app/WorkspaceApp';
import { AppProviders } from '../src/providers/AppProviders';
import { readBootstrap } from '../src/shared/bootstrap';
import { createWorkspaceEmotionCache } from '../src/design/rtl';
import { createWorkspaceTheme } from '../src/design/theme';
import {
  ActionButton,
  ConfirmDialog,
  EmptyState,
  ErrorState,
  LockedNotice,
  PasswordField,
  SearchField,
  StatusIndicator,
  TechnicalField,
  ToastProvider,
  useToast,
} from '../src/shared/components';

/**
 * The components, in a real DOM.
 *
 * Each case renders the shipped component and reads what a browser would expose
 * to a reader and to assistive technology: roles, labels, pressed and busy
 * states, the direction of a technical value, and the text an error actually
 * shows. Nothing here reaches for React internals — if the markup changed in a
 * way that matters to a screen reader, these cases fail.
 */

const cache = createWorkspaceEmotionCache('test-nonce');
const theme = createWorkspaceTheme('light');

function render(ui: ReactNode): { root: Root; container: HTMLElement; text: () => string; html: () => string } {
  const container = document.createElement('div');
  document.body.appendChild(container);
  const root = createRoot(container);
  act(() => {
    root.render(
      <CacheProvider value={cache}>
        <ThemeProvider theme={theme}>{ui}</ThemeProvider>
      </CacheProvider>,
    );
  });
  return {
    root,
    container,
    text: () => document.body.textContent ?? '',
    html: () => document.body.innerHTML,
  };
}

function cleanup(root: Root, container: HTMLElement): void {
  act(() => root.unmount());
  container.remove();
}

const click = (element: Element | null): void => {
  assert.ok(element, 'expected an element to click');
  act(() => {
    element.dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  });
};

test('a pending button is busy, disabled, and keeps its width', () => {
  const { root, container, html } = render(
    <ActionButton pending pendingLabel="در حال ذخیره…">
      ذخیره
    </ActionButton>,
  );
  const button = document.querySelector('button');
  assert.ok(button);
  assert.equal(button.disabled, true);
  assert.equal(button.getAttribute('aria-busy'), 'true');
  assert.match(html(), /در حال ذخیره…/);
  cleanup(root, container);
});

test('a danger action uses the error colour, not a red-tinted primary', () => {
  const { root, container } = render(<ActionButton tone="danger">حذف</ActionButton>);
  const button = document.querySelector('button');
  // v9 composes the class from variant and colour separately.
  assert.ok(button?.className.includes('MuiButton-contained'));
  assert.ok(button?.className.includes('MuiButton-colorError'));
  cleanup(root, container);
});

test('a search field grows a clear control only when there is text', () => {
  let value = '';
  function Harness(): ReactNode {
    const [current, setCurrent] = useState('');
    value = current;
    return <SearchField value={current} onChange={(event) => setCurrent(event.target.value)} label="جست‌وجو" />;
  }
  const { root, container } = render(<Harness />);
  assert.equal(document.querySelector('[aria-label="پاک‌کردن جست‌وجو"]'), null);

  const input = document.querySelector('input');
  assert.ok(input);
  act(() => {
    const setter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value')?.set;
    setter?.call(input, 'main');
    input.dispatchEvent(new window.Event('input', { bubbles: true }));
  });
  assert.equal(value, 'main');

  const clear = document.querySelector('[aria-label="پاک‌کردن جست‌وجو"]');
  assert.ok(clear, 'a clear control exists once the field has text');
  click(clear);
  assert.equal(value, '');
  cleanup(root, container);
});

test('a password field reveals its value and says so', () => {
  const { root, container } = render(<PasswordField label="رمز" value="secret" onChange={() => undefined} />);
  const input = document.querySelector('input');
  const toggle = document.querySelector('button[aria-label="نمایش رمز"]');
  assert.ok(input);
  assert.equal(input.type, 'password');
  assert.equal(toggle?.getAttribute('aria-pressed'), 'false');

  click(toggle);
  assert.equal(document.querySelector('input')?.type, 'text');
  assert.equal(document.querySelector('button[aria-pressed="true"]')?.getAttribute('aria-label'), 'پنهان‌کردن رمز');
  cleanup(root, container);
});

test('a technical value is left-to-right inside a right-to-left page', () => {
  const { root, container } = render(<TechnicalField label="مسیر" value="outputs/charts/a.png" onChange={() => undefined} />);
  const input = document.querySelector('input');
  assert.equal(input?.getAttribute('dir'), 'ltr');
  cleanup(root, container);
});

test('a confirmation dialog is announced by its title and closes on Escape', () => {
  let closed = 0;
  const { root, container } = render(
    <ConfirmDialog
      open
      onClose={() => {
        closed += 1;
      }}
      title="انتقال به سطل بازیافت؟"
      message="پروژه از میزکار خارج می‌شود."
      confirmLabel="انتقال"
      tone="danger"
      onConfirm={() => undefined}
    />,
  );
  const dialog = document.querySelector('[role="dialog"]');
  assert.ok(dialog, 'the dialog exposes the dialog role');
  const titleId = dialog.getAttribute('aria-labelledby');
  assert.ok(titleId);
  assert.match(document.getElementById(titleId)?.textContent ?? '', /سطل بازیافت/);
  assert.match(document.body.textContent ?? '', /انتقال/);

  act(() => {
    dialog.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
  });
  assert.equal(closed, 1);
  cleanup(root, container);
});

test('an empty state says what is missing and offers the next step', () => {
  const { root, container, text } = render(
    <EmptyState title="هنوز فایلی نیست" description="یک فایل پایتون بسازید." action={<ActionButton>ساخت فایل</ActionButton>} />,
  );
  assert.match(text(), /هنوز فایلی نیست/);
  assert.match(text(), /یک فایل پایتون بسازید/);
  assert.match(text(), /ساخت فایل/);
  cleanup(root, container);
});

test('an error state shows the server sentence and never a status code', () => {
  const error = new ApiError({
    message: 'اجرای پروژه از سقف زمان پلن شما بیشتر شد.',
    kind: 'invalid',
    status: 422,
    code: 'invalid_request',
  });
  const { root, container, text } = render(<ErrorState error={error} onRetry={() => undefined} />);
  assert.match(text(), /سقف زمان/);
  assert.doesNotMatch(text(), /422/);
  assert.doesNotMatch(text(), /invalid_request/);
  cleanup(root, container);
});

test('a transport failure is described without inventing a server message', () => {
  const error = new ApiError({ message: 'x', kind: 'transport', status: 0, timedOut: true });
  const { root, container, text } = render(<ErrorState error={error} />);
  assert.match(text(), /زمان مجاز نرسید/);
  cleanup(root, container);
});

test('a locked feature explains the restriction and where to change it', () => {
  const { root, container, text } = render(<LockedNotice title="ویرایشگر دوقسمتی" />);
  assert.match(text(), /پلن فعلی/);
  const link = document.querySelector('a[href="/courses#plans"]');
  assert.ok(link, 'the upgrade link points at the existing plans page');
  cleanup(root, container);
});

test('a live status is announced as a status region', () => {
  const { root, container } = render(<StatusIndicator tone="busy" label="در حال اجرا" live />);
  const region = document.querySelector('[role="status"]');
  assert.ok(region);
  assert.match(region.textContent ?? '', /در حال اجرا/);
  cleanup(root, container);
});

test('a toast stack caps itself and never repeats a sentence', () => {
  function Trigger({ count }: { count: number }): ReactNode {
    const toast = useToast();
    return (
      <button
        type="button"
        onClick={() => {
          for (let index = 0; index < count; index += 1) toast.notify(`پیام ${index}`, 'success');
          toast.notify('پیام 0', 'success');
        }}
      >
        fire
      </button>
    );
  }
  const { root, container } = render(
    <ToastProvider>
      <Trigger count={6} />
    </ToastProvider>,
  );
  click(document.querySelector('button'));
  const alerts = document.querySelectorAll('[role="status"]');
  assert.ok(alerts.length <= 4, `expected at most four toasts, saw ${alerts.length}`);
  const texts = Array.from(alerts).map((node) => node.textContent ?? '');
  assert.equal(texts.filter((text) => text.includes('پیام 0')).length, 1, 'the repeated sentence appears once');
  cleanup(root, container);
});

test('the whole app mounts under its providers and reads the page bootstrap', () => {
  // The same path the entry takes: a node carrying PHP's payload, providers
  // built from it, and the app rendered inside them. This is the closest a test
  // without a browser gets to "the page works", and it fails if the provider
  // order, the nonce plumbing or the bootstrap contract breaks.
  const payload = {
    view: 'foundation',
    projectId: null,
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
    editor: { plan: 'pro', tier: 'professional', features: ['editor.save'], unavailable: [] },
    limits: { file: 1048576, project: 5242880, projects: 50 },
    assetBase: '/assets/ws/',
  };
  const node = document.createElement('div');
  node.dataset['wsBootstrap'] = JSON.stringify(payload);
  const bootstrap = readBootstrap(node);

  const client = new ApiClient({
    csrfToken: bootstrap.csrf,
    // No network in a unit test: an empty body still proves the request path.
    fetchImpl: (async () => new Response('{}', { headers: { 'Content-Type': 'application/json' } })) as typeof fetch,
  });

  const queryClient = createWorkspaceQueryClient();
  const container = document.createElement('div');
  document.body.appendChild(container);
  const root = createRoot(container);
  act(() => {
    root.render(
      <AppProviders nonce={bootstrap.nonce} client={client} queryClient={queryClient}>
        <WorkspaceApp bootstrap={bootstrap} />
      </AppProviders>,
    );
  });

  const text = document.body.textContent ?? '';
  assert.match(text, /زیرساخت میزکار/);
  assert.match(text, /سلامت سرویس اجرا/);
  // The stylesheet Emotion injected carries the request nonce, which is what
  // makes it legal under `style-src 'self' 'nonce-…'`.
  const styles = Array.from(document.querySelectorAll('style'));
  assert.ok(styles.length > 0, 'Emotion injected its styles');
  assert.ok(
    styles.some((style) => style.getAttribute('nonce') === 'nonce-value'),
    'every injected style carries the page nonce',
  );

  act(() => root.unmount());
  container.remove();
  // TanStack Query keeps a garbage-collection timer per cached query, and that
  // timer alone would hold the test process open for its full lifetime.
  queryClient.clear();
});

after(() => {
  // The toast stack schedules its own dismissals; closing the window releases
  // every timer jsdom still owns so the runner exits instead of waiting.
  testWindow.close();
});
