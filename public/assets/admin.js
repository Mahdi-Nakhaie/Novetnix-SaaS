/*
 * Noventix admin panel behaviour.
 *
 * Everything here is an enhancement: the sidebar is a real set of links, the
 * range presets are real links, the filters are a real GET form and logout is a
 * real POST. With scripting off the panel still navigates, filters and logs out;
 * this file adds the collapse state, the drawer, the dropdown, the logout
 * confirmation, chart drawing and in-place range refresh.
 *
 * No value is computed here that the server does not also send: charts are
 * drawn from the data attribute the page rendered, and a range change asks the
 * panel's own JSON endpoint for the same payload.
 */
(function () {
  'use strict';

  var doc = document;
  doc.documentElement.classList.remove('no-js');
  doc.documentElement.classList.add('js');

  var body = doc.body;
  var SVG_NS = 'http://www.w3.org/2000/svg';

  function fa(value) {
    var digits = '۰۱۲۳۴۵۶۷۸۹';
    return String(value).replace(/[0-9]/g, function (d) { return digits.charAt(+d); });
  }

  function group(value) {
    return String(Math.round(value)).replace(/\B(?=(\d{3})+(?!\d))/g, '٬');
  }

  function faNumber(value) {
    return fa(group(value));
  }

  function faToman(value) {
    return group(value) + ' تومان';
  }

  function metricText(metric) {
    if (!metric || metric.available === false || metric.value === null || metric.value === undefined) {
      return { value: '—', empty: true };
    }
    if (metric.format === 'toman') return { value: faToman(metric.value) };
    if (metric.format === 'percent') return { value: fa(metric.value) + '<span class="adm-metric__unit">٪</span>' };
    return { value: fa(group(metric.value)) };
  }

  /* ---- toast ------------------------------------------------------------ */

  var toastRegion = doc.querySelector('[data-adm-toasts]');
  function toast(message, tone) {
    if (!toastRegion) return;
    var item = doc.createElement('p');
    item.className = 'adm-toast adm-toast--' + (tone === 'err' ? 'err' : 'ok');
    item.textContent = message;
    toastRegion.appendChild(item);
    window.setTimeout(function () { item.remove(); }, 5200);
  }

  /* ---- sidebar collapse (desktop) --------------------------------------- */

  var COLLAPSE_KEY = 'noventix.admin.sidebar';
  var collapseBtn = doc.querySelector('[data-adm-collapse]');
  function applyCollapsed(collapsed) {
    body.classList.toggle('is-collapsed', collapsed);
    if (collapseBtn) collapseBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    doc.dispatchEvent(new CustomEvent('adm:layout'));
  }
  try {
    if (window.localStorage.getItem(COLLAPSE_KEY) === 'collapsed') applyCollapsed(true);
  } catch (e) { /* storage can be blocked; the default stays expanded */ }
  if (collapseBtn) {
    collapseBtn.addEventListener('click', function () {
      var next = !body.classList.contains('is-collapsed');
      applyCollapsed(next);
      try { window.localStorage.setItem(COLLAPSE_KEY, next ? 'collapsed' : 'expanded'); } catch (e) { /* ignore */ }
    });
  }

  /* ---- mobile drawer ---------------------------------------------------- */

  var drawerToggle = doc.querySelector('[data-adm-drawer-toggle]');
  var scrim = doc.querySelector('.adm-scrim');
  var sidebar = doc.getElementById('adm-sidebar');
  function drawerOpen() { return body.classList.contains('is-drawer-open'); }
  function setDrawer(open) {
    body.classList.toggle('is-drawer-open', open);
    if (scrim) scrim.hidden = !open;
    if (drawerToggle) drawerToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open && sidebar) {
      var first = sidebar.querySelector('a, button');
      if (first) first.focus();
    } else if (drawerToggle && doc.activeElement && sidebar && sidebar.contains(doc.activeElement)) {
      drawerToggle.focus();
    }
  }
  if (drawerToggle) {
    drawerToggle.addEventListener('click', function () { setDrawer(!drawerOpen()); });
  }
  if (scrim) scrim.addEventListener('click', function () { setDrawer(false); });
  if (sidebar) {
    sidebar.addEventListener('click', function (event) {
      if (event.target.closest('.adm-nav__link')) setDrawer(false);
    });
  }
  window.addEventListener('resize', function () {
    if (window.innerWidth > 1024 && drawerOpen()) setDrawer(false);
  });

  /* ---- dropdown --------------------------------------------------------- */

  var dropdowns = Array.prototype.slice.call(doc.querySelectorAll('[data-adm-dropdown]'));
  function closeDropdown(dropdown) {
    var trigger = dropdown.querySelector('[data-adm-dropdown-trigger]');
    var menu = dropdown.querySelector('[data-adm-dropdown-menu]');
    if (!trigger || !menu) return;
    trigger.setAttribute('aria-expanded', 'false');
    menu.hidden = true;
  }
  function closeAllDropdowns(except) {
    dropdowns.forEach(function (d) { if (d !== except) closeDropdown(d); });
  }
  dropdowns.forEach(function (dropdown) {
    var trigger = dropdown.querySelector('[data-adm-dropdown-trigger]');
    var menu = dropdown.querySelector('[data-adm-dropdown-menu]');
    if (!trigger || !menu) return;
    trigger.addEventListener('click', function (event) {
      event.stopPropagation();
      var open = trigger.getAttribute('aria-expanded') === 'true';
      closeAllDropdowns(dropdown);
      trigger.setAttribute('aria-expanded', open ? 'false' : 'true');
      menu.hidden = open;
      if (!open) {
        var first = menu.querySelector('a, button');
        if (first) first.focus();
      }
    });
    menu.addEventListener('keydown', function (event) {
      if (event.key === 'Escape') { closeDropdown(dropdown); trigger.focus(); }
    });
  });
  doc.addEventListener('click', function (event) {
    if (!event.target.closest('[data-adm-dropdown]')) closeAllDropdowns(null);
  });

  /* ---- escape closes transient surfaces --------------------------------- */

  doc.addEventListener('keydown', function (event) {
    if (event.key !== 'Escape') return;
    if (drawerOpen()) setDrawer(false);
    closeAllDropdowns(null);
  });

  /* ---- logout confirmation ---------------------------------------------- */

  var logoutForm = doc.querySelector('[data-adm-logout-form]');
  var logoutDialog = doc.getElementById('adm-logout-dialog');
  if (logoutForm && logoutDialog && typeof logoutDialog.showModal === 'function') {
    logoutForm.addEventListener('submit', function (event) {
      event.preventDefault();
      if (logoutDialog.open) return;
      logoutDialog.showModal();
    });
    var confirmBtn = logoutDialog.querySelector('[data-adm-logout-confirm]');
    if (confirmBtn) {
      confirmBtn.addEventListener('click', function () {
        logoutDialog.close();
        logoutForm.submit();
      });
    }
    logoutDialog.addEventListener('click', function (event) {
      if (event.target === logoutDialog) logoutDialog.close();
    });
    Array.prototype.forEach.call(logoutDialog.querySelectorAll('[data-adm-dialog-cancel]'), function (btn) {
      btn.addEventListener('click', function () { logoutDialog.close(); });
    });
  }

  /* ---- generic dialogs -------------------------------------------------- */

  // Any button with data-adm-dialog-open="id" opens that <dialog>. The forms
  // inside post normally, so the confirmation is a convenience, not the guard:
  // the server checks the CSRF token and the current status either way.
  Array.prototype.forEach.call(doc.querySelectorAll('[data-adm-dialog-open]'), function (trigger) {
    var dialog = doc.getElementById(trigger.getAttribute('data-adm-dialog-open'));
    if (!dialog || typeof dialog.showModal !== 'function') return;
    trigger.addEventListener('click', function () { if (!dialog.open) dialog.showModal(); });
    dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });
    Array.prototype.forEach.call(dialog.querySelectorAll('[data-adm-dialog-cancel]'), function (btn) {
      btn.addEventListener('click', function () { dialog.close(); });
    });
  });

  /* ---- progress bars ---------------------------------------------------- */

  // The percentage lives in data-value because the page runs under a CSP that
  // forbids inline style. Setting the width here keeps the bar meaningful while
  // the number beside it stays readable without scripting.
  Array.prototype.forEach.call(doc.querySelectorAll('.adm-progress__fill[data-value]'), function (fill) {
    var value = Number(fill.getAttribute('data-value'));
    if (!isFinite(value)) return;
    fill.style.width = Math.max(0, Math.min(100, value)) + '%';
  });

  /* ---- charts ----------------------------------------------------------- */

  function el(name, attrs) {
    var node = doc.createElementNS(SVG_NS, name);
    for (var key in attrs) if (Object.prototype.hasOwnProperty.call(attrs, key)) node.setAttribute(key, attrs[key]);
    return node;
  }

  function compactTick(value, unit) {
    if (value === 0) return '۰';
    if (unit === 'toman') {
      if (value >= 1000000000) return fa((value / 1000000000).toFixed(1).replace('.0', '')) + ' میلیارد';
      if (value >= 1000000) return fa((value / 1000000).toFixed(1).replace('.0', '')) + ' میلیون';
      if (value >= 1000) return fa(Math.round(value / 1000)) + ' هزار';
    }
    return fa(group(value));
  }

  function niceMax(value) {
    if (value <= 0) return 4;
    var magnitude = Math.pow(10, Math.floor(Math.log10(value)));
    var step = magnitude / 2;
    return Math.ceil(value / step) * step;
  }

  function drawChart(root, onPoint) {
    var canvas = root.querySelector('[data-adm-chart-canvas]');
    if (!canvas) return;
    var empty = root.querySelector('[data-adm-chart-empty]');
    var data;
    try { data = JSON.parse(root.getAttribute('data-adm-chart') || '{}'); } catch (e) { data = {}; }
    var values = Array.isArray(data.values) ? data.values.map(Number) : [];
    var full = Array.isArray(data.full) ? data.full : [];
    var labels = Array.isArray(data.labels) ? data.labels : [];
    var unit = root.getAttribute('data-adm-chart-unit') || 'count';
    var kind = root.getAttribute('data-adm-chart-kind') || 'line';
    var hasData = values.length > 0 && values.some(function (v) { return v > 0; });

    canvas.innerHTML = '';
    var tipNode = root.querySelector('[data-adm-chart-tip]');
    if (tipNode) tipNode.hidden = true;
    if (empty) empty.hidden = hasData;
    canvas.hidden = !hasData;
    if (!hasData) return;

    var width = Math.max(260, canvas.clientWidth || 320);
    var small = width < 460;
    var height = small ? 178 : 210;
    var padTop = 12, padBottom = 26, padRight = 10;
    var padLeft = unit === 'toman' ? 58 : 40;
    var plotW = width - padLeft - padRight;
    var plotH = height - padTop - padBottom;
    var max = niceMax(Math.max.apply(null, values));
    var n = values.length;
    var slot = plotW / Math.max(1, n - 1);

    var svg = el('svg', { viewBox: '0 0 ' + width + ' ' + height, width: width, height: height, role: 'presentation' });

    // y grid and ticks
    var ticks = 4;
    for (var t = 0; t <= ticks; t++) {
      var value = (max / ticks) * t;
      var y = padTop + plotH - (plotH * t / ticks);
      svg.appendChild(el('line', { class: 'adm-chart__grid', x1: padLeft, x2: width - padRight, y1: y, y2: y }));
      var text = el('text', { class: 'adm-chart__axis', x: width - padRight, y: y - 4, 'text-anchor': 'end' });
      text.textContent = compactTick(value, unit);
      svg.appendChild(text);
    }

    // x labels, at most six
    var labelEvery = Math.max(1, Math.ceil(n / (small ? 4 : 6)));
    for (var i = 0; i < n; i++) {
      if (i % labelEvery !== 0 && i !== n - 1) continue;
      var cx = padLeft + plotW - (i * slot);
      if (kind === 'bar') cx = padLeft + plotW - (i + 0.5) * (plotW / n);
      var label = el('text', { class: 'adm-chart__axis', x: cx, y: height - 8, 'text-anchor': 'middle' });
      label.textContent = labels[i] !== undefined ? labels[i] : '';
      svg.appendChild(label);
    }

    var points = [];
    if (kind === 'bar') {
      var barSlot = plotW / n;
      var barW = Math.max(3, Math.min(26, barSlot * 0.58));
      for (var b = 0; b < n; b++) {
        var bh = max > 0 ? (values[b] / max) * plotH : 0;
        var bx = padLeft + plotW - (b + 0.5) * barSlot - barW / 2;
        var rect = el('rect', {
          class: 'adm-chart__bar', x: bx, y: padTop + plotH - bh, width: barW, height: Math.max(bh, values[b] > 0 ? 2 : 0), rx: 4
        });
        svg.appendChild(rect);
        points.push({ x: bx + barW / 2, y: padTop + plotH - bh, index: b, node: rect });
      }
    } else {
      var coords = values.map(function (v, index) {
        return {
          x: padLeft + plotW - index * slot,
          y: padTop + plotH - (max > 0 ? (v / max) * plotH : 0)
        };
      });
      var areaPath = 'M ' + coords[0].x + ' ' + (padTop + plotH) + ' ';
      coords.forEach(function (p) { areaPath += 'L ' + p.x + ' ' + p.y + ' '; });
      areaPath += 'L ' + coords[coords.length - 1].x + ' ' + (padTop + plotH) + ' Z';
      svg.appendChild(el('path', { class: 'adm-chart__area', d: areaPath }));
      var linePath = coords.map(function (p, index) { return (index === 0 ? 'M ' : 'L ') + p.x + ' ' + p.y; }).join(' ');
      svg.appendChild(el('path', { class: 'adm-chart__line', d: linePath }));
      if (coords.length <= 40) {
        coords.forEach(function (p, index) {
          var dot = el('circle', { class: 'adm-chart__dot', cx: p.x, cy: p.y, r: 3.2 });
          svg.appendChild(dot);
          points.push({ x: p.x, y: p.y, index: index, node: dot });
        });
      }
    }

    // hover targets: the whole column, so the tooltip does not need a precise aim
    var columnW = plotW / Math.max(1, n);
    for (var h = 0; h < n; h++) {
      var hit = el('rect', {
        class: 'adm-chart__hit',
        x: padLeft + plotW - (h + 1) * columnW,
        y: padTop,
        width: columnW,
        height: plotH,
        'data-index': h
      });
      (function (index) {
        hit.addEventListener('mouseenter', function () { onPoint && onPoint(index, points); });
        hit.addEventListener('mousemove', function () { onPoint && onPoint(index, points); });
        hit.addEventListener('mouseleave', function () { onPoint && onPoint(-1, points); });
      })(h);
      svg.appendChild(hit);
    }

    canvas.appendChild(svg);
  }

  function chartTip(root) {
    var tip = root.querySelector('[data-adm-chart-tip]');
    var canvas = root.querySelector('[data-adm-chart-canvas]');
    if (!tip || !canvas) return function () {};
    var data;
    try { data = JSON.parse(root.getAttribute('data-adm-chart') || '{}'); } catch (e) { data = {}; }
    var unit = root.getAttribute('data-adm-chart-unit') || 'count';
    return function (index, points) {
      if (index < 0) {
        tip.hidden = true;
        points.forEach(function (p) { if (p.node && p.node.classList) p.node.classList.remove('is-hover'); });
        return;
      }
      var point = null;
      points.forEach(function (p) { if (p.index === index) point = p; });
      var value = (data.values || [])[index] || 0;
      tip.innerHTML = '<strong></strong><span></span>';
      tip.querySelector('strong').textContent = (data.full || [])[index] || '';
      tip.querySelector('span').textContent = unit === 'toman' ? faToman(value) : fa(group(value)) + ' مورد';
      tip.hidden = false;
      var rect = canvas.getBoundingClientRect();
      var x = point ? point.x : 0;
      var y = point ? point.y : 0;
      var left = x > rect.width / 2 ? x - tip.offsetWidth - 10 : x + 10;
      tip.style.insetInlineStart = 'auto';
      tip.style.insetInlineEnd = 'auto';
      tip.style.left = Math.max(4, Math.min(rect.width - tip.offsetWidth - 4, left)) + 'px';
      tip.style.top = Math.max(2, y - tip.offsetHeight - 8) + 'px';
      points.forEach(function (p) {
        if (p.node && p.node.classList) p.node.classList.toggle('is-hover', p.index === index && p.node.classList.contains('adm-chart__bar'));
      });
    };
  }

  var charts = Array.prototype.slice.call(doc.querySelectorAll('[data-adm-chart]'));
  function renderChart(root) {
    drawChart(root, chartTip(root));
  }
  function renderAllCharts() { charts.forEach(renderChart); }
  renderAllCharts();

  var resizeTimer = null;
  window.addEventListener('resize', function () {
    window.clearTimeout(resizeTimer);
    resizeTimer = window.setTimeout(renderAllCharts, 120);
  });
  doc.addEventListener('adm:layout', renderAllCharts);

  /* ---- range refresh ---------------------------------------------------- */

  var metricsBox = doc.querySelector('[data-adm-metrics]');

  function setChartData(root, series) {
    root.setAttribute('data-adm-chart', JSON.stringify(series));
    var empty = root.querySelector('[data-adm-chart-empty]');
    var loading = root.querySelector('[data-adm-chart-loading]');
    var error = root.querySelector('[data-adm-chart-error]');
    if (loading) loading.hidden = true;
    if (error) error.hidden = true;
    renderChart(root);
    if (empty && empty.hidden === false) { /* chart already reports its own empty state */ }
  }

  function updateMetrics(metrics) {
    if (!metricsBox) return;
    Object.keys(metrics).forEach(function (key) {
      var card = metricsBox.querySelector('[data-adm-metric="' + key + '"]');
      if (!card) return;
      var metric = metrics[key];
      var text = metricText(metric);
      var valueNode = card.querySelector('[data-adm-metric-value]');
      var detailNode = card.querySelector('[data-adm-metric-detail]');
      if (valueNode) valueNode.innerHTML = text.value;
      if (detailNode) detailNode.textContent = metric.detail || '';
      card.setAttribute('data-state', 'ready');
    });
    metricsBox.classList.remove('is-busy');
  }

  function setBusy(busy) {
    if (metricsBox) metricsBox.classList.toggle('is-busy', busy);
    charts.forEach(function (root) {
      var loading = root.querySelector('[data-adm-chart-loading]');
      var error = root.querySelector('[data-adm-chart-error]');
      if (loading) loading.hidden = !busy;
      if (busy) {
        if (error) error.hidden = true;
        root.setAttribute('data-state', 'loading');
      } else if (root.getAttribute('data-state') !== 'error') {
        root.setAttribute('data-state', 'ready');
      }
    });
  }

  function showChartErrors() {
    charts.forEach(function (root) {
      var loading = root.querySelector('[data-adm-chart-loading]');
      var error = root.querySelector('[data-adm-chart-error]');
      if (loading) loading.hidden = true;
      if (error) error.hidden = false;
      root.setAttribute('data-state', 'error');
    });
    if (metricsBox) metricsBox.classList.remove('is-busy');
  }

  var lastUrl = window.location.pathname + window.location.search;
  // A page opts in by naming its JSON route on the range picker. Without one,
  // a preset is a plain link and the browser loads the page the server built
  // for that range — which is what a server-rendered list needs.
  var rangeBox = doc.querySelector('[data-adm-range-endpoint]');
  var rangeEndpoint = rangeBox ? rangeBox.getAttribute('data-adm-range-endpoint') : null;
  var financeEmpty = doc.querySelector('[data-adm-finance-empty]');

  function setRangeActive(activeKey) {
    Array.prototype.forEach.call(doc.querySelectorAll('.adm-range__preset'), function (link) {
      var key = null;
      try { key = new URL(link.href, window.location.origin).searchParams.get('range'); } catch (e) { key = null; }
      var isActive = key !== null && key === activeKey;
      link.classList.toggle('is-active', isActive);
      if (isActive) link.setAttribute('aria-current', 'true'); else link.removeAttribute('aria-current');
    });
  }

  // Every chart names the key its series lives under, so a page can carry any
  // number of charts and this function never has to know their ids.
  function applyCharts(payload) {
    var labels = (payload.series && payload.series.labels) || [];
    var chartsMap = (payload.series && payload.series.charts) || {};
    charts.forEach(function (root) {
      var key = root.getAttribute('data-adm-chart-key');
      var values = key && Object.prototype.hasOwnProperty.call(chartsMap, key) ? chartsMap[key] : null;
      if (!Array.isArray(values)) return;
      setChartData(root, {
        labels: labels.map(function (l) { return l.label; }),
        full: labels.map(function (l) { return l.full; }),
        values: values
      });
    });
  }

  function refreshRange(url) {
    if (!window.fetch || !rangeEndpoint) { window.location.href = url; return; }
    var target;
    try { target = new URL(url, window.location.origin); } catch (e) { window.location.href = url; return; }
    var requestUrl = rangeEndpoint + '?' + target.searchParams.toString();
    setBusy(true);
    window.fetch(requestUrl, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (response) {
        if (response.status === 401) { window.location.reload(); return null; }
        if (response.status === 400) {
          // An invalid custom range is the server's answer, not a broken chart:
          // the page itself explains it, so a reload shows that explanation.
          window.location.href = url;
          return null;
        }
        if (!response.ok) throw new Error('range');
        return response.json();
      })
      .then(function (payload) {
        if (!payload || !payload.metrics) return;
        updateMetrics(payload.metrics);
        applyCharts(payload);
        if (financeEmpty) {
          var hasData = payload.has_paid_orders !== false;
          financeEmpty.hidden = hasData;
        }
        lastUrl = url;
        if (window.history && window.history.replaceState) window.history.replaceState(null, '', url);
        var activeKey = null;
        try { activeKey = target.searchParams.get('range'); } catch (e) { activeKey = null; }
        setRangeActive(activeKey);
        setBusy(false);
        toast('بازهٔ زمانی به‌روز شد.', 'ok');
      })
      .catch(function () {
        showChartErrors();
        toast('داده‌های بازهٔ جدید دریافت نشد. دوباره تلاش کنید.', 'err');
      });
  }

  doc.addEventListener('click', function (event) {
    if (!rangeEndpoint) return;
    var preset = event.target.closest('.adm-range__preset');
    if (!preset || !window.fetch) return;
    var url = new URL(preset.href, window.location.origin);
    if (url.pathname !== window.location.pathname) return;
    event.preventDefault();
    refreshRange(url.pathname + url.search);
  });

  Array.prototype.forEach.call(doc.querySelectorAll('[data-adm-chart-retry]'), function (btn) {
    btn.addEventListener('click', function () { refreshRange(lastUrl); });
  });
})();
