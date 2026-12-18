<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;

/**
 * Токены восстановления пароля — таблица auth_tokens (этап 2B).
 * В хранилище лежит только SHA-256 токена, сам токен существует лишь в ссылке
 * письма. Токен одноразовый; новый запрос гасит предыдущий токен пользователя.
 * Файлы resets/* и указатели user_{id} больше не нужны.
 */
final class PasswordReset
{
    public const TTL = 3600; // 1 час
    private const KIND = 'reset';

    public static function issue(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $hash  = hash('sha256', $token);
        $now   = time();

        Db::tx(static function () use ($userId, $hash, $now): void {
            Db::run('DELETE FROM auth_tokens WHERE kind = ? AND user_id = ?', [self::KIND, $userId]);
            Db::run(
                'INSERT INTO auth_tokens(kind, hash, user_id, created_at, expires_at) VALUES(?, ?, ?, ?, ?)',
                [self::KIND, $hash, $userId, $now, $now + self::TTL]
            );
        });

        self::gc();
        return $token;
    }

    /** Пользователь по действующему токену (без погашения) */
    public static function peek(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;

        $row = Db::row(
            'SELECT user_id, expires_at FROM auth_tokens WHERE kind = ? AND hash = ?',
            [self::KIND, hash('sha256', $token)]
        );
        if ($row === null || (int)$row['expires_at'] < time()) return null;

        $user = User::find((int)$row['user_id']);
        if (!$user || !empty($user['is_blocked'])) return null;
        return $user;
    }

    /** Погашение: токен можно использовать только один раз */
    public static function consume(string $token): ?array
    {
        $user = self::peek($token);
        if ($user === null) return null;

        Db::run('DELETE FROM auth_tokens WHERE kind = ? AND hash = ?', [self::KIND, hash('sha256', $token)]);
        return $user;
    }

    /** Гасим активный токен пользователя (новый запрос или смена пароля в профиле) */
    public static function forgetForUser(int $userId): void
    {
        Db::run('DELETE FROM auth_tokens WHERE kind = ? AND user_id = ?', [self::KIND, $userId]);
    }

    /** Изредка убираем протухшие токены */
    private static function gc(): void
    {
        if (random_int(1, 50) !== 1) return;
        Db::run('DELETE FROM auth_tokens WHERE kind = ? AND expires_at < ?', [self::KIND, time() - self::TTL]);
    }
}