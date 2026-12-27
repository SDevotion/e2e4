<?php
declare(strict_types=1);

namespace App\Core;

final class App
{
    /**
     * Настройки соединения SQLite под форум на ~2500 тем / ~100k сообщений.
     * Применяются к соединению (не к файлу) и не меняют durability:
     * WAL и synchronous=NORMAL выставляет Db::pdo().
     *
     *  cache_size      — кэш страниц 8 МБ вместо 2 МБ по умолчанию;
     *  temp_store      — сортировки (ORDER BY CASE в списках) в памяти, а не в файле;
     *  mmap_size       — окно memory-map 32 МБ: чтение страниц без лишних copy;
     *  journal_size_limit — потолок размера WAL после checkpoint (не растёт бесконечно).
     *
     * Если хостинг запрещает mmap или storage лежит на сетевой ФС — поставьте
     * TUNE_MMAP = false (остальные настройки безопасны везде).
     */
    private const TUNE_CACHE_KB    = 8000;
    private const TUNE_MMAP        = true;
    private const TUNE_MMAP_BYTES  = 33554432;
    private const TUNE_WAL_LIMIT   = 4194304;

    public static function run(): void
    {
        // Защитные заголовки — на ВСЕХ ответах, до любого вывода (включая
        // лёгкий 404, бикон, раздачу вложений и попадания micro-cache).
        self::securityHeaders();
        self::forceHttps();

        $router = new Router();
        require APP_PATH . '/routes.php';

        $method = Request::method();
        $path = Request::path();

        // Лёгкий 404 ДО тяжёлого boot: сканеры/боты не запускают Installer,
        // сессию, шаблонизатор и чтение хранилища.
        $route = $router->resolve($method, $path);
        if ($route === null) {
            Profiler::start();
            self::light404($method);
            return;
        }

        // Лёгкий бикон просмотра (#13): только rate-limit + инкремент счётчика,
        // без тяжёлого boot (Installer/Profiler/micro-cache). Фоновая работа
        // выполняется полноценным cron (bin/worker.php, bin/cron.php), а не
        // веб-запросами — бикон тем более ничего фонового не тащит.
        if ($method === 'GET' && preg_match('#^/topic/\d+/view$#', $path) === 1) {
            try {
                $router->invoke($method, $route);
            } catch (\Throwable $e) {
                error_log('[forum] beacon: ' . $e->getMessage());
                if (!headers_sent()) http_response_code(500);
            }
            return;
        }

        // Лёгкая раздача вложений: бинарник отдаётся потоком напрямую, без
        // HTML-обёртки (ob_start + HttpCache::finalize), которая буферизовала бы
        // файл в памяти и переопределяла Cache-Control/ETag. В отличие от бикона,
        // раздача требует права attachment.view и видимости объекта, поэтому
        // вызывается контроллер (Auth/Gate/Post); cron не триггерим загрузками.
        if ($method === 'GET' && preg_match('#^/attachment/\d+(/thumb)?$#', $path) === 1) {
            try {
                $router->invoke($method, $route);
            } catch (\Throwable $e) {
                error_log('[forum] attachment: ' . $e->getMessage());
                if (!headers_sent()) http_response_code(500);
            }
            Session::close();
            return;
        }

        // Лёгкая раздача картинок реакций: свои ETag/Cache-Control, без
        // HTML-обёртки и буферизации (как у вложений). Приватность проверяет
        // контроллер; cron загрузками не триггерим.
        if ($method === 'GET' && preg_match('#^/reaction/\d+/file$#', $path) === 1) {
            try {
                $router->invoke($method, $route);
            } catch (\Throwable $e) {
                error_log('[forum] reaction: ' . $e->getMessage());
                if (!headers_sent()) http_response_code(500);
            }
            Session::close();
            return;
        }

        Profiler::start();
        Installer::run();
        self::tuneDb();

        // Фоновые задачи (очередь, отложенные публикации, обслуживание) выполняет
        // ПОЛНОЦЕННЫЙ cron: bin/worker.php (ежеминутно) и bin/cron.php (периодически).
        // Псевдо-cron на веб-запросах удалён — запросы не делают фоновой работы.

        // Гостевой micro-cache: попадание — отдаём сразу, без диспетчеризации.
        if ($method === 'GET' && HttpCache::serveHit()) {
            return;
        }

        $cacheable = $method === 'GET' && HttpCache::eligible();

        // Защита от stampede: при промахе только один процесс рендерит страницу,
        // остальные ждут и подхватывают готовый кэш. Инвалидация остаётся мгновенной.
        $guard = $cacheable ? HttpCache::guard() : null;
        if ($guard !== null && HttpCache::serveHit()) {
            $guard();
            return;
        }

        if ($method === 'GET') {
            $level = ob_get_level();
            ob_start();
            $done = false;
            register_shutdown_function(static function () use ($level, &$done): void {
                if (!$done) {
                    while (ob_get_level() > $level) ob_end_flush();
                }
            });
            try {
                $router->invoke($method, $route);
            } catch (\Throwable $e) {
                self::renderError($e);
            }
            $done = true;
            $body = (string)ob_get_clean();

            // Уборка сессии — ДО вывода тела. finalize() отправляет заголовки,
            // после чего session_start() невозможен: PHP пишет warning в журнал,
            // а old-значения форм не очищаются и протекают в следующие формы.
            Session::clearOld();
            Session::close();

            HttpCache::finalize($body, $cacheable);
            if ($guard !== null) $guard();
        } else {
            try {
                $router->invoke($method, $route);
            } catch (\Throwable $e) {
                self::renderError($e);
            }
            Session::close();
        }
    }

