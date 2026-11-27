// T06.5 front-end behaviour for the versioning experience: history tabs,
// commit rows, commit details, the comparison bar and the file diff. The markup
// is the page the server actually renders (outputs/editor-fixture.html) and the
// script is the one that ships, so a hook, a label or a state that drifts apart
// fails here rather than in the browser nobody can open.

'use strict';
const assert = require('assert');
const {boot, drain, sleep} = require('./ui-harness.js');

const results = [];
async function test(name, fn) {
  try { await fn(); results.push([true, name]); console.log('  ok  ' + name); }
  catch (error) { results.push([false, name]); console.log('  FAIL ' + name + '\n       ' + String(error.message).split('\n')[0]); }
}

const q = (h, selector) => h.root.querySelector(selector);
const qa = (h, selector) => h.root.querySelectorAll(selector);
const openVersions = h => q(h, '[data-ws-bt="versions"]').click();
const commitRows = h => qa(h, '[data-ws-commit-list] button');
const detailPayload = (id, message) => ({
  id, seq: id, revision: id + 4, message, created_at: '2026-11-20 10:05:00', author: 'مهدی', reference: 'c0ffee' + id,
  digest: 'd' + id, current: id === 2, policy: {enabled: true, plan: 'pro', limit: null},
  snapshot: {ok: true, problems: [], files: 1, bytes: 300},
  summary: {files: 1, folders: 0, bytes: 300, total: 1, shown: 1},
  entries: [{path: 'main.py', kind: 'file', bytes: 300}],
});
// The free plan answers with the same shape the workspace already knows, only
// with history switched off; nothing else about the page changes.
const freeState = () => ({
  files: {'main.py': {kind: 'file', data: Buffer.from("print('main')\n").toString('base64')}},
  revision: 5, runner_ready: true, dataset_paths: [],
  plan: {plan: 'free'}, capabilities: {terminal: false, concurrency: 1, run_per_5h: 5},
  budget: {limit: 5, used: 0, remaining: 5, reset_at: null},
  versions: {plan: 'free', enabled: false, limit: 0, days: 0}, terminal: {plan: 'free', enabled: false, full: false},
  usage: {plan: 'free', storage: {used: 2048, limit: 1048576, project_bytes: 1024, version_bytes: 0, history_bytes: 1024}, file: {count: 1, largest: 30, limit: 1048576},
    processing: {seconds: 0, duration_seconds: 2592000, failed_runs: 0, failed_seconds: 0}, runtime: {runs: 0, peak_memory_bytes: 0, cpu_millis: 0, memory_mb: 256},
    concurrency: {active: 0, limit: 1}, projects: {active: 1, archived: 0, total: 1, limit: 1}, run_budget: {limit: 5, used: 0, remaining: 5, reset_at: null}, plan_status: {read_only: false}},
  projects: {open: 1, limit: 1}, multi_file: {granted: false, limit: 1, files: 1, multi_file: false, blocked: false}, plan_status: {read_only: false},
});

