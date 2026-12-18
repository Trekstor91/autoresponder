<?php
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function respond(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $msg, int $code = 400, bool $relogin = false): void
{
    respond(['ok' => false, 'error' => $msg, 'relogin' => $relogin], $code);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('Nur POST erlaubt.', 405);
}

$input  = json_decode((string)file_get_contents('php://input'), true) ?: [];
$action = (string)($input['action'] ?? '');

if (!hash_equals($_SESSION['csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    fail('Ungültiges Sicherheits-Token. Bitte Seite neu laden.', 403);
}

$client = new CpanelClient($CONFIG);

try {
    switch ($action) {
        case 'status':
            respond(['ok' => true, 'email' => $_SESSION['email'] ?? null]);

        case 'login':
            if (throttle_blocked()) {
                fail('Zu viele Fehlversuche. Bitte 15 Minuten warten.', 429);
            }
            $email = strtolower(trim((string)($input['email'] ?? '')));
            $pass  = (string)($input['password'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $pass === '') {
                fail('Bitte E-Mail-Adresse und Passwort eingeben.');
            }
            $domain = substr($email, strpos($email, '@') + 1);
            $allowed = array_map('strtolower', $CONFIG['allowed_domains'] ?? []);
            if ($allowed && !in_array($domain, $allowed, true)) {
                fail('Diese Domain ist für das Tool nicht freigegeben.', 403);
            }
            try {
                $sess = $client->webmailLogin($email, $pass);
            } catch (CpanelException $e) {
                if ($e->authFailed) throttle_fail();
                throw $e;
            }
            throttle_reset();
            session_regenerate_id(true);
            $_SESSION['email'] = $email;
            if ($CONFIG['auth_mode'] === 'api_token') {
                // Passwort ist geprüft – die Webmail-Sitzung wird nicht mehr gebraucht.
                $client->webmailLogout($sess);
                $_SESSION['webmail'] = null;
            } else {
                $_SESSION['webmail'] = $sess;
            }
            respond(['ok' => true, 'email' => $email]);

        case 'logout':
            if (!empty($_SESSION['webmail'])) {
                $client->webmailLogout($_SESSION['webmail']);
            }
            $_SESSION = [];
            session_destroy();
            respond(['ok' => true]);
    }

    // Ab hier: Anmeldung erforderlich. Die E-Mail-Adresse kommt IMMER aus der Sitzung.
    if (empty($_SESSION['email'])) {
        fail('Nicht angemeldet.', 401, true);
    }
    $email = $_SESSION['email'];
    [$local, $domain] = explode('@', $email, 2);
    $wm = $_SESSION['webmail'] ?? null;

    switch ($action) {
        case 'get':
            $data = $client->uapi('Email', 'get_auto_responder', ['email' => $email], $wm);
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
                    'interval' => isset($data['interval']) ? (int)$data['interval'] : (int)$CONFIG['default_interval_hours'],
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

            $client->uapi('Email', 'add_auto_responder', $params, $wm);
            respond(['ok' => true]);

        case 'delete':
            $client->uapi('Email', 'delete_auto_responder', ['email' => $email], $wm);
            respond(['ok' => true]);

        default:
            fail('Unbekannte Aktion.');
    }
} catch (CpanelException $e) {
    if ($e->authFailed && $action !== 'login') {
        unset($_SESSION['email'], $_SESSION['webmail']);
        fail($e->getMessage(), 401, true);
    }
    fail($e->getMessage(), $e->authFailed ? 401 : 502);
} catch (Throwable $e) {
    error_log('autoresponder: ' . $e);
    fail('Interner Fehler.', 500);
}
