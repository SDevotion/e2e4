<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;

/**
 * Токены активации аккаунта по e-mail — таблица auth_tokens (этап 2B).
 * В хранилище лежит только SHA-256 токена, сам токен существует лишь в ссылке
 * письма. Токен одноразовый; повторная отправка гасит предыдущий токен
 * пользователя (DELETE по kind+user_id перед вставкой, в одной транзакции).
 * Файлы activations/* и указатели user_{id} больше не нужны.
 */
final class EmailVerification
{
    public const TTL = 259200; // 3 дня — дефолт; действующий срок из настроек регистрации
    private const KIND = 'activation';

    /** Действующий срок жизни токена активации (секунды) из настроек регистрации. */
    public static function ttl(): int
    {
        return Settings::registrationParams()['activation_hours'] * 3600;
    }

    public static function issue(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $hash  = hash('sha256', $token);
        $now   = time();

        Db::tx(static function () use ($userId, $hash, $now): void {
            Db::run('DELETE FROM auth_tokens WHERE kind = ? AND user_id = ?', [self::KIND, $userId]);
            Db::run(
                'INSERT INTO auth_tokens(kind, hash, user_id, created_at, expires_at) VALUES(?, ?, ?, ?, ?)',
                [self::KIND, $hash, $userId, $now, $now + self::ttl()]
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

    /** Гасим активный токен пользователя (повторная отправка, активация вручную, сброс пароля) */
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