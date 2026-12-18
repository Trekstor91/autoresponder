<?php
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
start_app_session('aradmin', (int)($CONFIG['admin_idle_minutes'] ?? 30) * 60);
$input  = json_api_start();
$action = (string)($input['action'] ?? '');

const USERNAME_RE = '/^[A-Za-z0-9._@-]{3,64}$/';

function user_list(Db $db): array
{
    $users = $db->all("SELECT id, username, active, created_at, last_login FROM users WHERE role = 'user' ORDER BY username COLLATE NOCASE");
    foreach ($users as &$u) {
        $u['id'] = (int)$u['id'];
        $u['active'] = (bool)$u['active'];
        $u['mailboxes'] = $db->mailboxesOf($u['id']);
    }
    return $users;
}

function get_user(Db $db, $id): array
{
    $u = $db->one("SELECT * FROM users WHERE id = ? AND role = 'user'", [(int)$id]);
    if (!$u) fail('Zugang nicht gefunden.', 404);
    return $u;
}

try {
    $db = open_db($CONFIG);
    $adminExists = $db->adminExists();
    $resetAllowed = !empty($CONFIG['admin_reset']);

    switch ($action) {
        case 'status':
            $a = current_user($db, 'admin');
            $warn = null;
            $docRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: null;
            $dataDir = realpath((string)$CONFIG['data_dir']) ?: null;
            if ($docRoot && $dataDir && strpos($dataDir . '/', $docRoot . '/') === 0) {
                $warn = 'Das Datenverzeichnis liegt im öffentlichen Webverzeichnis. Bitte data_dir in config.php außerhalb von public_html setzen.';
            }
            respond([
                'ok' => true,
                'admin' => $a ? $a['username'] : null,
                'setup' => !$adminExists || $resetAllowed,
                'reset' => $adminExists && $resetAllowed,
                'warning' => $warn,
                'expired' => !$a && !empty($_SESSION['expired']),
            ]);

        // ------------------------------------------------------ Ersteinrichtung / Zurücksetzen des Admins
        case 'setup_start':
            if ($adminExists && !$resetAllowed) fail('Der Admin ist bereits eingerichtet.', 403);
            if (throttle_blocked('admin', 5)) fail('Zu viele Fehlversuche. Bitte 15 Minuten warten.', 429);
            $key = (string)($CONFIG['setup_key'] ?? '');
            if (strlen($key) < 16) fail('In config.php ist kein setup_key (mindestens 16 Zeichen) gesetzt.', 403);
            if (!hash_equals($key, (string)($input['setup_key'] ?? ''))) {
                throttle_fail('admin');
                fail('Einrichtungsschlüssel falsch.', 403);
            }
            $secret = Totp::newSecret();
            $_SESSION['pending_setup'] = ['secret' => $secret, 'time' => time()];
            respond([
                'ok' => true,
                'secret' => trim(chunk_split($secret, 4, ' ')),
                'uri' => Totp::uri($secret, 'admin', (string)($CONFIG['totp_issuer'] ?? 'Abwesenheitsnotiz')),
            ]);

        case 'setup_finish':
            if ($adminExists && !$resetAllowed) fail('Der Admin ist bereits eingerichtet.', 403);
            $p = $_SESSION['pending_setup'] ?? null;
            if (!$p || time() - $p['time'] > 900) fail('Die Einrichtung ist abgelaufen. Bitte neu beginnen.');
            $name = trim((string)($input['username'] ?? ''));
            $pass = (string)($input['password'] ?? '');
            if (!preg_match(USERNAME_RE, $name)) fail('Benutzername: 3–64 Zeichen, nur Buchstaben, Ziffern und . _ @ -');
            if ($err = password_ok($pass)) fail($err);
            $step = Totp::verify($p['secret'], (string)($input['code'] ?? ''));
            if ($step === null) fail('Der Code aus der Authenticator-App ist falsch. Bitte Uhrzeit des Handys prüfen.');
            if ($db->one("SELECT 1 FROM users WHERE username = ? AND role = 'user'", [$name])) fail('Dieser Benutzername ist bereits als normaler Zugang vergeben.');

            $hash = password_hash($pass, PASSWORD_DEFAULT);
            if ($adminExists) {
                $db->run("UPDATE users SET username = ?, password_hash = ?, totp_secret = ?, totp_last_step = ?, active = 1, session_version = session_version + 1 WHERE role = 'admin'",
                    [$name, $hash, $p['secret'], $step]);
            } else {
                $db->run("INSERT INTO users (username, password_hash, role, totp_secret, totp_last_step, created_at) VALUES (?, ?, 'admin', ?, ?, ?)",
                    [$name, $hash, $p['secret'], $step, time()]);
            }
            unset($_SESSION['pending_setup']);
            throttle_reset('admin');
            login_session($db->one("SELECT * FROM users WHERE role = 'admin'"));
            respond(['ok' => true, 'admin' => $name, 'csrf' => $_SESSION['csrf'], 'reset_still_on' => $resetAllowed]);

        // ------------------------------------------------------ Anmeldung
        case 'login':
            if (throttle_blocked('admin', 5)) fail('Zu viele Fehlversuche. Bitte 15 Minuten warten.', 429);
            $name = trim((string)($input['username'] ?? ''));
            $a = $db->one("SELECT * FROM users WHERE username = ? AND role = 'admin'", [$name]);
            $pwOk = password_verify((string)($input['password'] ?? ''), $a['password_hash'] ?? DUMMY_HASH);
            $step = ($a && $pwOk) ? Totp::verify((string)$a['totp_secret'], (string)($input['code'] ?? ''), $a['totp_last_step'] !== null ? (int)$a['totp_last_step'] : null) : null;
            if (!$a || !$pwOk || $step === null) {
                throttle_fail('admin');
                fail('Anmeldung fehlgeschlagen. Benutzername, Passwort oder Code falsch.', 401);
            }
            throttle_reset('admin');
            $db->run('UPDATE users SET totp_last_step = ?, last_login = ? WHERE id = ?', [$step, time(), $a['id']]);
            login_session($a);
            respond(['ok' => true, 'admin' => $a['username'], 'csrf' => $_SESSION['csrf']]);

        case 'logout':
            $_SESSION = [];
            session_destroy();
            respond(['ok' => true]);
    }

    // ---------------------------------------------------------- ab hier: Admin-Anmeldung erforderlich
    $admin = current_user($db, 'admin');
    if (!$admin) {
        fail(!empty($_SESSION['expired']) ? 'Die Sitzung ist abgelaufen. Bitte neu anmelden.' : 'Nicht angemeldet.', 401, true);
    }

    switch ($action) {
        case 'list_users':
            respond(['ok' => true, 'users' => user_list($db)]);

        case 'cpanel_mailboxes':
            $client = new CpanelClient($CONFIG);
            $list = array_values(array_filter($client->listMailboxes(), function ($e) use ($CONFIG) { return domain_allowed($CONFIG, $e); }));
            respond(['ok' => true, 'mailboxes' => $list]);

        case 'create_user':
            $name = trim((string)($input['username'] ?? ''));
            $pass = (string)($input['password'] ?? '');
            if (!preg_match(USERNAME_RE, $name)) fail('Benutzername: 3–64 Zeichen, nur Buchstaben, Ziffern und . _ @ -');
            if ($err = password_ok($pass)) fail($err);
            if ($db->one('SELECT 1 FROM users WHERE username = ?', [$name])) fail('Dieser Benutzername ist bereits vergeben.');
            $db->run("INSERT INTO users (username, password_hash, role, created_at) VALUES (?, ?, 'user', ?)", [$name, password_hash($pass, PASSWORD_DEFAULT), time()]);
            respond(['ok' => true, 'id' => (int)$db->pdo->lastInsertId(), 'users' => user_list($db)]);

        case 'set_active':
            $u = get_user($db, $input['id'] ?? 0);
            $db->run('UPDATE users SET active = ?, session_version = session_version + 1 WHERE id = ?', [!empty($input['active']) ? 1 : 0, $u['id']]);
            respond(['ok' => true, 'users' => user_list($db)]);

        case 'reset_password':
            $u = get_user($db, $input['id'] ?? 0);
            $pass = (string)($input['password'] ?? '');
            if ($err = password_ok($pass)) fail($err);
            // Neue Sitzungsversion meldet den Zugang überall ab
            $db->run('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
            respond(['ok' => true, 'users' => user_list($db)]);

        case 'delete_user':
            $u = get_user($db, $input['id'] ?? 0);
            $db->run('DELETE FROM users WHERE id = ?', [$u['id']]);
            respond(['ok' => true, 'users' => user_list($db)]);

        case 'set_mailboxes':
            $u = get_user($db, $input['id'] ?? 0);
            $emails = [];
            foreach ((array)($input['mailboxes'] ?? []) as $e) {
                $e = strtolower(trim((string)$e));
                if ($e === '') continue;
                if (!filter_var($e, FILTER_VALIDATE_EMAIL)) fail('Ungültige E-Mail-Adresse: ' . $e);
                if (!domain_allowed($CONFIG, $e)) fail('Domain nicht freigegeben: ' . $e);
                $emails[$e] = true;
            }
            $db->pdo->beginTransaction();
            $db->run('DELETE FROM user_mailboxes WHERE user_id = ?', [$u['id']]);
            foreach (array_keys($emails) as $e) {
                $db->run('INSERT INTO user_mailboxes (user_id, email) VALUES (?, ?)', [$u['id'], $e]);
            }
            $db->pdo->commit();
            respond(['ok' => true, 'users' => user_list($db)]);

        case 'change_password':
            if (!password_verify((string)($input['old'] ?? ''), $admin['password_hash'])) fail('Das aktuelle Passwort ist falsch.');
            $step = Totp::verify((string)$admin['totp_secret'], (string)($input['code'] ?? ''), $admin['totp_last_step'] !== null ? (int)$admin['totp_last_step'] : null);
            if ($step === null) fail('Der Code aus der Authenticator-App ist falsch.');
            $new = (string)($input['new'] ?? '');
            if ($err = password_ok($new)) fail($err);
            $db->run('UPDATE users SET password_hash = ?, totp_last_step = ?, session_version = session_version + 1 WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $step, $admin['id']]);
            $_SESSION['sv'] = (int)$admin['session_version'] + 1;
            respond(['ok' => true]);

        default:
            fail('Unbekannte Aktion.');
    }
} catch (CpanelException $e) {
    fail($e->getMessage(), 502);
} catch (Throwable $e) {
    error_log('autoresponder admin: ' . $e);
    fail('Interner Fehler. Details stehen im PHP-Fehlerprotokoll.', 500);
}
