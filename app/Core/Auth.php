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
    }

    public static function logout(): void
    {
        Session::forget('user_id');
        Session::regenerate();
    }
}