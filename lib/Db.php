<?php
/** SQLite-Datenbank für Zugänge und Postfach-Zuweisungen. */
class Db
{
    /** @var PDO */
    public $pdo;

    public function __construct(string $dataDir)
    {
        if (!extension_loaded('pdo_sqlite')) {
            throw new RuntimeException('Die PHP-Erweiterung pdo_sqlite fehlt. Bitte in cPanel unter „PHP-Version auswählen“ aktivieren.');
        }
        if (!is_dir($dataDir) && !@mkdir($dataDir, 0700, true)) {
            throw new RuntimeException('Datenverzeichnis kann nicht angelegt werden: ' . $dataDir);
        }
        // Zusätzlicher Schutz, falls das Verzeichnis doch im Webroot liegt
        if (!is_file($dataDir . '/.htaccess')) {
            @file_put_contents($dataDir . '/.htaccess', "Require all denied\n");
        }
        $file = $dataDir . '/autoresponder.sqlite';
        $isNew = !is_file($file);
        $this->pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if ($isNew) {
            $this->pdo->exec('PRAGMA user_version = 1'); // legt die Datei sofort an
            @chmod($file, 0600);
        }
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS users (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                username        TEXT NOT NULL UNIQUE COLLATE NOCASE,
                password_hash   TEXT NOT NULL,
                role            TEXT NOT NULL DEFAULT 'user' CHECK (role IN ('user', 'admin')),
                active          INTEGER NOT NULL DEFAULT 1,
                totp_secret     TEXT,
                totp_last_step  INTEGER,
                session_version INTEGER NOT NULL DEFAULT 1,
                created_at      INTEGER NOT NULL,
                last_login      INTEGER
            );
            CREATE TABLE IF NOT EXISTS user_mailboxes (
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                email   TEXT NOT NULL COLLATE NOCASE,
                PRIMARY KEY (user_id, email)
            );
        ");
    }

    public function one(string $sql, array $p = []): ?array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($p);
        $row = $st->fetch();
        return $row === false ? null : $row;
    }

    public function all(string $sql, array $p = []): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($p);
        return $st->fetchAll();
    }

    public function run(string $sql, array $p = []): int
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($p);
        return $st->rowCount();
    }

    public function adminExists(): bool
    {
        return (bool)$this->one("SELECT 1 FROM users WHERE role = 'admin'");
    }

    public function mailboxesOf(int $userId): array
    {
        return array_column($this->all('SELECT email FROM user_mailboxes WHERE user_id = ? ORDER BY email', [$userId]), 'email');
    }
}
