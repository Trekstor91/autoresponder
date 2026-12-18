<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
start_app_session('aradmin', (int)($CONFIG['admin_idle_minutes'] ?? 30) * 60);
page_headers();
header('X-Robots-Tag: noindex, nofollow');
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
?><!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="csrf-token" content="<?= $h($_SESSION['csrf']) ?>">
<title>Abwesenheitsnotiz – Verwaltung</title>
<link rel="stylesheet" href="assets/app.css">
</head>
<body>
<header class="topbar admin">
  <h1>Abwesenheitsnotiz – Verwaltung</h1>
  <div id="userbox" hidden>
    <span id="adminname"></span>
    <button type="button" id="btn-pw" class="btn btn-light">Passwort ändern</button>
    <button type="button" id="btn-logout" class="btn btn-light">Abmelden</button>
  </div>
</header>

<main>
  <div id="warn" class="warn" hidden></div>
  <div id="msg" class="msg" hidden></div>

  <!-- Einrichtung Schritt 1 -->
  <section id="view-setup1" class="card narrow" hidden>
    <h2 id="setup-title">Admin einrichten</h2>
    <p class="hint">Gib den Einrichtungsschlüssel aus <code>config.php</code> (<code>setup_key</code>) ein.</p>
    <form id="form-setup1">
      <label for="setup-key">Einrichtungsschlüssel</label>
      <input id="setup-key" type="password" autocomplete="off" required>
      <button type="submit" class="btn btn-primary">Weiter</button>
    </form>
  </section>

  <!-- Einrichtung Schritt 2 -->
  <section id="view-setup2" class="card narrow" hidden>
    <h2>Zwei-Faktor-Anmeldung einrichten</h2>
    <p>1. Öffne eine Authenticator-App (z. B. Microsoft Authenticator, Google Authenticator), wähle
       „Konto hinzufügen“ → „Schlüssel manuell eingeben“ und trage diesen Schlüssel ein (Typ: zeitbasiert):</p>
    <div id="setup-secret" class="secret"></div>
    <p class="hint">Alternativ diesen Link in einen Passwort-Manager mit TOTP-Unterstützung übernehmen:<br>
       <code id="setup-uri" style="word-break: break-all;"></code></p>
    <p>2. Lege Benutzername und Passwort fest und bestätige mit dem 6-stelligen Code aus der App.</p>
    <form id="form-setup2">
      <label for="s2-user">Benutzername</label>
      <input id="s2-user" type="text" autocomplete="username" required>
      <label for="s2-pass">Passwort (mind. 10 Zeichen)</label>
      <input id="s2-pass" type="password" autocomplete="new-password" minlength="10" required>
      <label for="s2-pass2">Passwort wiederholen</label>
      <input id="s2-pass2" type="password" autocomplete="new-password" minlength="10" required>
      <label for="s2-code">Code aus der App</label>
      <input id="s2-code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required>
      <button type="submit" class="btn btn-primary">Einrichtung abschließen</button>
    </form>
  </section>

  <!-- Login -->
  <section id="view-login" class="card narrow" hidden>
    <h2>Admin-Anmeldung</h2>
    <form id="form-login">
      <label for="login-user">Benutzername</label>
      <input id="login-user" type="text" autocomplete="username" required>
      <label for="login-pass">Passwort</label>
      <input id="login-pass" type="password" autocomplete="current-password" required>
      <label for="login-code">Code aus der Authenticator-App</label>
      <input id="login-code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required>
      <button type="submit" class="btn btn-primary">Anmelden</button>
    </form>
  </section>

  <!-- Admin-Passwort ändern -->
  <section id="view-pw" class="card narrow" hidden>
    <h2>Admin-Passwort ändern</h2>
    <form id="form-pw">
      <label for="pw-old">Aktuelles Passwort</label>
      <input id="pw-old" type="password" autocomplete="current-password" required>
      <label for="pw-new">Neues Passwort (mind. 10 Zeichen)</label>
      <input id="pw-new" type="password" autocomplete="new-password" minlength="10" required>
      <label for="pw-new2">Neues Passwort wiederholen</label>
      <input id="pw-new2" type="password" autocomplete="new-password" minlength="10" required>
      <label for="pw-code">Code aus der Authenticator-App</label>
      <input id="pw-code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required>
      <div class="actions">
        <button type="submit" class="btn btn-primary">Speichern</button>
        <button type="button" id="pw-cancel" class="btn btn-light btn-spaced">Abbrechen</button>
      </div>
    </form>
  </section>

  <!-- Verwaltung -->
  <section id="view-main" hidden>
    <div class="card">
      <h2>Neuer Zugang</h2>
      <form id="form-new" class="inline-form">
        <div>
          <label for="new-user">Benutzername</label>
          <input id="new-user" type="text" required>
        </div>
        <div>
          <label for="new-pass">Passwort (mind. 10 Zeichen)</label>
          <input id="new-pass" type="text" autocomplete="off" minlength="10" required>
        </div>
        <button type="button" id="btn-gen" class="btn btn-light">Passwort erzeugen</button>
        <button type="submit" class="btn btn-primary">Anlegen</button>
      </form>
    </div>

    <div class="card" style="margin-top: 16px;">
      <h2>Zugänge</h2>
      <table>
        <thead><tr><th>Benutzername</th><th>Postfächer</th><th>Status</th><th>Letzte Anmeldung</th><th></th></tr></thead>
        <tbody id="users"></tbody>
      </table>
      <p id="no-users" class="muted" hidden>Noch keine Zugänge angelegt.</p>
    </div>

    <div class="card" id="mb-card" style="margin-top: 16px;" hidden>
      <h2>Postfächer für <span id="mb-user"></span></h2>
      <input id="mb-filter" type="text" placeholder="Filtern …">
      <div id="mb-list" class="mb-list"></div>
      <p id="mb-info" class="hint"></p>
      <div class="inline-form" style="margin-top: 12px;">
        <div>
          <label for="mb-add">Adresse manuell hinzufügen</label>
          <input id="mb-add" type="email" placeholder="name@domain.de">
        </div>
        <button type="button" id="btn-mb-add" class="btn btn-light">Hinzufügen</button>
      </div>
      <div class="actions">
        <button type="button" id="btn-mb-save" class="btn btn-primary">Zuweisung speichern</button>
        <button type="button" id="btn-mb-cancel" class="btn btn-light btn-spaced">Schließen</button>
      </div>
    </div>
  </section>
</main>
<script src="assets/admin.js"></script>
</body>
</html>
