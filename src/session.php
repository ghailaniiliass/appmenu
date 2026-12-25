<?php
declare(strict_types=1);
/**
 * Sessions serveur. Sur un hébergement mutualisé classique (PHP-FPM), les sessions
 * fichiers de PHP suffisent. Sur une plateforme sans disque persistant (Vercel),
 * les sessions sont stockées dans la base afin que toutes les instances partagent
 * la connexion caisse/administration et que le jeton CSRF reste valide.
 */
require_once __DIR__.'/db.php';

final class DbSessionHandler implements SessionHandlerInterface
{
    private PDO $pdo;
    private string $driver;
    private array $locked = [];

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    public function open(string $path, string $name): bool
    {
        if (random_int(1, 20) === 1) {
            try {
                $this->pdo->prepare('DELETE FROM sessions WHERE expires_at < ?')->execute([time()]);
            } catch (Throwable $e) {
                error_log('[omega3] session gc: '.$e->getMessage());
            }
        }
        return true;
    }

    public function close(): bool
    {
        foreach (array_keys($this->locked) as $id) $this->unlock($id);
        return true;
    }

    public function read(string $id): string|false
    {
        $this->lock($id);
        $s = $this->pdo->prepare('SELECT data FROM sessions WHERE id=? AND expires_at > ?');
        $s->execute([$id, time()]);
        $data = $s->fetchColumn();
        return is_string($data) ? $data : '';
    }

    public function write(string $id, string $data): bool
    {
        $expires = time() + max(600, (int)(getenv('SESSION_LIFETIME') ?: 43200));
        $sql = $this->driver === 'mysql'
            ? 'INSERT INTO sessions(id,data,expires_at) VALUES(?,?,?) ON DUPLICATE KEY UPDATE data=VALUES(data),expires_at=VALUES(expires_at)'
            : 'INSERT INTO sessions(id,data,expires_at) VALUES(?,?,?) ON CONFLICT (id) DO UPDATE SET data=excluded.data,expires_at=excluded.expires_at';
        $this->pdo->prepare($sql)->execute([$id, $data, $expires]);
        $this->unlock($id);
        return true;
    }

    public function destroy(string $id): bool
    {
        $this->pdo->prepare('DELETE FROM sessions WHERE id=?')->execute([$id]);
        $this->unlock($id);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        $this->pdo->prepare('DELETE FROM sessions WHERE expires_at < ?')->execute([time()]);
        return 0;
    }

    private function lock(string $id): void
    {
        if (isset($this->locked[$id])) return;
        try {
            if ($this->driver === 'pgsql') {
                $s = $this->pdo->prepare('SELECT pg_try_advisory_lock(hashtext(?))');
                for ($i = 0; $i < 50; $i++) {
                    $s->execute(['omega3_session:'.$id]);
                    if ((bool)$s->fetchColumn()) break;
                    usleep(100000);
                }
            } elseif ($this->driver === 'mysql') {
                $s = $this->pdo->prepare('SELECT GET_LOCK(?, 5)');
                $s->execute(['omega3_session_'.substr(sha1($id), 0, 40)]);
            } else {
                return;
            }
            $this->locked[$id] = $id;
        } catch (Throwable $e) {
            error_log('[omega3] session lock: '.$e->getMessage());
        }
    }

    private function unlock(string $id): void
    {
        if (!isset($this->locked[$id])) return;
        unset($this->locked[$id]);
        try {
            if ($this->driver === 'pgsql') {
                $this->pdo->prepare('SELECT pg_advisory_unlock(hashtext(?))')->execute(['omega3_session:'.$id]);
            } elseif ($this->driver === 'mysql') {
                $this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute(['omega3_session_'.substr(sha1($id), 0, 40)]);
            }
        } catch (Throwable $e) {
            error_log('[omega3] session unlock: '.$e->getMessage());
        }
    }
}

function start_app_session(): void
{
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_name('omega3_pos');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => (getenv('SESSION_SECURE') === 'true'),
        'samesite' => 'Strict',
        'path' => '/',
    ]);
    $driver = dbDriver();
    $mode = strtolower((string)(getenv('SESSION_DRIVER') ?: 'auto'));
    $useDatabase = $mode === 'database' || ($mode !== 'files' && in_array($driver, ['pgsql', 'mysql'], true));
    if ($useDatabase) {
        try {
            session_set_save_handler(new DbSessionHandler(db()), true);
        } catch (Throwable $e) {
            error_log('[omega3] session database unavailable, falling back to files: '.$e->getMessage());
        }
    }
    session_start();
}
