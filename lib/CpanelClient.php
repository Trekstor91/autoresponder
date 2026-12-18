<?php
/**
 * Minimaler Client für die cPanel-UAPI.
 *
 * Zwei Betriebsarten:
 *  - "webmail":   Login mit E-Mail-Adresse + Passwort am Webmail-Port (2096).
 *                 Die UAPI-Aufrufe laufen in der Webmail-Sitzung dieses Postfachs.
 *  - "api_token": Das Passwort wird weiterhin über den Webmail-Login geprüft,
 *                 die UAPI-Aufrufe laufen aber mit einem cPanel-API-Token (Port 2083).
 *                 Fallback, falls der Server Webmail-Nutzern die Funktionen nicht erlaubt.
 */
class CpanelException extends RuntimeException
{
    /** @var bool true = Sitzung bei cPanel abgelaufen / nicht autorisiert */
    public $authFailed = false;
}

class CpanelClient
{
    private $cfg;

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
    }

    /**
     * Meldet ein E-Mail-Konto am Webmail an.
     * @return array ['security_token' => '/cpsessXXXX', 'cookies' => 'name=value; ...']
     */
    public function webmailLogin(string $email, string $password): array
    {
        $url = $this->baseUrl((int)$this->cfg['webmail_port']) . '/login/?login_only=1';
        $res = $this->request('POST', $url, ['user' => $email, 'pass' => $password], []);

        $json = json_decode($res['body'], true);
        if ($res['code'] !== 200 || !is_array($json) || empty($json['status']) || empty($json['security_token'])) {
            $e = new CpanelException('Anmeldung fehlgeschlagen: E-Mail-Adresse oder Passwort falsch.');
            $e->authFailed = true;
            throw $e;
        }
        return [
            'security_token' => $json['security_token'],
            'cookies'        => $this->cookieHeader($res['cookies']),
        ];
    }

    /** Beendet eine Webmail-Sitzung (best effort, Fehler werden ignoriert). */
    public function webmailLogout(array $session): void
    {
        try {
            $url = $this->baseUrl((int)$this->cfg['webmail_port']) . $session['security_token'] . '/logout/';
            $this->request('GET', $url, null, ['Cookie: ' . $session['cookies']]);
        } catch (Throwable $e) {
            // egal
        }
    }

    /**
     * Ruft eine UAPI-Funktion auf.
     * @param array|null $webmailSession Sitzung aus webmailLogin() (nur Modus "webmail")
     * @return mixed das "data"-Feld der UAPI-Antwort
     */
    public function uapi(string $module, string $function, array $params, ?array $webmailSession)
    {
        if ($this->cfg['auth_mode'] === 'api_token') {
            $url = $this->baseUrl((int)$this->cfg['cpanel_port']) . "/execute/$module/$function";
            $headers = ['Authorization: cpanel ' . $this->cfg['cpanel_user'] . ':' . $this->cfg['api_token']];
        } else {
            if (!$webmailSession) {
                $e = new CpanelException('Nicht angemeldet.');
                $e->authFailed = true;
                throw $e;
            }
            $url = $this->baseUrl((int)$this->cfg['webmail_port']) . $webmailSession['security_token'] . "/execute/$module/$function";
            $headers = ['Cookie: ' . $webmailSession['cookies']];
        }

        $res = $this->request('POST', $url, $params, $headers);

        if ($res['code'] === 401 || $res['code'] === 403) {
            $e = new CpanelException('Die cPanel-Sitzung ist abgelaufen oder nicht berechtigt. Bitte neu anmelden.');
            $e->authFailed = true;
            throw $e;
        }
        $json = json_decode($res['body'], true);
        if (!is_array($json)) {
            throw new CpanelException("Unerwartete Antwort von cPanel (HTTP {$res['code']}).");
        }
        if (empty($json['status'])) {
            $errors = $json['errors'] ?? null;
            $msg = is_array($errors) ? implode(' ', $errors) : 'Unbekannter Fehler von cPanel.';
            throw new CpanelException($msg);
        }
        return $json['data'] ?? null;
    }

    private function baseUrl(int $port): string
    {
        return 'https://' . $this->cfg['cpanel_host'] . ':' . $port;
    }

    private function cookieHeader(array $cookies): string
    {
        $parts = [];
        foreach ($cookies as $name => $value) {
            $parts[] = $name . '=' . $value;
        }
        return implode('; ', $parts);
    }

    private function request(string $method, string $url, ?array $fields, array $headers): array
    {
        $ch = curl_init($url);
        $cookies = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => (bool)$this->cfg['verify_ssl'],
            CURLOPT_SSL_VERIFYHOST => $this->cfg['verify_ssl'] ? 2 : 0,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$cookies) {
                if (stripos($line, 'Set-Cookie:') === 0) {
                    $pair = trim(explode(';', substr($line, 11), 2)[0]);
                    if (strpos($pair, '=') !== false) {
                        [$n, $v] = explode('=', $pair, 2);
                        $cookies[trim($n)] = trim($v);
                    }
                }
                return strlen($line);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields ?? []));
        }
        $body = curl_exec($ch);
        if ($body === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new CpanelException('Verbindung zu cPanel fehlgeschlagen: ' . $err);
        }
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['code' => $code, 'body' => $body, 'cookies' => $cookies];
    }
}
