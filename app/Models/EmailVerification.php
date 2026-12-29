<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\AuthTokens;

/**
 * Токены активации аккаунта по e-mail — таблица auth_tokens (этап 2B).
 * В хранилище лежит только SHA-256 токена, сам токен существует лишь в ссылке
 * письма. Токен одноразовый; повторная отправка гасит предыдущий токен
 * пользователя (DELETE по kind+user_id перед вставкой, в одной транзакции).
 * Файлы activations/* и указатели user_{id} больше не нужны.
 *
 * Механика токенов (выдача/проверка/погашение/уборка) общая с PasswordReset
 * и живёт в App\Core\AuthTokens; здесь остаётся политика вида: kind, срок
 * из настроек регистрации и грейс уборки.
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
        // Срок читается ВНУТРИ транзакции записи (как раньше): замыкание
        // сохраняет точку чтения настроек, а не только значение.
        $token = AuthTokens::issue(self::KIND, $userId, static fn (): int => self::ttl());
        // Грейс уборки — константа TTL, а не срок из настроек: поведение прежнее.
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

    /** Гасим активный токен пользователя (повторная отправка, активация вручную, сброс пароля) */
    public static function forgetForUser(int $userId): void
    {
        AuthTokens::forgetForUser(self::KIND, $userId);
    }
}