<?php
declare(strict_types=1);

require_once __DIR__ . '/CpanelClient.php';
require_once __DIR__ . '/Db.php';
require_once __DIR__ . '/Totp.php';

/** Gültiger Hash eines zufälligen Passworts – für gleich lange Prüfzeit bei unbekannten Benutzernamen. */
const DUMMY_HASH = '$2y$10$VXG67F6kr/Cf89MjK9slAe8q.UnHAAsuEpsPJbCc4c32EdQr2x.oG';

$configFile = __DIR__ . '/../config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit('config.php fehlt. Bitte config.sample.php nach config.php kopieren und anpassen.');
}
$CONFIG = require $configFile;

/**
 * Startet eine Sitzung. Nutzer- und Admin-Bereich verwenden getrennte Sitzungen (eigene Cookies).
 * Nach $idleSeconds ohne Aktivität wird die Anmeldung verworfen.
 */
function start_app_session(string $name, int $idleSeconds): void
{
    ini_set('session.use_strict_mode', '1');
    session_name($name);
    $dir = dirname($_SERVER['SCRIPT_NAME']);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => $dir === '/' || $dir === '\\' ? '/' : $dir . '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    if (!empty($_SESSION['uid']) && (time() - (int)($_SESSION['last'] ?? 0)) > $idleSeconds) {
        unset($_SESSION['uid'], $_SESSION['sv']);
        $_SESSION['expired'] = true;
    }
    $_SESSION['last'] = time();
}

function open_db(array $config): Db
{
    return new Db($config['data_dir']);
}

/** Lädt den angemeldeten Zugang neu aus der DB und prüft Rolle, Aktiv-Status und Sitzungsversion. */
function current_user(Db $db, string $role): ?array
{
    if (empty($_SESSION['uid'])) return null;
    $u = $db->one('SELECT * FROM users WHERE id = ?', [(int)$_SESSION['uid']]);
    if (!$u || $u['role'] !== $role || !(int)$u['active'] || (int)$u['session_version'] !== (int)($_SESSION['sv'] ?? -1)) {
        unset($_SESSION['uid'], $_SESSION['sv']);
        return null;
    }
    return $u;
}

function login_session(array $u): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['sv'] = (int)$u['session_version'];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    unset($_SESSION['expired']);
}

function password_ok(string $pw): ?string
{
    if (mb_strlen($pw) < 10) return 'Das Passwort muss mindestens 10 Zeichen lang sein.';
    return null;
}

// ------------------------------------------------------------------ JSON-API-Helfer
function json_api_start(): array
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Nur POST erlaubt.', 405);
    if (!hash_equals($_SESSION['csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        fail('Ungültiges Sicherheits-Token. Bitte Seite neu laden.', 403);
    }
    return json_decode((string)file_get_contents('php://input'), true) ?: [];
}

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

function page_headers(): void
{
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https:; style-src 'self' 'unsafe-inline'; script-src 'self'; frame-ancestors 'none'");
}

// ------------------------------------------------------------------ Login-Bremse pro IP
function throttle_file(string $scope): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    return sys_get_temp_dir() . '/autoresponder_' . $scope . '_' . hash('sha256', $ip);
}

function throttle_recent(string $scope): array
{
    $f = throttle_file($scope);
    $data = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    return array_values(array_filter($data, function ($t) { return $t > time() - 900; }));
}

function throttle_blocked(string $scope, int $max): bool
{
    return count(throttle_recent($scope)) >= $max;
}

function throttle_fail(string $scope): void
{
    $data = throttle_recent($scope);
    $data[] = time();
    file_put_contents(throttle_file($scope), json_encode($data), LOCK_EX);
}

function throttle_reset(string $scope): void
{
    @unlink(throttle_file($scope));
}

/** Prüft, ob eine Adresse zu einer freigegebenen Domain gehört. */
function domain_allowed(array $config, string $email): bool
{
    $allowed = array_map('strtolower', $config['allowed_domains'] ?? []);
    if (!$allowed) return true;
    return in_array(strtolower(substr($email, strpos($email, '@') + 1)), $allowed, true);
}
