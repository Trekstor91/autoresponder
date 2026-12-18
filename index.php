<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https:; style-src 'self' 'unsafe-inline'; script-src 'self'; frame-ancestors 'none'");
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
?><!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= $h($_SESSION['csrf']) ?>">
<meta name="default-font" content="<?= $h($CONFIG['default_font']) ?>">
<meta name="default-size" content="<?= $h($CONFIG['default_font_size_pt']) ?>">
<meta name="default-interval" content="<?= $h($CONFIG['default_interval_hours']) ?>">
<title>Abwesenheitsnotiz</title>
<link rel="stylesheet" href="assets/app.css">
</head>
<body>
<header class="topbar">
  <h1>Abwesenheitsnotiz</h1>
  <div id="userbox" hidden>
    <span id="useremail"></span>
    <button type="button" id="btn-logout" class="btn btn-light">Abmelden</button>
  </div>
</header>

<main>
  <div id="msg" class="msg" hidden></div>

  <!-- Login -->
  <section id="view-login" class="card narrow" hidden>
    <h2>Anmelden</h2>
    <p class="hint">Mit der E-Mail-Adresse und dem Passwort des Postfachs.</p>
    <form id="form-login" autocomplete="on">
      <label for="login-email">E-Mail-Adresse</label>
      <input id="login-email" type="email" autocomplete="username" required>
      <label for="login-pass">Passwort</label>
      <input id="login-pass" type="password" autocomplete="current-password" required>
      <button type="submit" class="btn btn-primary">Anmelden</button>
    </form>
  </section>

  <!-- Editor -->
  <section id="view-editor" class="card" hidden>
    <div class="status-row">
      <span id="status-badge" class="badge"></span>
      <button type="button" id="btn-reload" class="btn btn-light">Neu laden</button>
    </div>

    <form id="form-ar">
      <label for="ar-from">Von</label>
      <input id="ar-from" type="text" maxlength="200" placeholder="z. B. Bernd Hesse | Encoura">

      <label for="ar-subject">Betreff</label>
      <input id="ar-subject" type="text" maxlength="250" required>

      <label>Nachrichtentext</label>
      <div class="editor-wrap">
        <div class="toolbar" id="toolbar">
          <select id="tb-font" title="Schriftart">
            <option value="">Schriftart</option>
            <option value="Arial, sans-serif">Arial</option>
            <option value="Calibri, Arial, sans-serif">Calibri</option>
            <option value="Verdana, sans-serif">Verdana</option>
            <option value="Tahoma, sans-serif">Tahoma</option>
            <option value="'Trebuchet MS', sans-serif">Trebuchet MS</option>
            <option value="Georgia, serif">Georgia</option>
            <option value="'Times New Roman', serif">Times New Roman</option>
            <option value="'Courier New', monospace">Courier New</option>
          </select>
          <select id="tb-size" title="Schriftgröße">
            <option value="">Größe</option>
            <option>8</option><option>9</option><option>10</option><option>11</option>
            <option>12</option><option>14</option><option>16</option><option>18</option>
            <option>20</option><option>24</option><option>28</option><option>36</option>
          </select>
          <span class="sep"></span>
          <button type="button" data-cmd="bold" title="Fett (Strg+B)"><b>F</b></button>
          <button type="button" data-cmd="italic" title="Kursiv (Strg+I)"><i>K</i></button>
          <button type="button" data-cmd="underline" title="Unterstrichen (Strg+U)"><u>U</u></button>
          <button type="button" data-cmd="strikeThrough" title="Durchgestrichen"><s>S</s></button>
          <span class="sep"></span>
          <label class="color" title="Schriftfarbe">A<input type="color" id="tb-color" value="#c00000"></label>
          <label class="color hl" title="Hervorhebung">▮<input type="color" id="tb-bg" value="#ffff00"></label>
          <span class="sep"></span>
          <button type="button" data-cmd="justifyLeft" title="Linksbündig">⯇</button>
          <button type="button" data-cmd="justifyCenter" title="Zentriert">≡</button>
          <button type="button" data-cmd="justifyRight" title="Rechtsbündig">⯈</button>
          <button type="button" data-cmd="insertUnorderedList" title="Aufzählung">•</button>
          <button type="button" data-cmd="insertOrderedList" title="Nummerierung">1.</button>
          <button type="button" id="tb-link" title="Link einfügen">🔗</button>
          <span class="sep"></span>
          <button type="button" data-cmd="removeFormat" title="Formatierung entfernen">⌫</button>
          <button type="button" data-cmd="undo" title="Rückgängig">↶</button>
          <button type="button" data-cmd="redo" title="Wiederholen">↷</button>
          <span class="sep"></span>
          <button type="button" id="tb-source" title="HTML-Quelltext anzeigen">&lt;/&gt;</button>
        </div>
        <div id="editor" class="editor" contenteditable="true" spellcheck="true"></div>
        <textarea id="source" class="source" hidden spellcheck="false"></textarea>
      </div>
      <div class="base-font">
        Grundschrift:
        <select id="base-font">
          <option value="Arial, sans-serif">Arial</option>
          <option value="Calibri, Arial, sans-serif">Calibri</option>
          <option value="Verdana, sans-serif">Verdana</option>
          <option value="Tahoma, sans-serif">Tahoma</option>
          <option value="'Trebuchet MS', sans-serif">Trebuchet MS</option>
          <option value="Georgia, serif">Georgia</option>
          <option value="'Times New Roman', serif">Times New Roman</option>
          <option value="'Courier New', monospace">Courier New</option>
        </select>
        <select id="base-size">
          <option>9</option><option>10</option><option>11</option><option>12</option><option>14</option>
        </select> pt
      </div>

      <label for="ar-interval">Intervall (Stunden)</label>
      <input id="ar-interval" type="number" min="0" step="1" required>
      <p class="hint">Stunden, die gewartet wird, bevor derselbe Absender erneut eine Antwort erhält. 0 = immer antworten.</p>

      <div class="grid2">
        <fieldset>
          <legend>Start</legend>
          <label class="radio"><input type="radio" name="start-mode" value="now" checked> Sofort</label>
          <label class="radio"><input type="radio" name="start-mode" value="at"> Am
            <input id="ar-start" type="datetime-local"></label>
        </fieldset>
        <fieldset>
          <legend>Ende</legend>
          <label class="radio"><input type="radio" name="stop-mode" value="never" checked> Nie</label>
          <label class="radio"><input type="radio" name="stop-mode" value="at"> Am
            <input id="ar-stop" type="datetime-local"></label>
        </fieldset>
      </div>

      <div class="actions">
        <button type="submit" class="btn btn-primary" id="btn-save">Speichern</button>
        <button type="button" class="btn btn-danger" id="btn-delete">Löschen</button>
      </div>
    </form>
  </section>
</main>
<script src="assets/app.js"></script>
</body>
</html>
