<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;

/**
 * Токены активации аккаунта по e-mail.
 * В хранилище лежит только SHA-256 токена (storage/activations/{hash}.json),
 * сам токен существует лишь в ссылке письма. Токен одноразовый,
 * повторная отправка письма гасит предыдущий токен пользователя.
 */
final class EmailVerification
{
    public const TTL = 259200; // 3 дня

    private static function file(string $hash): string { return 'activations/' . $hash; }
    private static function pointer(int $userId): string { return 'activations/user_' . $userId; }

    public static function issue(int $userId): string
    {
        self::forgetForUser($userId);

        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $now = time();

        FileDB::mutate(self::file($hash), function (array &$data) use ($userId, $now): void {
            $data = ['user_id' => $userId, 'created_at' => $now, 'expires_at' => $now + self::TTL];
        });
        FileDB::mutate(self::pointer($userId), function (array &$data) use ($hash): void {
            $data = ['hash' => $hash];
        });

        self::gc();
        return $token;
    }

    /** Пользователь по действующему токену (без погашения) */
    public static function peek(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
        $record = FileDB::jsonRead(self::file(hash('sha256', $token)));
        if ($record === [] || (int)($record['expires_at'] ?? 0) < time()) return null;

        $user = User::find((int)($record['user_id'] ?? 0));
        if (!$user || !empty($user['is_blocked'])) return null;
        return $user;
    }

    /** Погашение: токен можно использовать только один раз */
    public static function consume(string $token): ?array
    {
        $user = self::peek($token);
        if ($user === null) return null;
        FileDB::jsonDelete(self::file(hash('sha256', $token)));
        FileDB::jsonDelete(self::pointer((int)$user['id']));
        return $user;
    }

    /** Гасим активный токен пользователя (повторная отправка, активация вручную, сброс пароля) */
    public static function forgetForUser(int $userId): void
    {
        $pointer = FileDB::jsonRead(self::pointer($userId));
        if (!empty($pointer['hash'])) FileDB::jsonDelete(self::file((string)$pointer['hash']));
        FileDB::jsonDelete(self::pointer($userId));
    }

    /** Изредка убираем протухшие файлы токенов */
    private static function gc(): void
    {
        if (random_int(1, 50) !== 1) return;
        $dir = STORAGE_PATH . '/activations';
        if (!is_dir($dir)) return;
        $cutoff = time() - self::TTL * 2;
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            if ((int)@filemtime($file) < $cutoff) @unlink($file);
        }
    }
}