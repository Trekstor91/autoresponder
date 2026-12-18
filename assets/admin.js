(function () {
  'use strict';

  const $ = (id) => document.getElementById(id);
  let CSRF = document.querySelector('meta[name="csrf-token"]').content;
  let users = [];
  let cpanelMailboxes = null; // null = noch nicht geladen
  let mbUser = null;          // Zugang, dessen Postfächer gerade bearbeitet werden
  let mbSelected = new Set();

  // ---------------------------------------------------------------- API
  async function api(action, data) {
    const res = await fetch('admin-api.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
      body: JSON.stringify(Object.assign({ action }, data || {})),
    });
    let json;
    try { json = await res.json(); } catch (e) { json = { ok: false, error: 'Ungültige Serverantwort (HTTP ' + res.status + ').' }; }
    if (json.csrf) CSRF = json.csrf;
    if (!json.ok && json.relogin) showView('view-login');
    if (!json.ok) throw new Error(json.error || 'Fehler');
    return json;
  }

  function showMsg(text, ok) {
    const m = $('msg');
    m.textContent = text;
    m.className = 'msg ' + (ok ? 'ok' : 'err');
    m.hidden = false;
    window.scrollTo(0, 0);
    if (ok) setTimeout(() => { if (m.textContent === text) m.hidden = true; }, 5000);
  }
  const hideMsg = () => { $('msg').hidden = true; };

  function busy(on) {
    document.querySelectorAll('button, input, select').forEach((el) => { el.disabled = on; });
  }

  /** Führt eine Aktion mit Sperre und Fehlermeldung aus. */
  async function run(fn) {
    hideMsg();
    busy(true);
    try { await fn(); } catch (e) { showMsg(e.message, false); } finally { busy(false); }
  }

  function showView(id) {
    ['view-setup1', 'view-setup2', 'view-login', 'view-pw', 'view-main'].forEach((v) => { $(v).hidden = v !== id; });
    $('userbox').hidden = !(id === 'view-main' || id === 'view-pw');
  }

  function genPassword() {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!$%&?+#';
    const buf = new Uint32Array(16);
    crypto.getRandomValues(buf);
    return Array.from(buf, (n) => chars[n % chars.length]).join('');
  }

  const fmtDate = (ts) => (ts ? new Date(ts * 1000).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' }) : '–');

  // ---------------------------------------------------------------- Zugänge
  function el(tag, props, children) {
    const e = document.createElement(tag);
    Object.assign(e, props || {});
    (children || []).forEach((c) => e.append(c));
    return e;
  }

  function renderUsers() {
    const tb = $('users');
    tb.innerHTML = '';
    $('no-users').hidden = users.length > 0;
    users.forEach((u) => {
      const mbCell = el('td');
      if (u.mailboxes.length) u.mailboxes.forEach((m) => mbCell.append(el('span', { className: 'chip', textContent: m })));
      else mbCell.append(el('span', { className: 'muted', textContent: 'keine' }));

      const btn = (text, cls, fn) => {
        const b = el('button', { type: 'button', className: 'btn ' + cls, textContent: text });
        b.addEventListener('click', fn);
        return b;
      };
      const actions = el('div', { className: 'row-actions' }, [
        btn('Postfächer', 'btn-light', () => openMailboxes(u)),
        btn('Passwort zurücksetzen', 'btn-light', () => resetPassword(u)),
        btn(u.active ? 'Sperren' : 'Entsperren', 'btn-light', () => run(async () => {
          users = (await api('set_active', { id: u.id, active: !u.active })).users;
          renderUsers();
          showMsg('Zugang „' + u.username + '“ ' + (u.active ? 'gesperrt.' : 'entsperrt.'), true);
        })),
        btn('Löschen', 'btn-danger', () => {
          if (!confirm('Zugang „' + u.username + '“ wirklich löschen?')) return;
          run(async () => {
            users = (await api('delete_user', { id: u.id })).users;
            if (mbUser && mbUser.id === u.id) closeMailboxes();
            renderUsers();
            showMsg('Zugang gelöscht.', true);
          });
        }),
      ]);
      tb.append(el('tr', {}, [
        el('td', {}, [el('strong', { textContent: u.username })]),
        mbCell,
        el('td', { textContent: u.active ? 'aktiv' : 'gesperrt', className: u.active ? '' : 'muted' }),
        el('td', { textContent: fmtDate(u.last_login) }),
        el('td', {}, [actions]),
      ]));
    });
  }

  async function loadUsers() {
    users = (await api('list_users')).users;
    renderUsers();
  }

  function resetPassword(u) {
    const pw = prompt('Neues Passwort für „' + u.username + '“ (mind. 10 Zeichen).\nBitte notieren und dem Nutzer sicher übermitteln:', genPassword());
    if (pw === null) return;
    run(async () => {
      users = (await api('reset_password', { id: u.id, password: pw })).users;
      renderUsers();
      showMsg('Passwort für „' + u.username + '“ geändert. Der Zugang wurde überall abgemeldet.', true);
    });
  }

  $('btn-gen').addEventListener('click', () => { $('new-pass').value = genPassword(); });
  $('form-new').addEventListener('submit', (e) => {
    e.preventDefault();
    const name = $('new-user').value.trim();
    run(async () => {
      const res = await api('create_user', { username: name, password: $('new-pass').value });
      users = res.users;
      renderUsers();
      $('form-new').reset();
      showMsg('Zugang „' + name + '“ angelegt. Jetzt Postfächer zuweisen.', true);
      const created = users.find((x) => x.id === res.id);
      if (created) openMailboxes(created);
    });
  });

  // ---------------------------------------------------------------- Postfach-Zuweisung
  function renderMailboxList() {
    const filter = $('mb-filter').value.trim().toLowerCase();
    const all = new Set([...(cpanelMailboxes || []), ...mbSelected]);
    const list = $('mb-list');
    list.innerHTML = '';
    [...all].sort().filter((m) => !filter || m.includes(filter)).forEach((m) => {
      const cb = el('input', { type: 'checkbox', checked: mbSelected.has(m) });
      cb.addEventListener('change', () => { if (cb.checked) mbSelected.add(m); else mbSelected.delete(m); });
      const label = el('label', {}, [cb, m]);
      if (cpanelMailboxes && !cpanelMailboxes.includes(m)) label.append(el('span', { className: 'muted', textContent: ' (nicht in cPanel gefunden)' }));
      list.append(label);
    });
    if (!list.children.length) list.append(el('p', { className: 'muted', textContent: 'Keine Postfächer.' }));
  }

  async function openMailboxes(u) {
    mbUser = u;
    mbSelected = new Set(u.mailboxes.map((m) => m.toLowerCase()));
    $('mb-user').textContent = u.username;
    $('mb-filter').value = '';
    $('mb-card').hidden = false;
    renderMailboxList();
    $('mb-card').scrollIntoView({ behavior: 'smooth' });
    if (cpanelMailboxes === null) {
      $('mb-info').textContent = 'Lade Postfächer aus cPanel …';
      try {
        cpanelMailboxes = (await api('cpanel_mailboxes')).mailboxes;
        $('mb-info').textContent = cpanelMailboxes.length + ' Postfächer in cPanel gefunden.';
      } catch (e) {
        $('mb-info').textContent = 'Postfächer konnten nicht aus cPanel geladen werden (' + e.message + '). Adressen können manuell hinzugefügt werden.';
      }
      renderMailboxList();
    }
  }

  function closeMailboxes() {
    mbUser = null;
    $('mb-card').hidden = true;
  }

  $('mb-filter').addEventListener('input', renderMailboxList);
  $('btn-mb-add').addEventListener('click', () => {
    const v = $('mb-add').value.trim().toLowerCase();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) return showMsg('Bitte eine gültige E-Mail-Adresse eingeben.', false);
    mbSelected.add(v);
    $('mb-add').value = '';
    renderMailboxList();
  });
  $('btn-mb-cancel').addEventListener('click', closeMailboxes);
  $('btn-mb-save').addEventListener('click', () => {
    if (!mbUser) return;
    const u = mbUser;
    run(async () => {
      users = (await api('set_mailboxes', { id: u.id, mailboxes: [...mbSelected] })).users;
      renderUsers();
      closeMailboxes();
      showMsg('Postfächer für „' + u.username + '“ gespeichert.', true);
    });
  });

  // ---------------------------------------------------------------- Einrichtung
  $('form-setup1').addEventListener('submit', (e) => {
    e.preventDefault();
    run(async () => {
      const res = await api('setup_start', { setup_key: $('setup-key').value });
      $('setup-key').value = '';
      $('setup-secret').textContent = res.secret;
      $('setup-uri').textContent = res.uri;
      showView('view-setup2');
    });
  });

  $('form-setup2').addEventListener('submit', (e) => {
    e.preventDefault();
    if ($('s2-pass').value !== $('s2-pass2').value) return showMsg('Die Passwörter stimmen nicht überein.', false);
    run(async () => {
      const res = await api('setup_finish', { username: $('s2-user').value.trim(), password: $('s2-pass').value, code: $('s2-code').value });
      $('form-setup2').reset();
      await enterMain(res.admin);
      showMsg(res.reset_still_on
        ? 'Admin eingerichtet. WICHTIG: admin_reset in config.php jetzt wieder auf false setzen!'
        : 'Admin eingerichtet.', !res.reset_still_on);
    });
  });

  // ---------------------------------------------------------------- Login / Logout / Passwort
  async function enterMain(name) {
    $('adminname').textContent = name;
    showView('view-main');
    await loadUsers();
  }

  $('form-login').addEventListener('submit', (e) => {
    e.preventDefault();
    run(async () => {
      const res = await api('login', { username: $('login-user').value.trim(), password: $('login-pass').value, code: $('login-code').value });
      $('form-login').reset();
      await enterMain(res.admin);
    });
  });

  $('btn-logout').addEventListener('click', async () => {
    try { await api('logout'); } catch (e) { /* egal */ }
    location.reload();
  });

  $('btn-pw').addEventListener('click', () => { hideMsg(); $('form-pw').reset(); showView('view-pw'); });
  $('pw-cancel').addEventListener('click', () => { hideMsg(); showView('view-main'); });
  $('form-pw').addEventListener('submit', (e) => {
    e.preventDefault();
    if ($('pw-new').value !== $('pw-new2').value) return showMsg('Die neuen Passwörter stimmen nicht überein.', false);
    run(async () => {
      await api('change_password', { old: $('pw-old').value, new: $('pw-new').value, code: $('pw-code').value });
      $('form-pw').reset();
      showView('view-main');
      showMsg('Admin-Passwort geändert.', true);
    });
  });

  // ---------------------------------------------------------------- Start
  api('status').then(async (res) => {
    if (res.warning) { $('warn').textContent = res.warning; $('warn').hidden = false; }
    if (res.admin) return enterMain(res.admin);
    if (res.setup) {
      if (res.reset) $('setup-title').textContent = 'Admin neu einrichten (admin_reset ist aktiv)';
      showView('view-setup1');
      if (res.reset) {
        const link = document.createElement('p');
        link.className = 'hint';
        link.textContent = 'Hinweis: admin_reset = true in config.php. Nach der Einrichtung wieder auf false setzen.';
        $('view-setup1').append(link);
      }
      return;
    }
    showView('view-login');
    if (res.expired) showMsg('Die Sitzung ist abgelaufen. Bitte neu anmelden.', false);
  }).catch((e) => { showView('view-login'); showMsg(e.message, false); });
})();
