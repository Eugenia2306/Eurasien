/* Page editor (edit mode, administrators only). Loaded inline by eg-page-editor.php after window.EG_PE.
 * Pieces carry data-pe="key@scope" (text; data-pe-l = de|en|*), data-pe-a (link target), data-pe-i (image).
 * Changes are sent to the draft as you go; „Veröffentlichen“ puts the draft online. */
(function () {
  'use strict';
  var C = window.EG_PE;
  if (!C || !document.body) { return; }
  var d = document;
  var body = d.body;
  var units = C.units || {};
  var pending = {};
  var drafts = C.drafts || 0;
  var saving = false;
  var leaving = false;
  var failed = false;
  var saveTimer = 0;
  var editing = null;
  var initial = {};
  var ui = {};

  /* ---------- helpers ---------- */
  function el(tag, attrs, kids) {
    var n = d.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'text') { n.textContent = attrs[k]; } else if (k === 'on') {
        Object.keys(attrs.on).forEach(function (ev) { n.addEventListener(ev, attrs.on[ev]); });
      } else if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) { n.setAttribute(k, attrs[k] === true ? '' : attrs[k]); }
    });
    (kids || []).forEach(function (c) { if (c) { n.appendChild(typeof c === 'string' ? d.createTextNode(c) : c); } });
    return n;
  }
  function btn(label, cls, onClick, title) {
    return el('button', { type: 'button', 'class': 'eg-pe-btn' + (cls ? ' ' + cls : ''), title: title || null, on: { click: onClick } }, [label]);
  }
  function inUI(n) { return !!(n && n.closest && n.closest('.eg-pe-ui')); }
  function barBottom() { return ui.bar ? ui.bar.getBoundingClientRect().bottom : 56; }
  function sel(key, attr) { return d.querySelectorAll('[' + (attr || 'data-pe') + '="' + key + '"]'); }
  function unitOf(key) { return units[key] || null; }
  function visible(n) { return !!(n && (n.offsetWidth || n.offsetHeight || n.getClientRects().length)) && !n.closest('[hidden]'); }
  function api(method, path, data, keep) {
    return fetch(C.rest + path, {
      method: method, credentials: 'same-origin', keepalive: !!keep,
      headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' },
      body: data ? JSON.stringify(data) : undefined
    }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) {
        if (!r.ok) { throw new Error((j && j.message) || ('Fehler ' + r.status)); }
        return j;
      });
    });
  }
  var toastTimer = 0;
  function toast(msg, err) {
    if (ui.toast) { ui.toast.remove(); }
    ui.toast = el('div', { 'class': 'eg-pe-ui eg-pe-toast' + (err ? ' is-err' : ''), role: 'status', text: msg });
    body.appendChild(ui.toast);
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { if (ui.toast) { ui.toast.remove(); ui.toast = null; } }, err ? 7000 : 3800);
  }
  function clean(html) {
    return String(html || '').replace(/​/g, '').replace(/(<br\s*\/?>\s*)+$/i, '').replace(/\s+$/, '').replace(/^\s+/, '');
  }
  var EDITOR_ATTRS = ['data-pe', 'data-pe-l', 'data-pe-m', 'data-pe-a', 'data-pe-i', 'contenteditable', 'spellcheck'];
  /* Inner HTML of a piece without anything the editor added. */
  function htmlOf(n) {
    var c = n.cloneNode(true);
    c.querySelectorAll('*').forEach(function (x) {
      EDITOR_ATTRS.forEach(function (a) { x.removeAttribute(a); });
      x.classList.remove('eg-pe-changed', 'eg-pe-gen');
      if (x.getAttribute('class') === '') { x.removeAttribute('class'); }
    });
    return clean(c.innerHTML);
  }
  var scratch = d.createElement('div');
  function norm(html) {
    scratch.innerHTML = String(html || '');
    return scratch.innerHTML.replace(/\s+/g, ' ').trim();
  }

  /* ---------- the current wording of a piece ---------- */
  function valueOf(key) {
    var u = unitOf(key);
    if (!u) { return null; }
    var els = sel(key);
    if (u.t === 'x') {
      var v = { t: 'x', de: '', en: '' };
      els.forEach(function (n) { v[n.getAttribute('data-pe-l')] = htmlOf(n); });
      return v;
    }
    return els[0] ? { t: 'n', v: htmlOf(els[0]) } : null;
  }
  function original(key) { var u = unitOf(key); return (u && u.o) || initial[key] || null; }
  /* Does the piece differ from the original page (published or in the draft)? */
  function differs(key) {
    var u = unitOf(key);
    if (!u || !u.o) { return false; }
    var now = initial[key] || {};
    return Object.keys(u.o).some(function (l) { return norm(u.o[l]) !== norm(now[l]); });
  }
  function snapshot() {
    Object.keys(units).forEach(function (key) {
      var u = units[key];
      if (u.t === 'x' || u.t === 'n') {
        var o = {};
        sel(key).forEach(function (n) { o[u.t === 'x' ? n.getAttribute('data-pe-l') : 'v'] = n.innerHTML; });
        initial[key] = o;
      } else if (u.t === 'a') {
        var a = sel(key, 'data-pe-a')[0];
        if (a) { initial[key] = { href: a.getAttribute('href') }; }
      } else if (u.t === 'i') {
        var im = sel(key, 'data-pe-i')[0];
        if (im) { initial[key] = { src: im.getAttribute('src'), alt: im.getAttribute('alt') || '', srcset: im.getAttribute('srcset') }; }
      }
    });
  }
  function markChanged(key, on) {
    [sel(key), sel(key, 'data-pe-a'), sel(key, 'data-pe-i')].forEach(function (list) {
      list.forEach(function (n) { n.classList.toggle('eg-pe-changed', !!on); });
    });
  }

  /* ---------- saving the draft ---------- */
  function record(key, entry) {
    pending[key] = entry;
    markChanged(key, true);
    clearTimeout(saveTimer);
    saveTimer = setTimeout(flush, 700);
    status();
  }
  function flush() {
    clearTimeout(saveTimer);
    if (saving) { saveTimer = setTimeout(flush, 400); return Promise.resolve(); }
    var keys = Object.keys(pending);
    if (!keys.length) { return Promise.resolve(); }
    var batch = pending;
    pending = {};
    saving = true;
    status();
    return api('POST', 'draft', { page: C.page, changes: batch }, leaving).then(function (r) {
      drafts = r.drafts;
      failed = false;
      if (r.refused && r.refused.length) {
        toast(r.refused.length + ' Änderung(en) konnten nicht gespeichert werden. Bitte die Seite neu laden.', true);
      }
    }).catch(function (e) {
      Object.keys(batch).forEach(function (k) { if (!(k in pending)) { pending[k] = batch[k]; } });
      failed = true;
      toast('Speichern fehlgeschlagen: ' + e.message, true);
    }).then(function () { saving = false; status(); });
  }
  function status() {
    var n = Object.keys(pending).length;
    var s = ui.status;
    if (!s) { return; }
    s.className = 'eg-pe-status';
    if (failed) {
      s.textContent = 'Nicht gespeichert – Verbindung prüfen';
      s.classList.add('is-err');
    } else if (saving || n) {
      s.textContent = 'Speichert …';
    } else if (drafts > 0) {
      s.textContent = 'Entwurf: ' + drafts + (drafts === 1 ? ' Änderung' : ' Änderungen') + ' · nur für Sie sichtbar';
      s.classList.add('is-draft');
    } else {
      s.textContent = 'Keine offenen Änderungen';
    }
    if (ui.publish) { ui.publish.disabled = !(drafts > 0 || n); }
    if (ui.discard) { ui.discard.disabled = !(drafts > 0 || n); }
  }

  /* ---------- editing text ---------- */
  function caretAt(x, y) {
    var r = null;
    if (d.caretRangeFromPoint) { r = d.caretRangeFromPoint(x, y); } else if (d.caretPositionFromPoint) {
      var p = d.caretPositionFromPoint(x, y);
      if (p) { r = d.createRange(); r.setStart(p.offsetNode, p.offset); r.collapse(true); }
    }
    if (r) { var s = window.getSelection(); s.removeAllRanges(); s.addRange(r); }
  }
  function startEdit(n, ev) {
    if (editing && editing.el === n) { return; }
    if (editing) { finishEdit(true); }
    var key = n.getAttribute('data-pe');
    if (!unitOf(key)) { return; }
    editing = { el: n, key: key, before: n.innerHTML, block: n.getAttribute('data-pe-m') === 'block' };
    var det = n.closest('summary') ? n.closest('details') : null;
    if (det) { det.open = true; }
    try { d.execCommand('styleWithCSS', false, false); } catch (e) { /* older browsers */ }
    n.setAttribute('contenteditable', 'true');
    n.setAttribute('spellcheck', 'true');
    n.focus({ preventScroll: true });
    if (ev) { caretAt(ev.clientX, ev.clientY); }
    showTools();
  }
  function finishEdit(commit) {
    var ed = editing;
    if (!ed) { return; }
    editing = null;
    hideTools();
    closePop();
    ed.el.removeAttribute('contenteditable');
    ed.el.removeAttribute('spellcheck');
    if (!commit) { ed.el.innerHTML = ed.before; return; }
    if (clean(ed.el.innerHTML) === clean(ed.before)) { return; }
    var v = valueOf(ed.key);
    if (v) { record(ed.key, v); }
  }
  function resetPiece(key) {
    var o = original(key);
    var u = unitOf(key);
    if (!o || !u) { return; }
    if (editing && editing.key === key) { finishEdit(false); }
    sel(key).forEach(function (n) {
      var l = n.getAttribute('data-pe-l');
      n.innerHTML = u.t === 'x' ? (o[l] || '') : (o.v || '');
    });
    record(key, { t: 'reset' });
    markChanged(key, false);
  }
  function cmd(name, arg) {
    if (!editing) { return; }
    editing.el.focus({ preventScroll: true });
    d.execCommand(name, false, arg || null);
  }
  function showTools() {
    hideTools();
    var ed = editing;
    var u = unitOf(ed.key);
    var lang = ed.el.getAttribute('data-pe-l');
    var b = function (label, title, fn) {
      return el('button', { type: 'button', title: title, 'aria-label': title, on: { mousedown: function (e) { e.preventDefault(); }, click: fn } }, [label]);
    };
    var kids = [];
    if (lang === 'de' || lang === 'en') { kids.push(el('span', { 'class': 'eg-pe-lang', text: lang === 'de' ? 'Deutsch' : 'English' })); }
    kids.push(b('B', 'Fett', function () { cmd('bold'); }));
    kids.push(b('I', 'Kursiv', function () { cmd('italic'); }));
    kids.push(b('Link', 'Link setzen oder ändern', linkInText));
    if (ed.block) {
      kids.push(el('span', { 'class': 'sep' }));
      kids.push(b('H2', 'Zwischenüberschrift', function () { cmd('formatBlock', 'h2'); }));
      kids.push(b('H3', 'Kleine Überschrift', function () { cmd('formatBlock', 'h3'); }));
      kids.push(b('¶', 'Normaler Absatz', function () { cmd('formatBlock', 'p'); }));
      kids.push(b('•', 'Aufzählung', function () { cmd('insertUnorderedList'); }));
      kids.push(b('1.', 'Nummerierte Liste', function () { cmd('insertOrderedList'); }));
    }
    kids.push(el('span', { 'class': 'sep' }));
    if (ed.el.classList.contains('eg-pe-changed') || differs(ed.key)) {
      kids.push(b('↺ Original', 'Originaltext wiederherstellen (Deutsch und Englisch)', function () { resetPiece(ed.key); }));
    }
    kids.push(b('✓ Fertig', 'Fertig (Enter)', function () { finishEdit(true); }));
    ui.tools = el('div', { 'class': 'eg-pe-ui eg-pe-tools', role: 'toolbar', 'aria-label': 'Text bearbeiten' }, kids);
    body.appendChild(ui.tools);
    placeTools();
  }
  function placeTools() {
    if (!ui.tools || !editing) { return; }
    var r = editing.el.getBoundingClientRect();
    var t = ui.tools;
    var h = t.offsetHeight;
    var min = barBottom() + 8;
    var max = window.innerHeight - h - 8;
    var top = r.top - h - 10;
    if (top < min) { top = r.bottom + 10 <= max ? r.bottom + 10 : min; } /* tall piece: stays at the top of the screen */
    top = Math.max(min, Math.min(top, max));
    var left = Math.max(8, Math.min(r.left, window.innerWidth - t.offsetWidth - 8));
    t.style.top = top + 'px';
    t.style.left = left + 'px';
  }
  function hideTools() { if (ui.tools) { ui.tools.remove(); ui.tools = null; } }

  /* ---------- links ---------- */
  function closePop() { if (ui.pop) { ui.pop.remove(); ui.pop = null; } }
  function linkPop(rect, value, opts) {
    closePop();
    var listId = 'eg-pe-links';
    var input = el('input', { type: 'text', value: value || '', list: listId, placeholder: 'z. B. /kultur.html oder https://…', 'aria-label': 'Link-Ziel' });
    var dl = el('datalist', { id: listId }, (C.links || []).map(function (l) { return el('option', { value: l.url, label: l.label }); }));
    var ok = function () {
      var v = input.value.trim();
      if (!v) { input.focus(); return; }
      closePop();
      opts.onOk(v);
    };
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); ok(); }
      if (e.key === 'Escape') { e.preventDefault(); closePop(); if (opts.onCancel) { opts.onCancel(); } }
    });
    var row = [btn('Übernehmen', 'eg-pe-btn--primary', ok)];
    if (value) {
      row.push(el('a', { 'class': 'eg-pe-btn', href: value, target: '_blank', rel: 'noopener' }, ['Link öffnen ↗']));
    }
    if (opts.onExtra) { row.push(btn(opts.extraLabel, 'eg-pe-btn--danger', function () { closePop(); opts.onExtra(); })); }
    row.push(el('span', { 'class': 'grow' }));
    row.push(btn('Abbrechen', '', function () { closePop(); if (opts.onCancel) { opts.onCancel(); } }));
    ui.pop = el('div', { 'class': 'eg-pe-ui eg-pe-pop', role: 'dialog', 'aria-label': 'Link' }, [
      el('label', { text: opts.title || 'Link-Ziel' }), input, dl,
      el('p', { 'class': 'eg-pe-hint', text: 'Eine Seite der Website aus der Liste wählen, eine Web-Adresse (https://…), mailto:… oder tel:… eingeben.' }),
      el('div', { 'class': 'eg-pe-row' }, row)
    ]);
    body.appendChild(ui.pop);
    var top = rect.bottom + 10;
    if (top + ui.pop.offsetHeight > window.innerHeight - 8) { top = rect.top - ui.pop.offsetHeight - 10; }
    top = Math.max(barBottom() + 8, Math.min(top, window.innerHeight - ui.pop.offsetHeight - 8));
    ui.pop.style.top = top + 'px';
    ui.pop.style.left = Math.max(8, Math.min(rect.left, window.innerWidth - ui.pop.offsetWidth - 8)) + 'px';
    input.focus();
    input.select();
  }
  function linkInText() {
    if (!editing) { return; }
    var ed = editing;
    var outer = ed.el.closest('a[href]');
    if (outer) {
      if (outer.hasAttribute('data-pe-a')) { editLink(outer); } else { toast('Dieser Link wird an anderer Stelle gepflegt.'); }
      return;
    }
    var s = window.getSelection();
    var range = s.rangeCount ? s.getRangeAt(0).cloneRange() : null;
    var node = s.anchorNode;
    var a = node ? (node.nodeType === 1 ? node : node.parentElement).closest('a') : null;
    if (a && !ed.el.contains(a)) { a = null; }
    if (!a && (!range || range.collapsed)) { toast('Erst das Wort oder den Satz markieren, der verlinkt werden soll.'); return; }
    var restore = function () {
      ed.el.focus({ preventScroll: true });
      if (range) { s.removeAllRanges(); s.addRange(range); }
    };
    linkPop((a || ed.el).getBoundingClientRect(), a ? a.getAttribute('href') : '', {
      title: a ? 'Link ändern' : 'Link setzen',
      onOk: function (v) {
        restore();
        if (a) { a.setAttribute('href', v); } else { d.execCommand('createLink', false, v); }
      },
      extraLabel: 'Link entfernen',
      onExtra: a ? function () {
        restore();
        var r = d.createRange();
        r.selectNodeContents(a);
        s.removeAllRanges();
        s.addRange(r);
        d.execCommand('unlink');
      } : null,
      onCancel: restore
    });
  }
  function editLink(a) {
    if (editing) { finishEdit(true); }
    var key = a.getAttribute('data-pe-a');
    var u = unitOf(key);
    var o = original(key);
    linkPop(a.getBoundingClientRect(), a.getAttribute('href'), {
      title: 'Wohin führt dieser Link?',
      onOk: function (v) { a.setAttribute('href', v); record(key, { t: 'a', href: v }); },
      extraLabel: 'Original',
      onExtra: (u && u.o) || a.classList.contains('eg-pe-changed') ? function () {
        if (o && o.href) { a.setAttribute('href', o.href); }
        record(key, { t: 'reset' });
        markChanged(key, false);
      } : null
    });
  }

  /* ---------- images ---------- */
  function mediaUrl(m, size) {
    var s = m.media_details && m.media_details.sizes;
    return (s && s[size] && s[size].source_url) || m.source_url;
  }
  function editImage(img) {
    if (editing) { finishEdit(true); }
    var key = img.getAttribute('data-pe-i');
    var u = unitOf(key);
    var chosen = null;
    var grid = el('div', { 'class': 'eg-pe-grid', role: 'listbox', 'aria-label': 'Bilder der Mediathek' }, [el('div', { 'class': 'empty', text: 'Lädt …' })]);
    var alt = el('input', { type: 'text', value: img.getAttribute('alt') || '', 'aria-label': 'Alternativtext', 'data-auto': '1' });
    var search = el('input', { type: 'search', placeholder: 'Mediathek durchsuchen', 'aria-label': 'Mediathek durchsuchen' });
    var file = el('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp,image/gif', hidden: true });
    var load = function (q) {
      grid.innerHTML = '';
      grid.appendChild(el('div', { 'class': 'empty', text: 'Lädt …' }));
      fetch(C.media + '?media_type=image&per_page=48&orderby=date&order=desc' + (q ? '&search=' + encodeURIComponent(q) : ''), {
        credentials: 'same-origin', headers: { 'X-WP-Nonce': C.nonce }
      }).then(function (r) { return r.json(); }).then(function (list) {
        grid.innerHTML = '';
        if (!Array.isArray(list) || !list.length) { grid.appendChild(el('div', { 'class': 'empty', text: 'Keine Bilder gefunden.' })); return; }
        list.forEach(function (m) { grid.appendChild(tile(m)); });
      }).catch(function () { grid.innerHTML = ''; grid.appendChild(el('div', { 'class': 'empty', text: 'Mediathek konnte nicht geladen werden.' })); });
    };
    var tile = function (m) {
      var t = el('button', { type: 'button', 'aria-pressed': 'false', title: (m.title && m.title.rendered) || '' }, [
        el('img', { src: mediaUrl(m, 'medium'), alt: '', loading: 'lazy' })
      ]);
      t.addEventListener('click', function () {
        grid.querySelectorAll('[aria-pressed="true"]').forEach(function (x) { x.setAttribute('aria-pressed', 'false'); });
        t.setAttribute('aria-pressed', 'true');
        chosen = m;
        if (alt.dataset.auto === '1' && m.alt_text) { alt.value = m.alt_text; }
      });
      return t;
    };
    var st;
    search.addEventListener('input', function () { clearTimeout(st); st = setTimeout(function () { load(search.value.trim()); }, 350); });
    alt.addEventListener('input', function () { alt.dataset.auto = '0'; });
    file.addEventListener('change', function () {
      var f = file.files && file.files[0];
      if (!f) { return; }
      grid.innerHTML = '';
      grid.appendChild(el('div', { 'class': 'empty', text: 'Lädt hoch …' }));
      fetch(C.media, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': f.type || 'application/octet-stream', 'Content-Disposition': 'attachment; filename="' + encodeURIComponent(f.name) + '"' },
        body: f
      }).then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.message || r.status); } return j; }); })
        .then(function (m) { load(''); chosen = m; toast('Hochgeladen. Das neue Bild ist ausgewählt.'); })
        .catch(function (e) { toast('Hochladen fehlgeschlagen: ' + e.message, true); load(''); });
    });
    var close = function () { if (ui.modal) { ui.modal.remove(); ui.modal = null; } };
    var apply = function () {
      if (!chosen) { toast('Bitte ein Bild auswählen.'); return; }
      img.removeAttribute('srcset');
      img.removeAttribute('sizes');
      img.setAttribute('src', mediaUrl(chosen, 'large'));
      img.setAttribute('alt', alt.value.trim());
      record(key, { t: 'i', id: chosen.id, alt: alt.value.trim() });
      close();
    };
    var row = [btn('Übernehmen', 'eg-pe-btn--primary', apply)];
    if ((u && u.o) || img.classList.contains('eg-pe-changed')) {
      row.push(btn('Original', 'eg-pe-btn--danger', function () {
        var o = original(key);
        if (o) {
          img.setAttribute('src', o.src);
          img.setAttribute('alt', o.alt || '');
          if (o.srcset) { img.setAttribute('srcset', o.srcset); }
        }
        record(key, { t: 'reset' });
        markChanged(key, false);
        close();
      }));
    }
    var wrap = img.closest('a[data-pe-a]');
    if (wrap) { row.push(btn('Link des Bildes ändern', '', function () { close(); editLink(wrap); })); }
    row.push(el('span', { 'class': 'grow' }));
    row.push(btn('Abbrechen', '', close));
    ui.modal = el('div', { 'class': 'eg-pe-ui eg-pe-modal', on: { click: function (e) { if (e.target === ui.modal) { close(); } } } }, [
      el('div', { 'class': 'eg-pe-box', role: 'dialog', 'aria-label': 'Bild ersetzen' }, [
        el('h2', { text: 'Bild ersetzen' }),
        el('div', { 'class': 'eg-pe-row', style: 'margin-top:0' }, [
          el('div', { 'class': 'grow' }, [search]),
          el('label', { 'class': 'eg-pe-btn', style: 'margin:0' }, ['Neues Bild hochladen', file])
        ]),
        grid,
        el('label', { text: 'Alternativtext' }), alt,
        el('p', { 'class': 'eg-pe-hint', text: 'Beschreibt das Bild in einem Satz, für Menschen mit Screenreader und für Suchmaschinen.' }),
        el('div', { 'class': 'eg-pe-row' }, row)
      ])
    ]);
    body.appendChild(ui.modal);
    load('');
    search.focus();
  }

  /* ---------- history ---------- */
  function confirmInline(holder, question, yesLabel, onYes) {
    var orig = Array.prototype.slice.call(holder.childNodes);
    holder.innerHTML = '';
    holder.appendChild(el('span', { 'class': 'eg-pe-confirm' }, [
      question,
      btn(yesLabel, 'eg-pe-btn--primary', function () { onYes(); }),
      btn('Abbrechen', '', function () { holder.innerHTML = ''; orig.forEach(function (n) { holder.appendChild(n); }); })
    ]));
  }
  function openHistory() {
    if (editing) { finishEdit(true); }
    var box = el('div', { 'class': 'eg-pe-box', role: 'dialog', 'aria-label': 'Verlauf' }, [el('h2', { text: 'Verlauf' }), el('p', { text: 'Lädt …' })]);
    var close = function () { if (ui.modal) { ui.modal.remove(); ui.modal = null; } };
    ui.modal = el('div', { 'class': 'eg-pe-ui eg-pe-modal', on: { click: function (e) { if (e.target === ui.modal) { close(); } } } }, [box]);
    body.appendChild(ui.modal);
    flush().then(function () { return api('GET', 'history?page=' + encodeURIComponent(C.page)); }).then(function (h) {
      box.innerHTML = '';
      box.appendChild(el('h2', { text: 'Verlauf' }));
      box.appendChild(el('p', { 'class': 'eg-pe-hint', style: 'margin-top:-8px', text: 'Jede Veröffentlichung bleibt als Fassung erhalten (die letzten 30). Wiederherstellen ersetzt den Stand auf der Website sofort; ein offener Entwurf wird dabei verworfen.' }));
      var section = function (title, scope, data) {
        box.appendChild(el('h3', { text: title }));
        var rows = (data && data.rows) || [];
        var tbody = el('tbody');
        rows.forEach(function (r) {
          var cell = el('td');
          if (r.current) { cell.appendChild(el('span', { 'class': 'now', text: 'aktuell' })); } else {
            cell.appendChild(btn('Wiederherstellen', '', function () {
              confirmInline(cell, 'Diese Fassung wiederherstellen?', 'Ja, wiederherstellen', function () { restore(scope, r.i); });
            }));
          }
          tbody.appendChild(el('tr', {}, [el('td', { text: r.at }), el('td', { text: r.by }), el('td', { text: r.note }), cell]));
        });
        if (!rows.length) { tbody.appendChild(el('tr', {}, [el('td', { colspan: '4', text: 'Noch nichts veröffentlicht.' })])); }
        box.appendChild(el('table', { 'class': 'eg-pe-hist' }, [tbody]));
        if (data && data.changed) {
          var holder = el('div', { 'class': 'eg-pe-row' });
          holder.appendChild(btn('Originalzustand wiederherstellen', 'eg-pe-btn--danger', function () {
            confirmInline(holder, scope === 'g' ? 'Alle Änderungen am Fußbereich entfernen?' : 'Alle Änderungen an dieser Seite entfernen (auch die unter Website → Texte)?', 'Ja, Original', function () { restore(scope, 'original'); });
          }));
          box.appendChild(holder);
        }
      };
      if (h.p) { section('Diese Seite', 'p', h.p); }
      section('Fußbereich (auf allen Seiten gleich)', 'g', h.g);
      box.appendChild(el('div', { 'class': 'eg-pe-row' }, [el('span', { 'class': 'grow' }), btn('Schließen', '', close)]));
    }).catch(function (e) { box.innerHTML = ''; box.appendChild(el('h2', { text: 'Verlauf' })); box.appendChild(el('p', { text: 'Konnte nicht geladen werden: ' + e.message })); });
  }
  function restore(scope, i) {
    api('POST', 'restore', { page: C.page, scope: scope, i: i }).then(function () {
      toast('Wiederhergestellt. Die Seite lädt neu …');
      setTimeout(function () { location.reload(); }, 700);
    }).catch(function (e) { toast('Wiederherstellen fehlgeschlagen: ' + e.message, true); });
  }

  /* ---------- the bar ---------- */
  function setLang(l) {
    if (editing) { finishEdit(true); }
    if (window.EGLang && window.EGLang.set) { window.EGLang.set(l); }
    syncLang();
  }
  function curLang() {
    if (window.EGLang && window.EGLang.get) { return window.EGLang.get() === 'en' ? 'en' : 'de'; }
    return d.documentElement.lang === 'en' ? 'en' : 'de';
  }
  function syncLang() {
    if (!ui.seg) { return; }
    var l = curLang();
    ui.seg.querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-l') === l ? 'true' : 'false'); });
  }
  function publish() {
    if (editing) { finishEdit(true); }
    ui.publish.disabled = true;
    flush().then(function () { return api('POST', 'publish', { page: C.page }); }).then(function (r) {
      drafts = 0;
      status();
      toast(r.published ? 'Veröffentlicht. Die Website zeigt die Änderungen ab sofort.' : 'Es gab nichts zu veröffentlichen.');
    }).catch(function (e) { toast('Veröffentlichen fehlgeschlagen: ' + e.message, true); status(); });
  }
  function discard(holder) {
    if (editing) { finishEdit(true); }
    confirmInline(holder, 'Entwurf verwerfen?', 'Ja, verwerfen', function () {
      pending = {};
      clearTimeout(saveTimer);
      api('POST', 'discard', { page: C.page }).then(function () { location.reload(); })
        .catch(function (e) { toast('Verwerfen fehlgeschlagen: ' + e.message, true); });
    });
  }
  function leave() {
    if (editing) { finishEdit(true); }
    flush().then(function () { location.href = location.pathname + location.hash; });
  }
  function buildBar() {
    ui.status = el('span', { 'class': 'eg-pe-status', 'aria-live': 'polite' });
    ui.seg = el('div', { 'class': 'eg-pe-seg', role: 'group', 'aria-label': 'Sprache' }, [
      el('button', { type: 'button', 'data-l': 'de', on: { click: function () { setLang('de'); } } }, ['DE']),
      el('button', { type: 'button', 'data-l': 'en', on: { click: function () { setLang('en'); } } }, ['EN'])
    ]);
    ui.publish = btn('Veröffentlichen', 'eg-pe-btn--primary', publish, 'Alle Änderungen des Entwurfs auf die Website stellen');
    var discardHolder = el('span');
    ui.discard = btn('Verwerfen', '', function () { discard(discardHolder); }, 'Den Entwurf löschen; die Website bleibt, wie sie ist');
    discardHolder.appendChild(ui.discard);
    var preview = btn('Vorschau', '', function () {
      if (editing) { finishEdit(true); }
      var on = body.classList.toggle('eg-pe-preview');
      preview.setAttribute('aria-pressed', on ? 'true' : 'false');
      preview.textContent = on ? 'Bearbeiten' : 'Vorschau';
    }, 'Ohne Markierungen ansehen');
    var right = [];
    if (C.entry && C.entry.url) { right.push(el('a', { 'class': 'eg-pe-btn', href: C.entry.url, target: '_blank', rel: 'noopener' }, [C.entry.label + ' ↗'])); }
    var close = el('button', { type: 'button', 'class': 'eg-pe-btn eg-pe-close', title: 'Bearbeitung beenden (der Entwurf bleibt erhalten)',
      'aria-label': 'Beenden', on: { click: leave } }, [el('span', { 'class': 'eg-pe-t', text: 'Beenden' })]);
    right.push(preview, btn('Verlauf', '', openHistory, 'Frühere Fassungen wiederherstellen'), discardHolder, ui.publish, close);
    var title = (d.title || '').replace(/\s*\|.*$/, '');
    ui.bar = el('div', { 'class': 'eg-pe-ui eg-pe-bar', role: 'region', 'aria-label': 'Seite bearbeiten' }, [
      el('div', { 'class': 'eg-pe-bar__l' }, [el('span', { 'class': 'eg-pe-dot' }), el('strong', { text: 'Seite bearbeiten' }),
        el('span', { 'class': 'eg-pe-page', text: C.own ? title : title + ' · nur Fußbereich' })]),
      el('div', { 'class': 'eg-pe-bar__m' }, [ui.seg, ui.status]),
      el('div', { 'class': 'eg-pe-bar__r' }, right)
    ]);
    body.appendChild(ui.bar);
    /* Room for the bar: the page moves down, and site bars pinned to the top (fixed or sticky) move below it. */
    var shifted = [];
    var fit = function () {
      var h = ui.bar.offsetHeight;
      d.documentElement.style.setProperty('--eg-pe-h', h + 'px');
      shifted.forEach(function (n) { n.style.removeProperty('top'); });
      shifted = [];
      var seen = [];
      Array.prototype.slice.call(body.children).concat(Array.prototype.slice.call(d.querySelectorAll('.hd, .ubar'))).forEach(function (n) {
        if (seen.indexOf(n) >= 0 || inUI(n)) { return; }
        seen.push(n);
        var cs = getComputedStyle(n);
        var top = parseFloat(cs.top);
        /* full-screen layers (dialogs, menus) and things pinned to the bottom stay as they are */
        var pinned = cs.position === 'sticky' || (cs.position === 'fixed' && n.getBoundingClientRect().height < window.innerHeight / 2);
        if (pinned && !isNaN(top) && top < 300) {
          n.style.setProperty('top', (top + h) + 'px', 'important');
          shifted.push(n);
        }
      });
    };
    fit();
    var fitT = 0;
    window.addEventListener('resize', function () { clearTimeout(fitT); fitT = setTimeout(fit, 120); });
    syncLang();
    status();
  }

  /* ---------- labels for parts edited elsewhere ---------- */
  function buildLabels() {
    ui.labels = el('div', { 'class': 'eg-pe-ui eg-pe-labels' });
    body.appendChild(ui.labels);
    var items = [];
    var src = C.sources || {};
    var walker = d.createTreeWalker(body, NodeFilter.SHOW_COMMENT);
    var open = {};
    var c;
    while ((c = walker.nextNode())) {
      var m = /^(\/?)((?:wp:(?!text:)[a-z0-9:-]+)|(?:ev-[a-z0-9-]+))$/.exec((c.nodeValue || '').trim());
      if (!m) { continue; }
      if (!m[1]) { open[m[2]] = c; continue; }
      var start = open[m[2]];
      delete open[m[2]];
      if (!start || start.parentNode !== c.parentNode) { continue; }
      var name = m[2].replace(/^wp:/, '').replace(/:.*$/, '');
      var s = src[name];
      if (!s) { continue; }
      var els = [];
      for (var n = start.nextSibling; n && n !== c; n = n.nextSibling) { if (n.nodeType === 1) { els.push(n); n.classList.add('eg-pe-gen'); } }
      if (els.length) { items.push({ el: els[0], label: s[0], url: s[1] }); }
    }
    var hd = d.querySelector('header.hd');
    if (hd && src.header) { items.push({ el: hd, label: src.header[0], url: src.header[1], inside: true }); }
    items.forEach(function (it) {
      it.tag = el('a', { 'class': 'eg-pe-label', href: it.url, target: '_blank', rel: 'noopener', title: 'Dieser Bereich wird in WordPress gepflegt' },
        ['Aus WordPress: ' + it.label + ' ↗']);
      ui.labels.appendChild(it.tag);
    });
    var place = function () {
      items.forEach(function (it) {
        var r = it.el.getBoundingClientRect();
        var bb = barBottom();
        var show = visible(it.el) && r.bottom > bb + 4 && r.top < window.innerHeight && !body.classList.contains('eg-pe-preview');
        it.tag.style.display = show ? '' : 'none';
        if (show) {
          it.tag.style.top = Math.max(bb + 6, it.inside ? r.bottom - 12 : r.top - 30) + 'px';
          it.tag.style.left = Math.max(8, (it.inside ? r.right - it.tag.offsetWidth - 12 : r.left)) + 'px';
        }
      });
    };
    var raf = 0;
    var queue = function () { if (!raf) { raf = requestAnimationFrame(function () { raf = 0; place(); placeTools(); placeChip(); }); } };
    window.addEventListener('scroll', queue, { passive: true });
    window.addEventListener('resize', queue);
    d.addEventListener('click', function () { setTimeout(queue, 60); });
    setInterval(queue, 1500);
    place();
  }

  /* ---------- chip on links and images ---------- */
  var chipFor = null;
  var chipHide = 0;
  function placeChip() {
    if (!chipFor || !ui.chip) { return; }
    var r = chipFor.getBoundingClientRect();
    ui.chip.style.top = Math.max(barBottom() + 4, r.top + 6) + 'px';
    ui.chip.style.left = Math.max(8, Math.min(r.right - ui.chip.offsetWidth - 6, window.innerWidth - ui.chip.offsetWidth - 8)) + 'px';
  }
  function showChip(target) {
    clearTimeout(chipHide);
    if (body.classList.contains('eg-pe-preview') || (editing && editing.el.contains(target))) { return; }
    chipFor = target;
    ui.chip.textContent = target.tagName === 'IMG' ? 'Bild ersetzen' : 'Link ändern';
    ui.chip.style.display = 'block';
    placeChip();
  }
  function buildChip() {
    ui.chip = el('button', { type: 'button', 'class': 'eg-pe-ui eg-pe-chip' });
    ui.chip.addEventListener('mouseenter', function () { clearTimeout(chipHide); });
    ui.chip.addEventListener('mouseleave', function () { chipHide = setTimeout(function () { ui.chip.style.display = 'none'; }, 250); });
    ui.chip.addEventListener('click', function () {
      ui.chip.style.display = 'none';
      if (!chipFor) { return; }
      if (chipFor.tagName === 'IMG') { editImage(chipFor); } else { editLink(chipFor); }
    });
    body.appendChild(ui.chip);
    d.addEventListener('mouseover', function (e) {
      if (inUI(e.target)) { return; }
      var t = e.target.closest('img[data-pe-i], a[data-pe-a]');
      if (t && visible(t)) { showChip(t); } else if (chipFor) {
        clearTimeout(chipHide);
        chipHide = setTimeout(function () { ui.chip.style.display = 'none'; chipFor = null; }, 400);
      }
    });
  }

  /* ---------- events ---------- */
  d.addEventListener('click', function (e) {
    var t = e.target;
    if (inUI(t)) { return; }
    var a = t.closest('a[href]');
    if (body.classList.contains('eg-pe-preview')) {
      if (a) { e.preventDefault(); toast('Links sind im Bearbeitungsmodus gesperrt. „Beenden“ führt zur normalen Seite.'); }
      return;
    }
    if (editing && editing.el.contains(t)) { if (a) { e.preventDefault(); } return; }
    var img = t.closest('img[data-pe-i]');
    if (img) { e.preventDefault(); e.stopPropagation(); editImage(img); return; }
    var piece = t.closest('[data-pe]');
    if (piece && visible(piece) && unitOf(piece.getAttribute('data-pe'))) {
      e.preventDefault();
      e.stopPropagation();
      startEdit(piece, e);
      return;
    }
    if (editing) { finishEdit(true); }
    if (a) {
      e.preventDefault();
      e.stopPropagation();
      if (a.hasAttribute('data-pe-a')) { editLink(a); } else { toast('Dieser Link wird an anderer Stelle gepflegt.'); }
    }
  }, true);
  d.addEventListener('submit', function (e) { if (!inUI(e.target)) { e.preventDefault(); } }, true);
  d.addEventListener('keydown', function (e) {
    if (!editing) {
      if (e.key === 'Escape') { closePop(); }
      return;
    }
    if (!editing.el.contains(e.target)) { return; }
    if (e.key === 'Escape') { e.preventDefault(); finishEdit(false); return; }
    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); finishEdit(true); return; }
    if (e.key === 'Enter' && !editing.block) {
      e.preventDefault();
      if (e.shiftKey) { d.execCommand('insertLineBreak'); } else { finishEdit(true); }
      return;
    }
    if (e.key === ' ' && editing.el.closest('summary')) { e.preventDefault(); d.execCommand('insertText', false, ' '); }
  }, true);
  d.addEventListener('paste', function (e) {
    if (!editing || !editing.el.contains(e.target)) { return; }
    e.preventDefault();
    var text = (e.clipboardData || window.clipboardData).getData('text/plain') || '';
    if (!editing.block) { text = text.replace(/\s*\n\s*/g, ' '); }
    d.execCommand('insertText', false, text);
  }, true);
  d.addEventListener('focusout', function () {
    setTimeout(function () {
      if (!editing) { return; }
      var act = d.activeElement;
      if (editing.el.contains(act) || inUI(act)) { return; }
      finishEdit(true);
    }, 0);
  });
  window.addEventListener('beforeunload', function () {
    if (editing) { finishEdit(true); }
    if (Object.keys(pending).length) { leaving = true; saving = false; flush(); }
  });
  d.addEventListener('eg:lang', function () { setTimeout(syncLang, 0); });

  /* ---------- start ---------- */
  body.classList.add('eg-pe-on');
  snapshot();
  Object.keys(C.draftKeys || {}).forEach(function (k) { markChanged(k, true); });
  buildBar();
  buildChip();
  buildLabels();
}());
