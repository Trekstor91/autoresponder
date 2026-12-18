<?php
// Kopiere diese Datei nach config.php und passe die Werte an.
return [
    // Hostname des cPanel-Servers (ohne https:// und ohne Port), z. B. "server123.example-hoster.de"
    // oder "mail.encoura.de" – entscheidend ist, dass das SSL-Zertifikat für diesen Namen gilt.
    'cpanel_host'  => 'mail.example.de',

    // 'webmail'   = Login per E-Mail + Passwort, API-Aufrufe in der Webmail-Sitzung (Standard)
    // 'api_token' = Login per E-Mail + Passwort, API-Aufrufe aber mit cPanel-API-Token (Fallback)
    'auth_mode'    => 'webmail',

    'webmail_port' => 2096,
    'cpanel_port'  => 2083,

    // Nur für auth_mode = 'api_token':
    'cpanel_user'  => '',
    'api_token'    => '',

    // Nur Adressen dieser Domains dürfen sich anmelden. Leer = alle Domains.
    'allowed_domains' => ['example.de'],

    // SSL-Zertifikat von cPanel prüfen. Nur zum Testen auf false setzen!
    'verify_ssl'   => true,

    // Standard-Intervall für einen neuen Autoresponder (Stunden)
    'default_interval_hours' => 8,
    // Grundschrift der Nachricht (wird als <body style> gespeichert, nicht auf der Website änderbar)
    'default_font'           => 'Arial, sans-serif',
    'default_font_size_pt'   => 11,
];
