// Disconnection and concurrent-operation scenarios for the workspace state
// layer. The page is the markup the server actually renders and the script is
// the shipped one, so these assert the real state transitions rather than a
// hand-written imitation of them.

'use strict';
const assert = require('assert');
const {boot, drain, sleep} = require('./ui-harness.js');

const gui = h => ({
  code: h.hook('code'), sync: h.hook('sync'), msg: h.hook('message'),
  save: h.dom.querySelector('[data-ws-action="save"]'),
  reload: h.dom.querySelector('[data-ws-action="reload"]'),
  text: node => node.textContent,
});
const results = [];
async function test(name, fn) {
  try { await fn(); results.push(true); console.log('  ok  ' + name); }
  catch (error) { results.push(false); console.log('  FAIL ' + name + '\n       ' + String(error.message).split('\n')[0]); }
}

(async () => {
  await test('a load with no connection is reported as offline, not as an empty project', async () => {
    const h = boot({fetch: url => url.includes('/workspace/data') ? {reject: true} : null});
    const g = gui(h);
    await drain(); await sleep(20); await drain();
    assert.strictEqual(h.root.dataset.wsConnection, 'offline', 'connection marked offline');
    assert.strictEqual(g.sync.dataset.state, 'offline', 'sync line reports the lost connection');
    assert.ok(/ارتباط|اتصال/.test(g.text(g.msg)), 'the message explains the connection');
    assert.ok(!/Failed to fetch/.test(g.text(g.msg)), 'no raw browser error reaches the user');
    assert.ok(g.save.disabled, 'controls stay disabled with no server copy');
  });

  await test('a save over a dead connection keeps the unsaved buffer', async () => {
    let saving = false;
    const h = boot({fetch: url => { if (url.includes('/workspace/save')) { saving = true; return {reject: true}; } return null; }});
    const g = gui(h);
    await drain();
    g.code.value = "print('edited')\n";
    g.code.dispatch('input');
    assert.strictEqual(g.sync.dataset.state, 'dirty', 'an edit marks the buffer unsaved');
    g.save.disabled = false;
    g.save.click();
    await drain();
    assert.ok(saving, 'the save was attempted');
    assert.strictEqual(g.sync.dataset.state, 'offline', 'the failed save is reported as a connection problem');
    assert.strictEqual(g.code.value, "print('edited')\n", 'the typed buffer is untouched');
    assert.ok(/محفوظ|ذخیره‌نشده/.test(g.text(g.sync)), 'the line tells the user the work is kept');
  });

  await test('reconnection resumes without overwriting unsaved work', async () => {
    let dataLoads = 0;
    const h = boot({fetch: url => { if (url.includes('/workspace/data')) dataLoads++; return null; }});
    const g = gui(h);
    await drain();
    const before = dataLoads;
    g.code.value = "print('mine')\n";
    g.code.dispatch('input');
    for (const fn of h.windowListeners.online || []) fn();
    await drain();
    assert.strictEqual(dataLoads, before, 'coming back online does not reload the server copy');
    assert.strictEqual(g.code.value, "print('mine')\n", 'the unsaved buffer survives reconnection');
    assert.strictEqual(g.sync.dataset.state, 'dirty', 'the line still says the work is unsaved');
    assert.strictEqual(h.root.dataset.wsConnection, 'online', 'the connection flag is back online');
  });

  await test('a version conflict names the server revision and keeps the buffer', async () => {
    const h = boot({fetch: url => url.includes('/workspace/save')
      ? {ok: false, status: 409, body: {error: 'نسخه تغییر کرده است', conflict: true, revision: 9}}
      : null});
    const g = gui(h);
    await drain();
    g.code.value = "print('stale')\n";
    g.code.dispatch('input');
    g.save.disabled = false;
    g.save.click();
    await drain();
    assert.strictEqual(g.sync.dataset.state, 'conflict', 'the line reports a version conflict');
    assert.ok(g.text(g.msg).includes('۹'), 'the message names the revision the server holds');
    assert.ok(g.text(g.msg).includes('نسخه تغییر کرده است'), 'the backend message is shown as sent');
    assert.strictEqual(g.code.value, "print('stale')\n", 'the local buffer is kept');
  });

  await test('a confirmed reload actually reloads the server copy', async () => {
    let dataLoads = 0;
    const h = boot({fetch: url => { if (url.includes('/workspace/data')) dataLoads++; return null; }});
    const g = gui(h);
    await drain();
    const before = dataLoads;
    g.code.value = "print('discard me')\n";
    g.code.dispatch('input');
    g.reload.disabled = false;
    g.reload.click();
    await drain();
    // Destructive actions confirm through the page's own dialog now, not the
    // browser's; the server copy loads only after its button is pressed.
    assert.strictEqual(dataLoads, before, 'nothing is reloaded before the confirmation');
    h.dom.querySelector('[data-ws-confirm-ok]').dispatch('click');
    await drain();
    assert.strictEqual(dataLoads, before + 1, 'the confirmed reload fetched the server copy');
    assert.strictEqual(g.code.value, "print('main')\n", 'the editor shows the server copy');
  });

  await test('an expired session is named, not reported as a rejected save', async () => {
    const h = boot({fetch: url => url.includes('/workspace/save')
      ? {ok: false, status: 403, type: 'text/html', body: {}}
      : null});
    const g = gui(h);
    await drain();
    g.code.value = "print('keep')\n";
    g.code.dispatch('input');
    g.save.disabled = false;
    g.save.click();
    await drain();
    assert.ok(/نشست/.test(g.text(g.msg)), 'an expired session is named');
    assert.strictEqual(g.code.value, "print('keep')\n", 'the buffer is kept through the failed save');
  });

  await test('overlapping save clicks collapse into one request', async () => {
    const h = boot();
    const g = gui(h);
    await drain();
    const before = h.calls.filter(c => c.url.includes('/workspace/save')).length;
    g.code.value = "print('once')\n";
    g.code.dispatch('input');
    g.save.disabled = false;
    g.save.click(); g.save.click(); g.save.click();
    await drain();
    const after = h.calls.filter(c => c.url.includes('/workspace/save')).length;
    assert.strictEqual(after - before, 1, 'overlapping save clicks collapse into one request');
  });

  await test('closing the last tab of a dirty file asks before discarding', async () => {
    const h = boot();
    const g = gui(h);
    await drain();
    g.code.value = "print('unsaved')\n";
    g.code.dispatch('input');
    const close = h.dom.querySelector('.ws-filetab__close');
    assert.ok(close, 'the open file has a close control');
    close.click();
    await drain();
    const dialog = h.dom.querySelector('[data-ws-confirm-dialog]');
    assert.ok(dialog && dialog.open, 'the discard is confirmed first');
    assert.ok(g.text(dialog.querySelector('[data-ws-confirm-body]')).includes('کنار گذاشته'), 'the dialog says what is at risk');
    h.dom.querySelector('[data-ws-confirm-cancel]').dispatch('click');
    await drain();
    assert.strictEqual(g.code.value, "print('unsaved')\n", 'declining the confirmation keeps the buffer');
    assert.ok(h.dom.querySelector('.ws-filetab__close'), 'declining keeps the tab open');
  });

  const failed = results.filter(ok => !ok).length;
  console.log(failed ? '\n' + failed + ' FAILED' : '\nALL DISCONNECTION CASES PASSED');
  process.exit(failed ? 1 : 0);
})().catch(error => { console.error('FAIL: ' + error.message); process.exit(1); });
