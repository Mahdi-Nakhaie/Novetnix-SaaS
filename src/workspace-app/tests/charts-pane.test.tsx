import './setup-dom';
import { window as testWindow } from './setup-dom';
import assert from 'node:assert/strict';
import test, { after } from 'node:test';
import { act } from 'react';
import { ChartsPane, chartEntries } from '../src/charts/ChartsPane';
import { base64, createHarness, jsonResponse, releaseHandles, settle, waitFor } from './harness';

/**
 * Charts and visual output.
 *
 * The catalogue is the project's own manifest, so the rules that decide what a
 * chart is are pure and tested directly. The rendering cases then pin the one
 * security rule this panel exists to keep: a picture is shown through an image
 * element, never inlined as markup.
 */

after(() => {
  testWindow.close();
  releaseHandles();
});

function file(kind: 'file' | 'directory' = 'file'): { kind: 'file' | 'directory'; data: string } {
  return { kind, data: kind === 'file' ? base64('x') : '' };
}

test('the catalogue follows the legacy rule: the chart folder, plus run pictures', () => {
  const entries = chartEntries({
    'outputs/charts/accuracy.png': file(),
    'outputs/charts/curve.svg': file(),
    'outputs/charts/readme.md': file(),
    'plot.png': file(),
    'inputs/photo.png': file(),
    'outputs/images/cover.png': file(),
    'outputs/charts': file('directory'),
  });
  const paths = entries.map((entry) => entry.path);
  assert.deepEqual(paths, ['outputs/charts/accuracy.png', 'outputs/charts/curve.svg', 'plot.png']);
});

function snapshot(files: Record<string, unknown>): Record<string, unknown> {
  return {
    id: 12,
    revision: 2,
    title: 'پروژهٔ آزمون',
    files,
    dataset_paths: [],
    plan_status: { read_only: false, must_reduce: [] },
  };
}

async function mountWith(files: Record<string, unknown>): Promise<ReturnType<typeof createHarness>> {
  const harness = createHarness(() => jsonResponse(snapshot(files)));
  harness.render(<ChartsPane projectId={12} />);
  await waitFor(() => !(harness.container.textContent ?? '').includes('در حال خواندن نمودارها'), 'the project to load');
  await settle();
  return harness;
}

test('a PNG chart is drawn through an image element with its own data', async () => {
  const harness = await mountWith({ 'outputs/charts/accuracy.png': file() });
  try {
    const image = harness.container.querySelector('.nvch__card img');
    assert.ok(image instanceof window.HTMLImageElement, 'the chart is an image');
    assert.ok(image.src.startsWith('data:image/png;base64,'), 'the image carries the file itself');
    assert.equal(harness.container.querySelectorAll('.nvch__card').length, 1);
  } finally {
    harness.close();
  }
});

test('an SVG chart is an image too, so nothing inside it runs in this page', async () => {
  const harness = await mountWith({ 'outputs/charts/curve.svg': file() });
  try {
    const card = harness.container.querySelector('.nvch__card');
    assert.ok(card, 'the card rendered');
    const image = card.querySelector('img');
    assert.ok(image instanceof window.HTMLImageElement);
    assert.ok(image.src.startsWith('data:image/svg+xml;base64,'), 'the SVG travels as an image source');
    assert.equal(card.querySelector('svg'), null, 'the SVG is not inlined as markup');
    assert.equal(card.querySelector('object, iframe, embed'), null, 'and not embedded as a document');
  } finally {
    harness.close();
  }
});

test('a picture the run wrote is listed even outside the chart folder', async () => {
  const harness = await mountWith({ 'plot.png': file() });
  try {
    assert.equal(harness.container.querySelectorAll('.nvch__card').length, 1);
  } finally {
    harness.close();
  }
});

test('an image that cannot be decoded is reported instead of left blank', async () => {
  const harness = await mountWith({ 'outputs/charts/broken.png': file() });
  try {
    const image = harness.container.querySelector('.nvch__card img');
    assert.ok(image, 'the card tried to draw it');
    act(() => {
      image.dispatchEvent(new window.Event('error'));
    });
    await settle();
    assert.ok((harness.container.textContent ?? '').includes('به‌عنوان تصویر خوانده نشد'));
  } finally {
    harness.close();
  }
});

test('a project with no chart says so and suggests how one is made', async () => {
  const harness = await mountWith({ 'main.py': file() });
  try {
    const text = harness.container.textContent ?? '';
    assert.ok(text.includes('هنوز نموداری در این پروژه نیست'));
    assert.ok(text.includes('outputs/charts'));
  } finally {
    harness.close();
  }
});

test('with no project open the gallery says where charts come from', () => {
  const harness = createHarness(() => jsonResponse({}));
  try {
    harness.render(<ChartsPane projectId={null} />);
    assert.ok((harness.container.textContent ?? '').includes('پروژه‌ای انتخاب نشده'));
    assert.equal(harness.calls.length, 0);
  } finally {
    harness.close();
  }
});
