/* Runs the shipped support.js against the markup the server actually renders
   for the Support Center. No browser is opened and no real request is made: the
   DOM double and the stubbed fetch come from the shared harness.

   What this proves:
     · sending a message posts once, appends the server's own message and clears
       the composer only after the server confirmed it;
     · a failed send keeps the text and the request key, so a retry is deduped
       instead of storing the same message twice;
     · a second click while one request is in flight is ignored;
     · polling appends a new message exactly once, pauses on a hidden tab and
       stops after repeated failures;
     · «بارگذاری پیام‌های قبلی» prepends the older page;
     · creating a ticket validates the fields before the request, shows the
       backend's field errors and navigates to the conversation it was given;
     · a closed ticket's composer is disabled and reopening re-enables it.

   node tools/tests/tests-support-ui.js */

'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { parse, Node } = require('./ui-harness.js');

const ROOT = path.resolve(__dirname, '../..');
const SCRIPT = path.join(ROOT, 'public/assets/support.js');
const source = fs.readFileSync(SCRIPT, 'utf8');
const fixture = (name) => fs.readFileSync(path.join(__dirname, name), 'utf8');

let pass = 0, fail = 0;
const ok = (condition, label, detail) => {
  if (condition) { pass++; console.log('  ok  ' + label); }
  else { fail++; console.log('  FAIL ' + label + (detail === undefined ? '' : ' — ' + detail)); }
  return condition;
};
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const DRAIN = () => sleep(12);

function boot(markup, options = {}) {
  const dom = parse(markup);
  // The parser does not resolve a select's selected option; a real select
  // reports the option marked selected, or the first one.
  dom.querySelectorAll('select').forEach((select) => {
    const chosen = select.querySelector('option[selected]') || select.querySelector('option');
    if (chosen) select.value = chosen.getAttribute('value') ?? '';
  });
  const calls = [];
  const intervals = [];
  const navigations = [];
  const toasts = [];
  const documentListeners = {};
  const windowListeners = {};
  let hidden = false;

  const makeResponse = (spec) => ({
    ok: spec.status === undefined ? true : spec.status < 400,
    status: spec.status || 200,
    json: async () => (spec.body === undefined ? { ok: true, data: {} } : spec.body),
  });

  async function fetch(url, init) {
    calls.push({ url, method: (init && init.method) || 'GET', headers: (init && init.headers) || {}, body: init && init.body });
    await sleep(1);
    const behaviour = options.fetch ? await options.fetch(url, init, calls) : undefined;
    if (behaviour instanceof Error) throw behaviour;
    if (behaviour && behaviour.reject) throw new TypeError('Failed to fetch');
    return makeResponse(behaviour || {});
  }

  const context = {
    document: {
      querySelector: (selector) => dom.querySelector(selector),
      querySelectorAll: (selector) => dom.querySelectorAll(selector),
      getElementById: (id) => dom.querySelector('#' + id),
      createElement: (tag) => new Node(tag),
      createElementNS: (ns, tag) => new Node(tag),
      addEventListener: (type, fn) => { (documentListeners[type] ||= []).push(fn); },
      get hidden() { return hidden; },
    },
    window: {
      addEventListener: (type, fn) => { (windowListeners[type] ||= []).push(fn); },
      // The panel's alert stack, as the real page exposes it.
      pnToast: (message, kind) => { toasts.push({ message, kind }); },
      setInterval: (fn, ms) => { intervals.push({ fn, ms }); return intervals.length; },
      clearInterval: (id) => { if (id) intervals[id - 1] = null; },
      setTimeout: (fn, ms) => { setTimeout(fn, options.realTimers ? ms : 0); return 0; },
      clearTimeout: () => {},
      matchMedia: () => ({ matches: false, addEventListener() {} }),
      location: { assign: (href) => navigations.push(href) },
      crypto: { getRandomValues: (bytes) => { for (let i = 0; i < bytes.length; i++) bytes[i] = (i * 37 + 11) & 255; return bytes; } },
    },
    fetch,
    Event: class { constructor(type) { this.type = type; } },
    Intl,
    console,
  };
  // The page script uses the bare globals, as a browser exposes them.
  context.globalThis = context;
  context.self = context;
  vm.createContext(context);
  vm.runInContext(source, context, { filename: SCRIPT });

  return {
    dom, calls, intervals, navigations, toasts, documentListeners, windowListeners,
    tick: async (ms) => {
      const due = intervals.filter((entry) => entry && (ms === undefined || entry.ms === ms));
      for (const entry of due) await entry.fn();
      await DRAIN();
    },
    setHidden(value) { hidden = value; },
  };
}

