<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Ограничение частоты: фиксированное окно, счётчик в таблице rate_limits.
 * Атомарный read-modify-write под BEGIN IMMEDIATE (без потерянных апдейтов).
 * Заблокированные попытки счётчик не трогают (как прежний mutate без изменений).
 *
 * status()/hit() — раздельные проверка и инкремент: нужны там, где блокировать
 * надо ДО дорогой операции (bcrypt), а считать только неудачи (вход, H-3).
 *
 * clientIp() учитывает X-Forwarded-For ТОЛЬКО от доверенных прокси
 * (APP_TRUSTED_PROXIES): иначе за прокси ключ либо один на всех, либо каждый
 * раз новый — в обоих случаях лимит по IP не работает.
 */
final class RateLimiter
{
    public static function attempt(string $action, int $limit, int $window, string $id = ''): array
    {
        $id = $id !== '' ? $id : self::clientIp();
        $key = sha1($action . '|' . $id);
        $now = time();
        $retry = 0;

        $allowed = Db::tx(static function () use ($key, $now, $limit, $window, &$retry): bool {
            $row = Db::row('SELECT reset_at, count FROM rate_limits WHERE key = ?', [$key]);
            $reset = (int)($row['reset_at'] ?? 0);

            if ($reset <= $now) {
                self::store($key, $now + $window, 1, $now);
                return true;
            }
            if ((int)$row['count'] >= $limit) {
                $retry = max(1, $reset - $now);
                return false;
            }
            self::store($key, $reset, (int)$row['count'] + 1, $now);
            return true;
        });

        return ['allowed' => (bool)$allowed, 'retry' => $retry];
    }

    /**
     * Состояние счётчика БЕЗ инкремента.
     *
     * @return array{blocked: bool, retry: int, count: int}
     */
    public static function status(string $action, int $limit, string $id = ''): array
    {
        $id = $id !== '' ? $id : self::clientIp();
        $row = Db::row('SELECT reset_at, count FROM rate_limits WHERE key = ?', [sha1($action . '|' . $id)]);
        $now = time();
        $reset = (int)($row['reset_at'] ?? 0);
        if ($reset <= $now) return ['blocked' => false, 'retry' => 0, 'count' => 0];

        $count = (int)($row['count'] ?? 0);
        return [
            'blocked' => $count >= $limit,
            'retry'   => max(1, $reset - $now),
            'count'   => $count,
        ];
    }

    /** Инкремент счётчика без проверки лимита (считаем только неудачи). Возвращает новый счётчик. */
    public static function hit(string $action, int $window, string $id = ''): int
    {
        $id = $id !== '' ? $id : self::clientIp();
        $key = sha1($action . '|' . $id);
        $now = time();

        return (int)Db::tx(static function () use ($key, $now, $window): int {
            $row = Db::row('SELECT reset_at, count FROM rate_limits WHERE key = ?', [$key]);
            $reset = (int)($row['reset_at'] ?? 0);
            $fresh = $reset <= $now;
            $count = $fresh ? 1 : (int)$row['count'] + 1;
            self::store($key, $fresh ? $now + $window : $reset, $count, $now);
            return $count;
        });
    }

    public static function clear(string $action, string $id = ''): void
    {
        $id = $id !== '' ? $id : self::clientIp();
        Db::run('DELETE FROM rate_limits WHERE key = ?', [sha1($action . '|' . $id)]);
    }

    private static function store(string $key, int $reset, int $count, int $now): void
    {
        Db::run(
            'INSERT INTO rate_limits(key, reset_at, count, updated_at) VALUES(?, ?, ?, ?)
             ON CONFLICT(key) DO UPDATE SET reset_at = excluded.reset_at, count = excluded.count, updated_at = excluded.updated_at',
            [$key, $reset, $count, $now]
        );
    }

    /**
     * IP клиента для лимитов.
     *
     * По умолчанию — REMOTE_ADDR. За обратным прокси это адрес прокси: либо
     * один ключ на всех посетителей (пять чужих неудач запирают вход всему
     * форуму), либо, у CDN с ротацией адресов, каждый раз новый ключ и лимит
     * не срабатывает вовсе. Поэтому X-Forwarded-For учитывается ТОЛЬКО когда
     * REMOTE_ADDR входит в APP_TRUSTED_PROXIES (public/index.php). Из цепочки
     * берётся крайний ПРАВЫЙ недоверенный адрес: левые части подделывает клиент.
     */
    public static function clientIp(): string
    {
        $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($remote === '') return '0.0.0.0';
        if (!self::isTrustedProxy($remote)) return $remote;

        $chain = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($chain === '') return $remote;

        $parts = array_map('trim', explode(',', $chain));
        for ($i = count($parts) - 1; $i >= 0; $i--) {
            $ip = $parts[$i];
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) break;
            if (!self::isTrustedProxy($ip)) return $ip;
        }
        return $remote;
    }

    /** Доверенный прокси: точный IP или CIDR из APP_TRUSTED_PROXIES. */
    private static function isTrustedProxy(string $ip): bool
    {
        $list = defined('APP_TRUSTED_PROXIES') ? (array)APP_TRUSTED_PROXIES : [];
        foreach ($list as $entry) {
            $entry = trim((string)$entry);
            if ($entry === '') continue;
            if (str_contains($entry, '/')) {
                if (self::ipInCidr($ip, $entry)) return true;
            } elseif ($entry === $ip) {
                return true;
            }
        }
        return false;
    }

    private static function ipInCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = array_pad(explode('/', $cidr, 2), 2, '');
        $bits = (int)$bits;
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton($net);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) return false;
        if ($bits < 0 || $bits > strlen($ipBin) * 8) return false;

        $bytes = intdiv($bits, 8);
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) return false;
        $rest = $bits % 8;
        if ($rest === 0) return true;

        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
    }

    /** Уборка устаревших счётчиков. $force=true — из cron. */
    public static function gc(bool $force = false): void
    {
        if (!$force && random_int(1, 200) !== 1) return;
        Db::run('DELETE FROM rate_limits WHERE updated_at < ?', [time() - 86400]);
    }
}