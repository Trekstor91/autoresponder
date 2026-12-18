<?php
// Kopiere diese Datei nach config.php und passe die Werte an.
// Hier stehen nur Server-Einstellungen und Geheimnisse. Zugänge und Postfach-Zuweisungen
// werden im Admin-Bereich (admin.php) gepflegt und in einer SQLite-Datei in data_dir gespeichert.
return [
    // Hostname des cPanel-Servers (ohne https:// und ohne Port). Das SSL-Zertifikat muss für diesen Namen gelten.
    'cpanel_host' => 'mail.example.de',
    'cpanel_port' => 2083,

    // cPanel-Benutzername des Hosting-Kontos und API-Token
    // (cPanel → Sicherheit → „Manage API Tokens“). Der Token hat Vollzugriff auf das cPanel-Konto!
    'cpanel_user' => '',
    'api_token'   => '',

    // SSL-Zertifikat von cPanel prüfen. Nur zum Testen auf false setzen!
    'verify_ssl'  => true,

    // Verzeichnis für die Datenbank – unbedingt AUSSERHALB von public_html,
    // z. B. '/home/CPANELBENUTZER/autoresponder-data'. Wird bei Bedarf angelegt.
    'data_dir'    => '/home/CPANELBENUTZER/autoresponder-data',

    // Nur Postfächer dieser Domains können zugewiesen werden. Leer = alle Domains des Kontos.
    'allowed_domains' => ['example.de'],

    // Einrichtungsschlüssel für die erste Anmeldung im Admin-Bereich (mindestens 16 Zeichen, zufällig wählen).
    // Wird nur gebraucht, solange noch kein Admin existiert oder admin_reset = true ist.
    'setup_key'   => '',

    // Auf true setzen, um den Admin neu einzurichten (z. B. bei verlorenem Handy). Danach wieder auf false!
    'admin_reset' => false,

    // Name, unter dem der Eintrag in der Authenticator-App erscheint
    'totp_issuer' => 'Abwesenheitsnotiz',

    // Abmeldung nach so vielen Minuten ohne Aktivität
    'admin_idle_minutes' => 30,
    'user_idle_minutes'  => 480,

    // Standard-Intervall für einen neuen Autoresponder (Stunden)
    'default_interval_hours' => 8,
    // Grundschrift der Nachricht (wird als <body style> gespeichert, nicht auf der Website änderbar)
    'default_font'           => 'Arial, sans-serif',
    'default_font_size_pt'   => 11,
];