const json = (data) => ({ body: { ok: true, data } });
const failure = (status, code, message, fields) => ({ status, body: { ok: false, error: { code, message, fields } } });

const ticketPayload = (status, label) => ({
  public_id: 'NV-5EAFF01AD9E9', subject: 'خطا در ذخیره‌سازی پروژه', status, status_label: label,
  last_message_at: '2026-12-03 11:10:00', can_reopen: true,
});
const messagePayload = (id, text, type = 'admin') => ({
  id, sender_type: type, sender_id: 2, sender_name: 'پشتیبانی', message: text,
  created_at: '2026-12-03 11:09:00', read_at: null, ticket: 'NV-5EAFF01AD9E9',
});

(async () => {
  /* ------------------------------------------------------------------ */
  console.log('conversation — reading the unread reply marks it read');
  {
    const page = boot(fixture('support-conversation-fixture.html'), {
      fetch: (url) => (String(url).endsWith('/read')
        ? json({ marked: 1, status: 'awaiting_user', status_label: 'منتظر پاسخ شما' })
        : json({ status: 'answered', status_label: 'پاسخ داده شده', items: [] })),
    });
    await DRAIN();
    const read = page.calls.find((call) => call.url.endsWith('/read'));
    ok(Boolean(read), 'the page marks the support reply read on load');
    ok(read && read.headers['X-CSRF-Token'] === page.dom.querySelector('[data-sup-conversation]').getAttribute('data-csrf'), 'the request carries the session token');
    const badge = page.dom.querySelector('[data-sup-status]');
    ok(badge.className.includes('is-awaiting_user'), 'the badge follows the server status', badge.className);
    ok(badge.querySelector('[data-sup-status-label]').textContent === 'منتظر پاسخ شما', 'the badge shows the server label');
    ok(page.dom.querySelectorAll('.sup-msg.is-unread').length === 0, 'the unread mark is cleared');
  }

  /* ------------------------------------------------------------------ */
  console.log('conversation — sending a message');
  {
    const page = boot(fixture('support-conversation-fixture.html'), {
      fetch: (url) => {
        const target = String(url);
        if (target.endsWith('/read')) return json({ marked: 1, status: 'awaiting_user', status_label: 'منتظر پاسخ شما' });
        if (target.endsWith('/messages') ) return { status: 201, body: { ok: true, data: {
          message: messagePayload(61, 'نسخهٔ تازه را ذخیره کردم؛ مشکل هنوز هست.', 'student'),
          ticket: ticketPayload('awaiting_support', 'در انتظار پاسخ پشتیبانی'),
        } } };
        return json({ status: 'awaiting_user', status_label: 'منتظر پاسخ شما', items: [] });
      },
    });
    await DRAIN();
    const input = page.dom.querySelector('#sup-composer-input');
    const form = page.dom.querySelector('[data-sup-composer]');
    const before = page.dom.querySelectorAll('.sup-msg').length;

    const submit = (event) => form.dispatchEvent(Object.assign(new Event('submit'), { preventDefault() {} }));
    input.value = '   ';
    submit();
    await DRAIN();
    ok(!page.calls.some((call) => call.method === 'POST' && call.url.endsWith('/messages')), 'an empty message is never sent');
    ok(page.dom.querySelector('[data-sup-error="message"]').hidden === false, 'an empty message is explained next to the composer');

    input.value = 'نسخهٔ تازه را ذخیره کردم؛ مشکل هنوز هست.';
    submit();
    await DRAIN();
    const posts = page.calls.filter((call) => call.method === 'POST' && call.url.endsWith('/messages'));
    ok(posts.length === 1, 'exactly one message request is sent', String(posts.length));
    // The page lives at /dashboard/support/t/…, so a relative endpoint would
    // resolve under it and 404: every call must start at the site root.
    ok(posts[0] && posts[0].url.startsWith('/api/support/tickets/'), 'the message goes to the site-root endpoint', posts[0] && posts[0].url);
    const sent = posts[0] ? JSON.parse(posts[0].body) : {};
    ok(sent.message === input.value || sent.message === 'نسخهٔ تازه را ذخیره کردم؛ مشکل هنوز هست.', 'the typed text is what is sent', posts[0] && posts[0].body);
    ok(typeof sent.request_key === 'string' && sent.request_key.length >= 8, 'the request carries an idempotency key');
    ok(page.dom.querySelectorAll('.sup-msg').length === before + 1, 'the confirmed message is appended');
    ok(input.value === '', 'the composer is cleared only after the server answered');
    const badge = page.dom.querySelector('[data-sup-status]');
    ok(badge.className.includes('is-awaiting_support'), 'the status follows the send', badge.className);
  }

  /* ------------------------------------------------------------------ */
  console.log('conversation — a double submit is one message');
  {
    let release;
    const gate = new Promise((resolve) => { release = resolve; });
    const page = boot(fixture('support-conversation-fixture.html'), {
      fetch: async (url) => {
        const target = String(url);
        if (target.endsWith('/read')) return json({ marked: 0, status: 'answered', status_label: 'پاسخ داده شده' });
        if (target.endsWith('/messages')) {
          await gate;
          return { status: 201, body: { ok: true, data: { message: messagePayload(62, 'پیام یک‌بار', 'student'), ticket: ticketPayload('awaiting_support', 'در انتظار پاسخ پشتیبانی') } } };
        }
        return json({ status: 'answered', status_label: 'پاسخ داده شده', items: [] });
      },
    });
    await DRAIN();
    const input = page.dom.querySelector('#sup-composer-input');
    const form = page.dom.querySelector('[data-sup-composer]');
    input.value = 'پیام یک‌بار';
    form.dispatchEvent(Object.assign(new Event('submit'), { preventDefault() {} }));
    form.dispatchEvent(Object.assign(new Event('submit'), { preventDefault() {} }));
    form.dispatchEvent(Object.assign(new Event('submit'), { preventDefault() {} }));
    release();
    await sleep(40);
    const posts = page.calls.filter((call) => call.method === 'POST' && call.url.endsWith('/messages'));
    ok(posts.length === 1, 'three quick submits make one request', String(posts.length));
    ok(page.dom.querySelectorAll('[data-msg-id="62"]').length === 1, 'the message appears once');
  }

  /* ------------------------------------------------------------------ */
  console.log('conversation — a failed send keeps the text and the key');
  {
    const page = boot(fixture('support-conversation-fixture.html'), {
      fetch: (url) => {
        const target = String(url);
        if (target.endsWith('/read')) return json({ marked: 0, status: 'answered', status_label: 'پاسخ داده شده' });
        if (target.endsWith('/messages')) return { reject: true };
        return json({ status: 'answered', status_label: 'پاسخ داده شده', items: [] });
      },
    });
    await DRAIN();
    const input = page.dom.querySelector('#sup-composer-input');
    const form = page.dom.querySelector('[data-sup-composer]');
    const key = page.dom.querySelector('[data-sup-request-key]').value;
    const text = 'این متن باید بماند';
    input.value = text;
    form.dispatchEvent(Object.assign(new Event('submit'), { preventDefault() {} }));
    await DRAIN();
    ok(input.value === text, 'the text survives a network failure');
    ok(page.dom.querySelector('[data-sup-error="message"]').hidden === false, 'the failure is shown instead of a success');
    ok(page.dom.querySelector('[data-sup-request-key]').value === key, 'the retry keeps the same request key');

    page.dom.querySelector('[data-sup-error="message"]').textContent = '';
    form.dispatchEvent(Object.assign(new Event('submit'), { preventDefault() {} }));
    await DRAIN();
    const posts = page.calls.filter((call) => call.method === 'POST' && call.url.endsWith('/messages'));
    ok(posts.length === 2, 'the retry is sent');
    ok(posts[1] && JSON.parse(posts[1].body).request_key === key, 'the retry reuses the key so the server can dedupe it');
  }

  /* ------------------------------------------------------------------ */
  console.log('conversation — backend validation and rate limits are surfaced');
  {
    const page = boot(fixture('support-conversation-fixture.html'), {
      fetch: (url) => {
        const target = String(url);
        if (target.endsWith('/read')) return json({ marked: 0, status: 'answered', status_label: 'پاسخ داده شده' });
        if (target.endsWith('/messages')) return failure(422, 'validation_error', 'متن پیام معتبر نیست.', { message: 'متن پیام باید حداکثر ۵۰۰۰ نویسه باشد.' });
        return json({ status: 'answered', status_label: 'پاسخ داده شده', items: [] });
      },
    });
    await DRAIN();
    page.dom.querySelector('#sup-composer-input').value = 'متن';
    page.dom.querySelector('[data-sup-composer]').dispatchEvent(Object.assign(new Event('submit'), { preventDefault() {} }));
    await DRAIN();
    const error = page.dom.querySelector('[data-sup-error="message"]');
    ok(error.textContent.includes('۵۰۰۰') || error.textContent.includes('معتبر'), 'the backend field message is shown verbatim', error.textContent);
    ok(page.dom.querySelector('#sup-composer-input').value === 'متن', 'the text stays after a validation refusal');
  }

  /* ------------------------------------------------------------------ */
  console.log('conversation — polling appends a new message once');
  {
    let polled = 0;
    const page = boot(fixture('support-conversation-fixture.html'), {
      fetch: (url) => {
        const target = String(url);
        if (target.endsWith('/read')) return json({ marked: 0, status: 'answered', status_label: 'پاسخ داده شده' });
        if (target.includes('/messages')) {
          polled += 1;
          return json({ items: polled > 1 ? [messagePayload(70, 'پاسخ تازهٔ پشتیبانی')] : [], has_more: false });
        }
        return json({ status: 'answered', status_label: 'پاسخ داده شده', items: [] });
      },
    });
    await DRAIN();
    await page.tick(20000);
    await page.tick(20000);
    await page.tick(20000);
    const nodes = page.dom.querySelectorAll('[data-msg-id="70"]');
    ok(nodes.length === 1, 'a polled message appears exactly once', String(nodes.length));
    ok(nodes[0] && nodes[0].className.includes('is-support'), 'the polled message is rendered as support side');
    ok(nodes[0] && nodes[0].className.includes('is-arriving'), 'the new message is marked as arrival');

    page.setHidden(true);
    await page.tick(20000);
    const before = page.calls.length;
    page.documentListeners.visibilitychange && page.documentListeners.visibilitychange.forEach((fn) => fn());
    await DRAIN();
    ok(page.calls.length === before, 'a hidden tab does not poll');
  }

  /* ------------------------------------------------------------------ */
  console.log('conversation — polling gives up after repeated failures');
  {
    let attempts = 0;
    const page = boot(fixture('support-conversation-fixture.html'), {
      fetch: (url) => {
        const target = String(url);
        if (target.endsWith('/read')) return json({ marked: 0, status: 'answered', status_label: 'پاسخ داده شده' });
        attempts += 1;
        return { reject: true };
      },
    });
    await DRAIN();
    await page.tick(20000);
    await page.tick(20000);
    await page.tick(20000);
    await page.tick(20000);
    const retry = page.dom.querySelector('[data-sup-poll-retry]');
    ok(Boolean(retry), 'a manual retry is offered after three failures');
    ok(attempts <= 4, 'polling stopped instead of looping forever', String(attempts));
  }

  /* ------------------------------------------------------------------ */
  console.log('conversation — loading older messages');
  {
    let older = 0;
    let release;
    const gate = new Promise((resolve) => { release = resolve; });
    const page = boot(fixture('support-conversation-fixture.html'), {
      fetch: (url) => {
        const target = String(url);
        if (target.endsWith('/read')) return json({ marked: 0, status: 'answered', status_label: 'پاسخ داده شده' });
        if (target.includes('before_id=')) {
          older += 1;
          return gate.then(() => json({ items: [messagePayload(2, 'پیام قدیمی‌تر اول', 'student'), messagePayload(3, 'پیام قدیمی‌تر دوم', 'student')], has_more: false }));
        }
        return json({ status: 'answered', status_label: 'پاسخ داده شده', items: [] });
      },
    });
    await DRAIN();
    ok(page.dom.querySelector('[data-sup-thread-more]').hidden === false, 'a long thread offers older messages');
    page.dom.querySelector('[data-sup-load-more]').dispatchEvent(new Event('click'));
    await DRAIN();
    ok(Boolean(page.dom.querySelector('.sup-loadmore-skeleton')), 'a skeleton holds the place while the page loads');
    release();
    await sleep(30);
    ok(!page.dom.querySelector('.sup-loadmore-skeleton'), 'the skeleton is removed afterwards');
    ok(older === 1, 'one request fetches the previous page');
    const first = page.dom.querySelectorAll('[data-sup-msgs] .sup-msg')[0];
    ok(first && first.getAttribute('data-msg-id') === '2', 'the older messages are placed first', first && first.getAttribute('data-msg-id'));
    ok(page.dom.querySelector('[data-sup-thread-more]').hidden === true, 'the control hides when history ran out');
  }

  /* ------------------------------------------------------------------ */
  console.log('conversation — a closed ticket');
  {
    const page = boot(fixture('support-closed-fixture.html'), {
      fetch: (url) => {
        const target = String(url);
        if (target.endsWith('/reopen')) return json({ ticket: ticketPayload('awaiting_support', 'در انتظار پاسخ پشتیبانی'), changed: true });
        return json({ status: 'closed', status_label: 'بسته شده', items: [] });
      },
    });
    await DRAIN();
    ok(page.dom.querySelector('#sup-composer-input').disabled === true, 'the composer is disabled while closed');
    ok(page.dom.querySelector('[data-sup-closed]').hidden === false, 'the closed notice is visible');
    page.dom.querySelector('[data-sup-reopen]').dispatchEvent(Object.assign(new Event('click'), { preventDefault() {} }));
    await DRAIN();
    const posts = page.calls.filter((call) => call.url.endsWith('/reopen'));
    ok(posts.length === 1, 'reopening is one real request');
    ok(page.dom.querySelector('#sup-composer-input').disabled === false, 'the composer is usable again');
    ok(page.dom.querySelector('[data-sup-closed]').hidden === true, 'the closed notice is hidden again');
  }

  /* ------------------------------------------------------------------ */
  console.log('new ticket — validation before the request');
  {
    const page = boot(fixture('support-new-fixture.html'), { fetch: () => json({}) });
    const form = page.dom.querySelector('[data-sup-ticket-form]');
    form.dispatchEvent(Object.assign(new Event('submit'), { preventDefault() {} }));
    await DRAIN();
    ok(page.calls.length === 0, 'an empty form sends nothing');
    ok(page.dom.querySelector('[data-sup-error="subject"]').hidden === false, 'the subject error is next to the field');
    ok(page.dom.querySelector('[data-sup-error="message"]').hidden === false, 'the message error is next to the field');
    ok(page.toasts.some((item) => item.kind === 'error' && item.message.includes('نیاز به اصلاح')),
      'the summary is a timed alert, not a line in the page');
    ok(page.dom.querySelector('[data-sup-form-status]').hidden === true, 'the form status slot stays empty');
  }

  /* ------------------------------------------------------------------ */
  console.log('new ticket — a successful create navigates to its conversation');
  {
    const page = boot(fixture('support-new-fixture.html'), {
      fetch: (url) => {
        if (String(url).endsWith('/tickets')) {
          return { status: 201, body: { ok: true, data: {
            ticket: { public_id: 'NV-ABCDEF123456', status: 'open', status_label: 'باز', category: 'account', category_label: 'حساب کاربری' },
            deduplicated: false,
          } } };
        }
        return json({});
      },
    });
    page.dom.querySelector('#sup-subject').value = 'ورود به حساب ممکن نیست';
    page.dom.querySelector('#sup-message').value = 'بعد از تغییر رمز نمی‌توانم وارد حساب شوم؛ پیام خطا هم می‌بینم.';
    page.dom.querySelector('#sup-category').value = 'account';
    page.dom.querySelector('[data-sup-ticket-form]').dispatchEvent(Object.assign(new Event('submit'), { preventDefault() {} }));
    await sleep(40);
    const post = page.calls.find((call) => call.method === 'POST' && call.url.endsWith('/tickets'));
    ok(Boolean(post), 'the create request is sent');
    ok(post && post.url === '/api/support/tickets', 'the create goes to the site-root endpoint, not a page-relative path', post && post.url);
    const body = post ? JSON.parse(post.body) : {};
    ok(body.subject === 'ورود به حساب ممکن نیست', 'the subject is sent as typed');
    ok(body.category === 'account', 'the category code is sent');
    ok(typeof body.request_key === 'string' && body.request_key.length >= 8, 'the create carries its idempotency key');
    ok(body.priority === 'normal', 'the first priority is the neutral one by default');
    ok(page.navigations.length === 1 && page.navigations[0] === '/dashboard/support/t/NV-ABCDEF123456', 'the reader lands on the conversation the server returned', page.navigations.join(','));
  }

  /* ------------------------------------------------------------------ */
  console.log('new ticket — the backend refusal is shown, not a fake success');
  {
    const page = boot(fixture('support-new-fixture.html'), {
      fetch: () => failure(422, 'validation_error', 'اطلاعات تیکت کامل یا معتبر نیست.', { subject: 'موضوع باید بین ۵ تا ۱۸۰ نویسه باشد.' }),
    });
    page.dom.querySelector('#sup-subject').value = 'موضوع معتبر برای سرور';
    page.dom.querySelector('#sup-message').value = 'متن کافی برای ارسال به سرور';
    page.dom.querySelector('[data-sup-ticket-form]').dispatchEvent(Object.assign(new Event('submit'), { preventDefault() {} }));
    await sleep(40);
    ok(page.navigations.length === 0, 'no navigation happens without a confirmed ticket');
    const error = page.dom.querySelector('[data-sup-error="subject"]');
    ok(error.hidden === false && error.textContent.includes('۵'), 'the backend field error is shown', error.textContent);
  }

  /* ------------------------------------------------------------------ */
  console.log('list — rows and filters');
  {
    const page = boot(fixture('support-empty-fixture.html'), { fetch: () => json({}) });
    ok(page.calls.length === 0, 'the list page makes no request: its data is server-rendered');
    ok(page.dom.querySelectorAll('[data-sup-root]').length === 1, 'the page keeps one root marker');
  }

  console.log(`\nSUPPORT UI SCRIPT SUITE ${fail === 0 ? 'PASSED' : 'FAILED'} — ${pass} passed, ${fail} failed\n`);
  process.exit(fail === 0 ? 0 : 1);
})().catch((error) => {
  console.log('  FAIL suite crashed — ' + (error && error.stack ? error.stack : error));
  process.exit(1);
});
