<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\User;

/**
 * Одноразовые токены подтверждения — таблица auth_tokens (kind + SHA-256).
 * Общий механизм EmailVerification (kind='activation') и PasswordReset
 * (kind='reset'), где код был идентичен: в БД лежит только хэш, сам токен
 * существует лишь в ссылке письма.
 *
 * Инварианты (перенесены из моделей без изменений):
 *  - на пару (kind, user_id) живёт не больше одного токена: выдача гасит
 *    прежний DELETE'ом в той же транзакции, что и вставка;
 *  - токен одноразовый: consume() гасит строку после успешной проверки;
 *  - формат токена — 64 hex, проверка формата идёт ДО запроса к БД;
 *  - заблокированный пользователь по токену не проходит;
 *  - уборка протухших вероятностная (1/50) и с грейсом: строка, истёкшая
 *    меньше grace назад, остаётся.
 *
 * RememberMe (kind='remember') сюда НЕ входит: у него другая политика —
 * несколько токенов на пользователя, ротация и продление срока.
 *
 * $ttl в issue() — int или замыкание: EmailVerification читает срок из
 * настроек ВНУТРИ транзакции записи, замыкание сохраняет эту точку чтения.
 */
final class AuthTokens
{
    /**
     * Выдача токена: гасит прежний токен пользователя этого вида и пишет новый.
     * @param int|callable():int $ttl срок жизни в секундах (или его вычисление)
     */
    public static function issue(string $kind, int $userId, int|callable $ttl): string
    {
        $token = bin2hex(random_bytes(32));
        $hash  = hash('sha256', $token);
        $now   = time();

        Db::tx(static function () use ($kind, $userId, $hash, $now, $ttl): void {
            Db::run('DELETE FROM auth_tokens WHERE kind = ? AND user_id = ?', [$kind, $userId]);
            Db::run(
                'INSERT INTO auth_tokens(kind, hash, user_id, created_at, expires_at) VALUES(?, ?, ?, ?, ?)',
                [$kind, $hash, $userId, $now, $now + (is_int($ttl) ? $ttl : (int)$ttl())]
            );
        });

        return $token;
    }

    /** Пользователь по действующему токену (без погашения) */
    public static function peek(string $kind, string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;

        $row = Db::row(
            'SELECT user_id, expires_at FROM auth_tokens WHERE kind = ? AND hash = ?',
            [$kind, hash('sha256', $token)]
        );
        if ($row === null || (int)$row['expires_at'] < time()) return null;

        $user = User::find((int)$row['user_id']);
        if (!$user || !empty($user['is_blocked'])) return null;
        return $user;
    }

    /** Погашение: токен можно использовать только один раз */
    public static function consume(string $kind, string $token): ?array
    {
        $user = self::peek($kind, $token);
        if ($user === null) return null;

        Db::run('DELETE FROM auth_tokens WHERE kind = ? AND hash = ?', [$kind, hash('sha256', $token)]);
        return $user;
    }

    /** Гасим активный токен пользователя этого вида. */
    public static function forgetForUser(string $kind, int $userId): void
    {
        Db::run('DELETE FROM auth_tokens WHERE kind = ? AND user_id = ?', [$kind, $userId]);
    }

    /**
     * Уборка протухших токенов вида: изредка (1/50) при выдаче; $force — для
     * принудительного прохода (уборка, тесты). $graceSec — запас сверх
     * expires_at: строка, истёкшая меньше grace назад, остаётся (как в
     * моделях до выноса).
     * @return int число удалённых строк
     */
    public static function gc(string $kind, int $graceSec, bool $force = false): int
    {
        if (!$force && random_int(1, 50) !== 1) return 0;
        return Db::run('DELETE FROM auth_tokens WHERE kind = ? AND expires_at < ?', [$kind, time() - $graceSec]);
    }
}