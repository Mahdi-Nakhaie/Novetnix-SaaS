import assert from 'node:assert/strict';
import test from 'node:test';
import { BootstrapError, readBootstrap } from '../src/shared/bootstrap';

/**
 * The bootstrap is the only channel between PHP and the app, so it is validated
 * before anything is rendered. A payload that is missing a field, or has one of
 * the wrong type, must be refused with one clear message instead of surfacing
 * later as a confusing request failure.
 */

const VALID = {
  view: 'foundation',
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
  editor: { plan: 'pro', tier: 'professional', features: ['editor.save'], unavailable: ['editor.code_folding'] },
  limits: { file: 1048576, project: 5242880, projects: 50 },
  assetBase: '/assets/ws/',
};

function node(payload: unknown): HTMLElement {
  const raw = typeof payload === 'string' ? payload : JSON.stringify(payload);
  return { dataset: { wsBootstrap: raw } } as unknown as HTMLElement;
}

test('a complete payload is read into the typed shape', () => {
  const bootstrap = readBootstrap(node(VALID));

  assert.equal(bootstrap.projectId, 12);
  assert.equal(bootstrap.csrf, 'token');
  assert.equal(bootstrap.nonce, 'nonce-value');
  assert.equal(bootstrap.plan, 'pro');
  assert.equal(bootstrap.capabilities.editor, 'full');
  assert.equal(bootstrap.capabilities.projects, 50);
  assert.equal(bootstrap.editor.tier, 'professional');
  assert.deepEqual(bootstrap.editor.features, ['editor.save']);
  assert.equal(bootstrap.limits.file, 1048576);
  assert.equal(bootstrap.assetBase, '/assets/ws/');
});

test('the account’s editor settings travel with the bootstrap', () => {
  const settings = { font_size: 16, tab_size: 2, word_wrap: true };
  assert.deepEqual(readBootstrap(node({ ...VALID, editor: { ...VALID.editor, settings } })).editor.settings, settings);
});

test('a page served without settings reads them as absent, not as an error', () => {
  assert.equal(readBootstrap(node(VALID)).editor.settings, null);
});

test('no project is null, and stays null', () => {
  assert.equal(readBootstrap(node({ ...VALID, projectId: null })).projectId, null);
});

test('a missing attribute is refused with a readable message', () => {
  assert.throws(() => readBootstrap({ dataset: {} } as unknown as HTMLElement), BootstrapError);
});

test('a payload that is not JSON is refused', () => {
  assert.throws(() => readBootstrap(node('{not json')), BootstrapError);
});

test('a missing required field is refused rather than defaulted', () => {
  const { csrf: _csrf, ...withoutCsrf } = VALID;
  assert.throws(() => readBootstrap(node(withoutCsrf)), BootstrapError);
});

test('a field of the wrong type is refused', () => {
  const wrongCapabilities = { ...VALID, capabilities: { ...VALID.capabilities, terminal: 'yes' } };
  assert.throws(() => readBootstrap(node(wrongCapabilities)), BootstrapError);
});

test('the view decides which surface mounts, and an unknown one is refused', () => {
  assert.equal(readBootstrap(node({ ...VALID, view: 'showcase' })).view, 'showcase');
  assert.equal(readBootstrap(node({ ...VALID, view: 'shell' })).view, 'shell');
  assert.throws(() => readBootstrap(node({ ...VALID, view: 'editor' })), BootstrapError);
  const { view: _view, ...withoutView } = VALID;
  assert.throws(() => readBootstrap(node(withoutView)), BootstrapError);
});

test('a project id that is not a positive integer is refused', () => {
  for (const projectId of [0, -1, 1.5, '12']) {
    assert.throws(() => readBootstrap(node({ ...VALID, projectId })), BootstrapError, String(projectId));
  }
});

test('a feature list that is not a list of strings is refused', () => {
  const wrongEditor = { ...VALID, editor: { ...VALID.editor, features: [1, 2] } };
  assert.throws(() => readBootstrap(node(wrongEditor)), BootstrapError);
});

test('the editor level is a string, not a flag', () => {
  // The backend grades the editor (`full`, `limited`, `none`); treating it as a
  // boolean would silently hide the graded levels.
  const graded = { ...VALID, capabilities: { ...VALID.capabilities, editor: 'limited' } };
  assert.equal(readBootstrap(node(graded)).capabilities.editor, 'limited');
  const flagged = { ...VALID, capabilities: { ...VALID.capabilities, editor: true } };
  assert.throws(() => readBootstrap(node(flagged)), BootstrapError);
});
