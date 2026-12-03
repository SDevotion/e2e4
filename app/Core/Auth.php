<?php
declare(strict_types=1);

namespace App\Core;

final class Auth
{
    public static function user(): ?array
    {
        $id = Session::get('user_id');
        if ($id === null) return null;

        $user = FileDB::recordGet('users', (int)$id);
        if ($user === null || !empty($user['is_blocked'])) {
            Session::forget('user_id');
            return null;
        }

        // Неактивированный по e-mail аккаунт не имеет активной сессии.
        // Старые записи без поля is_activated считаются активированными.
        if (array_key_exists('is_activated', $user) && empty($user['is_activated'])) {
            Session::forget('user_id');
            return null;
        }

        // Сессии, выданные до смены/сброса пароля, недействительны.
        // У старых сессий и старых записей метка равна 0 — совместимость сохранена.
        if ((int)Session::get('auth_stamp', 0) !== (int)($user['password_changed_at'] ?? 0)) {
            Session::forget('user_id');
            Session::forget('auth_stamp');
            return null;
        }
        return $user;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function id(): int
    {
        return (int)Session::get('user_id', 0);
    }

    public static function login(array $user): void
    {
        Session::regenerate();
        Session::put('user_id', (int)$user['id']);
        Session::put('auth_stamp', (int)($user['password_changed_at'] ?? 0));
    }

    public static function logout(): void
    {
        Session::forget('user_id');
        Session::forget('auth_stamp');
        Session::regenerate();
    }
}