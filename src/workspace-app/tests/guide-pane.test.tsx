import './setup-dom';
import { window as testWindow } from './setup-dom';
import assert from 'node:assert/strict';
import test, { after } from 'node:test';
import { GuidePane } from '../src/guide/GuidePane';
import { base64, createHarness, jsonResponse, releaseHandles, settle, waitFor } from './harness';

/**
 * The project guide.
 *
 * The panel is a reader for the catalogue entry the server sends with the
 * project. These cases prove that: every sentence it shows came from the
 * payload, a field the payload does not carry is not drawn, and a project with
 * no guide says so instead of inventing one.
 */

after(() => {
  testWindow.close();
  releaseHandles();
});

function snapshot(challenge: unknown): Record<string, unknown> {
  return {
    id: 12,
    revision: 2,
    title: 'پروژهٔ آزمون',
    files: { 'main.py': { kind: 'file', data: base64('print(1)\n') } },
    dataset_paths: [],
    plan_status: { read_only: false, must_reduce: [] },
    challenge,
  };
}

async function mountWith(challenge: unknown): Promise<ReturnType<typeof createHarness>> {
  const harness = createHarness(() => jsonResponse(snapshot(challenge)));
  harness.render(<GuidePane projectId={12} />);
  await waitFor(() => !(harness.container.textContent ?? '').includes('در حال خواندن راهنما'), 'the project to load');
  await settle();
  return harness;
}

const CHALLENGE = {
  key: 'iris-basics',
  title: 'دسته‌بندی گل‌های آیریس',
  xp: 120,
  completed: false,
  criteria: [
    { id: 'c1', order: 1, title: 'مدل آموزش داده شده باشد' },
    { id: 'c2', order: 2, title: 'دقت روی دادهٔ آزمون گزارش شود' },
  ],
  guide: {
    description: 'در این پروژه یک مدل ساده برای دسته‌بندی گل‌ها می‌سازید.',
    goal: 'آشنایی با آموزش مدل و ارزیابی آن.',
    notes: 'پیش از آموزش، داده را به دو بخش تقسیم کنید.',
    input: 'datasets/iris.csv',
    output: 'یک جدول دقت برای هر دسته',
    level: 'مقدماتی',
    minutes: 45,
    steps: ['داده را بخوانید و بررسی کنید.', 'مدل را آموزش دهید.', 'دقت را گزارش کنید.'],
    datasets: ['datasets/iris.csv'],
    prerequisites: ['آشنایی با پایتون'],
  },
};

test('the guide renders the catalogue’s own text, not a copy of it', async () => {
  const harness = await mountWith(CHALLENGE);
  try {
    const text = harness.container.textContent ?? '';
    assert.ok(text.includes('دسته‌بندی گل‌های آیریس'), 'the title');
    assert.ok(text.includes(CHALLENGE.guide.description), 'the description');
    assert.ok(text.includes(CHALLENGE.guide.goal), 'the goal');
    assert.ok(text.includes(CHALLENGE.guide.notes), 'the notes');
    assert.ok(text.includes('مدل را آموزش دهید.'), 'the second step');
    assert.ok(text.includes('دقت روی دادهٔ آزمون گزارش شود'), 'a criterion');
    assert.ok(text.includes('آشنایی با پایتون'), 'a prerequisite');
    assert.ok(text.includes('در جریان'), 'completion comes from the server flag');
  } finally {
    harness.close();
  }
});

test('a field the catalogue does not carry is not drawn', async () => {
  const { notes: _notes, ...withoutNotes } = CHALLENGE.guide;
  const harness = await mountWith({ ...CHALLENGE, guide: withoutNotes });
  try {
    const text = harness.container.textContent ?? '';
    assert.ok(text.includes(CHALLENGE.guide.goal), 'the rest is still shown');
    assert.ok(!text.includes('نکتهٔ مهم'), 'no empty notes heading');
  } finally {
    harness.close();
  }
});

test('a completed project is reported as completed, from the server’s flag', async () => {
  const harness = await mountWith({ ...CHALLENGE, completed: true });
  try {
    assert.ok((harness.container.textContent ?? '').includes('تکمیل‌شده'));
  } finally {
    harness.close();
  }
});

test('a project without a guide says so and points at the catalogue', async () => {
  const harness = await mountWith(null);
  try {
    const text = harness.container.textContent ?? '';
    assert.ok(text.includes('این پروژه راهنما ندارد'));
    const link = harness.container.querySelector('a[href="/projects"]');
    assert.ok(link, 'the invitation links to the project catalogue');
  } finally {
    harness.close();
  }
});

test('an empty guide object draws no fabricated sections', async () => {
  const harness = await mountWith({ key: 'sandbox', title: 'سندباکس', xp: 0, completed: false, criteria: [], guide: {} });
  try {
    const text = harness.container.textContent ?? '';
    assert.ok(text.includes('سندباکس'), 'the title is still shown');
    assert.ok(!text.includes('هدف'), 'no goal heading');
    assert.ok(!text.includes('مراحل'), 'no steps heading');
    assert.ok(!text.includes('معیارهای پذیرش'), 'no criteria heading');
  } finally {
    harness.close();
  }
});

test('with no project open the guide says what it belongs to', () => {
  const harness = createHarness(() => jsonResponse({}));
  try {
    harness.render(<GuidePane projectId={null} />);
    assert.ok((harness.container.textContent ?? '').includes('پروژه‌ای انتخاب نشده'));
    assert.equal(harness.calls.length, 0);
  } finally {
    harness.close();
  }
});
