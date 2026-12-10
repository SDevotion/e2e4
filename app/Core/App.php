<?php
declare(strict_types=1);

namespace App\Core;

final class App
{
    public static function run(): void
    {
        Profiler::start();

        $router = new Router();
        require APP_PATH . '/routes.php';

        $method = Request::method();
        $path = Request::path();

        // Лёгкий 404 ДО тяжёлого boot: сканеры/боты не запускают Installer,
        // сессию, шаблонизатор и чтение хранилища.
        $route = $router->resolve($method, $path);
        if ($route === null) {
            self::light404($method);
            return;
        }

        Installer::run();

        // Планировщик отложенных публикаций: дешёвая stat-проверка маркера,
        // реальная публикация — не чаще раза в 30 секунд и под неблокирующим
        // замком. Выполняется ДО гостевого micro-cache: созревшая тема должна
        // попасть в ленты и сбросить кэш (ContentVersion бампается в Topic).
        \App\Models\ScheduledTopic::tick();

        // Гостевой micro-cache: попадание — отдаём сразу, без диспетчеризации.
        if ($method === 'GET' && HttpCache::serveHit()) {
            return;
        }

        $cacheable = $method === 'GET' && HttpCache::eligible();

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
            HttpCache::finalize($body, $cacheable);
        } else {
            try {
                $router->invoke($method, $route);
            } catch (\Throwable $e) {
                self::renderError($e);
            }
        }

        if ($method === 'GET') Session::clearOld();
        Session::close();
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