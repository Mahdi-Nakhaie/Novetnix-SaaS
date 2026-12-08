/* NOVENTIX — Student Support Center behaviour.

   The three support pages are complete without this file: the list filters are
   ordinary GET controls, the new-ticket form posts to tickets/create, the
   composer posts to tickets/reply and the reopen button carries a formaction.
   This script only removes reloads, and every one of its requests goes through
   the same /api/support endpoints with the session CSRF token.

   Rules it keeps:
     · one request per operation at a time — a second click is ignored, not
       queued, so a slow network can never send a message twice;
     · the composer text is cleared only after the server confirms the message,
       and a failed send keeps the text and the request key so a retry either
       stores it once or is recognised as the same request;
     · polling is bounded: it pauses on a hidden tab, stops after three
       consecutive failures, and offers a manual retry instead of retrying
       forever;
     · nothing is announced as saved before the server answered. */
(() => {
  const root = document.querySelector('[data-sup-root], [data-sup-new], [data-sup-conversation]');
  if (!root) return;

  const reduceMotion = window.matchMedia
    ? window.matchMedia('(prefers-reduced-motion: reduce)').matches
    : false;
  const POLL_MS = 20000;

  const escape = (value) => String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');

  const multiline = (value) => escape(value).replace(/\r?\n/g, '<br>');

  // Static icons are built as nodes, never as markup carrying message text.
  const iconSvg = (d, size = 15) => {
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('width', String(size));
    svg.setAttribute('height', String(size));
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.7');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    const path = document.createElementNS(ns, 'path');
    path.setAttribute('d', d);
    svg.append(path);
    return svg;
  };

  const TICK_PATH = 'M5 12.6 9.7 17.3 19 7.4';

  // The backend answers {ok:true,data} or {ok:false,error:{code,message,fields}}.
  class RequestError extends Error {
    constructor(kind, status, body) {
      super(kind);
      this.kind = kind;          // 'network' | 'http'
      this.status = status;
      this.body = body || null;
      this.fields = (body && body.error && body.error.fields) || null;
      this.code = (body && body.error && body.error.code) || '';
    }
    get message() {
      if (this.kind === 'network') return 'ارتباط با سرور برقرار نشد. اتصال خود را بررسی کنید و دوباره تلاش کنید.';
      if (this.body && this.body.error && this.body.error.message) return this.body.error.message;
      if (this.status === 419) return 'نشست شما منقضی شده است؛ صفحه را دوباره بارگذاری کنید.';
      if (this.status === 401) return 'برای ادامه باید دوباره وارد حساب شوید.';
      return 'درخواست انجام نشد. کمی بعد دوباره تلاش کنید.';
    }
  }

  // Every endpoint is called from the site root. The conversation lives at
  // /dashboard/support/t/{id}, so a relative path would resolve under that
  // page and never reach the API.
  async function api(pathname, options = {}) {
    const headers = { Accept: 'application/json' };
    if (options.body !== undefined) headers['Content-Type'] = 'application/json';
    if (options.csrf) headers['X-CSRF-Token'] = options.csrf;
    let response;
    try {
      response = await fetch(pathname, {
        method: options.method || 'GET',
        headers,
        body: options.body === undefined ? undefined : JSON.stringify(options.body),
      });
    } catch (error) {
      throw new RequestError('network', 0, null);
    }
    let body = null;
    try { body = await response.json(); } catch (error) { body = null; }
    if (!response.ok || !body || body.ok !== true) throw new RequestError('http', response.status, body);
    return body.data;
  }

  const setBusy = (button, busy, label, busyLabel) => {
    if (!button) return;
    button.disabled = busy;
    if (busy) button.setAttribute('aria-busy', 'true');
    else button.removeAttribute('aria-busy');
    if (label) {
      const target = button.querySelector('[data-sup-submit-label], [data-sup-send-label]') || button;
      if (busy && busyLabel) target.textContent = busyLabel;
      else target.textContent = label;
    }
  };

  const say = (node, text, kind) => {
    if (!node) return;
    node.textContent = text || '';
    node.classList.toggle('is-error', kind === 'error');
    node.classList.toggle('is-success', kind === 'success');
    node.hidden = !text;
  };

  /* The result of a ticket action is a timed alert over the page, not a coloured
     line inside the form. A field's own error still sits next to that field, so
     only the section's status slot goes through here. */
  const notify = (node, text, kind) => {
    if (text && typeof window.pnToast === 'function') {
      say(node, '', '');
      window.pnToast(text, kind === 'success' ? 'success' : 'error');
      return;
    }
    say(node, text, kind);
  };

  /* ------------------------------------------------------------------ *
   * Shared: a live character counter for every bounded field
   * ------------------------------------------------------------------ */
  const counters = root.querySelectorAll('[data-sup-count-for]');
  counters.forEach((counter) => {
    const field = document.getElementById(counter.getAttribute('data-sup-count-for'));
    if (!field) return;
    const max = Number(field.getAttribute('maxlength')) || 0;
    const paint = () => {
      const length = Array.from(field.value || '').length;
      counter.textContent = max ? `${length.toLocaleString('fa-IR')} / ${max.toLocaleString('fa-IR')}` : '';
      counter.classList.toggle('is-over', max > 0 && length > max);
    };
    field.addEventListener('input', paint);
    paint();
  });

  /* ------------------------------------------------------------------ *
   * List: a whole row is a shortcut to its ticket
   * ------------------------------------------------------------------ */
  const list = document.querySelector('[data-sup-root]');
  if (list) {
    list.querySelectorAll('.sup-row[data-href]').forEach((row) => {
      row.addEventListener('click', (event) => {
        if (event.target.closest('a')) return;
        window.location.assign(row.getAttribute('data-href'));
      });
      row.querySelectorAll('a').forEach((link) => {
        link.addEventListener('click', (event) => event.stopPropagation());
      });
    });
    list.querySelectorAll('[data-sup-autosubmit]').forEach((select) => {
      select.addEventListener('change', () => {
        const form = select.closest('form');
        if (form) form.submit();
      });
    });
  }

  /* ------------------------------------------------------------------ *
   * New ticket
   * ------------------------------------------------------------------ */
  const newForm = document.querySelector('[data-sup-ticket-form]');
  if (newForm) {
    const csrf = (newForm.querySelector('input[name="csrf"]') || {}).value || '';
    const keyField = newForm.querySelector('input[name="request_key"]');
    const subject = newForm.querySelector('#sup-subject');
    const message = newForm.querySelector('#sup-message');
    const category = newForm.querySelector('#sup-category');
    const status = newForm.querySelector('[data-sup-form-status]');
    const submit = newForm.querySelector('[data-sup-submit]');
    const messageMin = Number(message.getAttribute('minlength')) || 0;
    const subjectMin = Number(subject.getAttribute('minlength')) || 0;
    const fileInput = newForm.querySelector('[data-sup-file-input]');
    const fileList = newForm.querySelector('[data-sup-file-list]');
    const MAX_FILES = 3;
    let selectedFiles = [];
    let inFlight = false;

    const sizeLabel = (bytes) => {
      const kb = bytes / 1024;
      if (kb < 1024) return `${Math.max(1, Math.round(kb)).toLocaleString('fa-IR')} کیلوبایت`;
      return `${(kb / 1024).toLocaleString('fa-IR', { maximumFractionDigits: 1 })} مگابایت`;
    };

    const paintFiles = () => {
      if (!fileList) return;
      fileList.textContent = '';
      selectedFiles.forEach((file) => {
        const item = document.createElement('li');
        item.className = 'sup-files__item';
        const name = document.createElement('span');
        name.textContent = file.name;
        const size = document.createElement('small');
        size.textContent = sizeLabel(file.size);
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'sup-files__remove';
        remove.setAttribute('aria-label', `حذف ${file.name}`);
        remove.append(iconSvg('M6.8 6.8l10.4 10.4M17.2 6.8 6.8 17.2', 16));
        remove.addEventListener('click', () => {
          selectedFiles = selectedFiles.filter((entry) => entry !== file);
          paintFiles();
        });
        item.append(name, size, remove);
        fileList.append(item);
      });
      if (fileInput) fileInput.disabled = selectedFiles.length >= MAX_FILES;
    };

    if (fileInput) {
      fileInput.addEventListener('change', () => {
        const incoming = Array.from(fileInput.files || []);
        fileInput.value = '';
        const room = MAX_FILES - selectedFiles.length;
        const accepted = incoming.slice(0, Math.max(0, room));
        accepted.forEach((file) => { if (!selectedFiles.includes(file)) selectedFiles.push(file); });
        say(fieldErrorNode('files'), '', '');
        paintFiles();
        if (incoming.length > accepted.length) {
          say(fieldErrorNode('files'), `حداکثر ${MAX_FILES.toLocaleString('fa-IR')} فایل می‌توانید پیوست کنید.`, 'error');
        }
      });
    }

    function fieldErrorNode(name) { return newForm.querySelector(`[data-sup-error="${name}"]`); }

    const uploadFiles = async (publicId) => {
      if (!selectedFiles.length) return;
      const body = new FormData();
      selectedFiles.forEach((file) => body.append('files[]', file, file.name));
      let response;
      try {
        response = await fetch(`/api/support/tickets/${encodeURIComponent(publicId)}/attachments`, {
          method: 'POST',
          headers: { Accept: 'application/json', 'X-CSRF-Token': csrf },
          body,
        });
      } catch (error) {
        throw new RequestError('network', 0, null);
      }
      let payload = null;
      try { payload = await response.json(); } catch (error) { payload = null; }
      if (!response.ok || !payload || payload.ok !== true) throw new RequestError('http', response.status, payload);
      return payload.data;
    };

    const fieldError = (name, text) => {
      const node = newForm.querySelector(`[data-sup-error="${name}"]`);
      if (!node) return;
      node.textContent = text || '';
      node.hidden = !text;
      const field = node.closest('.sup-field');
      if (field) field.classList.toggle('has-error', Boolean(text));
    };

    const clearErrors = () => ['subject', 'message', 'category'].forEach((name) => fieldError(name, ''));

    const validate = () => {
      clearErrors();
      let firstInvalid = null;
      const rules = [
        ['subject', subject, subjectMin, 'عنوان درخواست را کامل بنویسید.'],
        ['message', message, messageMin, 'شرح درخواست را با جزئیات بنویسید.'],
      ];
      rules.forEach(([name, field, min, text]) => {
        const length = Array.from(field.value.trim()).length;
        if (length < min) { fieldError(name, text); firstInvalid = firstInvalid || field; }
        else if (length > Number(field.getAttribute('maxlength'))) { fieldError(name, 'متن بیش از حد بلند است.'); firstInvalid = firstInvalid || field; }
      });
      if (!category.value) { fieldError('category', 'دستهٔ درخواست را انتخاب کنید.'); firstInvalid = firstInvalid || category; }
      if (firstInvalid) firstInvalid.focus();
      return !firstInvalid;
    };

    newForm.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (inFlight) return;
      if (!validate()) { notify(status, 'چند فیلد نیاز به اصلاح دارد.', 'error'); return; }
      inFlight = true;
      say(status, '', '');
      setBusy(submit, true, 'ثبت تیکت', 'در حال ثبت...');
      try {
        const data = await api('/api/support/tickets', {
          method: 'POST',
          csrf,
          body: {
            subject: subject.value.trim(),
            message: message.value.trim(),
            category: category.value,
            priority: newForm.querySelector('#sup-priority').value,
            request_key: keyField.value,
          },
        });
        const ticket = data.ticket || {};
        if (selectedFiles.length) {
          say(status, 'در حال پیوست فایل‌ها...', '');
          try {
            await uploadFiles(ticket.public_id);
          } catch (error) {
            notify(status, error.message || error, 'error');
            setBusy(submit, false, 'ثبت تیکت', '');
            inFlight = false;
            return;
          }
        }
        notify(status, `تیکت ${ticket.public_id} ثبت شد؛ در حال باز کردن مکالمه...`, 'success');
        setBusy(submit, true, 'ثبت تیکت', 'در حال انتقال...');
        window.location.assign(`/dashboard/support/t/${encodeURIComponent(ticket.public_id)}`);
      } catch (error) {
        setBusy(submit, false, 'ثبت تیکت', '');
        if (error.fields) {
          Object.keys(error.fields).forEach((name) => fieldError(name, error.fields[name]));
        }
        if (error.code === 'rate_limited' && error.body && error.body.error && error.body.error.retry_after) {
          const minutes = Math.max(1, Math.round(error.body.error.retry_after / 60));
          notify(status, `${error.message} (حدود ${minutes.toLocaleString('fa-IR')} دقیقه)`, 'error');
        } else if (error.kind === 'network') {
          notify(status, error.message, 'error');
        } else {
          notify(status, error.message, 'error');
        }
        // The request key is kept: a retry of the same submission is deduped by
        // the server instead of creating a second ticket.
        inFlight = false;
      }
    });
  }

  /* ------------------------------------------------------------------ *
   * Conversation
   * ------------------------------------------------------------------ */
  const conv = document.querySelector('[data-sup-conversation]');
  if (conv) {
    const csrf = conv.getAttribute('data-csrf') || '';
    const ticket = conv.getAttribute('data-ticket') || '';
    const base = `/api/support/tickets/${encodeURIComponent(ticket)}`;
    const thread = conv.querySelector('[data-sup-msgs]');
    const statusSlot = conv.querySelector('[data-sup-status-slot]');
    const threadStatus = conv.querySelector('[data-sup-thread-status]');
    const more = conv.querySelector('[data-sup-thread-more]');
    const loadMore = conv.querySelector('[data-sup-load-more]');
    const composer = conv.querySelector('[data-sup-composer]');
    const input = composer.querySelector('textarea[name="body"]');
    const send = composer.querySelector('[data-sup-send]');
    const sendError = composer.querySelector('[data-sup-error="message"]');
    const keyField = composer.querySelector('[data-sup-request-key]');
    const closedPanel = conv.querySelector('[data-sup-closed]');
    const reopenButton = conv.querySelector('[data-sup-reopen]');
    const markReadForm = conv.querySelector('[data-sup-markread]');
    const statusEl = statusSlot ? statusSlot.querySelector('[data-sup-status]') : null;

    let sending = false;
    let polling = null;
    let pollFailures = 0;
    let lastId = Number(conv.getAttribute('data-last-id')) || 0;
    let hasMore = conv.getAttribute('data-has-more') === '1';
    let status = conv.getAttribute('data-status') || 'open';
    let pollTimer = null;

    const fa = (value) => String(value).replace(/[0-9]/g, (digit) => '۰۱۲۳۴۵۶۷۸۹'[Number(digit)]);
    const timeLabel = (iso) => {
      if (!iso) return '—';
      try {
        return new Intl.DateTimeFormat('fa-IR', { calendar: 'persian', dateStyle: 'short', timeStyle: 'short' }).format(new Date(iso));
      } catch (error) {
        return iso;
      }
    };

    const applyStatus = (next, label) => {
      if (!next) return;
      const changed = next !== status;
      status = next;
      conv.setAttribute('data-status', next);
      if (statusEl && label) {
        statusEl.className = `sup-badge is-${next}`;
        statusEl.setAttribute('data-sup-status', next);
        const text = statusEl.querySelector('[data-sup-status-label]');
        if (text) text.textContent = label;
      }
      const closed = next === 'closed';
      if (closed && closedPanel) {
        closedPanel.hidden = false;
        if (input) input.disabled = true;
        if (send) send.disabled = true;
      } else if (closedPanel) {
        closedPanel.hidden = true;
        if (input) input.disabled = false;
        if (send) send.disabled = false;
      }
      return changed;
    };

    const ticksNode = (read) => {
      const span = document.createElement('span');
      span.className = `sup-msg__ticks${read ? ' is-read' : ''}`;
      span.setAttribute('aria-label', read ? 'خوانده شده' : 'خوانده نشده');
      span.setAttribute('title', read ? 'خوانده شده' : 'خوانده نشده');
      span.append(iconSvg(TICK_PATH));
      if (read) span.append(iconSvg(TICK_PATH));
      return span;
    };

    const bubble = (message, arriving) => {
      const mine = message.sender_type === 'student';
      const item = document.createElement('li');
      item.className = `sup-msg ${mine ? 'is-mine' : 'is-support'}${mine || message.read_at ? '' : ' is-unread'}${arriving ? ' is-arriving' : ''}`;
      item.setAttribute('data-msg-id', String(message.id));
      item.setAttribute('data-sender', message.sender_type);
      item.innerHTML =
        `<div class="sup-msg__who"><span>${mine ? 'شما' : 'پشتیبانی Noventix'}</span></div>` +
        `<div class="sup-msg__bubble"><p>${multiline(message.message)}</p></div>` +
        `<div class="sup-msg__meta"><time datetime="${escape(message.created_at)}">${escape(timeLabel(message.created_at))}</time></div>`;
      if (mine) {
        const meta = item.querySelector('.sup-msg__meta');
        if (meta) meta.append(ticksNode(Boolean(message.read_at)));
      }
      return item;
    };

    const append = (message, arriving) => {
      if (!thread) return false;
      if (thread.querySelector(`[data-msg-id="${message.id}"]`)) return false;
      thread.append(bubble(message, arriving));
      lastId = Math.max(lastId, Number(message.id) || 0);
      const empty = conv.querySelector('[data-sup-thread-empty]');
      if (empty) empty.hidden = true;
      return true;
    };

    // The whole page is inserted before the same anchor, oldest first, so the
    // order the server sent is kept instead of being reversed entry by entry.
    const prependAll = (messages) => {
      if (!thread || !messages.length) return;
      const anchor = thread.firstElementChild;
      messages.forEach((message) => {
        if (thread.querySelector(`[data-msg-id="${message.id}"]`)) return;
        const node = bubble(message, false);
        if (anchor) thread.insertBefore(node, anchor);
        else thread.append(node);
      });
    };

    const scrollToEnd = () => {
      if (!thread || reduceMotion) return;
      const last = thread.lastElementChild;
      if (last && last.scrollIntoView) last.scrollIntoView({ block: 'end', behavior: 'smooth' });
    };

    const markRead = async (silent) => {
      try {
        const data = await api(`${base}/read`, { method: 'POST', csrf });
        thread.querySelectorAll('.sup-msg.is-support.is-unread').forEach((item) => item.classList.remove('is-unread'));
        const fresh = thread.querySelectorAll('.sup-msg__read.is-new');
        fresh.forEach((node) => node.remove());
        if (data && data.status) applyStatus(data.status, data.status_label);
        if (markReadForm) {
          const button = markReadForm.querySelector('button');
          if (button) { button.disabled = true; button.textContent = 'پیام‌ها خوانده شد'; }
        }
      } catch (error) {
        // Reading is a courtesy; a failure here must not disturb the thread.
        if (!silent) notify(threadStatus, error.message, 'error');
      }
    };

    // The two ticks on the student's own messages follow what support has read.
    const applyReadState = (message) => {
      const item = thread && thread.querySelector(`[data-msg-id="${message.id}"]`);
      if (!item || item.getAttribute('data-sender') !== 'student') return;
      const slot = item.querySelector('.sup-msg__ticks');
      if (!slot) return;
      const read = Boolean(message.read_at);
      slot.classList.toggle('is-read', read);
      slot.setAttribute('aria-label', read ? 'خوانده شده' : 'خوانده نشده');
      slot.setAttribute('title', read ? 'خوانده شده' : 'خوانده نشده');
      slot.replaceChildren();
      slot.append(iconSvg(TICK_PATH));
      if (read) slot.append(iconSvg(TICK_PATH));
    };

    const poll = async () => {
      if (polling || document.hidden || sending) return;
      polling = true;
      try {
        const detail = await api(`${base}`);
        if (detail.status) applyStatus(detail.status, detail.status_label);
        const messages = await api(`${base}/messages?limit=50`);
        (messages.items || []).forEach((message) => {
          if (Number(message.id) > lastId) append(message, true);
          else applyReadState(message);
        });
        pollFailures = 0;
        say(threadStatus, '', '');
      } catch (error) {
        pollFailures += 1;
        if (pollFailures >= 3) {
          stopPolling();
          notify(threadStatus, `${error.message} برای دریافت پیام‌های تازه دوباره تلاش کنید.`, 'error');
          if (!conv.querySelector('[data-sup-poll-retry]')) {
            const retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'sup-loadmore';
            retry.setAttribute('data-sup-poll-retry', '');
            retry.textContent = 'تلاش دوباره برای دریافت پیام‌ها';
            retry.addEventListener('click', () => {
              retry.remove();
              say(threadStatus, '', '');
              pollFailures = 0;
              startPolling();
              poll();
            });
            if (threadStatus && threadStatus.parentNode) threadStatus.parentNode.insertBefore(retry, threadStatus.nextSibling);
          }
        }
      } finally {
        polling = false;
      }
    };

    const startPolling = () => {
      stopPolling();
      if (document.hidden) return;
      pollTimer = window.setInterval(poll, POLL_MS);
    };

    const stopPolling = () => {
      if (pollTimer !== null) { window.clearInterval(pollTimer); pollTimer = null; }
    };

    if (markReadForm) {
      markReadForm.addEventListener('submit', (event) => { event.preventDefault(); markRead(true); });
      markRead(true);
    }

    // Closing asks first: the button only opens the dialog; the dialog's own
    // submit is what posts to the server.
    const closeDialog = conv.querySelector('[data-sup-confirm-close]');
    const closeForm = closeDialog ? closeDialog.querySelector('form') : null;
    const closeButton = conv.querySelector('[data-sup-close]');
    if (closeForm && closeDialog && closeButton) {
      closeButton.addEventListener('click', (event) => {
        if (typeof closeDialog.showModal === 'function') { event.preventDefault(); closeDialog.showModal(); }
      });
      const cancel = closeDialog.querySelector('[data-sup-confirm-close-no]');
      if (cancel) cancel.addEventListener('click', () => closeDialog.close());
      closeDialog.addEventListener('click', (event) => { if (event.target === closeDialog) closeDialog.close(); });
      closeForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const confirm = closeDialog.querySelector('[data-sup-confirm-close-yes]');
        if (confirm && confirm.disabled) return;
        setBusy(confirm, true, 'بله، تیکت بسته شود', 'در حال بستن...');
        try {
          const data = await api(`${base}/close`, { method: 'POST', csrf });
          const next = data.ticket || {};
          applyStatus(next.status || 'closed', next.status_label || 'بسته شده');
          if (typeof closeDialog.close === 'function') closeDialog.close();
          notify(threadStatus, 'تیکت بسته شد.', 'success');
          window.setTimeout(() => say(threadStatus, '', ''), 4000);
        } catch (error) {
          notify(threadStatus, error.message, 'error');
          setBusy(confirm, false, 'بله، تیکت بسته شود', '');
        }
      });
    }

    if (loadMore) {
      loadMore.addEventListener('click', async () => {
        if (loadMore.getAttribute('aria-busy') === 'true') return;
        const first = thread.firstElementChild;
        const beforeId = first ? Number(first.getAttribute('data-msg-id')) : 0;
        if (!beforeId) return;
        loadMore.setAttribute('aria-busy', 'true');
        loadMore.textContent = 'در حال بارگذاری...';
        // A quiet skeleton where the older messages will land, removed whether
        // the page arrives or the request fails.
        const skeleton = document.createElement('div');
        skeleton.className = 'sup-loadmore-skeleton';
        skeleton.setAttribute('aria-hidden', 'true');
        skeleton.innerHTML = '<span></span><span></span>';
        if (more && more.parentNode) more.parentNode.insertBefore(skeleton, thread);
        try {
          const page = await api(`${base}/messages?before_id=${beforeId}&limit=50`);
          prependAll(page.items || []);
          hasMore = Boolean(page.has_more);
          if (more) more.hidden = !hasMore;
        } catch (error) {
          notify(threadStatus, error.message, 'error');
        } finally {
          skeleton.remove();
          loadMore.removeAttribute('aria-busy');
          loadMore.textContent = 'بارگذاری پیام‌های قبلی';
        }
      });
    }

    const newKey = () => {
      const bytes = new Uint8Array(12);
      if (window.crypto && window.crypto.getRandomValues) window.crypto.getRandomValues(bytes);
      else for (let i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256);
      return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    };

    if (keyField) keyField.value = newKey();

    // The composer grows with the text up to a third of the screen, so a long
    // reply stays readable without pushing the thread out of view.
    const autosize = () => {
      if (!input || !('scrollHeight' in input)) return;
      input.style.height = 'auto';
      const limit = Math.round((window.innerHeight || 480) / 3);
      input.style.height = `${Math.min(input.scrollHeight || 0, limit)}px`;
    };

    const submitMessage = async () => {
      if (sending) return;
      const text = input.value.trim();
      if (!text) {
        say(sendError, 'پیام خالی را نمی‌توان فرستاد.', 'error');
        input.focus();
        return;
      }
      sending = true;
      say(sendError, '', '');
      setBusy(send, true, 'ارسال', 'در حال ارسال...');
      try {
        const data = await api(`${base}/messages`, {
          method: 'POST',
          csrf,
          body: { message: text, request_key: keyField.value },
        });
        if (data.message) append(data.message, false);
        if (data.ticket) applyStatus(data.ticket.status, data.ticket.status_label);
        input.value = '';
        input.dispatchEvent(new Event('input'));
        autosize();
        keyField.value = newKey();
        scrollToEnd();
        notify(threadStatus, 'پیام شما ارسال شد.', 'success');
        window.setTimeout(() => say(threadStatus, '', ''), 4000);
      } catch (error) {
        // The text stays, and so does the request key: if the message did reach
        // the server before the connection dropped, the retry is deduped.
        if (error.fields && error.fields.message) say(sendError, error.fields.message, 'error');
        else say(sendError, error.message, 'error');
      } finally {
        sending = false;
        setBusy(send, false, 'ارسال', '');
      }
    };

    if (composer) {
      composer.addEventListener('submit', (event) => {
        event.preventDefault();
        if (composer.getAttribute('data-sup-reopening') === '1') return;
        submitMessage();
      });
      if (input) {
        input.addEventListener('keydown', (event) => {
          if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            if (!input.disabled) submitMessage();
          }
        });
        input.addEventListener('input', () => {
          // A retry of an unchanged text keeps its key; editing makes a new one.
          if (!keyField.value) keyField.value = newKey();
          say(sendError, '', '');
          autosize();
        });
        autosize();
      }
    }

    if (reopenButton) {
      reopenButton.addEventListener('click', async (event) => {
        event.preventDefault();
        if (reopenButton.disabled) return;
        composer.setAttribute('data-sup-reopening', '1');
        reopenButton.disabled = true;
        setBusy(reopenButton, true, 'درخواست بازگشایی', 'در حال بازگشایی...');
        try {
          const data = await api(`${base}/reopen`, { method: 'POST', csrf });
          if (data.ticket) applyStatus(data.ticket.status, data.ticket.status_label);
          notify(threadStatus, 'تیکت دوباره باز شد؛ می‌توانید پیام بنویسید.', 'success');
          if (input) input.focus();
        } catch (error) {
          notify(threadStatus, error.message, 'error');
          reopenButton.disabled = false;
        } finally {
          composer.removeAttribute('data-sup-reopening');
          setBusy(reopenButton, false, 'درخواست بازگشایی', '');
        }
      });
    }

    document.addEventListener('visibilitychange', () => {
      if (document.hidden) stopPolling();
      else { startPolling(); poll(); }
    });
    window.addEventListener('pageshow', () => { startPolling(); });
    window.addEventListener('pagehide', stopPolling);
    startPolling();
  }
})();
