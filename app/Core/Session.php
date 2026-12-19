<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Сессия с ленивым стартом.
 *
 * v3: чтения (get/old/verifyCsrf) НЕ стартуют сессию, если у клиента нет
 * session-cookie — гостевые GET остаются без Set-Cookie и без сессионного lock.
 * v6 (#18): чтения открывают сессию в read_and_close (lock отпускается сразу,
 * параллельные запросы пользователя не сериализуются); записи (put/flash/
 * csrfToken/pullFlash/clearOld) открывают write-сессию. Гости без cookie не
 * стартуют сессию нигде.
 * v6.1: verifyCsrf() больше не требует PHP_SESSION_ACTIVE — read_and_close
 * сразу закрывает сессию (статус NONE), прежняя проверка отклоняла любой POST.
 * v6.2: cookie_secure по HTTPS (серверные HTTPS/REQUEST_SCHEME, без XFP).
 * v6.3: isHttps не доверяет X-Forwarded-Proto — чинит 419 логина за прокси.
 *
 * Этап 2B: данные сессии живут в SQLite (SessionStore), а не в файлах sess_*.
 * Handler регистрируется один раз на процесс перед первым session_start().
 *
 * v6.4 (perf): csrfToken/pullFlash/clearOld сначала ЧИТАЮТ сессию и только при
 * реальном изменении открывают write-сессию. Раньше любой GET вошедшего
 * пользователя (токен уже есть, flash пуст, old пуст) всё равно приводил к
 * перезаписи строки sessions на shutdown — писательская транзакция на каждый
 * GET при единственном писателе SQLite. Поведение то же: токен выдаётся, flash
 * снимается, old очищается.
 */
final class Session
{
    private static bool $handlerReady = false;

    public static function start(bool $readClose = false): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;

        // После отправки заголовков сессию не стартуем: session-cookie уже не
        // выдать, PHP пишет warning в журнал, а данные сессии не загружаются.
        // Сессионная работа обязана идти до вывода тела (App::run делает её
        // до HttpCache::finalize). Молча пропускаем, а не предупреждаем.
        if (headers_sent()) return;

        self::registerHandler();

        $opts = [
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            'cookie_secure'   => self::isHttps(),
            'use_strict_mode' => true,
        ];
        // read_and_close: читаем снапшот и сразу отпускаем lock сессии —
        // параллельные запросы того же пользователя не сериализуются на чтении.
        if ($readClose) $opts['read_and_close'] = true;
        session_start($opts);
    }

    /** SQLite-handler вместо файлового; регистрация строго до session_start(). */
    private static function registerHandler(): void
    {
        if (self::$handlerReady) return;
        session_set_save_handler(new SessionStore(), true);
        self::$handlerReady = true;
    }

    /**
     * HTTPS ли запрос — для флага Secure у session-cookie. Доверяем ТОЛЬКО
     * серверным индикаторам (HTTPS / REQUEST_SCHEME), а не X-Forwarded-Proto.
     *
     * XFP ставит прокси/CDN и он подделываем. Если прокси шлёт XFP=https, а
     * клиент заходит по HTTP, cookie получит Secure и браузер не вернёт её по
     * HTTP — сессия потеряется, любой POST даст 419 (реальный баг логина).
     * За TLS-терминирующим прокси сервер должен сам выставлять HTTPS=on
     * (nginx: fastcgi_param HTTPS on; Apache: SetEnvIf/RequestHeader).
     */
    public static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
        return ($_SERVER['REQUEST_SCHEME'] ?? '') === 'https';
    }

    public static function close(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
    }

    private static function boot(bool $write): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        if (!$write && !isset($_COOKIE[session_name()])) return;
        // Чтения — read_and_close (lock отпускается сразу); записи — обычный старт.
        self::start(!$write);
    }

    /** Данные сессии уже доступны в памяти (после любого boot). */
    private static function data(): array
    {
        return (isset($_SESSION) && is_array($_SESSION)) ? $_SESSION : [];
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
        // Токен уже выдан — читаем без write-лока и без перезаписи сессии.
        self::boot(false);
        $token = self::data()['_token'] ?? '';
        if (is_string($token) && $token !== '') return $token;

        self::boot(true);
        if (empty($_SESSION['_token'])) $_SESSION['_token'] = bin2hex(random_bytes(32));
        return $_SESSION['_token'];
    }

    public static function verifyCsrf(mixed $token): bool
    {
        self::boot(false);
        // read_and_close сразу закрывает сессию: статус после boot — NONE,
        // но $_SESSION загружен. Проверяем наличие данных, а не статус сессии:
        // прежняя проверка статуса отклоняла ЛЮБОЙ POST (вечный 419).
        if (!isset($_SESSION) || !is_array($_SESSION)) return false;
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
        // Гость без сессии и без cookie — flash нет, сессию НЕ стартуем.
        if (session_status() !== PHP_SESSION_ACTIVE && !isset($_COOKIE[session_name()])) return [];

        self::boot(false);
        $flash = self::data()['_flash'] ?? [];
        if (!is_array($flash) || $flash === []) return [];

        self::boot(true); // снимает flash — это запись, нужен write-lock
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
        if (session_status() !== PHP_SESSION_ACTIVE && !isset($_COOKIE[session_name()])) return;

        // Нечего снимать — write-сессию не открываем (лишняя запись на GET).
        self::boot(false);
        if (!array_key_exists('_old', self::data())) return;

        self::boot(true);
        unset($_SESSION['_old']);
    }
}