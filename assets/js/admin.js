/* ==========================================================================
   Flowborn back office (also used by the shop for dialogs and previews)
   - [data-drawer-open] / [data-drawer-close]   mobile sidebar
   - [data-sidebar-toggle]                      collapse/expand sidebar (saved in localStorage)
   - [data-sidebar-resizer]                     drag (or arrow keys) to resize the sidebar (saved)
   - [data-dropdown]                            profile menu
   - form[data-confirm="…"]                     confirm before submitting
   - [data-dialog="id"] + data-fields='{…}'     open a <dialog>, fill its fields
   - input[type=file][data-preview="id"]        image previews
   - canvas[data-chart]                         sales chart (Chart.js)
   - [data-copy="id"], [data-filter-rows="id"], select[data-autosubmit]
   ========================================================================== */
(function () {
  'use strict';

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $$(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

  /* ---------- Sidebar drawer ---------- */
  var sidebar = $('#sidebar');
  var backdrop = $('.drawer-backdrop');
  var opener = $('[data-drawer-open]');
  function setDrawer(open) {
    if (!sidebar) return;
    sidebar.classList.toggle('is-open', open);
    if (backdrop) backdrop.hidden = !open;
    if (opener) opener.setAttribute('aria-expanded', String(open));
    document.body.classList.toggle('drawer-open', open);
    if (open) { var first = $('a, button', sidebar); if (first) first.focus(); }
    else if (opener) opener.focus();
  }
  if (opener) opener.addEventListener('click', function () { setDrawer(true); });
  $$('[data-drawer-close]').forEach(function (el) { el.addEventListener('click', function () { setDrawer(false); }); });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && sidebar && sidebar.classList.contains('is-open')) setDrawer(false);
  });
  // Phone drawer: close once a destination is chosen; reset it if the window grows past phone width.
  $$('.sidebar a', document).forEach(function (a) {
    a.addEventListener('click', function () { if (sidebar.classList.contains('is-open')) setDrawer(false); });
  });
  var wide = window.matchMedia('(min-width: 768px)');
  function onWide() { if (wide.matches && sidebar && sidebar.classList.contains('is-open')) setDrawer(false); }
  if (wide.addEventListener) wide.addEventListener('change', onWide); else if (wide.addListener) wide.addListener(onWide);

  /* ---------- Sidebar (≥768px): collapse to a rail and drag-resize, both remembered ---------- */
  var root = document.documentElement;
  var toggle = $('[data-sidebar-toggle]');
  var resizer = $('[data-sidebar-resizer]');
  var STORE = 'fb.sidebar', STORE_W = 'fb.sidebar.width';
  var MIN_W = 200, DEFAULT_W = 264, COLLAPSE_AT = 140;          // dragging the edge left of 140px snaps to the rail
  function maxW() { return Math.max(DEFAULT_W, Math.min(420, window.innerWidth - 480)); }
  function clampW(w) { return Math.round(Math.min(maxW(), Math.max(MIN_W, w))); }
  function saved() { try { return localStorage.getItem(STORE); } catch (e) { return null; } }
  function store(k, v) { try { localStorage.setItem(k, v); } catch (e) { /* private mode: still works for this page */ } }
  function isCollapsed() { return root.classList.contains('sidebar-collapsed'); }
  function savedW() { var w = 0; try { w = parseInt(localStorage.getItem(STORE_W), 10); } catch (e) {} return w > 0 ? w : DEFAULT_W; }
  var width = clampW(savedW());
  function setWidth(w) { width = clampW(w); root.style.setProperty('--sidebar-w', width + 'px'); syncControls(); }
  function syncControls() {
    if (toggle) {
      toggle.setAttribute('aria-expanded', String(!isCollapsed()));
      toggle.setAttribute('aria-label', isCollapsed() ? 'Expand sidebar' : 'Collapse sidebar');
    }
    if (resizer) {
      resizer.setAttribute('aria-valuemin', String(MIN_W));
      resizer.setAttribute('aria-valuemax', String(maxW()));
      resizer.setAttribute('aria-valuenow', String(isCollapsed() ? MIN_W : width));
      resizer.setAttribute('aria-valuetext', isCollapsed() ? 'Collapsed to icons' : width + ' pixels');
    }
  }
  function setCollapsed(on) { root.classList.toggle('sidebar-collapsed', on); syncControls(); fitBrand(); }
  function remember() { store(STORE, isCollapsed() ? 'collapsed' : 'expanded'); if (!isCollapsed()) store(STORE_W, String(width)); }

  if (toggle) {
    toggle.addEventListener('click', function () { setCollapsed(!isCollapsed()); remember(); hideTip(); });
    // With no saved choice, follow the screen size: rail on tablets, full sidebar on desktops.
    var tablet = window.matchMedia('(min-width: 768px) and (max-width: 1023.98px)');
    var follow = function () { if (saved() === null) setCollapsed(tablet.matches); };
    if (tablet.addEventListener) tablet.addEventListener('change', follow); else if (tablet.addListener) tablet.addListener(follow);
  }
  // Keep the width inside the limits when the window changes size (the saved choice is not overwritten).
  if (sidebar) window.addEventListener('resize', function () { setWidth(savedW()); });

  if (resizer) {
    /* Dragging: at most one width change per display frame, written straight onto the grid and the handle.
       (Changing --sidebar-w on <html> during the drag would make every element on the page recalculate its
       style each frame, because custom properties inherit; it is committed once, when the drag ends.) */
    var shell = $('.admin-shell');
    var dragging = false, pending = null, frame = 0, grab = 0;
    var paint = function (w) {
      if (w === null) { shell.style.gridTemplateColumns = ''; resizer.style.left = ''; return; }   // collapsed: CSS rail rules
      shell.style.gridTemplateColumns = w + 'px minmax(0, 1fr)';
      resizer.style.left = (w - 5) + 'px';
    };
    var applyDrag = function () {
      frame = 0;
      var x = pending; pending = null;
      if (x === null) return;
      if (x < COLLAPSE_AT) { if (!isCollapsed()) { root.classList.add('sidebar-collapsed'); paint(null); } }
      else {
        if (isCollapsed()) root.classList.remove('sidebar-collapsed');
        var w = clampW(x);
        if (w !== width || !shell.style.gridTemplateColumns) { width = w; paint(w); }
      }
    };
    var stop = function () {
      if (!dragging) return;
      if (frame) { window.cancelAnimationFrame(frame); frame = 0; }
      applyDrag();                                      // flush a move still waiting for the next frame
      dragging = false;
      setWidth(width);                                // commit: --sidebar-w on <html>, aria values
      paint(null);
      void shell.offsetWidth;                         // settle the final width while transitions are still off, so
      root.classList.remove('sidebar-resizing');      // ending a quick flick never animates back from the old width
      syncControls(); remember(); fitBrand();
    };
    resizer.addEventListener('pointerdown', function (e) {
      if (e.button !== 0 || !shell) return;
      e.preventDefault();
      // Keep the pointer where it grabbed the handle, so the edge does not jump to the cursor on the first move.
      grab = Math.max(-10, Math.min(10, e.clientX - (isCollapsed() ? 76 : width)));
      dragging = true; root.classList.add('sidebar-resizing'); hideTip();
      if (!isCollapsed()) paint(width);
      try { resizer.setPointerCapture(e.pointerId); } catch (err) { /* capture is a nicety; the window listeners still follow */ }
    });
    // Listen on the window (plus pointer capture) so a fast drag that leaves the thin handle, or the window, still follows.
    window.addEventListener('pointermove', function (e) {
      if (!dragging) return;
      if (e.buttons === 0 && e.pointerType === 'mouse') { stop(); return; }   // button released outside the window
      pending = e.clientX - grab;                    // the sidebar starts at x = 0, so its width is the pointer position
      if (!frame) frame = window.requestAnimationFrame(applyDrag);
    });
    window.addEventListener('pointerup', stop);
    window.addEventListener('pointercancel', stop);
    resizer.addEventListener('lostpointercapture', stop);
    window.addEventListener('blur', stop);
    resizer.addEventListener('dblclick', function () { setCollapsed(false); setWidth(DEFAULT_W); remember(); });
    resizer.addEventListener('keydown', function (e) {
      var step = e.shiftKey ? 48 : 16, handled = true;
      if (e.key === 'ArrowLeft') { if (!isCollapsed()) { if (width <= MIN_W) setCollapsed(true); else setWidth(width - step); } }
      else if (e.key === 'ArrowRight') { if (isCollapsed()) setCollapsed(false); else setWidth(width + step); }
      else if (e.key === 'Home') setCollapsed(true);
      else if (e.key === 'End') { setCollapsed(false); setWidth(maxW()); }
      else if (e.key === 'Enter' || e.key === ' ') setCollapsed(!isCollapsed());
      else handled = false;
      if (handled) { e.preventDefault(); remember(); }
    });
  }

  // Show the shop name only when it fits completely (never cut off); its tooltip covers the hidden case.
  // The name's room only grows with the sidebar, so once a width is known to fit (or not), wider (or narrower)
  // widths need no measuring: a drag only measures near the cut-off instead of forcing a layout every frame.
  var brandName = sidebar ? $('.sidebar__brand .brand__name', sidebar) : null;
  var fitsFrom = Infinity, cutUpTo = -1;
  function fitBrand() {
    if (!brandName || (wide.matches && isCollapsed())) return;   // the rail hides the name anyway
    var w = Math.round(sidebar.getBoundingClientRect().width), cache = wide.matches;   // the phone drawer: always measure
    if (cache && w >= fitsFrom) { sidebar.classList.remove('is-name-hidden'); return; }
    if (cache && w <= cutUpTo) { sidebar.classList.add('is-name-hidden'); return; }
    sidebar.classList.remove('is-name-hidden');
    var cut = brandName.scrollWidth > brandName.clientWidth + 1;
    if (cut) sidebar.classList.add('is-name-hidden');
    if (cache) { if (cut) cutUpTo = Math.max(cutUpTo, w); else fitsFrom = Math.min(fitsFrom, w); }
  }
  function refitBrand() { fitsFrom = Infinity; cutUpTo = -1; fitBrand(); }   // after fonts load or the layout changes
  if (sidebar) {
    setWidth(width);
    fitBrand();
    if (window.ResizeObserver) new ResizeObserver(fitBrand).observe(sidebar);
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(refitBrand);
    if (wide.addEventListener) wide.addEventListener('change', refitBrand); else if (wide.addListener) wide.addListener(refitBrand);
  }

  // Tooltips: on the icon rail, and for any label that is not fully visible. Visual only (aria-hidden):
  // the labels are still in the links for screen readers.
  var tip = null;
  function hideTip() { if (tip) tip.hidden = true; }
  function showTip(el) {
    if (!wide.matches || root.classList.contains('sidebar-resizing')) return;
    var label;
    if (el.matches('[data-sidebar-toggle]')) { if (!isCollapsed()) return; label = el.getAttribute('aria-label'); }
    else {
      var span = $('.sidebar__label, .brand__name', el);
      if (!span || span.scrollWidth <= span.clientWidth + 1) return;   // fully visible: no tooltip needed
      label = span.textContent;
    }
    if (!tip) { tip = document.createElement('div'); tip.className = 'rail-tip'; tip.setAttribute('aria-hidden', 'true'); document.body.appendChild(tip); }
    var r = el.getBoundingClientRect();
    tip.textContent = label.trim();
    tip.style.left = (r.right + 10) + 'px';
    tip.style.top = (r.top + r.height / 2) + 'px';
    tip.hidden = false;
  }
  if (sidebar) {
    $$('.sidebar__link, .sidebar__brand .brand, [data-sidebar-toggle]', sidebar).forEach(function (el) {
      el.addEventListener('mouseenter', function () { showTip(el); });
      el.addEventListener('focus', function () { showTip(el); });
      el.addEventListener('mouseleave', hideTip);
      el.addEventListener('blur', hideTip);
    });
    var navEl = $('.sidebar__nav', sidebar);
    if (navEl) navEl.addEventListener('scroll', hideTip, { passive: true });
  }

  /* ---------- Dropdowns ---------- */
  $$('[data-dropdown]').forEach(function (dd) {
    var btn = $('[data-dropdown-toggle]', dd);
    var menu = $('.dropdown__menu', dd);
    function set(open) { menu.hidden = !open; btn.setAttribute('aria-expanded', String(open)); }
    btn.addEventListener('click', function (e) { e.stopPropagation(); set(menu.hidden); if (!menu.hidden) { var a = $('a', menu); if (a) a.focus(); } });
    document.addEventListener('click', function (e) { if (!dd.contains(e.target)) set(false); });
    dd.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { set(false); btn.focus(); }
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        var items = $$('a', menu), i = items.indexOf(document.activeElement);
        if (i === -1) return;
        e.preventDefault();
        items[(i + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length].focus();
      }
    });
  });

  /* ---------- Confirmations (capture phase: runs before validation/loading handlers) ---------- */
  document.addEventListener('submit', function (e) {
    var form = e.target;
    var msg = form.getAttribute('data-confirm');
    var btn = e.submitter;
    if (!msg && btn && btn.hasAttribute('data-confirm-submit')) msg = btn.getAttribute('data-confirm-submit');
    if (form.hasAttribute('data-status-form')) {
      var chosen = $('input[name="to"]:checked', form);
      var note = $('input[name="note"]', form);
      if (chosen && chosen.hasAttribute('data-needs-note') && note && note.value.trim() === '') {
        e.preventDefault();
        e.stopImmediatePropagation();
        note.setAttribute('aria-invalid', 'true');
        note.focus();
        var hint = $('[data-note-hint]', form);
        if (hint) hint.textContent = 'required: enter a reason';
        return;
      }
      if (chosen) msg = 'Change this order to "' + chosen.parentNode.textContent.trim() + '"?' +
        (chosen.value === 'confirmed' ? ' Stock will be deducted now.' : '') +
        (chosen.value === 'cancelled' ? ' Any deducted stock will be restored.' : '');
    }
    if (msg && !window.confirm(msg)) { e.preventDefault(); e.stopImmediatePropagation(); }
  }, true);

  // Delegated, so it also works for rows swapped in by instant filters.
  document.addEventListener('change', function (e) {
    var sel = e.target;
    if (!sel.matches || !sel.matches('select[data-autosubmit]')) return;
    var msg = sel.getAttribute('data-confirm-change');
    if (msg && !window.confirm(msg)) {
      $$('option', sel).forEach(function (o) { o.selected = o.defaultSelected; });   // back to the saved value
      return;
    }
    sel.form.submit();
  });

  /* ---------- Dialogs ---------- */
  function openDialog(dialog, fields) {
    if (!dialog) return;
    if (fields) {
      Object.keys(fields).forEach(function (k) {
        var input = dialog.querySelector('[name="' + k + '"]');
        if (input) input.value = fields[k];
        $$('[data-field="' + k + '"]', dialog).forEach(function (el) { el.textContent = fields[k]; });
      });
    }
    if (typeof dialog.showModal === 'function') dialog.showModal(); else dialog.setAttribute('open', '');
    var focusable = dialog.querySelector('.modal__body input:not([type=hidden]), .modal__body select, .modal__body textarea');
    if (focusable) focusable.focus();
  }
  // Delegated, so buttons in rows swapped in by instant filters keep working.
  document.addEventListener('click', function (e) {
    var btn = e.target.closest && e.target.closest('[data-dialog]');
    if (!btn) return;
    var fields = null;
    try { fields = btn.dataset.fields ? JSON.parse(btn.dataset.fields) : null; } catch (err) { fields = null; }
    openDialog(document.getElementById(btn.getAttribute('data-dialog')), fields);
  });
  $$('dialog.modal').forEach(function (dialog) {
    $$('[data-dialog-close]', dialog).forEach(function (b) { b.addEventListener('click', function () { dialog.close(); }); });
    dialog.addEventListener('click', function (e) { if (e.target === dialog) dialog.close(); }); // backdrop click
    if (dialog.hasAttribute('data-open')) openDialog(dialog);
  });

  /* ---------- Image previews ---------- */
  $$('input[type="file"][data-preview]').forEach(function (input) {
    var box = document.getElementById(input.getAttribute('data-preview'));
    if (!box) return;
    // A file that will be refused on saving gets a note instead of a broken thumbnail. (The server still checks
    // every file; this only tells the user sooner.)
    var note = function (file, why) {
      var p = document.createElement('p');
      p.className = 'image-preview__note';
      p.textContent = file.name + ': ' + why;
      box.appendChild(p);
    };
    input.addEventListener('change', function () {
      box.innerHTML = '';
      Array.prototype.slice.call(input.files || [], 0, 8).forEach(function (file) {
        if (!/^image\/(jpeg|png|webp)$/.test(file.type)) { note(file, 'choose a JPG, PNG or WebP image.'); return; }
        if (file.size > 5 * 1024 * 1024) { note(file, 'larger than 5 MB.'); return; }
        var img = document.createElement('img');
        img.alt = '';
        img.src = URL.createObjectURL(file);
        img.onload = function () { URL.revokeObjectURL(img.src); };
        img.onerror = function () { URL.revokeObjectURL(img.src); img.remove(); note(file, 'this file is not a readable image.'); };
        box.appendChild(img);
      });
    });
  });

  /* ---------- Copy to clipboard ---------- */
  $$('[data-copy]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var el = document.getElementById(btn.getAttribute('data-copy'));
      if (!el || !navigator.clipboard) return;
      navigator.clipboard.writeText(el.textContent.trim()).then(function () {
        var original = btn.innerHTML;
        btn.textContent = 'Copied';
        setTimeout(function () { btn.innerHTML = original; }, 1600);
      });
    });
  });

  /* ---------- Table row filter ---------- */
  $$('[data-filter-rows]').forEach(function (input) {
    var body = document.getElementById(input.getAttribute('data-filter-rows'));
    input.addEventListener('input', function () {
      var term = input.value.trim().toLowerCase();
      $$('tr[data-row-text]', body).forEach(function (tr) {
        tr.hidden = term !== '' && tr.getAttribute('data-row-text').indexOf(term) === -1;
      });
    });
  });

  /* ---------- New order: hide new-customer fields when an existing customer is chosen ---------- */
  var custSel = $('[data-toggle-new-customer]');
  var custBox = $('[data-new-customer]');
  if (custSel && custBox) {
    var sync = function () { custBox.hidden = custSel.value !== '0'; };
    custSel.addEventListener('change', sync);
    sync();
  }

  /* ---------- Sales chart (also re-run on results swapped in by instant filters) ---------- */
  initCharts(document);
  function initCharts(scope) { $$('canvas[data-chart]', scope).forEach(drawChart); }
  function drawChart(canvas) {
    if (!window.Chart) return;
    var data = JSON.parse(canvas.getAttribute('data-chart'));
    var peso = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
    var font = { family: "'DM Sans', system-ui, sans-serif" };
    new window.Chart(canvas, {
      data: {
        labels: data.labels,
        datasets: [
          { type: 'bar', label: 'Sales', data: data.sales, backgroundColor: '#D98FA3', hoverBackgroundColor: '#A4536A',
            borderRadius: 6, maxBarThickness: 36, yAxisID: 'y', order: 2 },
          { type: 'line', label: 'Orders', data: data.orders, borderColor: '#244B3C', backgroundColor: '#244B3C',
            borderWidth: 2, pointRadius: 3, tension: .3, yAxisID: 'y1', order: 1 }
        ]
      },
      options: {
        responsive: true, maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { position: 'bottom', labels: { font: font, color: '#5E655F', usePointStyle: true, boxWidth: 8 } },
          tooltip: { callbacks: { label: function (ctx) {
            return ctx.dataset.label + ': ' + (ctx.dataset.yAxisID === 'y' ? peso.format(ctx.parsed.y) : ctx.parsed.y);
          } } }
        },
        scales: {
          x: { grid: { display: false }, ticks: { font: font, color: '#5E655F' } },
          y: { beginAtZero: true, grid: { color: '#EFEAE2' }, border: { display: false },
               ticks: { font: font, color: '#5E655F', callback: function (v) { return '₱' + Number(v).toLocaleString('en-PH'); } } },
          y1: { beginAtZero: true, position: 'right', grid: { display: false }, border: { display: false },
                ticks: { font: font, color: '#5E655F', precision: 0 } }
        }
      }
    });
  }

  /* ---------- Instant filters ----------
     form[data-live-filter]: selects and dates apply on change, search applies while typing (debounced).
     The same page is fetched with the new query and every [data-live-region] is swapped by id, so the
     search box keeps focus. Links to "?…" inside the form or a live region (status chips, pagination,
     presets, Reset) load the same way. The address bar is updated, so refresh, back and shared links work.
     Any failure (e.g. an expired session) falls back to a normal page load. */
  (function () {   // own scope: its helper names (apply, load, swap…) must not clash with the code above
  var liveForm = $('form[data-live-filter]');
  if (liveForm && window.fetch && window.DOMParser && window.URLSearchParams && window.history && history.pushState) {
    $$('[data-filter-submit]', liveForm).forEach(function (b) { b.hidden = true; });
    var announcer = document.createElement('p');
    announcer.className = 'visually-hidden';
    announcer.setAttribute('aria-live', 'polite');
    liveForm.parentNode.insertBefore(announcer, liveForm.nextSibling);

    var seq = 0, controller = null, busyTimer = null, typingTimer = null;
    var path = location.pathname;

    var formUrl = function () {
      var params = new URLSearchParams();
      new FormData(liveForm).forEach(function (v, k) { if (typeof v === 'string' && v.trim() !== '') params.append(k, v.trim()); });
      var s = params.toString();                      // no "page": any filter change starts again at page 1
      return path + (s ? '?' + s : '');
    };
    var currentUrl = function () { return location.pathname + location.search; };
    var setBusy = function (on) {
      liveForm.classList.toggle('is-loading', on);
      $$('[data-live-region]').forEach(function (r) { if (on) r.setAttribute('aria-busy', 'true'); else r.removeAttribute('aria-busy'); });
    };
    var syncFields = function (doc) {
      var fresh = doc.querySelector('form[data-live-filter]');
      if (!fresh) return;
      // Hidden inputs (e.g. the status chosen with a chip) follow the server; visible fields too, except the one being edited.
      $$('input[type="hidden"]', liveForm).forEach(function (h) { if (!fresh.querySelector('input[type="hidden"][name="' + h.name + '"]')) h.remove(); });
      $$('input[type="hidden"]', fresh).forEach(function (h) {
        var mine = liveForm.querySelector('input[type="hidden"][name="' + h.name + '"]');
        if (mine) mine.value = h.value; else liveForm.insertBefore(h.cloneNode(true), liveForm.firstChild);
      });
      $$('input:not([type="hidden"]), select', fresh).forEach(function (f) {
        if (!f.id) return;
        var mine = document.getElementById(f.id);
        if (!mine || mine === document.activeElement || !liveForm.contains(mine)) return;
        if (mine.tagName === 'SELECT') $$('option', mine).forEach(function (o, i) { o.selected = f.options[i] ? f.options[i].selected : false; });
        else mine.value = f.value;
      });
    };
    var swap = function (doc) {
      $$('[data-live-region]').forEach(function (region) {
        var next = region.id && doc.getElementById(region.id);
        if (!next) return;
        $$('canvas', region).forEach(function (c) { var ch = window.Chart && window.Chart.getChart && window.Chart.getChart(c); if (ch) ch.destroy(); });
        var copy = document.importNode(next, true);
        region.parentNode.replaceChild(copy, region);
        initCharts(copy);
      });
      syncFields(doc);
      var info = $('.pager__info'), empty = $('#live-results .empty-state__title');
      announcer.textContent = empty ? empty.textContent : (info ? info.textContent + ' shown' : 'Results updated');
    };
    var load = function (url, history_) {
      if (controller) controller.abort();
      controller = window.AbortController ? new AbortController() : null;
      var mine = ++seq;
      clearTimeout(busyTimer);
      busyTimer = setTimeout(function () { setBusy(true); }, 120);   // only show the indicator if it is not instant
      fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' }, signal: controller ? controller.signal : undefined })
        .then(function (res) {
          if (!res.ok || (res.redirected && new URL(res.url).pathname !== path)) throw new Error('fallback');
          return res.text();
        })
        .then(function (html) {
          if (mine !== seq) return;
          swap(new DOMParser().parseFromString(html, 'text/html'));
          if (history_ === 'push') history.pushState({ live: true }, '', url);
          else if (history_ === 'replace') history.replaceState({ live: true }, '', url);
        })
        .catch(function (err) { if (err && err.name === 'AbortError') return; location.href = url; })
        .then(function () { if (mine === seq) { clearTimeout(busyTimer); setBusy(false); } });
    };
    var apply = function (mode) {
      clearTimeout(typingTimer);
      var url = formUrl();
      if (url !== currentUrl()) load(url, mode);
    };

    liveForm.addEventListener('change', function (e) {
      if (e.target.matches('input[type="search"], input[type="text"]')) return;   // text applies while typing
      if (e.target.type === 'date' && e.target.value !== '' && !e.target.checkValidity()) return;
      apply('push');
    });
    liveForm.addEventListener('input', function (e) {
      if (!e.target.matches('input[type="search"], input[type="text"]')) return;
      clearTimeout(typingTimer);
      typingTimer = setTimeout(function () { apply('replace'); }, 350);
    });
    liveForm.addEventListener('submit', function (e) { e.preventDefault(); apply('push'); });
    document.addEventListener('click', function (e) {
      var a = e.target.closest && e.target.closest('a[href^="?"]');
      if (!a || a.hasAttribute('data-no-live') || a.hasAttribute('download')) return;
      if (!liveForm.contains(a) && !a.closest('[data-live-region]')) return;
      if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;   // new tab etc.
      e.preventDefault();
      var url = path + a.getAttribute('href').replace(/^\?$/, '');
      var inPager = !!a.closest('.pager');
      load(url, 'push');
      if (inPager) { var top = $('#live-results'); if (top) top.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
    });
    window.addEventListener('popstate', function () { load(currentUrl(), null); });
  }
  })();
})();
