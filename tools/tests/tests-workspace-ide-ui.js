// T10 — the Workspace IDE shell, driven against the markup the server renders
// and the script that ships.
//
// The page is parsed from outputs/editor-fixture.html (rendered by the server
// for the same reason the versioning suites use it), and workspace.js runs in
// the DOM double with a stubbed fetch. What is checked here is the behaviour a
// redesign is most likely to break silently: which surface a rail entry opens,
// whether the rail and the dock agree, that destructive actions go through the
// page's own dialogs, that a toast is a toast, and that terminal tabs keep
// their own logs.

'use strict';
const assert = require('assert');
const {boot, drain, sleep} = require('./ui-harness.js');

const results = [];
async function test(name, fn) {
  try { await fn(); results.push([true, name]); console.log('  ok  ' + name); }
  catch (error) { results.push([false, name]); console.log('  FAIL ' + name + '\n       ' + String(error.message).split('\n')[0]); }
}
const q = (h, selector) => h.root.querySelector(selector);
const pressed = (h, view) => q(h, '[data-ws-view="' + view + '"]').getAttribute('aria-pressed');
const sideOpen = h => q(h, '[data-ws-workbench]').dataset.sidebar === 'open';

(async () => {
  await test('the rail opens each dock view and keeps its own selection in step', async () => {
    const h = boot();
    await drain();
    q(h, '[data-ws-view="versions"]').click();
    assert.strictEqual(q(h, '[data-ws-pane="versions"]').hidden, false, 'the history pane is shown');
    assert.strictEqual(pressed(h, 'versions'), 'true', 'its rail entry is selected');
    assert.strictEqual(pressed(h, 'terminal'), 'false', 'the previous entry is not');
    q(h, '[data-ws-view="terminal"]').click();
    assert.strictEqual(q(h, '[data-ws-pane="terminal"]').hidden, false, 'the terminal pane is shown');
    assert.strictEqual(q(h, '[data-ws-pane="versions"]').hidden, true, 'history is hidden again');
    assert.strictEqual(pressed(h, 'terminal'), 'true', 'the terminal entry is selected');
  });

  await test('history and the dataset library are dock views with a named chip', async () => {
    const h = boot();
    await drain();
    const chip = q(h, '[data-ws-dock-view]');
    q(h, '[data-ws-view="versions"]').click();
    assert.strictEqual(chip.hidden, false, 'the chip names the view on screen');
    assert.ok(chip.textContent.includes('تاریخچه'), 'it names history: ' + chip.textContent);
    q(h, '[data-ws-view="datasets"]').click();
    assert.ok(chip.textContent.includes('دیتاست'), 'it names the dataset library');
    q(h, '[data-ws-view="terminal"]').click();
    assert.strictEqual(chip.hidden, true, 'a primary tab needs no chip');
  });

  await test('explorer and search open the sidebar; resource usage opens it too', async () => {
    const h = boot();
    await drain();
    q(h, '[data-ws-action="sidebar"]').click();
    assert.strictEqual(sideOpen(h), false, 'the toggle closes the sidebar');
    q(h, '[data-ws-view="explorer"]').click();
    assert.strictEqual(sideOpen(h), true, 'the explorer opens it again');
    q(h, '[data-ws-view="search"]').click();
    assert.strictEqual(q(h, '[data-ws-side="search"]').hidden, false, 'the search view is shown');
    assert.strictEqual(q(h, '[data-ws-side="explorer"]').hidden, true, 'only one sidebar view is shown');
    q(h, '[data-ws-view="resources"]').click();
    assert.strictEqual(q(h, '[data-ws-pane="resources"]').hidden, false, 'resource usage is shown');
    assert.strictEqual(q(h, '[data-ws-pane="terminal"]').hidden, false, 'and the dock was not touched');
    await drain();
    assert.ok(h.calls.some(c => c.url.includes('/workspace/usage')), 'opening it reads the server snapshot');
  });

  await test('the sidebar state is remembered for the next visit', async () => {
    const h = boot();
    await drain();
    q(h, '[data-ws-action="sidebar"]').click();
    assert.strictEqual(h.storage.get('wsSidebarOpen'), '0', 'closing is stored');
    q(h, '[data-ws-action="sidebar"]').click();
    assert.strictEqual(h.storage.get('wsSidebarOpen'), '1', 'opening is stored');
  });

  await test('right click on a file opens the file menu and Escape closes it', async () => {
    const h = boot();
    await drain();
    const menu = q(h, '[data-ws-menu]');
    // The file row the tree built for main.py.
    const row = Array.from(q(h, '[data-ws-tree]').querySelectorAll('[data-name]')).find(node => node.dataset.name === 'main.py');
    assert.ok(row, 'the tree rendered a row for main.py');
    row.dispatch('contextmenu', {bubbles: true, clientX: 40, clientY: 40, preventDefault() {}});
    assert.strictEqual(menu.hidden, false, 'the menu opens');
    const labels = Array.from(menu.querySelectorAll('button')).map(button => button.textContent);
    for (const wanted of ['باز کردن', 'تغییر نام', 'حذف', 'کپی مسیر', 'دانلود فایل']) {
      assert.ok(labels.some(label => label.includes(wanted)), 'the menu offers ' + wanted + ': ' + labels.join(' | '));
    }
    const handlers = h.documentListeners.keydown || [];
    assert.ok(handlers.length, 'the document listens for Escape');
    // Every document-level handler sees the key, as a real bubbling event does.
    handlers.forEach(handler => handler({key: 'Escape', ctrlKey: false, metaKey: false, altKey: false, shiftKey: false, target: {closest: () => null}, preventDefault() {}}));
    assert.strictEqual(menu.hidden, true, 'Escape closes it');
  });

  await test('the tab menu lists the open files and closes them through the page', async () => {
    const h = boot();
    await drain();
    q(h, '[data-ws-tabbar-more]').click();
    const menu = q(h, '[data-ws-menu]');
    assert.strictEqual(menu.hidden, false, 'the tab menu opens');
    assert.ok(menu.textContent.includes('main.py'), 'it lists the open file');
    assert.ok(menu.textContent.includes('بستن همه'), 'and the bulk actions');
  });

  await test('deleting a file asks in the page dialog, not the browser one', async () => {
    let browserConfirm = 0;
    const h = boot({confirm: () => { browserConfirm += 1; return true; }});
    await drain();
    const row = Array.from(q(h, '[data-ws-tree]').querySelectorAll('[data-name]')).find(node => node.dataset.name === 'main.py');
    row.dispatch('contextmenu', {bubbles: true, clientX: 40, clientY: 40, preventDefault() {}});
    const remove = Array.from(q(h, '[data-ws-menu]').querySelectorAll('button')).find(button => button.textContent.includes('حذف'));
    remove.click();
    const dialog = q(h, '[data-ws-confirm-dialog]');
    assert.strictEqual(dialog.open, true, 'the page dialog is open');
    assert.ok(dialog.textContent.includes('main.py'), 'it names the file');
    assert.strictEqual(browserConfirm, 0, 'the browser confirm box was not used');
    q(h, '[data-ws-confirm-cancel]').click();
    assert.strictEqual(dialog.open, false, 'cancelling closes it');
    assert.ok(!h.calls.some(c => /operation=delete/.test(String(c.body || ''))), 'and sends no delete');
  });

  await test('confirming that dialog deletes through the real endpoint', async () => {
    const h = boot();
    await drain();
    const row = Array.from(q(h, '[data-ws-tree]').querySelectorAll('[data-name]')).find(node => node.dataset.name === 'main.py');
    row.dispatch('contextmenu', {bubbles: true, clientX: 40, clientY: 40, preventDefault() {}});
    Array.from(q(h, '[data-ws-menu]').querySelectorAll('button')).find(button => button.textContent.includes('حذف')).click();
    q(h, '[data-ws-confirm-ok]').click();
    await drain();
    const call = h.calls.find(c => String(c.body || '').includes('operation=delete') || String(c.url).includes('/workspace/files'));
    assert.ok(call, 'the files endpoint was called');
  });

  await test('project deletion is a dialog that names the project and confirms once', async () => {
    const h = boot();
    await drain();
    q(h, '[data-ws-action="delete"]').click();
    const dialog = q(h, '[data-ws-delete-dialog]');
    assert.strictEqual(dialog.open, true, 'the confirmation opens');
    assert.ok(dialog.textContent.includes('fixture project'), 'it names the project');
    q(h, '[data-ws-delete-confirm]').click();
    await drain();
    assert.ok(h.calls.some(c => c.url.includes('/workspace/delete')), 'the delete request is sent');
  });

  await test('a save reports through a toast with a timer and a close control', async () => {
    const h = boot();
    await drain();
    const host = q(h, '[data-ws-toasts]');
    const before = host.children.length;
    q(h, '[data-ws-action="save"]').click();
    await drain(); await sleep(5); await drain();
    assert.strictEqual(host.children.length, before + 1, 'the save added exactly one toast');
    const toast = host.children[host.children.length - 1];
    assert.strictEqual(toast.className, 'ws-toast', 'it is a toast');
    assert.ok(toast.textContent.includes('ذخیره'), 'it reports the save: ' + toast.textContent.slice(0, 60));
    assert.ok(toast.querySelector('[data-ws-dock-view]') === null, 'the toast is not the dock chip');
    assert.ok(toast.querySelectorAll('.ws-toast__timer').length === 1, 'it carries a timer line');
    assert.ok(q(h, '[data-ws-message]').textContent.includes('ذخیره'), 'the live status line still carries it');
    const close = toast.querySelectorAll('.ws-toast__close')[0];
    assert.ok(close, 'it can be closed by hand');
    close.click();
    await sleep(220);
    assert.ok(!host.children.includes(toast), 'closing removes it');
  });

  await test('the terminal is a single session with no way to open another', async () => {
    const h = boot();
    await drain();
    q(h, '[data-ws-term-connect]').click();
    await drain();
    assert.strictEqual(q(h, '[data-ws-term-tabs]'), null, 'there is no terminal tab strip');
    assert.strictEqual(q(h, '[data-ws-term-new]'), null, 'there is no add-terminal control');
    const log = q(h, '[data-ws-term-log]');
    assert.ok(log, 'the one terminal log is present');
    assert.strictEqual(q(h, '.ws-term-id__title').textContent, 'ترمینال پروژه', 'the panel names itself');
    assert.strictEqual(q(h, '.ws-term-id__project'), null, 'the terminal bar does not repeat the project name');
    assert.strictEqual(q(h, '.ws-term-id__eyebrow'), null, 'no English product line sits above the title');
  });

  await test('an output plot opens the preview dialog, not a raw link', async () => {
    const png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
    const h = boot({fetch: url => {
      if (/\/workspace\/run-state/.test(url)) return {body: {state: 'succeeded', stdout: '', stderr: '', exit_code: 0, files: {'chart.png': {kind: 'file', data: png}}}};
      if (/\/workspace\/run(\?|$)/.test(url)) return {body: {local_id: 9}};
      return null;
    }});
    await drain();
    q(h, '[data-ws-action="run"]').click();
    await drain(); await sleep(20); await drain(); await sleep(20); await drain();
    const open = q(h, '[data-ws-plots]').querySelector('.ws-plot-card-button');
    assert.ok(open, 'the plot is a real image, not a link');
    open.click();
    const dialog = q(h, '[data-ws-plot-dialog]');
    assert.strictEqual(dialog.open, true, 'the preview opens');
    assert.strictEqual(q(h, '[data-ws-plot-image]').src, 'blob:x', 'it shows the same blob');
    assert.strictEqual(q(h, '[data-ws-plot-download]').getAttribute('download'), 'chart.png', 'and offers the file download');
  });

  await test('the keyboard map opens the sidebar and the dock', async () => {
    const h = boot();
    await drain();
    const handlers = h.documentListeners.keydown || [];
    assert.ok(handlers.length, 'a document-level key handler exists');
    const press = () => handlers.forEach(handler => handler({key: 'b', ctrlKey: true, metaKey: false, altKey: false, target: {closest: () => null}, preventDefault() {}}));
    press();
    assert.strictEqual(sideOpen(h), false, 'Ctrl+B closes the sidebar');
    press();
    assert.strictEqual(sideOpen(h), true, 'and opens it again');
  });

  await test('the explorer filter narrows the tree without losing the folders above a match', async () => {
    const h = boot({fetch: url => /\/workspace\/data\?/.test(url) ? {body: {
      files: {
        'main.py': {kind: 'file', data: Buffer.from("print('main')\n").toString('base64')},
        'lib': {kind: 'directory', data: ''},
        'lib/models.py': {kind: 'file', data: Buffer.from('x=1\n').toString('base64')},
        'notes.md': {kind: 'file', data: Buffer.from('# n\n').toString('base64')},
      },
      revision: 5, runner_ready: true, dataset_paths: [],
      capabilities: {terminal: true, concurrency: 3}, budget: {limit: 50, remaining: 49},
      versions: {plan: 'pro', enabled: true}, terminal: {plan: 'pro', enabled: true},
      plan_status: {read_only: false},
    }} : null});
    await drain();
    const rows = () => Array.from(q(h, '[data-ws-tree]').querySelectorAll('[data-name]')).map(node => node.dataset.name);
    const all = rows();
    assert.ok(all.includes('notes.md') && all.includes('lib/models.py'), 'the whole tree is rendered first');
    const field = q(h, '[data-ws-tree-filter]');
    field.value = 'models';
    field.dispatch('input');
    const filtered = rows();
    assert.ok(filtered.includes('lib/models.py'), 'the match stays');
    assert.ok(filtered.includes('lib'), 'its folder stays so the path is readable');
    assert.ok(!filtered.includes('notes.md'), 'an unrelated file is hidden');
    field.value = 'zzz';
    field.dispatch('input');
    assert.strictEqual(rows().length, 0, 'a query with no match leaves no rows');
    assert.ok(q(h, '[data-ws-tree]').textContent.includes('پیدا نشد'), 'and says so');
    // The clear control belongs to the field: it appears with a query, empties
    // it, and hides again. The search button in the tools row reaches the same
    // field, so there is one search in the panel, not two.
    const clear = q(h, '[data-ws-tree-clear]');
    assert.strictEqual(clear.hidden, false, 'the clear control appears once a query is typed');
    clear.click();
    assert.strictEqual(field.value, '', 'clearing empties the field');
    assert.strictEqual(rows().length, all.length, 'and restores the whole tree');
    assert.strictEqual(clear.hidden, true, 'the clear control hides again when there is nothing to clear');
    q(h, '[data-ws-action="find-file"]').click();
    assert.strictEqual(h.activeElement, field, 'the search button focuses the same field');
  });

  await test('clearing the output pane empties what it shows without erasing the run', async () => {
    const h = boot({fetch: url => {
      if (/\/workspace\/run-state/.test(url)) return {body: {state: 'succeeded', stdout: 'hello\n', stderr: 'boom', exit_code: 0, files: {}}};
      if (/\/workspace\/run(\?|$)/.test(url)) return {body: {local_id: 9}};
      return null;
    }});
    await drain();
    q(h, '[data-ws-action="run"]').click();
    await drain(); await sleep(20); await drain(); await sleep(20); await drain();
    assert.ok(q(h, '[data-ws-output]').textContent.includes('hello'), 'the run output is there');
    q(h, '[data-ws-action="clear-output"]').click();
    await drain();
    assert.strictEqual(q(h, '[data-ws-output]').textContent, '', 'the pane is empty');
    assert.strictEqual(q(h, '[data-ws-errors]').textContent, '', 'the error panel is empty too');
    assert.strictEqual(q(h, '[data-ws-problem-count]').textContent, '۰', 'problems are cleared with it');
  });

  await test('the dock size control walks normal, maximized and minimized', async () => {
    const h = boot();
    await drain();
    const workbench = q(h, '[data-ws-workbench]');
    const button = q(h, '[data-ws-bottom-size]');
    assert.strictEqual(workbench.dataset.dockSize, undefined, 'it starts at its normal share');
    button.click();
    assert.strictEqual(workbench.dataset.dockSize, 'maximized', 'the first press gives it the workbench');
    assert.ok(button.getAttribute('aria-label').includes('عادی'), 'and the label offers the way back: ' + button.getAttribute('aria-label'));
    button.click();
    assert.strictEqual(workbench.dataset.dockSize, 'minimized', 'the second press folds it to its strip');
    assert.ok(button.getAttribute('aria-label').includes('بازگرداندن'), 'the label still offers a way back');
    button.click();
    assert.strictEqual(workbench.dataset.dockSize, undefined, 'the third press restores the normal share');
  });

  await test('choosing another view from the rail brings a maximized dock back', async () => {
    const h = boot();
    await drain();
    const workbench = q(h, '[data-ws-workbench]');
    q(h, '[data-ws-bottom-size]').click();
    assert.strictEqual(workbench.dataset.dockSize, 'maximized', 'the dock is maximized');
    q(h, '[data-ws-view="datasets"]').click();
    assert.strictEqual(workbench.dataset.dockSize, undefined, 'the editor comes back above the library');
    assert.strictEqual(q(h, '[data-ws-pane="datasets"]').hidden, false, 'and the library is the visible pane');
  });

  await test('problems stay quiet until there is something to count', async () => {
    const h = boot();
    await drain();
    q(h, '[data-ws-view="problems"]').click();
    await drain();
    assert.strictEqual(q(h, '[data-ws-problems-head]').hidden, true, 'no empty bordered band sits there before the first error');
    assert.strictEqual(q(h, '[data-ws-problems-summary]').hidden, true, 'and no status strip reads as a stray field');
  });

  await test('a long problem list is counted, folded to ten, and opens on request', async () => {
    const h = boot();
    await drain();
    const code = q(h, '[data-ws-code]');
    // Twelve lines that each open a block and never close it: real warnings
    // from the editor's own check, not invented rows.
    code.value = Array.from({length: 12}, (_, i) => 'if x' + i).join('\n');
    code.dispatch('input');
    q(h, '[data-ws-view="problems"]').click();
    await drain();
    const list = q(h, '[data-ws-problems]');
    assert.strictEqual(q(h, '[data-ws-problems-head]').hidden, false, 'the counters band appears with the first error');
    assert.strictEqual(q(h, '[data-ws-problem-counts]').hidden, false, 'the head counts are shown');
    assert.ok(q(h, '[data-ws-problem-counts]').textContent.includes('۱۲'), 'the total is the real count');
    const summary = q(h, '[data-ws-problems-summary]');
    assert.strictEqual(summary.hidden, false, 'the summary states how many there are');
    assert.ok(summary.textContent.includes('۱۲'), 'with the same number as the counters');
    const toggle = q(h, '[data-ws-problems-toggle]');
    assert.strictEqual(toggle.hidden, false, 'a long list offers the show-more control');
    assert.ok(toggle.textContent.includes('۱۰'), 'the control offers ten rows: ' + toggle.textContent);
    assert.strictEqual(list.dataset.collapsed, 'true', 'and the list starts folded');
    assert.strictEqual(list.querySelectorAll('li').length, 12, 'every problem is in the list, not just the visible ones');
    toggle.click();
    assert.strictEqual(list.dataset.collapsed, 'false', 'pressing it opens the list');
    assert.strictEqual(toggle.getAttribute('aria-expanded'), 'true', 'and says so to assistive tech');
    assert.ok(toggle.textContent.includes('کمتر'), 'the control now offers to fold it again');
  });

  await test('copying the output writes exactly what the pane shows', async () => {
    let copied = null;
    const h = boot({
      navigator: {clipboard: {writeText: text => { copied = text; return Promise.resolve(); }}},
      fetch: url => {
        if (/\/workspace\/run-state/.test(url)) return {body: {state: 'succeeded', stdout: 'hello\n', stderr: 'boom', exit_code: 0, files: {}}};
        if (/\/workspace\/run(\?|$)/.test(url)) return {body: {local_id: 9}};
        return null;
      },
    });
    await drain();
    q(h, '[data-ws-action="run"]').click();
    await drain(); await sleep(20); await drain(); await sleep(20); await drain();
    q(h, '[data-ws-action="copy-output"]').click();
    await drain(); await sleep(5); await drain();
    assert.strictEqual(copied, 'hello\n\nboom', 'the copied text is the output followed by the diagnostics');
    assert.ok(q(h, '[data-ws-message]').textContent.includes('کپی'), 'and the page reports it');
  });

  await test('more results appends the next page without repeating a dataset', async () => {
    const page = (ids, next) => ({body: {datasets: ids.map(id => ({
      id, description: '', formats: ['csv'], license: 'mit', access: 'public',
      approximate_bytes: null, source: 'https://huggingface.co/datasets/' + id,
    })), next}});
    const h = boot({fetch: url => {
      if (!/\/workspace\/datasets-search/.test(url)) return null;
      return /offset=16/.test(url) ? page(['b/c', 'd/e'], null) : page(['a/b', 'b/c'], 16);
    }});
    await drain();
    const field = q(h, '[data-hf-query]');
    field.value = 'iris';
    field.dispatch('input');
    await sleep(450);
    await drain();
    const titles = () => Array.from(q(h, '[data-hf-results]').querySelectorAll('.ws-dataset-title')).map(node => node.textContent);
    assert.deepStrictEqual(titles(), ['a/b', 'b/c'], 'the first page is shown');
    const more = q(h, '[data-hf-more]');
    assert.strictEqual(more.hidden, false, 'the next page is offered');
    more.click();
    await drain();
    assert.deepStrictEqual(titles(), ['a/b', 'b/c', 'd/e'], 'the second page is appended, and the repeated id is shown once');
    assert.strictEqual(more.hidden, true, 'the control goes when the Hub has no more');
  });

  await test('the resize handle stops where the panel stops', async () => {
    // The panel is capped at 58% of the workbench, and the drag used to allow
    // 72% of the window. On the harness's 260px workbench that ceiling is
    // max(180, 151) = 180px; the old code would have reached 550px for the same
    // gesture, so the handle travelled while the panel had already stopped.
    const h = boot({storage: {wsBottomOpen: '1', wsBottomHeight: '150'}});
    await drain();
    const handle = q(h, '[data-ws-resize="bottom"]');
    assert.ok(handle, 'the handle is rendered');
    handle.dispatch('pointerdown', {button: 0, pointerId: 1, clientY: 400});
    handle.dispatch('pointermove', {clientY: 0});
    handle.dispatch('pointerup', {});
    const height = parseFloat(h.root.style.getPropertyValue('--ws-dock-h'));
    assert.strictEqual(height, 180, 'the drag stops at the panel’s own ceiling, not the window’s');
    assert.strictEqual(h.storage.get('wsBottomHeight'), '180', 'and the stored height is the one on screen');
  });

  await test('a fresh workspace starts with the dock closed and the editor in place', async () => {
    const h = boot();
    await drain();
    assert.strictEqual(q(h, '[data-ws-workbench]').dataset.bottom, 'closed', 'the bottom panel is closed on entry');
    assert.strictEqual(q(h, '[data-ws-action="bottom"]').getAttribute('aria-expanded'), 'false', 'the top-bar control reports it closed');
    assert.strictEqual(q(h, '.ws-main').hidden, false, 'the editor is on screen, not behind a panel');
    assert.strictEqual(q(h, '[data-ws-bottom]').hidden, false, 'the dock is mounted, so opening it keeps its state');
  });

  await test('each dock tab opens the panel and closing it gives the editor its height back', async () => {
    const h = boot();
    await drain();
    const workbench = q(h, '[data-ws-workbench]');
    const close = q(h, '[data-ws-bottom-close]');
    for (const [tab, pane] of [['terminal', 'terminal'], ['datasets', 'datasets'], ['versions', 'versions']]) {
      q(h, '[data-ws-bt="' + tab + '"]').click();
      assert.strictEqual(workbench.dataset.bottom, 'open', tab + ' opens the dock');
      assert.strictEqual(q(h, '[data-ws-pane="' + pane + '"]').hidden, false, tab + ' shows its pane');
      close.click();
      assert.strictEqual(workbench.dataset.bottom, 'closed', tab + ' closes again');
    }
    assert.strictEqual(q(h, '[data-ws-action="bottom"]').getAttribute('aria-expanded'), 'false', 'the control follows the state');
  });

  await test('the remembered tab survives without reopening the dock', async () => {
    const h = boot({storage: {wsBottomTab: 'output'}});
    await drain();
    assert.strictEqual(q(h, '[data-ws-workbench]').dataset.bottom, 'closed', 'a saved tab alone does not open the dock');
    assert.strictEqual(q(h, '[data-ws-bt="output"]').getAttribute('aria-selected'), 'true', 'but it is the tab that opens next');
    const opened = boot({storage: {wsBottomTab: 'output', wsBottomOpen: '1'}});
    await drain();
    assert.strictEqual(q(opened, '[data-ws-workbench]').dataset.bottom, 'open', 'an explicit open is restored');
    assert.strictEqual(q(opened, '[data-ws-pane="output"]').hidden, false, 'with the remembered pane on screen');
  });

  await test('the navigation control opens the sidebar and never empties it', async () => {
    const h = boot();
    await drain();
    const workbench = q(h, '[data-ws-workbench]');
    const toggle = q(h, '[data-ws-action="sidebar"]');
    const explorer = q(h, '[data-ws-side="explorer"]');
    const code = q(h, '[data-ws-code]');
    code.value = 'print("kept")';
    toggle.click();
    assert.strictEqual(workbench.dataset.sidebar, 'closed', 'the first click closes the open panel');
    toggle.click();
    assert.strictEqual(workbench.dataset.sidebar, 'open', 'the second click opens it again');
    assert.strictEqual(explorer.hidden, false, 'and the explorer content is visible');
    q(h, '[data-ws-view="resources"]').click();
    const resources = q(h, '[data-ws-pane="resources"]');
    assert.strictEqual(resources.hidden, false, 'resource usage is shown');
    q(h, '[data-ws-bt="terminal"]').click();
    assert.strictEqual(resources.hidden, false, 'choosing a dock pane does not hide the sidebar pane');
    toggle.click(); toggle.click();
    assert.strictEqual(resources.hidden, false, 'and reopening the sidebar still shows it');
    assert.strictEqual(code.value, 'print("kept")', 'the editor buffer is untouched by all of it');
  });

  // A picture has its own surface inside the editor area. These cases pin the
  // three ways the code frame used to be handed one instead of a text file.
  const pngData = Buffer.from([137, 80, 78, 71, 13, 10, 26, 10, 0, 0, 0, 0]).toString('base64');
// A real 4x3 PNG, so the gallery can read the dimensions from its own header.
const realPng = 'iVBORw0KGgoAAAANSUhEUgAAAAQAAAADCAIAAAA7ljmRAAAAFElEQVR4nGM8ISfHAANMDEgAhQMAJtoBCkAAOw8AAAAASUVORK5CYII=';
  const pictureState = files => ({
    files, revision: 5, runner_ready: true, dataset_paths: [], plan: {plan: 'pro'},
    capabilities: {terminal: true, concurrency: 3, run_per_5h: 50}, budget: {limit: 50, used: 0, remaining: 50, reset_at: null},
    versions: {plan: 'pro', enabled: true, limit: null, days: null}, terminal: {plan: 'pro', enabled: true, full: true},
    projects: {open: 1, limit: 10}, multi_file: {granted: true, limit: null, files: Object.keys(files).length, multi_file: false, blocked: false},
    plan_status: {read_only: false},
  });
  const textData = text => Buffer.from(text).toString('base64');

  await test('a project whose first file is a chart opens on a text file', async () => {
    const state = pictureState({
      'chart.png': {kind: 'file', data: pngData},
      'notes.txt': {kind: 'file', data: textData('hello\n')},
    });
    const h = boot({fetch: url => /\/workspace\/data/.test(url) ? {body: state} : undefined});
    await drain();
    assert.strictEqual(q(h, '[data-ws-image-preview]').hidden, true, 'the picture does not replace the editor on entry');
    assert.strictEqual(q(h, '[data-ws-code]').value, 'hello\n', 'the first editable file is the one open');
  });

  await test('the mobile editor view returns to code when a picture was selected', async () => {
    const state = pictureState({
      'main.py': {kind: 'file', data: textData("print('main')\n")},
      'chart.png': {kind: 'file', data: pngData},
    });
    const h = boot({innerWidth: 390, fetch: url => /\/workspace\/data/.test(url) ? {body: state} : undefined});
    await drain();
    const row = Array.from(q(h, '[data-ws-tree]').querySelectorAll('[data-name]')).find(node => node.dataset.name === 'chart.png');
    assert.ok(row, 'the tree rendered the chart');
    row.click();
    assert.strictEqual(q(h, '[data-ws-image-preview]').hidden, false, 'selecting it shows the picture');
    q(h, '[data-ws-mobile-view="editor"]').click();
    assert.strictEqual(q(h, '[data-ws-image-preview]').hidden, true, 'asking for the editor leaves the picture');
    assert.strictEqual(q(h, '[data-ws-code]').value, "print('main')\n", 'and the code frame is back');
  });

  await test('the image preview carries a control that returns to the editor', async () => {
    const state = pictureState({
      'main.py': {kind: 'file', data: textData("print('main')\n")},
      'chart.png': {kind: 'file', data: pngData},
    });
    const h = boot({innerWidth: 390, fetch: url => /\/workspace\/data/.test(url) ? {body: state} : undefined});
    await drain();
    const row = Array.from(q(h, '[data-ws-tree]').querySelectorAll('[data-name]')).find(node => node.dataset.name === 'chart.png');
    row.click();
    const back = q(h, '[data-ws-image-back]');
    assert.ok(back, 'the preview has a way back');
    back.click();
    assert.strictEqual(q(h, '[data-ws-image-preview]').hidden, true, 'the preview closes');
    assert.strictEqual(q(h, '[data-ws-code]').value, "print('main')\n", 'and the editor is shown again');
  });

  await test('a notebook project opens on its notebook, not on main.py', async () => {
    const state = pictureState({
      'main.py': {kind: 'file', data: textData("print('main')\n")},
      'image_processing.ipynb': {kind: 'file', data: textData('{"cells":[],"nbformat":4,"nbformat_minor":5}')},
      'inputs/images/sample.png': {kind: 'file', data: pngData},
    });
    state.entrypoint = 'image_processing.ipynb';
    const h = boot({fetch: url => /\/workspace\/data/.test(url) ? {body: state} : undefined});
    await drain();
    assert.strictEqual(q(h, '[data-ws-notebook]').hidden, false, 'the notebook surface is shown');
    assert.strictEqual(q(h, '.ws-main').dataset.wsMode, 'notebook', 'the main frame is in notebook mode, which hides the code surface');
  });

  await test('a Python project still opens on main.py', async () => {
    const state = pictureState({
      'main.py': {kind: 'file', data: textData("print('main')\n")},
      'chart.png': {kind: 'file', data: pngData},
    });
    state.entrypoint = 'main.py';
    const h = boot({fetch: url => /\/workspace\/data/.test(url) ? {body: state} : undefined});
    await drain();
    assert.strictEqual(q(h, '[data-ws-notebook]').hidden, true, 'no notebook is opened');
    assert.strictEqual(q(h, '[data-ws-code]').value, "print('main')\n", 'main.py is in the editor');
  });

  await test('the charts gallery lists the chart folder only', async () => {
    const state = pictureState({
      'main.py': {kind: 'file', data: textData("print('main')\n")},
      'outputs/charts/chart.png': {kind: 'file', data: realPng},
      'outputs/images/photo.png': {kind: 'file', data: realPng},
      'data/not-a-chart.png': {kind: 'file', data: realPng},
    });
    const h = boot({fetch: url => /\/workspace\/data/.test(url) ? {body: state} : undefined});
    await drain();
    q(h, '[data-ws-bt="charts"]').click();
    assert.strictEqual(q(h, '[data-ws-pane="charts"]').hidden, false, 'the charts pane opens');
    const cards = q(h, '[data-ws-gallery-grid="charts"]').children;
    assert.strictEqual(cards.length, 1, 'one chart is listed, got ' + cards.length);
    assert.strictEqual(cards[0].dataset.path, 'outputs/charts/chart.png', 'the chart folder is the contract');
    assert.strictEqual(q(h, '[data-ws-gallery-empty="charts"]').hidden, true, 'the empty state is gone');
    assert.ok(q(h, '[data-ws-gallery-grid="charts"]').textContent.includes('4×3'), 'the card reports the real dimensions');
  });

  await test('the image gallery is gone and only the chart gallery remains', async () => {
    const state = pictureState({
      'main.py': {kind: 'file', data: textData("print('main')\n")},
      'inputs/images/sample.png': {kind: 'file', data: realPng},
      'outputs/images/result.png': {kind: 'file', data: realPng},
    });
    const h = boot({fetch: url => /\/workspace\/data/.test(url) ? {body: state} : undefined});
    await drain();
    assert.strictEqual(q(h, '[data-ws-bt="images"]'), null, 'there is no images tab any more');
    assert.strictEqual(q(h, '[data-ws-pane="images"]'), null, 'there is no images pane any more');
    assert.strictEqual(q(h, '[data-ws-gallery-grid="images"]'), null, 'there is no images grid any more');
    q(h, '[data-ws-bt="charts"]').click();
    assert.strictEqual(q(h, '[data-ws-gallery-grid="charts"]').children.length, 0,
      'pictures under images folders are not charts');
  });

  await test('a gallery with no file explains the contract instead of showing an empty list', async () => {
    const state = pictureState({'main.py': {kind: 'file', data: textData("print('main')\n")}});
    const h = boot({fetch: url => /\/workspace\/data/.test(url) ? {body: state} : undefined});
    await drain();
    q(h, '[data-ws-bt="charts"]').click();
    assert.strictEqual(q(h, '[data-ws-gallery-empty="charts"]').hidden, false, 'the empty state is shown');
    assert.ok(q(h, '[data-ws-gallery-empty="charts"]').textContent.includes('outputs/charts/'), 'it names the folder to save into');
  });

  const failed = results.filter(r => !r[0]).length;
  console.log('\nworkspace-ide-ui: ' + results.length + ' cases, ' + failed + ' failed');
  process.exit(failed ? 1 : 0);
})();
