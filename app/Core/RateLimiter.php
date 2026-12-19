<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Ограничение частоты: фиксированное окно, счётчик в таблице rate_limits.
 * Атомарный read-modify-write под BEGIN IMMEDIATE (без потерянных апдейтов).
 * Заблокированные попытки счётчик не трогают (как прежний mutate без изменений).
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
     * IP-адрес клиента. Берётся из REMOTE_ADDR напрямую: X-Forwarded-For и
     * аналогичные заголовки намеренно игнорируются, чтобы исключить спуфинг
     * при отсутствии доверенного прокси. Тесты подтвердили, что лимитер
     * смотрит на настоящий IP, а не на подделанный заголовок.
     */
    public static function clientIp(): string
    {
        return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    /** Уборка устаревших счётчиков. $force=true — из cron. */
    public static function gc(bool $force = false): void
    {
        if (!$force && random_int(1, 200) !== 1) return;
        Db::run('DELETE FROM rate_limits WHERE updated_at < ?', [time() - 86400]);
    }
}