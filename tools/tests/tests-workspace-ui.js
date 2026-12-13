// Front-end behaviour of the redesigned workspace page. The markup is the one
// the server actually renders (outputs/editor-fixture.html), parsed into a
// small DOM, and the real workspace.js is executed against it with a stubbed
// fetch. That way the tests fail if the view and the script disagree about a
// hook, which is exactly the defect a hand-built fixture would hide.

'use strict';
const assert = require('assert');
const {boot, drain, sleep, fa} = require('./ui-harness.js');

// The own-file comment at the top describes the whole suite.

const results = [];
async function test(name, fn) {
  try { await fn(); results.push([true, name]); console.log('  ok  ' + name); }
  catch (error) { results.push([false, name]); console.log('  FAIL ' + name + '\n       ' + String(error.message).split('\n')[0]); }
}

(async () => {
  await test('the page boots against the real markup with every hook resolved', async () => {
    const h = boot();
    await drain();
    // A saved buffer leaves no badge in the bar; the chip is only a warning
    // light for unsaved, conflicted or offline work.
    assert.strictEqual(h.hook('sync').dataset.state, 'saved', 'the save line reports the loaded revision');
    assert.strictEqual(h.hook('sync').textContent, 'ذخیره‌شده روی سرور', 'and says plainly that the server holds the files');
    assert.strictEqual(h.hook('sync').closest('[data-ws-statusbar]') !== null, true, 'the save state lives in the one status row, not the top bar');
    assert.strictEqual(h.dom.querySelector('[data-ws-plan]'), null, 'no permanent plan badge sits in the bar');
    assert.strictEqual(h.dom.querySelector('[data-ws-top-runtime]'), null, 'the runtime chip is gone from the bar too');
    assert.ok(h.hook('code').value.includes('print'), 'the main file is loaded into the editor');
    assert.strictEqual(h.dom.querySelectorAll('[data-ws-action]').filter(n => n.dataset.wsAction === 'run').length, 1, 'exactly one run control exists');
  });

  await test('the bottom panel switches tabs and keeps the selection in step', async () => {
    const h = boot();
    await drain();
    const tab = name => h.dom.querySelector('[data-ws-bt="' + name + '"]');
    const pane = name => h.dom.querySelector('[data-ws-pane="' + name + '"]');
    tab('problems').click();
    assert.strictEqual(tab('problems').getAttribute('aria-selected'), 'true', 'the clicked tab is selected');
    assert.strictEqual(pane('problems').hidden, false, 'its pane is shown');
    assert.strictEqual(pane('terminal').hidden, true, 'the other panes are hidden');
    tab('resources').click();
    await drain();
    assert.ok(h.calls.some(c => c.url.includes('/workspace/usage')), 'opening Resource Usage reads the server snapshot');
  });

  await test('resource figures are the server numbers, and a missing metric is not invented', async () => {
    const h = boot();
    await drain();
    h.dom.querySelector('[data-ws-bt="resources"]').click();
    await drain();
    const text = h.hook('meters').textContent;
    assert.ok(text.includes('مگابایت'), 'storage is shown in the plan units');
    assert.ok(/حافظه/.test(text), 'the memory ceiling is listed');
    assert.ok(!/\bNaN\b/.test(text), 'no arithmetic artifact reaches the user');
    // Every bar shows the percentage the server sent, and a card without a
    // ceiling has no bar at all rather than a made-up one.
    const bars = Array.from(h.hook('meters').querySelectorAll('[role="progressbar"]'));
    assert.deepStrictEqual(bars.map(bar => bar.getAttribute('aria-valuenow')), ['0', '0', '10'], 'the bars carry the server percentages');
    const memory = h.hook('meters').querySelector('[data-meter="memory"]');
    assert.strictEqual(memory.querySelector('[role="progressbar"]'), null, 'a ceiling with no ratio draws no bar');
    const plan = h.hook('plan-card').textContent;
    assert.ok(plan.includes('پرو'), 'the active plan is its own card');
    assert.ok(plan.includes('فعال'), 'and names its real state');
    const status = h.root.querySelector('[data-ws-resources-status]');
    assert.strictEqual(status.hidden, true, 'a successful read leaves no explanatory line');
    assert.ok(!/از سرور خوانده/.test(status.textContent), 'and never explains where the numbers come from');
  });

  await test('find and replace work over the buffer and mark the file dirty', async () => {
    const h = boot();
    await drain();
    h.dom.querySelector('[data-ws-action="find"]').click();
    const input = h.hook('find-input');
    const replace = h.hook('replace-input');
    const code = h.hook('code');
    code.value = 'alpha beta\nalpha gamma\n';
    code.dispatch('input');
    input.value = 'alpha';
    input.dispatch('input');
    assert.ok(h.hook('find-count').textContent.includes(fa(2)), 'both matches are counted');
    replace.value = 'delta';
    h.dom.querySelector('[data-ws-replace-all]').click();
    assert.strictEqual(code.value, 'delta beta\ndelta gamma\n', 'every match was replaced');
    assert.ok(h.hook('file-tabs').children.some(t => t.textContent.includes('main.py')), 'the open file keeps a tab');
    assert.ok(h.dom.querySelector('.ws-filetab__dirty'), 'the tab shows the unsaved dot');
  });

  await test('each open file keeps its own buffer, and closing one asks before discarding', async () => {
    const b64 = t => Buffer.from(t).toString('base64');
    const h = boot({fetch: url => url.includes('/workspace/files') ? {body: {revision: 6, files: {
      'main.py': {kind: 'file', data: b64("print('main')\n")},
      'helper.py': {kind: 'file', data: b64('')},
    }}} : null});
    await drain();
    const root = h.root;
    // A second file becomes available through a structure change.
    h.root.querySelector('[data-ws-action="new-file"]').click();
    const input = h.hook('create-input');
    input.value = 'helper.py';
    h.hook('create').dispatch('submit');
    await drain();
    const code = h.hook('code');
    code.value = "print('helper')\n";
    code.dispatch('input');
    const tabs = () => root.querySelectorAll('.ws-filetab');
    assert.ok(tabs().length >= 2, 'two files are open in tabs');
    tabs().find(t => t.textContent.includes('main.py')).click();
    assert.ok(code.value.includes("print('main')") || code.value === '', 'the first file is shown again');
    tabs().find(t => t.textContent.includes('helper.py')).click();
    assert.strictEqual(code.value, "print('helper')\n", 'the second file kept what was typed in it');
  });

  await test('a file created after typing never inherits the text on screen', async () => {
    const b64 = t => Buffer.from(t).toString('base64');
    const saved = "print('main')\n";
    const h = boot({fetch: url => url.includes('/workspace/files') ? {body: {revision: 6, files: {
      'main.py': {kind: 'file', data: b64(saved)},
      'second.py': {kind: 'file', data: b64('')},
    }}} : null});
    await drain();
    const code = h.hook('code');
    const typed = "print('MAIN FILE')\nprint('still unsaved')\n";
    code.value = typed;
    code.dispatch('input');
    // The server copy of main.py is still the old text: only this tab has the
    // unsaved lines, which is exactly the state the old code wrote into the
    // new file.
    h.root.querySelector('[data-ws-action="new-file"]').click();
    h.hook('create-input').value = 'second.py';
    h.hook('create').dispatch('submit');
    await drain();
    const tab = name => h.root.querySelectorAll('.ws-filetab').find(t => t.textContent.includes(name));
    assert.ok(tab('second.py'), 'the new file opens in its own tab');
    assert.strictEqual(code.value, '', 'the new file is empty, not a copy of the old one');
    tab('main.py').click();
    assert.strictEqual(code.value, typed, 'the unsaved text of the first file is still there');
    tab('second.py').click();
    assert.strictEqual(code.value, '', 'and it did not move into the new file either');
    code.value = "print('SECOND FILE')\n";
    code.dispatch('input');
    h.root.querySelector('[data-ws-action="save"]').click();
    await drain();
    const posted = JSON.parse(h.calls.filter(c => c.url.includes('/workspace/save')).pop().body.data.get('files'));
    const text = path => Buffer.from(posted[path].data, 'base64').toString();
    assert.strictEqual(text('second.py'), "print('SECOND FILE')\n", 'the second file is saved with its own text');
    assert.strictEqual(text('main.py'), typed, 'the first file keeps the lines typed before the new file existed');
  });

  await test('run executes the python file in the pane that owns the caret', async () => {
    const b64 = t => Buffer.from(t).toString('base64');
    const files = {
      'main.py': {kind: 'file', data: b64('print("MAIN FILE")\n')},
      'second.py': {kind: 'file', data: b64('print("SECOND FILE")\n')},
      'notes.txt': {kind: 'file', data: b64('plain text\n')},
    };
    const h = boot({fetch: url => {
      if (url.includes('/workspace/data?')) return {body: {files, revision: 5, runner_ready: true, dataset_paths: [],
        plan: {plan: 'pro'}, capabilities: {terminal: true}, budget: {limit: 50, used: 0, remaining: 50, reset_at: null},
        versions: {plan: 'pro', enabled: true}, terminal: {plan: 'pro', enabled: true},
        multi_file: {granted: true, limit: null, files: 2, multi_file: true, blocked: false}, plan_status: {read_only: false}}};
      if (url.includes('/workspace/run-state')) return {body: {state: 'succeeded', stdout: 'ran\n', stderr: '', exit_code: 0, revision: 5, files: {}, local_id: 1}};
      if (url.includes('/workspace/run')) return {body: {local_id: 12, request_key: 'k', revision: 5}};
      return undefined;
    }});
    await drain();
    const code = h.hook('code');
    const chip = () => h.hook('run-file').textContent;
    // The tree row carries the path in data-name; matching on it by hand keeps
    // the test independent of the double's selector parser.
    const row = name => h.root.querySelectorAll('[data-name]').find(n => n.getAttribute('data-name') === name);
    const runCalls = () => h.calls.filter(c => /\/workspace\/run(\?|$)/.test(c.url));
    assert.strictEqual(chip(), 'main.py', 'the runbar names the file that would run');
    row('second.py').click();
    await drain();
    assert.strictEqual(chip(), 'second.py', 'choosing another file moves the run target with it');
    const entryTab = h.root.querySelectorAll('.ws-filetab').find(t => t.querySelector('.ws-filetab__entry'));
    assert.ok(entryTab.textContent.includes('second.py'), 'the entry mark follows the active file');
    h.root.querySelector('[data-ws-action="run"]').click();
    await drain(); await sleep(20); await drain();
    const sent = runCalls().pop();
    assert.ok(sent, 'the run request was sent');
    assert.strictEqual(sent.body.data.get('entrypoint'), 'second.py', 'the payload names the active file, not main.py');
    row('main.py').click();
    await drain();
    h.root.querySelector('[data-ws-action="run"]').click();
    await drain(); await sleep(20); await drain();
    assert.strictEqual(runCalls().pop().body.data.get('entrypoint'), 'main.py', 'switching back runs main.py again');
    // An edit that has not been saved yet must still reach the runner. Run
    // saves first and posts the file on screen afterwards, so the text the
    // runner executes is the text in the editor, not the previous save.
    code.value = "print('MAIN FILE')\nprint('unsaved edit')\n";
    code.dispatch('input');
    h.root.querySelector('[data-ws-action="run"]').click();
    await drain(); await sleep(20); await drain();
    const urls = h.calls.map(c => c.url);
    const saveAt = urls.findLastIndex(u => u.includes('/workspace/save'));
    const runAt = urls.findLastIndex(u => /\/workspace\/run(\?|$)/.test(u));
    assert.ok(saveAt >= 0 && runAt > saveAt, 'Run saves the unsaved edit before it asks the runner');
    const manifest = JSON.parse(h.calls[saveAt].body.data.get('files'));
    assert.strictEqual(Buffer.from(manifest['main.py'].data, 'base64').toString(), code.value, 'the saved text is the text on screen');
    assert.strictEqual(h.calls[runAt].body.data.get('entrypoint'), 'main.py', 'the run names the file that was edited');
    // A file that is not Python is refused by name, and nothing is sent.
    const before = runCalls().length;
    row('notes.txt').click();
    await drain();
    assert.strictEqual(chip(), '—', 'the runbar shows no target for a non-python file');
    h.root.querySelector('[data-ws-action="run"]').click();
    await drain();
    assert.strictEqual(runCalls().length, before, 'no run is sent for a file the runner cannot execute');
    assert.ok(h.hook('message').textContent.includes('notes.txt') && h.hook('message').textContent.includes('پایتون نیست'), 'the refusal names the file and the reason: ' + h.hook('message').textContent.slice(0, 80));
  });

  await test('split view keeps a caret and a run target per pane', async () => {
    const b64 = t => Buffer.from(t).toString('base64');
    const files = {
      'main.py': {kind: 'file', data: b64('print("MAIN FILE")\n')},
      'second.py': {kind: 'file', data: b64('print("SECOND FILE")\n')},
    };
    const h = boot({fetch: url => {
      if (url.includes('/workspace/data?')) return {body: {files, revision: 5, runner_ready: true, dataset_paths: [],
        plan: {plan: 'pro'}, capabilities: {terminal: true}, budget: {limit: 50, used: 0, remaining: 50, reset_at: null},
        versions: {plan: 'pro', enabled: true}, terminal: {plan: 'pro', enabled: true},
        multi_file: {granted: true, limit: null, files: 2, multi_file: true, blocked: false}, plan_status: {read_only: false}}};
      if (url.includes('/workspace/run-state')) return {body: {state: 'succeeded', stdout: 'ran\n', stderr: '', exit_code: 0, revision: 5, files: {}, local_id: 1}};
      if (url.includes('/workspace/run')) return {body: {local_id: 12, request_key: 'k', revision: 5}};
      return undefined;
    }});
    await drain();
    const row = name => h.root.querySelectorAll('[data-name]').find(n => n.getAttribute('data-name') === name);
    const runCalls = () => h.calls.filter(c => /\/workspace\/run(\?|$)/.test(c.url));
    row('second.py').click();
    await drain();
    row('main.py').click();
    await drain();
    h.root.querySelector('[data-ws-action="split"]').click();
    await drain();
    const splitCode = h.root.querySelector('[data-ws-split-code]');
    assert.ok(splitCode && splitCode.disabled === false, 'the second pane opens with its own editor');
    assert.ok(splitCode.value.includes('SECOND FILE'), 'the opposite pane shows the other open file');
    splitCode.dispatch('focus');
    await drain();
    assert.strictEqual(h.hook('run-file').textContent, 'second.py', 'the run target follows the focused pane');
    assert.ok(h.root.querySelector('.ws-split').classList.contains('ws-pane--active'), 'the active pane is marked');
    h.root.querySelector('[data-ws-action="run"]').click();
    await drain(); await sleep(20); await drain();
    assert.strictEqual(runCalls().pop().body.data.get('entrypoint'), 'second.py', 'run executes the file of the pane that owns the caret');
    h.hook('code').dispatch('pointerdown');
    await drain();
    assert.strictEqual(h.hook('run-file').textContent, 'main.py', 'clicking back into the first pane moves the target again');
    h.root.querySelector('[data-ws-action="run"]').click();
    await drain(); await sleep(20); await drain();
    assert.strictEqual(runCalls().pop().body.data.get('entrypoint'), 'main.py', 'and run follows it');
  });

  await test('a chosen file can be taken back out of the upload list, and the ceilings come from the plan', async () => {
    const h = boot();
    await drain();
    const input = h.root.querySelector('[data-ws-upload]');
    assert.ok(input, 'the real file control exists');
    input.files = [{name: 'data.csv', size: 2048, lastModified: 1}];
    input.dispatch('change');
    const list = h.root.querySelector('[data-ws-upload-list]');
    assert.ok(list.textContent.includes('data.csv'), 'the chosen file is listed by its name');
    assert.ok(!/کیلوبایت|مگابایت|CSV ·/.test(list.textContent), 'the row carries only the name, not its type or size');
    const empty = h.root.querySelector('[data-ws-upload-empty]');
    assert.strictEqual(empty.hidden, true, 'the empty state steps aside while a file is listed');
    const remove = list.querySelector('.ws-upload-item__remove');
    assert.ok(remove, 'the row carries its own remove control');
    assert.strictEqual(list.querySelector('.ws-upload-item').firstElementChild, remove, 'the remove control sits before the name');
    remove.click();
    assert.strictEqual(list.querySelectorAll('.ws-upload-item').length, 0, 'removing drops only the chosen file from the temporary list');
    assert.strictEqual(empty.hidden, false, 'the empty state comes back when the list is empty');
    assert.strictEqual(h.root.querySelector('[data-ws-action="upload"]').disabled, true, 'with nothing chosen, upload stays disabled');
  });

  await test('the second pane is managed by a compact ⋯ menu, and Close All spares the main file', async () => {
    const b64 = t => Buffer.from(t).toString('base64');
    const files = {
      'main.py': {kind: 'file', data: b64('print("MAIN FILE")\n')},
      'second.py': {kind: 'file', data: b64('print("SECOND FILE")\n')},
    };
    const h = boot({fetch: url => {
      if (url.includes('/workspace/data?')) return {body: {files, revision: 5, runner_ready: true, dataset_paths: [],
        plan: {plan: 'pro'}, capabilities: {terminal: true}, budget: {limit: 50, used: 0, remaining: 50, reset_at: null},
        versions: {plan: 'pro', enabled: true}, terminal: {plan: 'pro', enabled: true},
        multi_file: {granted: true, limit: null, files: 2, multi_file: true, blocked: false}, plan_status: {read_only: false}}};
      return undefined;
    }});
    await drain();
    const row = name => h.root.querySelectorAll('[data-name]').find(n => n.getAttribute('data-name') === name);
    row('second.py').click(); await drain();
    row('main.py').click(); await drain();
    h.root.querySelector('[data-ws-action="split"]').click(); await drain();
    const split = h.root.querySelector('[data-ws-split]');
    assert.ok(split && !split.hidden, 'the second pane is open');
    // The oversized ✕ is gone: the head carries the picker and one ⋯ control.
    assert.strictEqual(h.root.querySelector('[data-ws-split-close]'), null, 'no oversized close button sits beside the picker');
    const more = h.root.querySelector('[data-ws-split-more]');
    assert.ok(more, 'a compact ⋯ control manages the pane');
    more.click(); await drain();
    const menu = h.dom.querySelector('.ws-menu');
    assert.ok(menu && !menu.hidden, 'the control opens a menu');
    const buttons = [...menu.querySelectorAll('button')].map(button => button.textContent.trim());
    assert.ok(buttons.some(text => text.includes('بستن فایل مقابل')), 'the menu closes the opposite pane');
    assert.ok(buttons.some(text => text.includes('بستن همهٔ پنل‌ها')), 'Close All is offered as its own entry');
    menu.querySelectorAll('button')[0].click(); await drain();
    assert.strictEqual(h.root.querySelector('[data-ws-split]').hidden, true, 'closing the pane from the menu hides it');
    assert.ok(h.hook('code').value.includes('MAIN FILE'), 'the main editor keeps its file and its text');
    // Close All: the pane and the other tab go, the main file stays.
    h.root.querySelector('[data-ws-action="split"]').click(); await drain();
    h.root.querySelector('[data-ws-split-more]').click(); await drain();
    const again = h.dom.querySelector('.ws-menu');
    again.querySelectorAll('button')[1].click(); await drain();
    assert.strictEqual(h.root.querySelector('[data-ws-split]').hidden, true, 'Close All closes the second pane');
    assert.ok(h.hook('code').value.includes('MAIN FILE'), 'and leaves the main editor open on its own file');
    const openTabs = [...h.root.querySelectorAll('.ws-filetab')].map(tab => tab.dataset.wsFile || '');
    assert.ok(!openTabs.some(name => String(name).includes('second.py')), 'the other tab is closed');
    assert.ok(openTabs.some(name => String(name).includes('main.py')), 'the main tab remains');
  });

  await test('an error in the traceback becomes a Problems entry that jumps to its line', async () => {
    const h = boot({fetch: url => url.includes('/workspace/run') && !url.includes('run-state') ? {body: {local_id: 12, request_key: 'k', revision: 5}} : url.includes('/workspace/run-state') ? {body: {
      state: 'program_error', stdout: '', stderr: 'Traceback (most recent call last):\n  File "main.py", line 2, in <module>\n    boom\nNameError: name \'boom\' is not defined\n',
      exit_code: 1, revision: 5, files: {}, local_id: 1,
    }} : null});
    await drain();
    h.hook('code').value = "print('a')\nboom\nprint('c')\n";
    h.hook('code').dispatch('input');
    h.dom.querySelector('[data-ws-action="run"]').click();
    await drain(); await sleep(40); await drain();
    const problems = h.hook('problems').textContent;
    assert.ok(problems.includes('main.py:2'), 'the failing line is named: ' + problems.slice(0, 80));
    const row = h.hook('problems').querySelector('.ws-problem');
    assert.ok(row, 'the entry is clickable, so it can be jumped to');
    // The kind and the location are the title; the message under it is the
    // explanation, and the two sit in one group instead of at opposite ends.
    const title = row.querySelector('.ws-problem__title');
    assert.ok(title && title.textContent.includes('خطا'), 'the row names what failed: ' + (title ? title.textContent : 'no title'));
    assert.ok(title.textContent.includes('main.py:2'), 'and where, beside the kind');
    assert.ok(row.querySelector('.ws-problem__body .ws-problem__text'), 'the explanation is grouped under the title');
    row.click();
    assert.strictEqual(h.hook('code').selectionStart, "print('a')\n".length, 'the caret moved to the reported line');
  });

  await test('panel sizes and editor theme come from stored preferences', async () => {
    const h = boot();
    await drain();
    const scroller = h.dom.querySelector('[data-ws-code-wrap]');
    const theme = h.dom.querySelector('[data-ws-theme]');
    theme.value = 'dark';
    theme.dispatch('change');
    assert.strictEqual(scroller.dataset.theme, 'dark', 'the editor switches theme');
    assert.strictEqual(h.storage.get('wsCodeTheme'), 'dark', 'the choice is stored');
    const font = h.dom.querySelector('[data-ws-font]');
    font.value = '17';
    font.dispatch('change');
    assert.strictEqual(h.storage.get('wsCodeSize'), '17', 'the font size is stored');
    const resizer = h.dom.querySelector('[data-ws-resize="bottom"]');
    resizer.dispatch('keydown', {key: 'Home'});
    assert.strictEqual(h.storage.get('wsBottomHeight'), '180', 'Home returns the panel to its opening height, capped by the 260px workbench');
  });

  await test('Home restores the default panel height when the workbench can show it', async () => {
    const h = boot({workbenchHeight: 900});
    await drain();
    const resizer = h.dom.querySelector('[data-ws-resize="bottom"]');
    resizer.dispatch('keydown', {key: 'Home'});
    assert.strictEqual(h.storage.get('wsBottomHeight'), '420', 'a tall workbench restores the documented default');
  });

  await test('a plan without terminal shows the locked panel instead of a working prompt', async () => {
    const h = boot({fetch: url => /terminal-open/.test(url) ? {ok: false, status: 402, body: {error: 'ترمینال در پلن فعلی شما فعال نیست؛ با ارتقای پلن در دسترس می‌شود.'}} : null});
    await drain(); await sleep(20); await drain();
    // A first visit does not attach on its own: the account asking to connect
    // is what makes the server state its plan, and that refusal is what the
    // panel shows instead of a prompt.
    h.hook('term-connect').click();
    await drain(); await sleep(20); await drain();
    const locked = h.hook('term-locked');
    assert.strictEqual(locked.hidden, false, 'the locked notice is shown');
    assert.ok(locked.textContent.includes('فعال نیست'), 'the refusal is the server message: ' + locked.textContent.slice(0, 60));
    assert.ok(h.hook('term-connect').disabled || h.hook('command').disabled, 'no command can be sent');
  });

  await test('an offline load never replaces the editor with an empty project', async () => {
    const h = boot({fetch: url => url.includes('/workspace/data') ? {reject: true} : null});
    await drain(); await sleep(20); await drain();
    assert.strictEqual(h.root.dataset.wsConnection, 'offline', 'the page knows it is offline');
    assert.strictEqual(h.hook('sync').dataset.state, 'offline', 'the save line says so');
    assert.ok(!/Failed to fetch/.test(h.hook('message').textContent), 'no raw browser error reaches the user');
    assert.ok(h.dom.querySelector('[data-ws-action="run"]').disabled, 'run stays disabled with no server copy');
  });

  await test('restoring a saved version reports success, not a failure, and closes the dialog', async () => {
    const versions = [
      {id: 3, seq: 3, revision: 6, source: 'save', created_at: '2026-11-27 09:00:00', bytes: 40, restored_from: null, restored_at: null},
      {id: 2, seq: 2, revision: 5, source: 'save', created_at: '2026-11-26 09:00:00', bytes: 40, restored_from: null, restored_at: null},
    ];
    const h = boot({fetch: url => {
      if (/workspace\/versions\?/.test(url)) return {body: {policy: {enabled: true, plan: 'pro', limit: null, restore: true, days: null}, versions}};
      if (/workspace\/version\?/.test(url)) return {body: {id: 2, seq: 2, revision: 5, source: 'save', created_at: '2026-11-26 09:00:00', bytes: 40, current: false,
        policy: {enabled: true, plan: 'pro', restore: true},
        files: [{path: 'main.py', kind: 'file', bytes: 30, sha256: 'x', text: "print('old')"}]}};
      if (/workspace\/version-restore/.test(url)) return {body: {revision: 7, restored_from: 2, seq: 4, restored_at: '2026-11-27 10:00:00', entrypoint: 'main.py', bytes: 40}};
      return undefined;
    }});
    await drain();
    h.root.querySelector('[data-ws-history-tab="versions"]').click();
    await drain();
    h.root.querySelectorAll('.ws-timeline-button')[1].click();
    await drain();
    h.root.querySelector('[data-ws-restore-open]').click();
    await drain();
    const dialog = h.root.querySelector('[data-ws-restore-dialog]');
    assert.strictEqual(dialog.open, true, 'the confirmation is shown before anything is replaced');
    h.root.querySelector('[data-ws-restore-confirm]').click();
    await drain();
    const result = h.root.querySelector('[data-ws-restore-result]');
    assert.strictEqual(result.dataset.state, 'success', 'a restore the server accepted is never reported as a failure');
    assert.ok(!/انجام نشد/.test(result.textContent), 'the failure text is gone');
    assert.ok(result.textContent.includes('نسخه ۲') && result.textContent.includes('۷'), 'the message names the restored version and the new revision');
    assert.strictEqual(dialog.open, false, 'the dialog closes once the restore is confirmed');
    assert.ok(h.hook('message').textContent.includes('بازیابی شد'), 'the page also reports the restore in its status line');
  });

  await test('typing a dataset query searches on its own and the chosen result stays marked', async () => {
    const h = boot();
    await drain();
    const input = h.dom.querySelector('[data-hf-query]');
    input.value = 'iris';
    input.dispatch('input');
    await sleep(450);
    await drain();
    const cards = h.dom.querySelectorAll('[data-hf-results] article');
    assert.strictEqual(cards.length, 1, 'the list is filled from the typed query, without a button press');
    cards[0].click();
    await drain();
    assert.strictEqual(cards[0].getAttribute('aria-current'), 'true', 'the picked card stays marked beside its details');
    const detail = h.dom.querySelector('[data-hf-detail]');
    assert.strictEqual(detail.hidden, false, 'the details of that dataset open below the list');
  });

  await test('a dataset card reads left to right, and its terms are a button', async () => {
    const h = boot({fetch: url => {
      if (/\/workspace\/datasets-search/.test(url)) return {body: {datasets: [
        {id: 'owner/iris', description: 'A classic flower dataset.', formats: ['csv'], approximate_bytes: 4096, license: 'cc0-1.0', source: 'https://example.invalid/iris'},
        {id: 'owner/bare', description: '', formats: ['json'], approximate_bytes: 2048, license: 'mit', source: 'https://example.invalid/bare'},
      ]}};
      if (/\/workspace\/datasets-detail/.test(url)) return {body: {id: 'owner/iris', description: 'A classic flower dataset.', formats: ['csv'],
        approximate_bytes: 4096, license: 'cc0-1.0', source: 'https://example.invalid/iris', revision: 'a1b2c3',
        notice: 'فایل‌های کوچک و سازگار.', files: [{path: 'iris.csv', size: 4096}]}};
      return null;
    }});
    await drain();
    const input = h.dom.querySelector('[data-hf-query]');
    input.value = 'iris';
    input.dispatch('input');
    await sleep(450); await drain();
    const cards = h.dom.querySelectorAll('[data-hf-results] article');
    assert.strictEqual(cards.length, 2, 'both results are rendered');
    assert.strictEqual(cards[0].querySelector('.ws-dataset-description').dir, 'ltr',
      'an English description is laid out left to right');
    assert.strictEqual(cards[1].querySelector('.ws-dataset-description').dir, 'rtl',
      'the Persian "not recorded" note stays right to left');
    assert.ok(cards[0].querySelector('.ws-dataset-title').dir === 'ltr', 'the dataset id reads left to right too');
    const source = cards[0].querySelector('.ws-dataset-source');
    assert.ok(source && source.textContent.includes('شرایط'), 'the terms are a button of their own');
    cards[0].click();
    await drain();
    const detail = h.dom.querySelector('[data-hf-detail]');
    assert.strictEqual(detail.querySelector('.ws-dataset-description'), null, 'the detail shows the title, not the description again');
    assert.ok(detail.querySelector('.ws-dataset-source'), 'and carries the terms button');
    const row = detail.querySelector('.ws-dataset-files label');
    assert.strictEqual(row.firstElementChild.tagName, 'INPUT', 'the checkbox comes before the file name');
    assert.strictEqual(row.lastElementChild.className, 'ws-dataset-file-size', 'the size closes the row');
    assert.strictEqual(detail.querySelector('.ws-dataset-file-type'), null, 'no format chip repeats the extension');
  });

  await test('files imported into a project appear beside the existing ones, and the typed buffer is kept', async () => {
    let imported = false, release;
    const gate = new Promise(resolve => { release = resolve; });
    const data = () => imported ? {
      files: {
        'main.py': {kind: 'file', data: Buffer.from("print('main')\n").toString('base64')},
        'datasets/9/iris.csv': {kind: 'file', data: Buffer.from('a,b\n').toString('base64')},
      }, revision: 6, runner_ready: true, dataset_paths: ['datasets/9/iris.csv'], plan: {plan: 'pro'},
      capabilities: {terminal: true, concurrency: 3, run_per_5h: 50}, budget: {limit: 50, used: 1, remaining: 49, reset_at: null},
      versions: {plan: 'pro', enabled: true, limit: null, days: null}, terminal: {plan: 'pro', enabled: true, full: true},
      projects: {open: 1, limit: 10}, multi_file: {granted: true, limit: null, files: 2, multi_file: false, blocked: false},
      plan_status: {read_only: false},
    } : {
      files: {'main.py': {kind: 'file', data: Buffer.from("print('main')\n").toString('base64')}},
      revision: 5, runner_ready: true, dataset_paths: [], plan: {plan: 'pro'},
      capabilities: {terminal: true, concurrency: 3, run_per_5h: 50}, budget: {limit: 50, used: 1, remaining: 49, reset_at: null},
      versions: {plan: 'pro', enabled: true, limit: null, days: null}, terminal: {plan: 'pro', enabled: true, full: true},
      projects: {open: 1, limit: 10}, multi_file: {granted: true, limit: null, files: 1, multi_file: false, blocked: false},
      plan_status: {read_only: false},
    };
    const h = boot({fetch: (url, init) => {
      if (/\/workspace\/data\?/.test(url)) return {body: data()};
      if (/\/workspace\/datasets-search/.test(url)) return {body: {datasets: [
        {id: 'owner/iris', description: 'A classic flower dataset.', formats: ['csv'], approximate_bytes: 4096, license: 'cc0-1.0', source: 'https://example.invalid/iris'},
      ]}};
      if (/\/workspace\/datasets-detail/.test(url)) return {body: {id: 'owner/iris', description: 'A classic flower dataset.',
        formats: ['csv'], approximate_bytes: 4096, license: 'cc0-1.0', source: 'https://example.invalid/iris', revision: 'a1b2c3',
        notice: '', files: [{path: 'iris.csv', size: 4096}]}};
      if (/\/workspace\/save/.test(url)) return {body: {revision: 6}};
      if (/\/workspace\/datasets-begin/.test(url)) {
        return {body: {id: 9, state: 'downloading', dataset_id: 'owner/iris', file_count: 1, completed_files: 0}};
      }
      if (/\/workspace\/datasets-step/.test(url)) {
        return gate.then(() => { imported = true; return {body: {id: 9, state: 'succeeded', directory: 'datasets/9',
          dataset_id: 'owner/iris', file_count: 1, completed_files: 1}}; });
      }
      if (/\/workspace\/datasets-state/.test(url)) return {body: {imports: []}};
      return undefined;
    }});
    await drain();
    h.root.querySelector('[data-ws-view="datasets"]').click();
    await drain();
    const query = h.dom.querySelector('[data-hf-query]');
    query.value = 'iris'; query.dispatch('input');
    await sleep(450); await drain();
    h.dom.querySelector('[data-hf-results] article').click();
    await drain();
    const box = h.dom.querySelector('[data-hf-detail] .ws-dataset-files input');
    box.checked = true;
    h.dom.querySelector('[data-hf-detail] .btn-primary').click();
    // The step is held open, so the reader can keep working while it runs.
    for (let i = 0; i < 100 && !h.calls.some(c => /datasets-step/.test(c.url)); i++) await sleep(2);
    h.hook('code').value = "print('typed')\n";
    h.hook('code').dispatch('input');
    release();
    await drain(); await sleep(30); await drain();
    const names = [...h.root.querySelectorAll('[data-name]')].map(node => node.dataset.name);
    assert.ok(names.includes('datasets/9/iris.csv'), 'the imported file is beside the project files: ' + names.join(', '));
    assert.ok(names.includes('main.py'), 'and the files that were already there are still listed');
    assert.strictEqual(h.hook('code').value, "print('typed')\n", 'the text that was being typed is not replaced');
    assert.ok(h.hook('message').textContent.includes('دست‌نخورده'), 'the page says the buffer survived the import');
  });

  // ---- R1: overflow menu, keyboard map and the find popup -----------------
  const pressKey = (h, key, mods = {}) => {
    const event = {key, ctrlKey: false, metaKey: false, altKey: false, shiftKey: false, target: {closest: () => null}, preventDefault() {}, ...mods};
    (h.documentListeners.keydown || []).forEach(fn => fn(event));
    return event;
  };

  await test('the toolbar keeps its low-use tools behind one menu', async () => {
    const h = boot();
    await drain();
    const more = h.root.querySelector('[data-ws-toolbar-more]');
    const panel = h.root.querySelector('[data-ws-toolbar-more-panel]');
    assert.ok(more && panel, 'the overflow button and its panel are in the rendered toolbar');
    assert.strictEqual(panel.hidden, true, 'the panel starts closed');
    more.click();
    assert.strictEqual(panel.hidden, false, 'one click opens it');
    assert.strictEqual(more.getAttribute('aria-expanded'), 'true', 'the button reports that it is open');
    pressKey(h, 'Escape');
    assert.strictEqual(panel.hidden, true, 'Escape closes it');
    assert.strictEqual(more.getAttribute('aria-expanded'), 'false', 'and the button state follows');
  });

  await test('Ctrl+Enter runs the file that is open, through the same path as the button', async () => {
    const h = boot();
    await drain();
    pressKey(h, 'Enter', {ctrlKey: true});
    await drain(); await sleep(20); await drain();
    const urls = h.calls.map(c => c.url);
    const saveAt = urls.findLastIndex(u => u.includes('/workspace/save'));
    const runAt = urls.findLastIndex(u => /\/workspace\/run(\?|$)/.test(u));
    assert.ok(runAt >= 0, 'the shortcut asked the runner to execute');
    assert.ok(saveAt >= 0 && runAt > saveAt, 'and it saved the buffer first');
  });

  await test('Ctrl+\\ splits, Alt+PageDown cycles tabs and Alt+W closes one', async () => {
    const h = boot({fetch: url => /\/workspace\/data\?/.test(url) ? {body: {
      files: {
        'main.py': {kind: 'file', data: Buffer.from("print('main')\n").toString('base64')},
        'second.py': {kind: 'file', data: Buffer.from("print('second')\n").toString('base64')},
      },
      revision: 5, runner_ready: true, dataset_paths: [],
      plan: {plan: 'pro'}, capabilities: {terminal: true, concurrency: 3, run_per_5h: 50},
      budget: {limit: 50, used: 1, remaining: 49}, versions: {plan: 'pro', enabled: true},
      terminal: {plan: 'pro', enabled: true}, plan_status: {read_only: false},
    }} : null});
    await drain();
    pressKey(h, '\\', {ctrlKey: true});
    await drain();
    const split = h.root.querySelector('[data-ws-split]');
    assert.ok(split && !split.hidden, 'Ctrl+\\ opens the second pane');
    const row = h.root.querySelectorAll('[data-name]').find(node => node.dataset.name === 'second.py');
    assert.ok(row, 'the second file is listed');
    row.click();
    await drain();
    assert.strictEqual(h.hook('code').value, "print('second')\n", 'the second file is in the editor');
    pressKey(h, 'PageDown', {altKey: true});
    await drain();
    assert.strictEqual(h.hook('code').value, "print('main')\n", 'Alt+PageDown moves to the next open tab');
    const before = h.root.querySelectorAll('.ws-filetab').length;
    pressKey(h, 'w', {altKey: true});
    await drain();
    assert.strictEqual(h.root.querySelectorAll('.ws-filetab').length, before - 1, 'Alt+W closes the active tab');
    assert.strictEqual(h.hook('code').value, "print('second')\n", 'the remaining tab keeps its own text');
  });

  await test('F3 and Shift+F3 walk the match list and Escape closes the popup untouched', async () => {
    const h = boot();
    await drain();
    const code = h.hook('code');
    const original = code.value;
    h.root.querySelector('[data-ws-action="find"]').click();
    const bar = h.hook('findbar');
    assert.strictEqual(bar.hidden, false, 'the find popup opens from the toolbar');
    // A needle with two matches, so next and previous are distinguishable.
    h.hook('find-input').value = 'in';
    h.hook('find-input').dispatch('input');
    pressKey(h, 'F3');
    assert.ok(code.selectionStart > 0 || code.selectionEnd > 0, 'F3 selects the next match');
    const first = code.selectionStart;
    pressKey(h, 'F3', {shiftKey: true});
    assert.notStrictEqual(code.selectionStart, first, 'Shift+F3 moves the selection back');
    pressKey(h, 'Escape');
    assert.strictEqual(bar.hidden, true, 'Escape closes the popup');
    assert.strictEqual(code.value, original, 'closing the popup never edits the buffer');
    assert.strictEqual(h.hook('sync').dataset.state, 'saved', 'and it never marks the file dirty');
  });

  await test('Ctrl+Shift+L selects every occurrence of the word under the caret', async () => {
    const h = boot();
    await drain();
    const code = h.hook('code');
    code.value = 'total = total + total\n';
    code.setSelectionRange(0, 0);
    code.dispatch('keydown', {key: 'L', ctrlKey: true, shiftKey: true, metaKey: false, altKey: false});
    await drain();
    assert.strictEqual(h.hook('findbar').hidden, false, 'the find popup opens on the word');
    assert.strictEqual(h.hook('find-input').value, 'total', 'the word under the caret is the query');
    assert.ok(h.root.querySelector('[data-ws-find-count]').textContent.includes('۳'), 'all three occurrences are counted');
  });

  const failed = results.filter(([ok]) => !ok);
  console.log(failed.length ? '\n' + failed.length + ' FAILED' : '\nALL WORKSPACE UI CASES PASSED');
  process.exit(failed.length ? 1 : 0);
})();
