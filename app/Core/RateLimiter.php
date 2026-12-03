<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Ограничение частоты: фиксированное окно, счётчик на файл.
 * Ключ = действие + IP (для гостей) или id пользователя (для авторизованных).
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
        });

        self::gc();
        return ['allowed' => (bool)$allowed, 'retry' => $retry];
    }

    /** Сброс счётчика (например, после успешного входа) */
    public static function clear(string $action, string $id = ''): void
    {
        $id = $id !== '' ? $id : self::clientIp();
        FileDB::jsonDelete('ratelimit/' . sha1($action . '|' . $id));
    }

    private static function clientIp(): string
    {
        return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    private static function gc(): void
    {
        if (random_int(1, 200) !== 1) return;
        $dir = STORAGE_PATH . '/ratelimit';
        if (!is_dir($dir)) return;
        $cutoff = time() - 86400;
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            if ((int)@filemtime($file) < $cutoff) @unlink($file);
        }
    }
}