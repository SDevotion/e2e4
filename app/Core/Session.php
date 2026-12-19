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
 *
 * v6.5 (sec, H-1/H-2): ОДИН read-старт сессии на запрос. Раньше каждое чтение
 * (Auth::user() → Session::get(), can(), csrf_field(), old()) после
 * read_and_close открывало сессию заново, а PHP при повторном session_start()
 * переотправляет Set-Cookie с тем же id: PS(id) переживает закрытие сессии,
 * а флаг send_cookie взводится заново. На странице темы это давало ~12
 * одинаковых Set-Cookie на сообщение: >100 заголовков ломали http.client,
 * >16 КБ — Node/undici. Теперь чтения после первого старта берут данные из
 * $_SESSION (PHP сохраняет его после read_and_close), а накопленные дубли
 * куки снимаются в close()/regenerate() — ровно один Set-Cookie на ответ.
 * Доверие к памяти снимается при смене cookie/id и при сбросе $_SESSION:
 * это признаки «нового запроса», данные нужно перечитать из хранилища.
 */
final class Session
{
    private static bool $handlerReady = false;

    /** Сессия уже открывалась в этом запросе: данные лежат в $_SESSION. */
    private static bool $booted = false;

    /** Кука, с которой был старт: смена значения — чужая сессия, нужен новый старт. */
    private static ?string $bootCookie = null;

    /** Id, с которым был старт: session_id() извне (новый «запрос») сбрасывает доверие к памяти. */
    private static ?string $bootId = null;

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

        self::$booted = true;
        self::$bootCookie = isset($_COOKIE[session_name()]) ? (string)$_COOKIE[session_name()] : null;
        self::$bootId = session_id();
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

        // Конец сессионной работы запроса: ровно один Set-Cookie на ответ.
        self::normalizeCookieHeaders();
        self::$booted = false;
        self::$bootCookie = null;
        self::$bootId = null;
    }

    /**
     * Убрать дубли Set-Cookie сессионной куки, оставив ПОСЛЕДНИЙ (актуальный id).
     *
     * Ничего не добавляет: если кук не было — не создаём. Это принципиально для
     * гостевого micro-cache (HttpCache::finalize не кэширует ответ с Set-Cookie)
     * и для ленивого старта: гость без сессии должен уйти без куки.
     * Прочие (не сессионные) куки сохраняются как есть.
     */
    public static function normalizeCookieHeaders(): void
    {
        if (headers_sent()) return;

        $name = session_name();
        $session = [];
        $other = [];
        foreach (headers_list() as $header) {
            if (stripos($header, 'Set-Cookie:') !== 0) continue;
            $value = ltrim(substr($header, strlen('Set-Cookie:')));
            $eq = strpos($value, '=');
            $cookieName = trim($eq === false ? $value : substr($value, 0, $eq));
            if (strcasecmp($cookieName, $name) === 0) {
                $session[] = $header;
            } else {
                $other[] = $header;
            }
        }
        if (count($session) <= 1) return;

        header_remove('Set-Cookie');
        foreach ($other as $header) header($header, false);
        // Последняя установка — она же результат ротации (login/logout).
        header((string)end($session), false);
    }

    private static function boot(bool $write): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;

        $cookie = isset($_COOKIE[session_name()]) ? (string)$_COOKIE[session_name()] : null;

        if (!$write) {
            if ($cookie === null) return;
            // Данные этой сессии уже загружены в текущем запросе и всё ещё в
            // памяти ($_SESSION переживает read_and_close). Повторный
            // session_start() не нужен: он лишь плодит Set-Cookie (H-1).
            //
            // Доверяем памяти только на трёх условиях: та же cookie, тот же
            // id и живой $_SESSION. Сброс $_SESSION или смена session_id()
            // извне — это «новый запрос» (так эмулируют запросы тесты):
            // данные в памяти больше не наши, читаем хранилище заново.
            if (self::$booted && self::$bootCookie === $cookie && isset($_SESSION)
                && (session_id() === '' || session_id() === self::$bootId)) {
                return;
            }
        }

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
        self::$bootId = session_id();
        // Старт перед ротацией мог отправить куку со СТАРЫМ id (H-2):
        // оставляем только последнюю — с новым.
        self::normalizeCookieHeaders();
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