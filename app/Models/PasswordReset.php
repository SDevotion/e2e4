<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\AuthTokens;

/**
 * Токены восстановления пароля — таблица auth_tokens (этап 2B).
 * В хранилище лежит только SHA-256 токена, сам токен существует лишь в ссылке
 * письма. Токен одноразовый; новый запрос гасит предыдущий токен пользователя.
 * Файлы resets/* и указатели user_{id} больше не нужны.
 *
 * Механика токенов (выдача/проверка/погашение/уборка) общая с EmailVerification
 * и живёт в App\Core\AuthTokens; здесь остаётся политика вида: kind и срок.
 */
final class PasswordReset
{
    public const TTL = 3600; // 1 час
    private const KIND = 'reset';

    public static function issue(int $userId): string
    {
        $token = AuthTokens::issue(self::KIND, $userId, self::TTL);
        AuthTokens::gc(self::KIND, self::TTL);
        return $token;
    }

    /** Пользователь по действующему токену (без погашения) */
    public static function peek(string $token): ?array
    {
        return AuthTokens::peek(self::KIND, $token);
    }

    /** Погашение: токен можно использовать только один раз */
    public static function consume(string $token): ?array
    {
        return AuthTokens::consume(self::KIND, $token);
    }

    /** Гасим активный токен пользователя (новый запрос или смена пароля в профиле) */
    public static function forgetForUser(int $userId): void
    {
        AuthTokens::forgetForUser(self::KIND, $userId);
    }
}