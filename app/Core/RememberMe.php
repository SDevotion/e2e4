<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\User;

/**
 * Remember-me («запомнить меня») — постоянный вход поверх сессионного.
 *
 * Сессия живёт session.gc_maxlifetime (по умолчанию ~24 мин) и сессионной
 * cookie: закрытие браузера или пауза разлогинивают. Remember-me добавляет
 * отдельную долгоживущую cookie, по которой Auth::user() лениво восстанавливает
 * сессию, когда та пуста/истекла. Гостей без cookie это не касается: сессия не
 * стартует, БД не трогается (прежний ленивый инвариант).
 *
 * Хранение — таблица auth_tokens (kind='remember'), как у PasswordReset: в БД
 * лежит только SHA-256 токена, сам токен — лишь в cookie. Схема не меняется
 * (kind свободный TEXT), GC по expires_at уже есть в Cron (общий для токенов).
 *
 * Безопасность:
 *  - cookie HttpOnly + SameSite=Lax + Secure по HTTPS (Session::isHttps);
 *  - в БД только хэш: утечка базы не раскрывает cookie;
 *  - смена пароля (User::setPassword) гасит ВСЕ remember-токены пользователя;
 *    выход (Auth::logout) гасит токен текущего устройства;
 *  - заблокированный/неактивированный аккаунт по cookie не входит;
 *  - токен не старше password_changed_at (страховка поверх гашения);
 *  - потолок токенов на пользователя (MAX_PER_USER) — несколько устройств,
 *    но без неограниченного роста.
 *
 * Срок скользящий: успешный вход продлевает expires_at на TTL и переустанавливает
 * cookie. Ротации значения на каждом использовании нет намеренно: она гонится
 * с параллельными вкладками (одна удаляет токен, другая остаётся гостем) и
 * усложняет схему; статичный bearer-токен с хэшем в БД и гашением при смене
 * пароля/выходе — тот же паттерн, что у ссылок сброса. Ротация с грейсом —
 * возможное будущее усиление.
 */
final class RememberMe
{
    public const COOKIE_NAME = 'e2e4_remember';
    public const TTL = 2592000; // 30 дней
    private const KIND = 'remember';
    private const MAX_PER_USER = 10;

    public static function cookieName(): string
    {
        return self::COOKIE_NAME;
    }

    /**
     * Выдать токен пользователю (после успешного входа с галочкой).
     * Возвращает сырое значение cookie — тестам и отладке; в браузер уходит
     * через setcookie. В БД — только хэш.
     */
    public static function issue(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $hash  = hash('sha256', $token);
        $now   = time();
        $exp   = $now + self::TTL;

        Db::tx(static function () use ($userId, $hash, $now, $exp): void {
            Db::run(
                'INSERT INTO auth_tokens(kind, hash, user_id, created_at, expires_at) VALUES(?, ?, ?, ?, ?)',
                [self::KIND, $hash, $userId, $now, $exp]
            );
            // Потолок устройств: оставляем MAX_PER_USER самых свежих токенов.
            $rows = Db::rows(
                'SELECT hash FROM auth_tokens WHERE kind = ? AND user_id = ? ORDER BY created_at DESC, hash DESC',
                [self::KIND, $userId]
            );
            foreach (array_slice($rows, self::MAX_PER_USER) as $old) {
                Db::run('DELETE FROM auth_tokens WHERE kind = ? AND hash = ?', [self::KIND, (string)$old['hash']]);
            }
        });

        self::setCookie($token, $exp);
        return $token;
    }

    /**
     * Ленивый вход по cookie: вызывается из Auth::user(), когда сессия пуста.
     * Валидный токен → сессия восстанавливается (Auth::login), срок продлевается.
     * Невалидный/истёкший → cookie гасится, возвращается null (гость).
     */
    public static function attempt(): ?array
    {
        if (headers_sent()) return null;

        $raw = $_COOKIE[self::COOKIE_NAME] ?? null;
        if (!is_string($raw) || $raw === '') return null;
        if (preg_match('/^[a-f0-9]{64}$/', $raw) !== 1) {
            self::clearCookie();
            return null;
        }

        $hash = hash('sha256', $raw);
        $row = Db::row(
            'SELECT user_id, created_at, expires_at FROM auth_tokens WHERE kind = ? AND hash = ?',
            [self::KIND, $hash]
        );
        if ($row === null || (int)$row['expires_at'] < time()) {
            self::clearCookie();
            return null;
        }

        $user = User::find((int)$row['user_id']);
        if ($user === null || !empty($user['is_blocked']) || !User::isActivated($user)) {
            self::dropHash($hash);
            self::clearCookie();
            return null;
        }
        // Токен не мог быть выдан до последней смены пароля.
        if ((int)$row['created_at'] < (int)($user['password_changed_at'] ?? 0)) {
            self::dropHash($hash);
            self::clearCookie();
            return null;
        }

        // Скользящий срок: продлеваем токен и cookie, входим в сессию.
        $exp = time() + self::TTL;
        Db::run('UPDATE auth_tokens SET expires_at = ? WHERE kind = ? AND hash = ?', [$exp, self::KIND, $hash]);
        self::setCookie($raw, $exp);
        Auth::login($user);
        return $user;
    }

    /** Выход: гасим токен текущего устройства и чистим cookie. */
    public static function forget(): void
    {
        $raw = $_COOKIE[self::COOKIE_NAME] ?? null;
        if (is_string($raw) && preg_match('/^[a-f0-9]{64}$/', $raw) === 1) {
            self::dropHash(hash('sha256', $raw));
        }
        self::clearCookie();
    }

    /** Смена пароля/анонимизация/удаление: гасим все remember-токены пользователя. */
    public static function forgetForUser(int $userId): void
    {
        if ($userId <= 0) return;
        Db::run('DELETE FROM auth_tokens WHERE kind = ? AND user_id = ?', [self::KIND, $userId]);
    }

    private static function dropHash(string $hash): void
    {
        Db::run('DELETE FROM auth_tokens WHERE kind = ? AND hash = ?', [self::KIND, $hash]);
    }

    private static function cookiePath(): string
    {
        $base = Request::basePath();
        return $base !== '' ? $base : '/';
    }

    private static function setCookie(string $value, int $expires): void
    {
        if (headers_sent()) return;
        setcookie(self::COOKIE_NAME, $value, [
            'expires'  => $expires,
            'path'     => self::cookiePath(),
            'secure'   => Session::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::COOKIE_NAME] = $value;
    }

    private static function clearCookie(): void
    {
        if (!headers_sent()) {
            setcookie(self::COOKIE_NAME, '', [
                'expires'  => time() - 3600,
                'path'     => self::cookiePath(),
                'secure'   => Session::isHttps(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        unset($_COOKIE[self::COOKIE_NAME]);
    }
}