# Abwesenheitsnotiz – Autoresponder-Tool für cPanel

Kleine PHP-Web-App, mit der ein Postfach-Nutzer seinen cPanel-Autoresponder selbst
**anzeigen, anlegen, ändern und löschen** kann. Die Anmeldung erfolgt mit der
**E-Mail-Adresse und dem Passwort des Postfachs**.

## Funktionen

- Login mit E-Mail + Passwort (Webmail-Login von cPanel, Port 2096)
- Aktuellen Autoresponder auslesen, mit Statusanzeige (aktiv, geplant, abgelaufen, keiner)
- Felder (in dieser Reihenfolge): **Intervall (Stunden)**, **Start** (sofort/Datum), **Ende** (nie/Datum), **Von**, **Betreff**, **Nachrichtentext**
- **Von** ist mit der E-Mail-Adresse vorbelegt; bleibt das Feld leer, wird die E-Mail-Adresse verwendet
- Editor mit Fett, Kursiv, Unterstrichen, Durchgestrichen, Schriftart, Schriftgröße (pt),
  Schriftfarbe, Hervorhebung, Ausrichtung, Listen, Links, Formatierung entfernen sowie einer HTML-Quelltextansicht
- Grundschrift und -größe sind nur in `config.php` einstellbar (`default_font`, `default_font_size_pt`)
- Fest eingestellt: Zeichensatz `utf-8`, HTML = an, E-Mail-Adresse = die angemeldete Adresse
  (sie kommt serverseitig aus der Sitzung, das Formular kann sie nicht ändern)
- Die Nachricht wird als vollständiges HTML-Dokument gespeichert, die Grundschrift steht im `<body style>`

## Installation

1. Den Repository-Inhalt in ein Verzeichnis auf dem Webspace hochladen, z. B. `public_html/abwesenheit/`.
2. `config.sample.php` nach `config.php` kopieren und anpassen:
   - `cpanel_host`: Hostname des cPanel-Servers, für den das SSL-Zertifikat gilt
   - `allowed_domains`: z. B. `['encoura.de']`
3. Die Seite per **HTTPS** aufrufen. PHP ab 7.4 mit der cURL-Erweiterung wird benötigt.

Die `.htaccess` sperrt `config.php`, `lib/` und die README für den Webzugriff (Apache/LiteSpeed).

## Betriebsarten (`auth_mode`)

| Modus | Passwortprüfung | API-Aufrufe |
|---|---|---|
| `webmail` (Standard) | Webmail-Login des Postfachs | in der Webmail-Sitzung des Postfachs |
| `api_token` (Fallback) | Webmail-Login des Postfachs | mit cPanel-API-Token des Hosting-Kontos (Port 2083) |

Den Modus `api_token` nur nutzen, wenn der Server Webmail-Nutzern die Autoresponder-Funktionen
nicht erlaubt. Der Token hat Vollzugriff auf das cPanel-Konto. Das Tool schränkt die Aufrufe
zwar auf die angemeldete Adresse ein, trotzdem muss `config.php` besonders geschützt sein.

## Verwendete cPanel-UAPI-Funktionen

| Aktion | Funktion | Parameter |
|---|---|---|
| Lesen | `Email::get_auto_responder` | `email` (vollständige Adresse) |
| Anlegen/Ändern | `Email::add_auto_responder` | `email` (lokaler Teil), `domain`, `from`, `subject`, `body`, `is_html=1`, `charset=utf-8`, `interval` (Stunden), `start`/`stop` (Unix-Zeit, weggelassen = sofort/nie) |
| Löschen | `Email::delete_auto_responder` | `email` (vollständige Adresse) |

> **Hinweis:** Diese Funktionen, Parameter und der Webmail-Login (`POST /login/?login_only=1`,
> Antwort mit `security_token`) wurden nur gegen einen nachgebauten Test-Server geprüft, nicht gegen
> die offizielle cPanel-Dokumentation und nicht gegen einen echten Server. Bitte vor dem
> produktiven Einsatz mit einem Testpostfach prüfen. Alle cPanel-spezifischen Aufrufe liegen in
> `lib/CpanelClient.php` und `api.php`.

## Sicherheit

- Das Passwort wird nicht gespeichert. Die PHP-Sitzung enthält nur das Webmail-Sitzungs-Cookie und das Token.
- CSRF-Token für alle API-Aufrufe, Session-Cookie mit `HttpOnly` und `SameSite=Strict`, strenge Content-Security-Policy
- Login-Bremse: höchstens 5 Fehlversuche pro IP in 15 Minuten
- Skripte, iframes und `on*`-Attribute werden aus dem HTML entfernt
