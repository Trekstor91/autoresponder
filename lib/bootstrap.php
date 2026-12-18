<?php
declare(strict_types=1);

require_once __DIR__ . '/CpanelClient.php';

$configFile = __DIR__ . '/../config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit('config.php fehlt. Bitte config.sample.php nach config.php kopieren und anpassen.');
}
$CONFIG = require $configFile;

ini_set('session.use_strict_mode', '1');
session_name('arsess');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => dirname($_SERVER['SCRIPT_NAME']) === '/' ? '/' : dirname($_SERVER['SCRIPT_NAME']) . '/',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

/** Einfache Login-Bremse pro IP (Datei im System-Temp). */
function throttle_file(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    return sys_get_temp_dir() . '/autoresponder_login_' . hash('sha256', $ip);
}

function throttle_blocked(): bool
{
    $f = throttle_file();
    if (!is_file($f)) return false;
    $data = json_decode((string)file_get_contents($f), true) ?: [];
    $recent = array_filter($data, function ($t) { return $t > time() - 900; });
    return count($recent) >= 5;
}

function throttle_fail(): void
{
    $f = throttle_file();
    $data = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    $data = array_values(array_filter($data, function ($t) { return $t > time() - 900; }));
    $data[] = time();
    file_put_contents($f, json_encode($data), LOCK_EX);
}

function throttle_reset(): void
{
    @unlink(throttle_file());
}
