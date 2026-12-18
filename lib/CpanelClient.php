<?php
/**
 * Minimaler Client für die cPanel-UAPI mit API-Token des Hosting-Kontos.
 * Header: "Authorization: cpanel <cpanel_user>:<api_token>", Port 2083.
 */
class CpanelException extends RuntimeException
{
}

class CpanelClient
{
    private $cfg;

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
    }

    /**
     * Ruft eine UAPI-Funktion auf und gibt das "data"-Feld der Antwort zurück.
     * @return mixed
     */
    public function uapi(string $module, string $function, array $params = [])
    {
        if (empty($this->cfg['cpanel_user']) || empty($this->cfg['api_token'])) {
            throw new CpanelException('cPanel-Benutzer oder API-Token fehlt in config.php.');
        }
        $url = 'https://' . $this->cfg['cpanel_host'] . ':' . (int)$this->cfg['cpanel_port'] . "/execute/$module/$function";

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => (bool)$this->cfg['verify_ssl'],
            CURLOPT_SSL_VERIFYHOST => $this->cfg['verify_ssl'] ? 2 : 0,
            CURLOPT_HTTPHEADER     => ['Authorization: cpanel ' . $this->cfg['cpanel_user'] . ':' . $this->cfg['api_token']],
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
        ]);
        $body = curl_exec($ch);
        if ($body === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new CpanelException('Verbindung zu cPanel fehlgeschlagen: ' . $err);
        }
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($code === 401 || $code === 403) {
            throw new CpanelException('cPanel hat den API-Token abgelehnt (HTTP ' . $code . '). Bitte cpanel_user und api_token in config.php prüfen.');
        }
        $json = json_decode($body, true);
        if (!is_array($json)) {
            throw new CpanelException("Unerwartete Antwort von cPanel (HTTP $code).");
        }
        if (empty($json['status'])) {
            $errors = $json['errors'] ?? null;
            throw new CpanelException(is_array($errors) ? implode(' ', $errors) : 'Unbekannter Fehler von cPanel.');
        }
        return $json['data'] ?? null;
    }

    /** Liste aller E-Mail-Adressen des Hosting-Kontos (UAPI Email::list_pops). */
    public function listMailboxes(): array
    {
        $data = $this->uapi('Email', 'list_pops');
        $out = [];
        foreach ((array)$data as $row) {
            $email = strtolower(trim((string)($row['email'] ?? '')));
            if (strpos($email, '@') !== false) {
                $out[] = $email;
            }
        }
        sort($out);
        return array_values(array_unique($out));
    }
}
