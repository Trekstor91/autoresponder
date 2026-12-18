(function () {
  'use strict';

  const $ = (id) => document.getElementById(id);
  const meta = (n) => document.querySelector('meta[name="' + n + '"]').content;
  let CSRF = meta('csrf-token');
  const DEFAULT_FONT = meta('default-font');
  const DEFAULT_SIZE = meta('default-size');
  const DEFAULT_INTERVAL = meta('default-interval');

  const editor = $('editor');
  const source = $('source');
  let sourceMode = false;
  let savedRange = null;
  let pendingSizePt = null;
  let applyingSize = false;

  // ---------------------------------------------------------------- API
  async function api(action, data) {
    const res = await fetch('api.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
      body: JSON.stringify(Object.assign({ action }, data || {})),
    });
    let json;
    try { json = await res.json(); } catch (e) { json = { ok: false, error: 'Ungültige Serverantwort (HTTP ' + res.status + ').' }; }
    if (json.csrf) CSRF = json.csrf;
    if (!json.ok && json.relogin) showLogin();
    if (!json.ok) throw new Error(json.error || 'Fehler');
    return json;
  }

  function showMsg(text, ok) {
    const m = $('msg');
    m.textContent = text;
    m.className = 'msg ' + (ok ? 'ok' : 'err');
    m.hidden = false;
    if (ok) setTimeout(() => { if (m.textContent === text) m.hidden = true; }, 5000);
  }
  function hideMsg() { $('msg').hidden = true; }

  function busy(on) {
    document.querySelectorAll('button, input, select').forEach((el) => { el.disabled = on; });
  }

  // ---------------------------------------------------------------- Views
  function showView(id) {
    ['view-login', 'view-pw', 'view-none', 'view-editor'].forEach((v) => { $(v).hidden = v !== id; });
    $('userbox').hidden = id === 'view-login';
  }

  function showLogin() { showView('view-login'); }

  const mailbox = () => $('mailbox').value;

  /** Zeigt den Editor (oder den Hinweis „kein Postfach“) für den angemeldeten Zugang. */
  function showMain(user, mailboxes) {
    $('username').textContent = user;
    const sel = $('mailbox');
    const prev = sel.value;
    sel.innerHTML = '';
    mailboxes.forEach((m) => sel.add(new Option(m, m)));
    if (mailboxes.includes(prev)) sel.value = prev;
    if (!mailboxes.length) { showView('view-none'); return; }
    showView('view-editor');
    loadResponder();
  }

  // ---------------------------------------------------------------- Datum
  function tsToLocalInput(ts) {
    const d = new Date(ts * 1000);
    const p = (n) => String(n).padStart(2, '0');
    return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes());
  }
  function localInputToTs(v) {
    if (!v) return null;
    const t = new Date(v).getTime();
    return isNaN(t) ? null : Math.floor(t / 1000);
  }
  function fmt(ts) {
    return new Date(ts * 1000).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' });
  }

  function setStatus(exists, r) {
    const b = $('status-badge');
    const now = Date.now() / 1000;
    if (!exists) { b.className = 'badge off'; b.textContent = 'Kein Autoresponder eingerichtet'; $('btn-delete').hidden = true; return; }
    $('btn-delete').hidden = false;
    if (r.stop && r.stop < now) { b.className = 'badge off'; b.textContent = 'Abgelaufen am ' + fmt(r.stop); }
    else if (r.start && r.start > now) { b.className = 'badge planned'; b.textContent = 'Geplant ab ' + fmt(r.start) + (r.stop ? ' bis ' + fmt(r.stop) : ''); }
    else { b.className = 'badge on'; b.textContent = 'Aktiv' + (r.stop ? ' bis ' + fmt(r.stop) : ''); }
  }

  // ---------------------------------------------------------------- HTML laden / erzeugen
  function escapeHtml(s) {
    return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  function stripDangerous(root) {
    root.querySelectorAll('script, iframe, object, embed, style, meta, link, title').forEach((n) => n.remove());
    root.querySelectorAll('*').forEach((el) => {
      [...el.attributes].forEach((a) => {
        if (/^on/i.test(a.name)) el.removeAttribute(a.name);
        if ((a.name === 'href' || a.name === 'src') && /^\s*javascript:/i.test(a.value)) el.removeAttribute(a.name);
      });
    });
  }

  function applyBase() {
    editor.style.fontFamily = DEFAULT_FONT;
    editor.style.fontSize = DEFAULT_SIZE + 'pt';
  }

  function loadBody(body, isHtml) {
    let inner;
    if (isHtml) {
      const doc = new DOMParser().parseFromString(body, 'text/html');
      stripDangerous(doc);
      inner = doc.body.innerHTML.trim();
    } else {
      inner = body.split(/\r?\n\r?\n/).map((p) => '<p>' + escapeHtml(p).replace(/\r?\n/g, '<br>') + '</p>').join('');
    }
    editor.innerHTML = inner || '<p><br></p>';
  }

  /** Ersetzt <font>-Tags (z. B. aus execCommand) durch <span style="..."> */
  function normalizeFonts(root) {
    const created = [];
    root.querySelectorAll('font').forEach((f) => {
      const span = document.createElement('span');
      if (f.getAttribute('face')) span.style.fontFamily = f.getAttribute('face');
      if (f.getAttribute('color')) span.style.color = f.getAttribute('color');
      const sz = f.getAttribute('size');
      if (sz === '7' && pendingSizePt) span.style.fontSize = pendingSizePt + 'pt';
      else if (sz) span.style.fontSize = ({ 1: 8, 2: 10, 3: 12, 4: 14, 5: 18, 6: 24, 7: 36 }[sz] || 12) + 'pt';
      while (f.firstChild) span.appendChild(f.firstChild);
      f.replaceWith(span);
      created.push(span);
    });
    // Chrome setzt beim Tippen nach fontSize=7 teils "font-size: xxx-large" statt <font size=7>
    if (pendingSizePt) {
      root.querySelectorAll('[style*="xxx-large"]').forEach((el) => {
        if (el.style.fontSize === 'xxx-large') el.style.fontSize = pendingSizePt + 'pt';
      });
    }
    return created;
  }

  function editorHtml() {
    if (sourceMode) {
      const doc = new DOMParser().parseFromString(source.value, 'text/html');
      stripDangerous(doc);
      editor.innerHTML = doc.body.innerHTML;
    }
    const clone = editor.cloneNode(true);
    normalizeFonts(clone);
    stripDangerous(clone);
    return clone.innerHTML.trim();
  }

  function buildHtml() {
    return '<!DOCTYPE html>\n<html lang="de">\n<head>\n<meta charset="UTF-8">\n<title>Abwesenheitsnotiz</title>\n</head>\n' +
      '<body style="font-family: ' + DEFAULT_FONT.replace(/"/g, "'") + '; font-size: ' + DEFAULT_SIZE + 'pt;">\n' +
      editorHtml() + '\n</body>\n</html>';
  }

  // ---------------------------------------------------------------- Editor-Befehle
  function saveSelection() {
    const sel = window.getSelection();
    if (sel.rangeCount && editor.contains(sel.anchorNode)) savedRange = sel.getRangeAt(0).cloneRange();
  }
  function restoreSelection() {
    editor.focus();
    if (savedRange) {
      const sel = window.getSelection();
      sel.removeAllRanges();
      sel.addRange(savedRange);
    }
  }

  function exec(cmd, val) {
    if (sourceMode) return;
    restoreSelection();
    document.execCommand('styleWithCSS', false, true);
    document.execCommand(cmd, false, val === undefined ? null : val);
    saveSelection();
    updateToolbar();
  }

  function applyFontSize(pt) {
    if (sourceMode) return;
    restoreSelection();
    pendingSizePt = pt;
    applyingSize = true;
    document.execCommand('styleWithCSS', false, false);
    document.execCommand('fontSize', false, '7');
    document.execCommand('styleWithCSS', false, true);
    applyingSize = false;
    const spans = normalizeFonts(editor);
    if (spans.length) {
      // Markierung auf den neu formatierten Text legen, damit weitere Formatierungen greifen
      const r = document.createRange();
      r.setStartBefore(spans[0]);
      r.setEndAfter(spans[spans.length - 1]);
      const sel = window.getSelection();
      sel.removeAllRanges();
      sel.addRange(r);
    }
    saveSelection();
  }

  function updateToolbar() {
    document.querySelectorAll('#toolbar button[data-cmd]').forEach((b) => {
      let on = false;
      try { on = document.queryCommandState(b.dataset.cmd); } catch (e) { /* ignorieren */ }
      b.classList.toggle('active', on);
    });
    updateFontSelects();
  }

  // ---------------------------------------------------------------- Schriftart/-größe der Markierung anzeigen
  const firstFamily = (f) => (f || '').split(',')[0].replace(/['"]/g, '').trim().toLowerCase();

  /** Elemente, deren Text in der aktuellen Markierung liegt (bzw. das Element am Cursor). */
  function selectedElements() {
    const sel = window.getSelection();
    if (!sel.rangeCount) return [];
    const r = sel.getRangeAt(0);
    if (!editor.contains(r.commonAncestorContainer)) return [];
    const elOf = (n) => (n.nodeType === 3 ? n.parentNode : n);
    if (r.collapsed) return [elOf(r.startContainer)];
    const out = [];
    const root = r.commonAncestorContainer.nodeType === 3 ? r.commonAncestorContainer.parentNode : r.commonAncestorContainer;
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    for (let n = walker.nextNode(); n && out.length < 500; n = walker.nextNode()) {
      if (!r.intersectsNode(n) || !n.nodeValue.trim()) continue;
      if (n === r.startContainer && r.startOffset >= n.nodeValue.length) continue;
      if (n === r.endContainer && r.endOffset === 0) continue;
      out.push(n.parentNode);
    }
    return out.length ? out : [elOf(r.startContainer)];
  }

  /** Setzt ein Auswahlfeld auf einen Wert; fehlt die Option, wird eine Zusatzoption angelegt. */
  function showInSelect(select, value, label) {
    let dyn = select.querySelector('option[data-dyn]');
    if (value === null) { select.value = ''; return; }
    const match = [...select.options].find((o) => !o.dataset.dyn && o.value && o.value === value);
    if (match) { select.value = match.value; return; }
    if (!dyn) { dyn = new Option('', ''); dyn.dataset.dyn = '1'; select.add(dyn); }
    dyn.value = value;
    dyn.textContent = label;
    select.value = value;
  }

  // Bei Cursor ohne Markierung gilt eine gewählte Schrift/Größe erst für den nächsten getippten Text.
  // Bis dahin soll die Leiste die gewählte Einstellung zeigen, nicht die des Texts davor.
  let typingOverride = null;
  function rememberTypingStyle(kind, value) {
    const sel = window.getSelection();
    if (!sel.rangeCount || !sel.isCollapsed) { typingOverride = null; return; }
    if (!typingOverride || typingOverride.node !== sel.anchorNode || typingOverride.offset !== sel.anchorOffset) {
      typingOverride = { node: sel.anchorNode, offset: sel.anchorOffset };
    }
    typingOverride[kind] = value;
  }

  function updateFontSelects() {
    if (sourceMode) return;
    const sel = window.getSelection();
    if (typingOverride && !(sel.isCollapsed && sel.anchorNode === typingOverride.node && sel.anchorOffset === typingOverride.offset)) {
      typingOverride = null;
    }
    const els = selectedElements();
    if (!els.length) return;
    const fams = new Set(), sizes = new Set();
    let famRaw = '';
    els.forEach((el) => {
      const cs = getComputedStyle(el);
      fams.add(firstFamily(cs.fontFamily));
      famRaw = cs.fontFamily;
      sizes.add(Math.round(parseFloat(cs.fontSize) * 0.75 * 2) / 2); // px -> pt, auf 0,5 gerundet
    });

    const fSel = $('tb-font');
    if (typingOverride && typingOverride.font) showInSelect(fSel, typingOverride.font);
    else if (fams.size === 1) {
      const fam = [...fams][0];
      const opt = [...fSel.options].find((o) => o.value && !o.dataset.dyn && firstFamily(o.value) === fam);
      if (opt) showInSelect(fSel, opt.value);
      else showInSelect(fSel, famRaw, famRaw.split(',')[0].replace(/['"]/g, '').trim());
    } else showInSelect(fSel, null); // gemischt

    const sSel = $('tb-size');
    if (typingOverride && typingOverride.size) showInSelect(sSel, typingOverride.size);
    else if (sizes.size === 1) {
      const pt = String([...sizes][0]);
      showInSelect(sSel, pt, pt.replace('.', ','));
    } else showInSelect(sSel, null);
  }

  function toggleSource() {
    if (!sourceMode) {
      const clone = editor.cloneNode(true);
      normalizeFonts(clone);
      source.value = clone.innerHTML.replace(/(<\/(p|div|li|ul|ol|h\d)>)/g, '$1\n');
      editor.hidden = true;
      source.hidden = false;
      sourceMode = true;
    } else {
      const doc = new DOMParser().parseFromString(source.value, 'text/html');
      stripDangerous(doc);
      editor.innerHTML = doc.body.innerHTML || '<p><br></p>';
      source.hidden = true;
      editor.hidden = false;
      sourceMode = false;
    }
    $('tb-source').classList.toggle('active', sourceMode);
    document.querySelectorAll('#toolbar button:not(#tb-source), #toolbar select, #toolbar input').forEach((el) => { el.disabled = sourceMode; });
  }

  // Toolbar-Buttons dürfen den Fokus nicht aus dem Editor nehmen
  document.querySelectorAll('#toolbar button').forEach((b) => b.addEventListener('mousedown', (e) => e.preventDefault()));
  document.querySelectorAll('#toolbar button[data-cmd]').forEach((b) => b.addEventListener('click', () => exec(b.dataset.cmd)));

  $('tb-font').addEventListener('change', (e) => {
    const v = e.target.value;
    if (!v) return;
    restoreSelection();
    rememberTypingStyle('font', v);
    exec('fontName', v);
  });
  $('tb-size').addEventListener('change', (e) => {
    const v = e.target.value;
    if (!v) return;
    restoreSelection();
    rememberTypingStyle('size', v);
    applyFontSize(v);
    updateToolbar();
  });
  $('tb-color').addEventListener('input', (e) => { e.target.parentNode.style.borderBottomColor = e.target.value; exec('foreColor', e.target.value); });
  $('tb-bg').addEventListener('input', (e) => { e.target.parentNode.style.borderBottomColor = e.target.value; exec('hiliteColor', e.target.value); });
  $('tb-link').addEventListener('click', () => {
    const url = prompt('Link-Adresse (https://… oder mailto:…):', 'https://');
    if (!url || /^\s*javascript:/i.test(url)) return;
    exec('createLink', url.trim());
  });
  $('tb-source').addEventListener('click', toggleSource);

  editor.addEventListener('keyup', () => { saveSelection(); updateToolbar(); });
  editor.addEventListener('mouseup', () => { saveSelection(); updateToolbar(); });
  editor.addEventListener('input', () => { if (!applyingSize) normalizeFonts(editor); });
  document.addEventListener('selectionchange', () => {
    if (document.activeElement === editor) { saveSelection(); updateToolbar(); }
  });

  // Eingefügte Inhalte bereinigen (z. B. aus Word/Outlook)
  editor.addEventListener('paste', (e) => {
    const html = e.clipboardData && e.clipboardData.getData('text/html');
    if (!html) return; // Klartext: Browser-Standard
    e.preventDefault();
    const doc = new DOMParser().parseFromString(html, 'text/html');
    stripDangerous(doc);
    doc.body.querySelectorAll('*').forEach((el) => {
      el.removeAttribute('class');
      el.removeAttribute('id');
      if (el.tagName.includes(':')) el.replaceWith(...el.childNodes); // o:p etc.
    });
    document.execCommand('insertHTML', false, doc.body.innerHTML);
  });

  // ---------------------------------------------------------------- Formular
  function fillForm(exists, r) {
    $('ar-from').value = r.from || mailbox();
    $('ar-subject').value = r.subject || '';
    $('ar-interval').value = exists ? r.interval : DEFAULT_INTERVAL;
    loadBody(r.body || '', r.is_html);
    if (sourceMode) toggleSource();

    document.querySelector('input[name=start-mode][value=' + (r.start ? 'at' : 'now') + ']').checked = true;
    $('ar-start').value = r.start ? tsToLocalInput(r.start) : '';
    document.querySelector('input[name=stop-mode][value=' + (r.stop ? 'at' : 'never') + ']').checked = true;
    $('ar-stop').value = r.stop ? tsToLocalInput(r.stop) : '';
    setStatus(exists, r);
  }

  async function loadResponder() {
    busy(true);
    try {
      const res = await api('get', { mailbox: mailbox() });
      fillForm(res.exists, res.responder);
    } catch (e) {
      showMsg(e.message, false);
    } finally {
      busy(false);
    }
  }

  $('ar-start').addEventListener('focus', () => { document.querySelector('input[name=start-mode][value=at]').checked = true; });
  $('ar-stop').addEventListener('focus', () => { document.querySelector('input[name=stop-mode][value=at]').checked = true; });

  $('form-ar').addEventListener('submit', async (e) => {
    e.preventDefault();
    hideMsg();
    const startMode = document.querySelector('input[name=start-mode]:checked').value;
    const stopMode = document.querySelector('input[name=stop-mode]:checked').value;
    const start = startMode === 'at' ? localInputToTs($('ar-start').value) : null;
    const stop = stopMode === 'at' ? localInputToTs($('ar-stop').value) : null;
    if (startMode === 'at' && !start) return showMsg('Bitte ein Startdatum wählen.', false);
    if (stopMode === 'at' && !stop) return showMsg('Bitte ein Enddatum wählen.', false);
    if (start && stop && stop <= start) return showMsg('Das Ende muss nach dem Start liegen.', false);
    if (stop && stop < Date.now() / 1000 && !confirm('Das Enddatum liegt in der Vergangenheit – der Autoresponder wäre sofort inaktiv. Trotzdem speichern?')) return;

    const payload = {
      from: $('ar-from').value.trim() || mailbox(),
      subject: $('ar-subject').value.trim(),
      body: buildHtml(),
      interval: parseInt($('ar-interval').value, 10) || 0,
      start, stop,
    };
    busy(true);
    try {
      await api('save', Object.assign({ mailbox: mailbox() }, payload));
      showMsg('Autoresponder gespeichert.', true);
      busy(false);
      await loadResponder();
    } catch (err) {
      showMsg(err.message, false);
    } finally {
      busy(false);
    }
  });

  $('btn-delete').addEventListener('click', async () => {
    if (!confirm('Autoresponder für ' + mailbox() + ' wirklich löschen?')) return;
    hideMsg();
    busy(true);
    try {
      await api('delete', { mailbox: mailbox() });
      showMsg('Autoresponder gelöscht.', true);
      busy(false);
      await loadResponder();
    } catch (err) {
      showMsg(err.message, false);
    } finally {
      busy(false);
    }
  });

  $('btn-reload').addEventListener('click', () => { hideMsg(); loadResponder(); });

  // ---------------------------------------------------------------- Login / Logout
  $('form-login').addEventListener('submit', async (e) => {
    e.preventDefault();
    hideMsg();
    busy(true);
    try {
      const res = await api('login', { username: $('login-user').value, password: $('login-pass').value });
      $('login-pass').value = '';
      busy(false);
      showMain(res.user, res.mailboxes);
    } catch (err) {
      showMsg(err.message, false);
    } finally {
      busy(false);
    }
  });

  $('btn-logout').addEventListener('click', async () => {
    try { await api('logout'); } catch (e) { /* egal */ }
    location.reload();
  });

  $('mailbox').addEventListener('change', () => { hideMsg(); loadResponder(); });

  // ---------------------------------------------------------------- Passwort ändern
  $('btn-pw').addEventListener('click', () => { hideMsg(); $('form-pw').reset(); showView('view-pw'); });
  $('pw-cancel').addEventListener('click', () => { hideMsg(); backToMain(); });
  async function backToMain() {
    try { const res = await api('status'); if (res.user) showMain(res.user, res.mailboxes); else showLogin(); } catch (e) { showLogin(); }
  }
  $('form-pw').addEventListener('submit', async (e) => {
    e.preventDefault();
    hideMsg();
    if ($('pw-new').value !== $('pw-new2').value) return showMsg('Die neuen Passwörter stimmen nicht überein.', false);
    busy(true);
    try {
      await api('change_password', { old: $('pw-old').value, new: $('pw-new').value });
      $('form-pw').reset();
      busy(false);
      await backToMain();
      showMsg('Passwort geändert.', true);
    } catch (err) {
      showMsg(err.message, false);
    } finally {
      busy(false);
    }
  });

  // ---------------------------------------------------------------- Start
  document.execCommand('defaultParagraphSeparator', false, 'p');
  applyBase();
  api('status').then((res) => {
    if (res.user) showMain(res.user, res.mailboxes); else showLogin();
  }).catch((e) => { showLogin(); showMsg(e.message, false); });
})();
