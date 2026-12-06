<?php
declare(strict_types=1);

namespace App\Core;

final class App
{
    public static function run(): void
    {
        Profiler::start();
        Session::start();
        Installer::run();
        StorageGC::run(); // вероятностная уборка осиротевших *.lock-сайдкаров

        $router = new Router();
        require APP_PATH . '/routes.php';

        try {
            $router->dispatch(Request::method(), Request::path());
        } catch (\Throwable $e) {
            error_log('[forum] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            if (!headers_sent()) http_response_code(500);
            echo View::render('errors/error', [
                'title' => '500', 'code' => 500,
                'message' => APP_DEBUG
                    ? $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'
                    : 'Внутренняя ошибка сервера.',
            ]);
        }

        if (Request::method() === 'GET') Session::clearOld();
    }
}