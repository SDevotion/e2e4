<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Сессия с ленивым стартом.
 *
 * v3: чтения (get/old/pullFlash/verifyCsrf) НЕ стартуют сессию, если у клиента
 * нет session-cookie — гостевые GET-страницы остаются без Set-Cookie и без
 * сессионного файла/lock. Записи (put/flash/csrfToken/regenerate) стартуют всегда.
 */
final class Session
{
    public static function start(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start([
                'cookie_httponly' => true,
                'cookie_samesite' => 'Lax',
                'use_strict_mode' => true,
            ]);
        }
    }

    public static function close(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
    }

    private static function boot(bool $write): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        if (!$write && !isset($_COOKIE[session_name()])) return;
        self::start();
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        self::boot(false);
        return $_SESSION[$key] ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        self::boot(true);
        $_SESSION[$key] = $value;
    }

    public static function forget(string $key): void
    {
        self::boot(true);
        unset($_SESSION[$key]);
    }

    public static function regenerate(): void
    {
        self::boot(true);
        session_regenerate_id(true);
    }

    // ---- CSRF ----
    public static function csrfToken(): string
    {
        self::boot(true);
        if (empty($_SESSION['_token'])) $_SESSION['_token'] = bin2hex(random_bytes(32));
        return $_SESSION['_token'];
    }

    public static function verifyCsrf(mixed $token): bool
    {
        self::boot(false);
        if (session_status() !== PHP_SESSION_ACTIVE) return false;
        $stored = $_SESSION['_token'] ?? '';
        return is_string($token) && $token !== '' && is_string($stored) && $stored !== ''
            && hash_equals($stored, $token);
    }

    // ---- Flash ----
    public static function flash(string $type, string $message): void
    {
        self::boot(true);
        $_SESSION['_flash'][$type][] = $message;
    }

    public static function pullFlash(): array
    {
        self::boot(false);
        if (session_status() !== PHP_SESSION_ACTIVE) return [];
        $flash = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);
        return $flash;
    }

    // ---- Старые значения форм ----
    public static function flashOld(array $data): void
    {
        self::boot(true);
        unset($data['password'], $data['password_confirm'], $data['_token']);
        $_SESSION['_old'] = $data;
    }

    public static function old(string $key, string $default = ''): string
    {
        self::boot(false);
        return (string)($_SESSION['_old'][$key] ?? $default);
    }

    public static function oldArray(string $key): array
    {
        self::boot(false);
        $value = $_SESSION['_old'][$key] ?? [];
        return is_array($value) ? $value : [];
    }

    public static function clearOld(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) unset($_SESSION['_old']);
    }
}