(async () => {
  await test('the versions tab lists the real commits, newest first, with their own labels', async () => {
    const h = boot();
    await drain();
    openVersions(h);
    await drain();
    assert.ok(h.calls.some(c => c.url.includes('/workspace/commits?id=')), 'opening the tab asks the server for the commits');
    assert.strictEqual(q(h, '[data-ws-history-tab="commits"]').getAttribute('aria-selected'), 'true', 'the commits tab is the one selected');
    assert.strictEqual(q(h, '[data-ws-history-tab="versions"]').getAttribute('aria-selected'), 'false', 'the other tab is not selected');
    const rows = commitRows(h);
    assert.strictEqual(rows.length, 2, 'both commits are listed');
    assert.ok(rows[0].textContent.includes('مقابل'), 'the newest commit message leads its row');
    assert.ok(rows[0].textContent.includes('مهدی'), 'the creator is secondary information on the row');
    assert.ok(rows[0].textContent.includes('c0ffee2'), 'the commit reference is shown');
    assert.ok(q(h, '[data-ws-commits-status]').textContent.includes('۲'), 'the status line counts what the server returned');
  });

  await test('a commit row opens the verified detail, and back returns focus to the row', async () => {
    const h = boot();
    await drain();
    openVersions(h);
    await drain();
    const row = commitRows(h)[0];
    row.click();
    await drain();
    assert.strictEqual(q(h, '[data-ws-commit-detail]').hidden, false, 'the detail opens beside the list');
    assert.strictEqual(row.getAttribute('aria-pressed'), 'true', 'the row that was opened is marked');
    assert.strictEqual(q(h, '[data-ws-commit-title]').textContent, 'مقابل', 'the detail is titled with the commit message');
    assert.strictEqual(q(h, '[data-ws-commit-badge]').textContent, 'وضعیت فعلی', 'the badge states whether this is the current state');
    const facts = q(h, '[data-ws-commit-facts]').textContent;
    assert.ok(facts.includes('مهدی') && facts.includes('c0ffee2'), 'creator and reference are in the facts');
    assert.ok(!/\/var\/|\/storage\/|blob/i.test(facts), 'no private storage path reaches the facts');
    assert.strictEqual(q(h, '[data-ws-commit-snapshot]').dataset.state, 'ok', 'the snapshot status is the server verification result');
    assert.strictEqual(qa(h, '[data-ws-commit-entries] .ws-commit-entry').length, 2, 'the file summary lists the snapshot entries');
    q(h, '[data-ws-commit-back]').click();
    await drain();
    assert.strictEqual(q(h, '[data-ws-commit-detail]').hidden, true, 'back closes the detail');
    assert.strictEqual(h.activeElement, row, 'focus goes back to the row the reader came from');
  });

  await test('an unverified snapshot is reported as such, never as content', async () => {
    const h = boot({fetch: async url => {
      if (!/commit-detail\?/.test(url)) return undefined;
      return {body: {...detailPayload(2, 'مقابل'), snapshot: {ok: false, problems: ['missing blob'], files: 0, bytes: 0}, entries: [], summary: {files: 0, folders: 0, bytes: 0, total: 0, shown: 0}}};
    }});
    await drain();
    openVersions(h);
    await drain();
    commitRows(h)[0].click();
    await drain();
    assert.strictEqual(q(h, '[data-ws-commit-snapshot]').dataset.state, 'error', 'a failed verification is an error state');
    assert.ok(q(h, '[data-ws-commit-snapshot]').textContent.includes('در دسترس'), 'the reader is told the content is not read');
    assert.strictEqual(q(h, '[data-ws-commit-entries-title]').hidden, true, 'an empty file summary is not titled');
  });

  await test('compare from the detail puts the opened commit on the base side', async () => {
    const h = boot();
    await drain();
    openVersions(h);
    await drain();
    commitRows(h)[0].click();
    await drain();
    q(h, '[data-ws-commit-compare]').click();
    await drain();
    assert.strictEqual(q(h, '[data-ws-compare-from]').value, '2', 'the opened commit is the base');
    assert.strictEqual(q(h, '[data-ws-compare-to]').value, '1', 'the other commit is the comparison side');
    assert.strictEqual(q(h, '[data-ws-compare-go]').disabled, false, 'the compare action is available');
    assert.strictEqual(q(h, '[data-ws-compare-hint]').textContent, '', 'no hint is needed for a valid pair');
  });

  await test('a comparison shows the summary, the filters and the first changed file diff', async () => {
    const h = boot();
    await drain();
    openVersions(h);
    await drain();
    q(h, '[data-ws-compare-go]').click();
    await drain();
    assert.ok(h.calls.some(c => c.url.includes('/workspace/compare?id=')), 'the compare endpoint is called with the chosen pair');
    assert.strictEqual(q(h, '[data-ws-compare-result]').hidden, false, 'the result is shown');
    const versus = q(h, '[data-ws-compare-versus]').textContent;
    assert.ok(versus.includes('پایه') && versus.includes('مقابل'), 'both sides are named');
    assert.ok(versus.includes('قدیمی‌تر') && versus.includes('جدیدتر'), 'the reader is told which side is older');
    const summary = q(h, '[data-ws-compare-summary]').textContent;
    assert.ok(summary.includes('افزوده ۱') && summary.includes('تغییر یافته ۱'), 'the summary uses the server counts');
    const filters = qa(h, '[data-ws-compare-filters] .ws-compare__filter');
    assert.strictEqual(filters.length, 5, 'every change type has a filter');
    assert.strictEqual(filters[0].getAttribute('aria-pressed'), 'true', 'the full list is the selected filter');
    const files = qa(h, '[data-ws-compare-files] .ws-change-button');
    assert.strictEqual(files.length, 2, 'both changed files are listed');
    assert.strictEqual(files[0].getAttribute('aria-pressed'), 'true', 'the first changed file is opened for the reader');
    const lines = qa(h, '[data-ws-compare-diff] .ws-diff-line');
    assert.strictEqual(lines.length, 3, 'the diff renders every line the server returned');
    assert.deepStrictEqual(lines.map(line => line.dataset.type), ['context', 'remove', 'add'], 'line types are preserved');
    const gutters = qa(h, '[data-ws-compare-diff] .ws-diff-line:not([data-type=context])');
    assert.ok(q(h, '[data-ws-compare-diff] .ws-diff-lines') !== null, 'the diff uses the line list, not the legacy pairs');
  });

  await test('filtering the change list keeps the selected file and the reader focus', async () => {
    const h = boot();
    await drain();
    openVersions(h);
    await drain();
    q(h, '[data-ws-compare-go]').click();
    await drain();
    const added = qa(h, '[data-ws-compare-filters] .ws-compare__filter').find(b => b.textContent.startsWith('افزوده'));
    added.focus();
    added.click();
    await drain();
    assert.strictEqual(h.activeElement, qa(h, '[data-ws-compare-filters] .ws-compare__filter')[1], 'focus stays on the chosen filter');
    const files = qa(h, '[data-ws-compare-files] .ws-change-button');
    assert.strictEqual(files.length, 1, 'only the added file is listed');
    assert.ok(files[0].textContent.includes('new.py'), 'the filtered file is the added one');
    files[0].focus();
    files[0].click();
    await drain();
    const pressed = qa(h, '[data-ws-compare-files] .ws-change-button').find(b => b.getAttribute('aria-pressed') === 'true');
    assert.ok(pressed && pressed.textContent.includes('new.py'), 'the file can be selected inside a filter');
    assert.strictEqual(h.activeElement, pressed, 'the rebuilt list keeps focus on the selected file');
    const all = qa(h, '[data-ws-compare-filters] .ws-compare__filter')[0];
    all.click();
    await drain();
    const kept = qa(h, '[data-ws-compare-files] .ws-change-button').find(b => b.textContent.includes('new.py'));
    assert.strictEqual(kept.getAttribute('aria-pressed'), 'true', 'widening the filter keeps the same file selected');
  });

  await test('choosing one commit on both sides disables Compare with an explanation', async () => {
    const h = boot();
    await drain();
    openVersions(h);
    await drain();
    const from = q(h, '[data-ws-compare-from]');
    const to = q(h, '[data-ws-compare-to]');
    from.value = '2'; from.dispatch('change');
    to.value = '2'; to.dispatch('change');
    assert.strictEqual(q(h, '[data-ws-compare-go]').disabled, true, 'an identical pair cannot be compared');
    assert.ok(q(h, '[data-ws-compare-hint]').textContent.includes('دو کامیت متفاوت'), 'the reader is told why');
  });

  await test('swapping exchanges the two sides and hides the stale result', async () => {
    const h = boot();
    await drain();
    openVersions(h);
    await drain();
    q(h, '[data-ws-compare-go]').click();
    await drain();
    const before = [q(h, '[data-ws-compare-from]').value, q(h, '[data-ws-compare-to]').value];
    q(h, '[data-ws-compare-swap]').click();
    await drain();
    assert.deepStrictEqual([q(h, '[data-ws-compare-from]').value, q(h, '[data-ws-compare-to]').value], [before[1], before[0]], 'the two sides change places');
    assert.strictEqual(q(h, '[data-ws-compare-result]').hidden, true, 'a result for the old pair is not left on screen');
    assert.strictEqual(q(h, '[data-ws-compare-go]').disabled, false, 'the swapped pair can be compared');
  });

  await test('identical snapshots are stated as identical, not as an empty change list', async () => {
    const h = boot({fetch: async url => {
      if (!/\/workspace\/compare\?/.test(url)) return undefined;
      return {body: {
        from: {id: 1, seq: 1, revision: 5, reference: 'c0ffee1', message: 'پایه', created_at: '2026-11-19 09:00:00'},
        to: {id: 2, seq: 2, revision: 6, reference: 'c0ffee2', message: 'مقابل', created_at: '2026-11-20 10:05:00'},
        identical: true, summary: {added: 0, modified: 0, deleted: 0, renamed: 0, unchanged: 0, total: 0},
        directories: {added: 0, deleted: 0}, total: 0, truncated: false, policy: {enabled: true, plan: 'pro'}, files: [],
      }};
    }});
    await drain();
    openVersions(h);
    await drain();
    q(h, '[data-ws-compare-go]').click();
    await drain();
    assert.ok(q(h, '[data-ws-compare-summary]').textContent.includes('محتوای یکسانی'), 'the summary says the snapshots match');
    assert.ok(q(h, '[data-ws-compare-files]').textContent.includes('محتوای یکسانی'), 'the file list repeats it instead of showing nothing');
  });

  await test('a file whose diff is unavailable says why and shows no code', async () => {
    const h = boot({fetch: async url => {
      if (!/compare-diff\?/.test(url)) return undefined;
      return {body: {path: 'logo.png', status: 'modified', from_path: null, from_bytes: 10, to_bytes: 12, available: false, reason: 'binary',
        lines: [], truncated: false, whitespace_only: false, approximate: false}};
    }});
    await drain();
    openVersions(h);
    await drain();
    q(h, '[data-ws-compare-go]').click();
    await drain();
    assert.ok(q(h, '[data-ws-compare-file-status]').textContent.includes('دودویی'), 'the reason is explained in the reader words');
    assert.strictEqual(q(h, '[data-ws-compare-diff]').hidden, true, 'no code surface is shown for a binary file');
  });

  await test('the all-versions tab loads the stored versions and hides the commit list', async () => {
    const h = boot();
    await drain();
    openVersions(h);
    await drain();
    q(h, '[data-ws-history-tab="versions"]').click();
    await drain();
    assert.ok(h.calls.some(c => c.url.includes('/workspace/versions?id=')), 'the versions endpoint is read');
    assert.strictEqual(q(h, '[data-ws-history-commits]').hidden, true, 'the commit view gives way');
    assert.strictEqual(q(h, '[data-ws-versions-body]').hidden, false, 'the version list is shown');
    assert.strictEqual(q(h, '[data-ws-history-tab="versions"]').getAttribute('aria-selected'), 'true', 'the versions tab is selected');
    q(h, '[data-ws-history-tab="commits"]').click();
    await drain();
    assert.strictEqual(q(h, '[data-ws-history-commits]').hidden, false, 'going back shows the commit list again');
    assert.strictEqual(q(h, '[data-ws-versions-body]').hidden, true, 'and hides the version list');
  });

  await test('the refresh button reloads the visible commit list', async () => {
    const h = boot();
    await drain();
    openVersions(h);
    await drain();
    const before = h.calls.filter(c => c.url.includes('/workspace/commits?id=')).length;
    q(h, '[data-ws-versions-refresh]').click();
    await drain();
    const after = h.calls.filter(c => c.url.includes('/workspace/commits?id=')).length;
    assert.strictEqual(after, before + 1, 'the button asks the server again');
  });

  await test('a failed list load is an error state the refresh button can retry', async () => {
    let failed = false;
    const h = boot({fetch: async url => {
      if (!/\/workspace\/commits\?/.test(url) || failed) return undefined;
      failed = true;
      return {ok: false, status: 500, body: {error: 'بارگذاری تاریخچه ممکن نشد.'}};
    }});
    await drain();
    openVersions(h);
    await drain();
    const status = q(h, '[data-ws-commits-status]');
    assert.strictEqual(status.dataset.state, 'error', 'the failure is shown as an error');
    assert.strictEqual(status.textContent, 'بارگذاری تاریخچه ممکن نشد.', 'the server message is shown as-is');
    assert.strictEqual(q(h, '[data-ws-commits-body]').hidden, true, 'no half-filled list is shown');
    q(h, '[data-ws-versions-refresh]').click();
    await drain();
    assert.strictEqual(commitRows(h).length, 2, 'the retry fills the list');
    assert.strictEqual(status.dataset.state, undefined, 'the error state is cleared by a good answer');
  });

  await test('a free plan sees the Pro notice and history is never requested', async () => {
    const h = boot({fetch: async url => {
      if (!/\/workspace\/data\?/.test(url)) return undefined;
      return {body: freeState()};
    }});
    await drain();
    openVersions(h);
    await drain();
    const lock = q(h, '[data-ws-versions-locked]');
    assert.strictEqual(lock.hidden, false, 'the lock notice is shown');
    assert.strictEqual(lock.dataset.state, 'locked', 'it is in its locked state');
    assert.ok(lock.textContent.includes('پلن پرو'), 'the notice names the plan the feature belongs to');
    assert.ok(lock.textContent.includes('تاریخچهٔ نسخه‌ها'), 'it names the feature');
    assert.strictEqual(q(h, '.ws-history-tabs').hidden, true, 'tabs that lead only to the same notice are hidden');
    assert.strictEqual(q(h, '[data-ws-versions-refresh]').hidden, true, 'a refresh that cannot succeed is hidden');
    const upgrade = lock.querySelector('a');
    assert.ok(upgrade && upgrade.href === '/courses#plans', 'the existing upgrade path is offered');
    assert.strictEqual(h.calls.some(c => c.url.includes('/workspace/commits')), false, 'a locked plan does not ask for history');
  });

  await test('a server refusal of history shows the same notice as the plan itself', async () => {
    const h = boot({fetch: async url => {
      if (!/\/workspace\/commits\?/.test(url)) return undefined;
      return {ok: false, status: 403, body: {error: 'forbidden'}};
    }});
    await drain();
    openVersions(h);
    await drain();
    assert.strictEqual(q(h, '[data-ws-versions-locked]').hidden, false, 'the refusal becomes the lock notice, not a raw error');
    assert.strictEqual(q(h, '[data-ws-commits-status]').hidden, true, 'no authorization text is shown to the reader');
    assert.strictEqual(q(h, '[data-ws-compare]').hidden, true, 'the comparison bar is hidden with the list');
  });

  await test('the slower of two commit answers never paints over the newer one', async () => {
    const h = boot({fetch: async url => {
      const m = /commit-detail\?id=\d+&commit=(\d+)/.exec(url);
      if (!m) return undefined;
      const id = Number(m[1]);
      if (id === 1) await sleep(40);
      return {body: detailPayload(id, id === 1 ? 'کامیت قدیمی' : 'کامیت تازه')};
    }});
    await drain();
    openVersions(h);
    await drain();
    const rows = commitRows(h);
    rows[1].click();
    rows[0].click();
    await sleep(90);
    await drain();
    assert.strictEqual(q(h, '[data-ws-commit-title]').textContent, 'کامیت تازه', 'the newest choice is what stays on screen');
    assert.strictEqual(rows[0].getAttribute('aria-pressed'), 'true', 'only the newest row stays marked');
    assert.strictEqual(rows[1].getAttribute('aria-pressed'), 'false', 'the older row is not left marked');
  });

  await test('commit text is rendered as text, never as markup', async () => {
    const evil = '<img src=x onerror="alert(1)">';
    const h = boot({fetch: async url => {
      if (!/\/workspace\/commits\?/.test(url)) return undefined;
      return {body: {commits: [{id: 3, seq: 3, revision: 7, message: evil, created_at: '2026-11-21 10:00:00', author: 'مهدی', reference: 'c0ffee3'}], total: 1, next: null}};
    }});
    await drain();
    openVersions(h);
    await drain();
    const message = q(h, '[data-ws-commit-list] .ws-commit-message');
    assert.strictEqual(message.textContent, evil, 'the message is kept verbatim as text');
    assert.strictEqual(q(h, '[data-ws-commit-list] img'), null, 'no element is created from the message');
  });

  // ---- Restoring a commit ------------------------------------------------
  // A commit the project does not currently hold, on a plan that allows
  // restoring, is what the restore flow starts from.
  const restorable = (id, extra = {}) => ({
    ...detailPayload(id, id === 1 ? 'پایه' : 'مقابل'),
    current: false,
    policy: {enabled: true, plan: 'pro', limit: null, restore: true},
    ...extra,
  });
  const openDetail = async h => {
    await drain();
    openVersions(h);
    await drain();
    commitRows(h)[1].click();
    await drain();
  };
  const withDetail = (body, fetch) => boot({fetch: async (url, init) => {
    if (/commit-detail\?/.test(url)) return {body};
    return fetch ? fetch(url, init) : undefined;
  }});

  await test('the restore action is offered only for a commit the project does not hold', async () => {
    const h = withDetail(restorable(1));
    await openDetail(h);
    assert.strictEqual(q(h, '[data-ws-commit-restore]').disabled, false, 'a historical commit can be restored');
    assert.strictEqual(q(h, '[data-ws-commit-restore-note]').textContent, '', 'no note is needed when restore is available');
    const current = withDetail(restorable(1, {current: true}));
    await openDetail(current);
    assert.strictEqual(q(current, '[data-ws-commit-restore]').disabled, true, 'the state the project already holds is not restored again');
    assert.ok(q(current, '[data-ws-commit-restore-note]').textContent.includes('یکسان'), 'and the reader is told why');
  });

  await test('a plan without restore keeps the action disabled and says so', async () => {
    const h = withDetail(restorable(1, {policy: {enabled: true, plan: 'pro', limit: null, restore: false}}));
    await openDetail(h);
    assert.strictEqual(q(h, '[data-ws-commit-restore]').disabled, true, 'the action is not offered');
    assert.ok(q(h, '[data-ws-commit-restore-note]').textContent.includes('در پلن فعلی'), 'the note names the plan limit');
  });

  await test('the confirmation names the commit, its message, its time and what will happen', async () => {
    const h = withDetail(restorable(1));
    await openDetail(h);
    q(h, '[data-ws-commit-restore]').click();
    await drain();
    const dialog = q(h, '[data-ws-commit-restore-dialog]');
    assert.strictEqual(dialog.open, true, 'the confirmation is a real dialog');
    const facts = q(h, '[data-ws-commit-restore-facts]').textContent;
    assert.ok(facts.includes('پایه'), 'the commit message is shown as it was written');
    assert.ok(facts.includes('c0ffee1'), 'the commit reference is shown');
    assert.ok(facts.includes('پیام کامیت') && facts.includes('زمان ثبت'), 'the message and its timestamp are labelled');
    const warning = dialog.textContent;
    assert.ok(warning.includes('جایگزین می‌شوند'), 'the reader is told the current files are replaced');
    assert.ok(warning.includes('پس از این کامیت ساخته شده'), 'and that files created later are removed');
    assert.ok(warning.includes('تاریخچهٔ کامیت‌ها دست‌نخورده می‌ماند'), 'the commit history is stated to stay intact');
    assert.ok(warning.includes('کامیت جدید نمی‌سازد'), 'no commit is created by the restore');
    assert.ok(warning.includes('برگشت‌پذیر نیست'), 'the reader is told it is not casually undone');
    assert.ok(!/بازگردانی تاریخچه|rollback/i.test(warning), 'history is never described as rolled back');
  });

  await test('the plan lists the changes and the confirm button waits for it', async () => {
    const h = withDetail(restorable(1), async url => {
      if (!/restore-plan\?/.test(url)) return undefined;
      await sleep(30);
      return undefined;
    });
    await openDetail(h);
    q(h, '[data-ws-commit-restore]').click();
    await sleep(5);
    assert.strictEqual(q(h, '[data-ws-commit-restore-plan]').dataset.state, 'loading', 'the dialog says the plan is being read');
    assert.strictEqual(q(h, '[data-ws-commit-restore-confirm]').disabled, true, 'the destructive button waits for the plan');
    await drain();
    const plan = q(h, '[data-ws-commit-restore-plan]');
    assert.strictEqual(plan.dataset.state, 'ready', 'the plan replaces the loading state');
    const chips = qa(h, '[data-ws-commit-restore-plan] .ws-restore-count');
    assert.strictEqual(chips.length, 3, 'each change type that occurs has a count');
    assert.ok(chips.map(c => c.textContent).some(t => t.includes('افزوده') && t.includes('۱')), 'an addition is counted in the reader numbers');
    assert.ok(chips.map(c => c.textContent).some(t => t.includes('حذف')), 'a removal is counted');
    const entries = qa(h, '[data-ws-commit-restore-plan] .ws-restore-entry');
    assert.strictEqual(entries.length, 3, 'the changed paths are listed');
    assert.ok(entries.some(e => e.textContent.includes('old.py')), 'a file that would be removed is named');
    assert.ok(entries.some(e => e.textContent.includes('notes.txt')), 'a file that would come back is named');
    assert.strictEqual(entries[0].querySelector('.ws-restore-entry__path').dir, 'ltr', 'paths stay left-to-right');
    assert.strictEqual(q(h, '[data-ws-commit-restore-confirm]').disabled, false, 'the plan makes the confirmation available');
  });

  await test('confirming sends one request, shows a loading state and reports the server result', async () => {
    const h = withDetail(restorable(1), async (url, init) => {
      if (!/commit-restore/.test(url)) return undefined;
      await sleep(25);
      return undefined;
    });
    await openDetail(h);
    q(h, '[data-ws-commit-restore]').click();
    await drain();
    const confirm = q(h, '[data-ws-commit-restore-confirm]');
    confirm.click();
    confirm.click();
    assert.strictEqual(confirm.disabled, true, 'a second submission is blocked while the first is in flight');
    assert.strictEqual(confirm.textContent, 'در حال بازیابی…', 'the button says what is happening');
    assert.strictEqual(q(h, '[data-ws-commit-restore-result]').dataset.state, 'loading', 'no success is claimed before the server answers');
    await drain();
    const posts = h.calls.filter(c => c.url.includes('/workspace/commit-restore'));
    assert.strictEqual(posts.length, 1, 'only one restore request is sent');
    const body = posts[0].body.data;
    assert.strictEqual(body.get('commit'), '2', 'the request names the commit that was confirmed');
    assert.ok(body.get('csrf') && body.get('id') && body.get('revision'), 'the request carries the session and project fields');
    const result = q(h, '[data-ws-commit-restore-result]');
    assert.strictEqual(result.dataset.state, 'success', 'the result is the server answer');
    assert.ok(result.textContent.includes('بازیابی شد') && result.textContent.includes('c0ffee2'), 'the reader sees which commit was restored');
    assert.strictEqual(q(h, '[data-ws-commit-restore-dialog]').open, false, 'the dialog closes after success');
  });

  await test('a conflict keeps the dialog open, shows the reason and reads the project again', async () => {
    let failed = false;
    const h = withDetail(restorable(1), async url => {
      if (!/commit-restore/.test(url) || failed) return undefined;
      failed = true;
      return {ok: false, status: 409, body: {error: 'پروژه در تب دیگری تغییر کرده؛ پیش از بازیابی دوباره باز کنید.', conflict: true, revision: 7}};
    });
    await openDetail(h);
    q(h, '[data-ws-commit-restore]').click();
    await drain();
    const before = h.calls.filter(c => /workspace\/data\?/.test(c.url)).length;
    q(h, '[data-ws-commit-restore-confirm]').click();
    await drain();
    const result = q(h, '[data-ws-commit-restore-result]');
    assert.strictEqual(result.dataset.state, 'error', 'the failure is shown as an error');
    assert.ok(result.textContent.includes('بازیابی انجام نشد'), 'the reader is told the restore did not happen');
    assert.ok(result.textContent.includes('تب دیگری'), 'the server message is shown as-is');
    assert.strictEqual(q(h, '[data-ws-commit-restore-dialog]').open, true, 'the dialog stays open for a retry');
    assert.ok(h.calls.filter(c => /workspace\/data\?/.test(c.url)).length > before, 'the project is read again so the retry is based on its real state');
  });

  await test('an invalid snapshot is refused in the plan and cannot be confirmed', async () => {
    const h = withDetail(restorable(1), async url => {
      if (!/restore-plan\?/.test(url)) return undefined;
      return {ok: false, status: 422, body: {error: 'Snapshot این کامیت سالم یا قابل بازیابی نیست؛ پروژهٔ فعلی تغییری نمی‌کند.', code: 'snapshot_invalid'}};
    });
    await openDetail(h);
    q(h, '[data-ws-commit-restore]').click();
    await drain();
    const plan = q(h, '[data-ws-commit-restore-plan]');
    assert.strictEqual(plan.dataset.state, 'error', 'the plan reports the refusal');
    assert.ok(plan.textContent.includes('تغییری نمی‌کند'), 'the reader is told the project is untouched');
    assert.strictEqual(q(h, '[data-ws-commit-restore-confirm]').disabled, true, 'an unverified snapshot cannot be confirmed');
  });

  await test('a commit that was restored is marked as such, not as the current commit', async () => {
    const h = withDetail(restorable(1, {current: true, restored: {revision: 7, at: '2026-11-27 10:00:00'}}));
    await openDetail(h);
    assert.strictEqual(q(h, '[data-ws-commit-badge]').textContent, 'بازیابی‌شده از این کامیت', 'the badge names how the state got here');
    assert.ok(q(h, '[data-ws-commit-restore-note]').textContent.includes('پیش‌تر بازیابی شده'), 'and the note says a repeat changes nothing');
  });

  const passed = results.filter(r => r[0]).length;
  const failed = results.length - passed;
  console.log('\n' + passed + ' passed, ' + failed + ' failed');
  process.exitCode = failed ? 1 : 0;
})();