    /**
     * Защитные HTTP-заголовки (периметр). Ставятся один раз в начале запроса.
     *
     * CSP намеренно БЕЗ script-src/style-src: в шаблонах есть инлайн-скрипты
     * (poll/builder, admin/attachments, topic/show) и onsubmit-хендлеры, а
     * tailwind.min.js генерирует стили в рантайме — строгий script-src сломал
     * бы интерфейс. Поэтому закрываем то, что не ломает UI: кликджекинг
     * (frame-ancestors + X-Frame-Options), инъекцию <base>, object/embed и
     * отправку форм на чужой хост. Полный CSP со script-src 'self' требует
     * выноса инлайн-скриптов во внешние файлы (отдельная задача).
     *
     * HSTS отдаётся ТОЛЬКО по HTTPS (по HTTP браузер его игнорирует по спецификации).
     */
    private static function securityHeaders(): void
    {
        if (headers_sent()) return;
        header_remove('X-Powered-By');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: geolocation=(), microphone=(), camera=(), payment=(), usb=()');
        header("Content-Security-Policy: frame-ancestors 'none'; base-uri 'self'; object-src 'none'; form-action 'self'");
        if (Session::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    /**
     * Принудительный HTTPS (опция FORCE_HTTPS в public/index.php). По умолчанию
     * выключено, чтобы не ломать локальную разработку и тесты. На проде без
     * управления nginx включает редирект HTTP->HTTPS на уровне приложения.
     * CLI и встроенный сервер не редиректим (тесты/локалка). Host берём из
     * запроса (для forcing-HTTPS это безопасно: браузер жертвы шлёт свой Host),
     * мусор/управляющие символы отсекаем — открытого редиректа не создаём.
     */
    private static function forceHttps(): void
    {
        if (!defined('FORCE_HTTPS') || !FORCE_HTTPS) return;
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server') return;
        if (Session::isHttps()) return;
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '' || preg_match('/[^a-zA-Z0-9.:\-]/', $host) === 1) return;
        $uri = str_replace(["\r", "\n"], '', (string)($_SERVER['REQUEST_URI'] ?? '/'));
        if (!headers_sent()) header('Location: https://' . $host . $uri, true, 301);
        exit;
    }

    /**
     * Настройки соединения SQLite на запрос. Сбой настройки не должен ронять
     * запрос: это оптимизация, а не требование корректности.
     */
    private static function tuneDb(): void
    {
        try {
            $pdo = Db::pdo();
            $pdo->exec('PRAGMA cache_size = -' . self::TUNE_CACHE_KB);
            $pdo->exec('PRAGMA temp_store = MEMORY');
            $pdo->exec('PRAGMA journal_size_limit = ' . self::TUNE_WAL_LIMIT);
            if (self::TUNE_MMAP) {
                $pdo->exec('PRAGMA mmap_size = ' . self::TUNE_MMAP_BYTES);
            }
        } catch (\Throwable $e) {
            error_log('[forum] db tune: ' . $e->getMessage());
        }
    }

    /** Минимальный 404 без сессии/шаблона/хранилища. */
    private static function light404(string $method): void
    {
        http_response_code(404);
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
            header('X-Robots-Tag: noindex');
            if ($method === 'GET') header('Cache-Control: public, max-age=60');
        }
        $home = htmlspecialchars(url('/'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        echo '<!doctype html><html lang="ru"><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>404 · Форум</title>'
            . '<body style="font:15px/1.55 -apple-system,Segoe UI,Roboto,Arial,sans-serif;'
            . 'background:#f3f5f9;color:#1c2430;text-align:center;padding:60px 16px">'
            . '<div style="font-size:72px;font-weight:800">404</div>'
            . '<p>Страница не найдена.</p>'
            . '<p><a href="' . $home . '" style="color:#4f46e5">На главную</a></p>';
    }

    private static function renderError(\Throwable $e): void
    {
        error_log('[forum] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        if (!headers_sent()) http_response_code(500);
        echo View::render('errors/error', [
            'title' => '500', 'code' => 500,
            'message' => APP_DEBUG
                ? $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'
                : 'Внутренняя ошибка сервера.',
        ]);
    }
}