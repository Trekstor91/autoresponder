# Abwesenheitsnotiz – Autoresponder-Tool für cPanel

PHP-Web-App zum Verwalten von cPanel-Autorespondern mit **eigenen Programm-Zugängen**.
Ein **Admin** legt Zugänge an und weist jedem Zugang ein oder mehrere E-Mail-Postfächer zu.
Jeder Zugang kann nur die Autoresponder der ihm zugewiesenen Postfächer anzeigen, anlegen, ändern und löschen.

## Aufbau

| Bereich | URL | Anmeldung |
|---|---|---|
| Nutzer | `index.php` | Benutzername + Passwort |
| Admin | `admin.php` | Benutzername + Passwort + 6-stelliger Code aus einer Authenticator-App (2FA) |

- **config.php** enthält nur Server-Einstellungen und Geheimnisse: cPanel-Host, API-Token, Datenverzeichnis und Einrichtungsschlüssel.
- **Zugänge und Zuweisungen** liegen in einer SQLite-Datei in `data_dir`, außerhalb von `public_html`.
- **cPanel-Zugriff** läuft über einen API-Token des Hosting-Kontos. Postfach-Passwörter werden nicht benötigt.

## Funktionen

**Nutzer**
- Auswahl des Postfachs, wenn mehrere zugewiesen sind
- Felder: Intervall (Stunden), Start (sofort oder Datum), Ende (nie oder Datum), Von, Betreff, Nachrichtentext
- **Von** ist mit der Postfach-Adresse vorbelegt. Bleibt das Feld leer, wird die Postfach-Adresse verwendet.
- Editor mit Fett, Kursiv, Unterstrichen, Durchgestrichen, Schriftart, Schriftgröße (pt), Schriftfarbe,
  Hervorhebung, Ausrichtung, Listen, Links, „Formatierung entfernen“ und HTML-Quelltextansicht
- Fest eingestellt: Zeichensatz `utf-8`, HTML an. Die Grundschrift wird nur in `config.php` festgelegt.
- Eigenes Passwort ändern

**Admin** (genau ein Admin, nur Verwaltung)
- Zugänge anlegen (mit Passwort-Generator), sperren/entsperren, Passwort zurücksetzen, löschen
- Postfächer zuweisen: Liste aus cPanel (`Email::list_pops`), filterbar, oder Adresse manuell eingeben
- Eigenes Passwort ändern (mit 2FA-Code)

## Installation

1. Den Repository-Inhalt hochladen, z. B. nach `public_html/abwesenheit/`.
2. In cPanel unter **Sicherheit → Manage API Tokens** einen API-Token erstellen.
3. `config.sample.php` nach `config.php` kopieren und ausfüllen:
   - `cpanel_host`, `cpanel_user`, `api_token`
   - `data_dir`: Verzeichnis **außerhalb** von `public_html`, z. B. `/home/CPANELBENUTZER/autoresponder-data`
   - `allowed_domains`, z. B. `['encoura.de']`
   - `setup_key`: zufällige Zeichenkette mit mindestens 16 Zeichen
4. `admin.php` per HTTPS aufrufen. Dort mit dem `setup_key` den Admin einrichten:
   - den angezeigten Schlüssel in der Authenticator-App eintragen
   - Benutzername und Passwort festlegen
   - mit dem Code aus der App bestätigen
5. Im Admin-Bereich die Zugänge anlegen und Postfächer zuweisen.

Voraussetzungen: PHP ab 7.4 mit den Erweiterungen **cURL** und **pdo_sqlite**.

## Admin-Zugang wiederherstellen

Wenn Handy oder Passwort verloren gehen:

1. In `config.php` `'admin_reset' => true` setzen.
2. `admin.php` aufrufen und den Admin mit dem `setup_key` neu einrichten. Zugänge und Zuweisungen bleiben erhalten.
3. `admin_reset` sofort wieder auf `false` setzen.

## Sicherheit

- **Passwörter** werden mit `password_hash` gespeichert. Mindestlänge: 10 Zeichen.
- **Admin:** Pflicht-2FA nach RFC 6238. Ein Code kann nicht zweimal verwendet werden. Admin und Nutzer haben getrennte Sitzungen; die Admin-Sitzung wird nach 30 Minuten Inaktivität beendet (einstellbar).
- **Login-Bremse:** höchstens 5 Fehlversuche pro IP in 15 Minuten, getrennt für Nutzer und Admin.
- **Zuweisung:** Bei jeder Anfrage wird serverseitig geprüft, ob das Postfach dem Zugang zugewiesen ist.
- **Sofortige Abmeldung:** Sperren eines Zugangs oder Zurücksetzen seines Passworts meldet ihn sofort überall ab.
- **Weitere Schutzmaßnahmen:** CSRF-Token, Session-Cookies mit `HttpOnly` und `SameSite=Strict`, strenge Content-Security-Policy.
- **Dateischutz:** Die `.htaccess` sperrt `config.php`, `lib/` und `*.sqlite`. Das Datenverzeichnis bekommt eine eigene `.htaccess`.
  Liegt `data_dir` im Webroot, zeigt der Admin-Bereich eine Warnung.
- **API-Token:** Er hat Vollzugriff auf das cPanel-Konto. Deshalb `config.php` niemals veröffentlichen.

## Verwendete cPanel-UAPI-Funktionen

| Aktion | Funktion | Parameter |
|---|---|---|
| Postfächer auflisten | `Email::list_pops` | – |
| Lesen | `Email::get_auto_responder` | `email` (vollständige Adresse) |
| Anlegen/Ändern | `Email::add_auto_responder` | `email` (lokaler Teil), `domain`, `from`, `subject`, `body`, `is_html=1`, `charset=utf-8`, `interval` (Stunden), `start`/`stop` (Unix-Zeit, weggelassen = sofort/nie) |
| Löschen | `Email::delete_auto_responder` | `email` (vollständige Adresse) |

> **Teststand:** Die Version mit Postfach-Login wurde im Dezember 2026 an einem echten cPanel-Server erfolgreich getestet.
> Die Version mit Admin-Bereich und API-Token (Port 2083, `Email::list_pops`) wurde bisher nur gegen einen
> nachgebauten Test-Server geprüft.
