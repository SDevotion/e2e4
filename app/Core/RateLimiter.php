<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Ограничение частоты: фиксированное окно, счётчик на файл.
 * v3: запись без fsync (восстановимые счётчики); GC — из cron.
 */
final class RateLimiter
{
    public static function attempt(string $action, int $limit, int $window, string $id = ''): array
    {
        $id = $id !== '' ? $id : self::clientIp();
        $name = 'ratelimit/' . sha1($action . '|' . $id);
        $now = time();
        $retry = 0;

        $allowed = FileDB::mutate($name, function (array &$data) use ($now, $limit, $window, &$retry): bool {
            $reset = (int)($data['reset_at'] ?? 0);
            if ($reset <= $now) {
                $data = ['reset_at' => $now + $window, 'count' => 0];
                $reset = $now + $window;
            }
            $data['count'] = (int)($data['count'] ?? 0) + 1;
            if ($data['count'] > $limit) {
                $retry = max(1, $reset - $now);
                return false;
            }
            return true;
        }, false);

        return ['allowed' => (bool)$allowed, 'retry' => $retry];
    }

    public static function clear(string $action, string $id = ''): void
    {
        $id = $id !== '' ? $id : self::clientIp();
        FileDB::jsonDelete('ratelimit/' . sha1($action . '|' . $id));
    }

    private static function clientIp(): string
    {
        return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    /** Уборка устаревших счётчиков. $force=true — из cron. */
    public static function gc(bool $force = false): void
    {
        if (!$force && random_int(1, 200) !== 1) return;
        $dir = STORAGE_PATH . '/ratelimit';
        if (!is_dir($dir)) return;
        $cutoff = time() - 86400;
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            if ((int)@filemtime($file) < $cutoff) @unlink($file);
        }
    }
}