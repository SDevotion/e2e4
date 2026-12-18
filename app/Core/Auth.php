<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\User;

final class Auth
{
    private static ?array $cached = null;
    private static int $cachedId = 0;
    private static bool $resolved = false;

    public static function user(): ?array
    {
        $id = (int)Session::get('user_id', 0);
        if ($id <= 0) {
            self::$resolved = false;
            self::$cached = null;
            self::$cachedId = 0;
            return null;
        }

        // Per-request мемоизация: одно чтение пользователя на запрос вместо десятков.
        if (self::$resolved && self::$cachedId === $id) {
            return self::$cached;
        }

        // Пользователи в SQLite — читаем через модель.
        $user = User::find($id);
        $result = null;
        if ($user !== null && empty($user['is_blocked'])) {
            $activated = User::isActivated($user);
            $stampOk = (int)Session::get('auth_stamp', 0) === (int)($user['password_changed_at'] ?? 0);
            if ($activated && $stampOk) {
                $result = $user;
            }
        }

        if ($result === null) {
            Session::forget('user_id');
            Session::forget('auth_stamp');
        }

        self::$resolved = true;
        self::$cachedId = $id;
        self::$cached = $result;
        return $result;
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
        self::$resolved = false;
        self::$cached = null;
        self::$cachedId = 0;
    }

    public static function logout(): void
    {
        Session::forget('user_id');
        Session::forget('auth_stamp');
        Session::regenerate();
        self::$resolved = false;
        self::$cached = null;
        self::$cachedId = 0;
    }
}