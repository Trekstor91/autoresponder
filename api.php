<?php
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
start_app_session('arsess', (int)($CONFIG['user_idle_minutes'] ?? 480) * 60);
$input  = json_api_start();
$action = (string)($input['action'] ?? '');

try {
    $db = open_db($CONFIG);
    $client = new CpanelClient($CONFIG);

    switch ($action) {
        case 'status':
            $u = current_user($db, 'user');
            respond(['ok' => true, 'user' => $u ? $u['username'] : null, 'mailboxes' => $u ? $db->mailboxesOf((int)$u['id']) : []]);

        case 'login':
            if (throttle_blocked('user', 5)) fail('Zu viele Fehlversuche. Bitte 15 Minuten warten.', 429);
            $name = trim((string)($input['username'] ?? ''));
            $pass = (string)($input['password'] ?? '');
            $u = $db->one("SELECT * FROM users WHERE username = ? AND role = 'user'", [$name]);
            // Hash auch bei unbekanntem Namen prüfen, damit die Antwortzeit nichts verrät
            $hash = $u['password_hash'] ?? DUMMY_HASH;
            if (!password_verify($pass, $hash) || !$u || !(int)$u['active']) {
                throttle_fail('user');
                fail('Benutzername oder Passwort falsch.', 401);
            }
            throttle_reset('user');
            if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
                $db->run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
            }
            $db->run('UPDATE users SET last_login = ? WHERE id = ?', [time(), $u['id']]);
            login_session($u);
            respond(['ok' => true, 'user' => $u['username'], 'mailboxes' => $db->mailboxesOf((int)$u['id']), 'csrf' => $_SESSION['csrf']]);

        case 'logout':
            $_SESSION = [];
            session_destroy();
            respond(['ok' => true]);
    }

    // ---------------------------------------------------------- ab hier: Anmeldung erforderlich
    $u = current_user($db, 'user');
    if (!$u) {
        $expired = !empty($_SESSION['expired']);
        fail($expired ? 'Die Sitzung ist abgelaufen. Bitte neu anmelden.' : 'Nicht angemeldet.', 401, true);
    }

    if ($action === 'change_password') {
        $old = (string)($input['old'] ?? '');
        $new = (string)($input['new'] ?? '');
        if (!password_verify($old, $u['password_hash'])) fail('Das aktuelle Passwort ist falsch.');
        if ($err = password_ok($new)) fail($err);
        $db->run('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $u['id']]);
        $_SESSION['sv'] = (int)$u['session_version'] + 1;
        respond(['ok' => true]);
    }

    // Postfach muss dem Zugang zugewiesen sein – bei jeder Anfrage neu geprüft
    $email = strtolower(trim((string)($input['mailbox'] ?? '')));
    if (!in_array($email, array_map('strtolower', $db->mailboxesOf((int)$u['id'])), true)) {
        fail('Dieses Postfach ist Ihrem Zugang nicht zugewiesen.', 403);
    }
    [$local, $domain] = explode('@', $email, 2);

    switch ($action) {
        case 'get':
            $data = $client->uapi('Email', 'get_auto_responder', ['email' => $email]);
            $data = is_array($data) ? $data : [];
            $exists = trim((string)($data['subject'] ?? '')) !== '' || trim((string)($data['body'] ?? '')) !== '';
            respond([
                'ok'        => true,
                'exists'    => $exists,
                'responder' => [
                    'from'     => (string)($data['from'] ?? ''),
                    'subject'  => (string)($data['subject'] ?? ''),
                    'body'     => (string)($data['body'] ?? ''),
                    'is_html'  => !empty($data['is_html']),
                    'interval' => isset($data['interval']) && $data['interval'] !== '' ? (int)$data['interval'] : (int)$CONFIG['default_interval_hours'],
                    'start'    => !empty($data['start']) ? (int)$data['start'] : null,
                    'stop'     => !empty($data['stop'])  ? (int)$data['stop']  : null,
                ],
            ]);

        case 'save':
            $from     = trim((string)($input['from'] ?? ''));
            $subject  = trim((string)($input['subject'] ?? ''));
            $body     = (string)($input['body'] ?? '');
            $interval = (int)($input['interval'] ?? 0);
            $start    = isset($input['start']) && $input['start'] !== null ? (int)$input['start'] : null;
            $stop     = isset($input['stop'])  && $input['stop']  !== null ? (int)$input['stop']  : null;

            if ($from === '') $from = $email;
            if ($subject === '') fail('Bitte einen Betreff eingeben.');
            if (trim(strip_tags($body)) === '') fail('Bitte einen Nachrichtentext eingeben.');
            if ($interval < 0) fail('Das Intervall darf nicht negativ sein.');
            if ($start !== null && $stop !== null && $stop <= $start) fail('Das Ende muss nach dem Start liegen.');
            if (preg_match('/[\r\n]/', $from . $subject)) fail('Zeilenumbrüche in „Von“ oder „Betreff“ sind nicht erlaubt.');

            // Aktive Inhalte entfernen
            $body = preg_replace('#<(script|iframe|object|embed)\b[^>]*>.*?</\1\s*>#is', '', $body);
            $body = preg_replace('#\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $body);

            $params = [
                'email'    => $local,
                'domain'   => $domain,
                'from'     => $from,
                'subject'  => $subject,
                'body'     => $body,
                'is_html'  => 1,
                'charset'  => 'utf-8',
                'interval' => $interval,
            ];
            if ($start !== null) $params['start'] = $start;
            if ($stop !== null)  $params['stop']  = $stop;

            $client->uapi('Email', 'add_auto_responder', $params);
            respond(['ok' => true]);

        case 'delete':
            $client->uapi('Email', 'delete_auto_responder', ['email' => $email]);
            respond(['ok' => true]);

        default:
            fail('Unbekannte Aktion.');
    }
} catch (CpanelException $e) {
    fail($e->getMessage(), 502);
} catch (Throwable $e) {
    error_log('autoresponder: ' . $e);
    fail('Interner Fehler. Details stehen im PHP-Fehlerprotokoll.', 500);
}
