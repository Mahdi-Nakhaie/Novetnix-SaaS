import './setup-dom';
import { window as testWindow } from './setup-dom';
import assert from 'node:assert/strict';
import test, { after } from 'node:test';
import { act, type ReactElement } from 'react';
import { ApiClient } from '../src/api/client';
import { SETTINGS_DEFAULTS, readSettings, saveSettings, type EditorSettings } from '../src/settings/api';
import { SettingsProvider, useSettings } from '../src/settings/SettingsProvider';
import { SettingsDialog } from '../src/settings/SettingsDialog';
import { buttonByText, createHarness, jsonResponse, releaseHandles, settle, waitFor } from './harness';

/**
 * Workspace settings.
 *
 * They are the account's settings, saved through `workspace/editor-settings`
 * and gated by the plan. These cases pin the three things that matter: the
 * payload the client sends, the values it adopts (the server's answer, not the
 * ones it hoped for), and what happens when the server refuses.
 */

after(() => {
  testWindow.close();
  releaseHandles();
});

test('an unreadable payload falls back to the documented defaults', () => {
  assert.deepEqual(readSettings(null), SETTINGS_DEFAULTS);
  assert.deepEqual(readSettings('nonsense'), SETTINGS_DEFAULTS);
  assert.deepEqual(readSettings({ font_size: 99, tab_size: 3 }), SETTINGS_DEFAULTS);
});

test('valid values are kept and invalid ones fall back on their own', () => {
  const settings = readSettings({ font_size: 16, tab_size: 2, word_wrap: true, line_highlight: false });
  assert.equal(settings.font_size, 16);
  assert.equal(settings.tab_size, 2);
  assert.equal(settings.word_wrap, true);
  assert.equal(settings.line_highlight, false);
  assert.equal(settings.bracket_colors, SETTINGS_DEFAULTS.bracket_colors);
});

test('saving sends the server’s allowed keys and adopts its answer', async () => {
  const calls: { url: string; fields: Record<string, string> }[] = [];
  const fetchImpl = (async (input: RequestInfo | URL, init?: RequestInit) => {
    const fields: Record<string, string> = {};
    if (init?.body instanceof FormData) for (const [key, value] of init.body.entries()) if (typeof value === 'string') fields[key] = value;
    calls.push({ url: String(input), fields });
    return jsonResponse({ settings: { font_size: 18, tab_size: 4, word_wrap: true } });
  }) as unknown as typeof fetch;
  const client = new ApiClient({ csrfToken: 'csrf-value', fetchImpl });

  const next: EditorSettings = { ...SETTINGS_DEFAULTS, font_size: 18, word_wrap: true };
  const stored = await saveSettings(client, next);
  assert.equal(calls[0]?.url, '/workspace/editor-settings');
  assert.equal(calls[0]?.fields['font_size'], '18');
  assert.equal(calls[0]?.fields['tab_size'], '4');
  assert.equal(calls[0]?.fields['word_wrap'], '1');
  assert.equal(calls[0]?.fields['line_highlight'], '1');
  assert.equal(calls[0]?.fields['minimap'], '1');
  assert.equal(calls[0]?.fields['csrf'], 'csrf-value');
  // The answer is the authority: the client adopts what the server stored.
  assert.equal(stored.font_size, 18);
  assert.equal(stored.word_wrap, true);
});

function Probe(): ReactElement {
  const { settings, error, update } = useSettings();
  return (
    <div>
      <span data-probe="size">{settings.font_size}</span>
      <span data-probe="wrap">{settings.word_wrap ? 'on' : 'off'}</span>
      <span data-probe="error">{error ?? ''}</span>
      <button type="button" onClick={() => void update({ ...settings, font_size: 20 })}>
        تغییر
      </button>
    </div>
  );
}

function probe(container: HTMLElement, name: string): string {
  return container.querySelector(`[data-probe="${name}"]`)?.textContent ?? '';
}

test('a refused save keeps the previous values and says why', async () => {
  const harness = createHarness(() => jsonResponse({ error: 'این تنظیمات در پلن فعلی شما نیست.', code: 'editor_capability' }, 403));
  try {
    harness.render(
      <SettingsProvider initial={{ ...SETTINGS_DEFAULTS, font_size: 15 }}>
        <Probe />
      </SettingsProvider>,
    );
    await settle();
    assert.equal(probe(harness.container, 'size'), '15');

    act(() => {
      buttonByText(harness.container, 'تغییر').click();
    });
    await waitFor(() => probe(harness.container, 'error') !== '', 'the refusal');

    assert.equal(probe(harness.container, 'size'), '15', 'the value did not move');
    assert.ok(probe(harness.container, 'error').includes('پلن فعلی'));
  } finally {
    harness.close();
  }
});

test('a stored save becomes the new state', async () => {
  const harness = createHarness(() => jsonResponse({ settings: { font_size: 20, tab_size: 4, word_wrap: false } }));
  try {
    harness.render(
      <SettingsProvider initial={null}>
        <Probe />
      </SettingsProvider>,
    );
    await settle();
    assert.equal(probe(harness.container, 'size'), String(SETTINGS_DEFAULTS.font_size));

    act(() => {
      buttonByText(harness.container, 'تغییر').click();
    });
    await waitFor(() => probe(harness.container, 'size') === '20', 'the stored value');
    assert.equal(probe(harness.container, 'error'), '');
  } finally {
    harness.close();
  }
});

test('without the plan the dialog shows the values but cannot save them', async () => {
  const harness = createHarness(() => jsonResponse({ settings: SETTINGS_DEFAULTS }));
  try {
    harness.render(
      <SettingsProvider initial={null}>
        <SettingsDialog open onClose={() => undefined} available={false} />
      </SettingsProvider>,
    );
    await settle();

    const submit = buttonByText(document.body, 'ذخیره') as HTMLButtonElement;
    assert.equal(submit.disabled, true, 'the save button is disabled');
    const checkbox = document.body.querySelector('input[type="checkbox"]') as HTMLInputElement | null;
    assert.ok(checkbox, 'the flags are still shown');
    assert.equal(checkbox.disabled, true, 'and cannot be changed');
  } finally {
    harness.close();
  }
});

test('with the plan the dialog saves through the provider', async () => {
  const harness = createHarness((call) => {
    assert.equal(call.url, '/workspace/editor-settings');
    return jsonResponse({ settings: { ...SETTINGS_DEFAULTS, font_size: 16 } });
  });
  try {
    let closed = 0;
    harness.render(
      <SettingsProvider initial={null}>
        <SettingsDialog open onClose={() => { closed += 1; }} available />
      </SettingsProvider>,
    );
    await settle();

    const submit = buttonByText(document.body, 'ذخیره') as HTMLButtonElement;
    assert.equal(submit.disabled, false);
    act(() => {
      submit.click();
    });
    await waitFor(() => closed === 1, 'the dialog to close on success');
    assert.equal(harness.calls.length, 1);
    assert.equal(harness.calls[0]?.fields['font_size'], String(SETTINGS_DEFAULTS.font_size));
  } finally {
    harness.close();
  }
});
