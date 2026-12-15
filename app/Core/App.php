<?php
declare(strict_types=1);

namespace App\Core;

final class App
{
    public static function run(): void
    {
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
        // без тяжёлого boot (Installer/Cron/Profiler/micro-cache). Псевдо-cron
        // триггерится просмотрами страниц; бикон не должен случайно тащить cron.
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

        Profiler::start();
        Installer::run();

        // Псевдо-cron: очередь, отложенные публикации и обслуживание хранилища
        // выполняются на веб-запросах — без настройки cron на хостинге.
        // Дешёвая stat-проверка маркеров; работа — под неблокирующим замком.
        // Без FPM — синхронно до диспетчеризации (с бюджетом времени, см. Cron);
        // на FPM — сразу после отдачи ответа (fastcgi_finish_request).
        Cron::tick();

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
            HttpCache::finalize($body, $cacheable);
            if ($guard !== null) $guard();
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