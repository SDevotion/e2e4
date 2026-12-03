<?php
declare(strict_types=1);

namespace App\Core;

abstract class Controller
{
    protected function view(string $template, array $data = [], int $status = 200): void
    {
        http_response_code($status);
        echo View::render($template, $data);
    }

    protected function abort(int $code, string $message): never
    {
        http_response_code($code);
        echo View::render('errors/error', ['title' => (string)$code, 'code' => $code, 'message' => $message]);
        exit;
    }

    protected function requireAuth(): void
    {
        if (!Auth::check()) {
            if (Request::method() === 'GET') Session::put('intended', Request::path());
            Session::flash('error', 'Войдите, чтобы выполнить это действие.');
            redirect('/login');
        }
    }

    protected function requirePermission(string $permission): void
    {
        $this->requireAuth();
        if (!Gate::allows(Auth::user(), $permission)) {
            $this->abort(403, 'Недостаточно прав для этого действия.');
        }
    }

    protected function requirePermissionFor(string $permission, int $ownerId): void
    {
        $this->requireAuth();
        if (!Gate::allowsFor(Auth::user(), $permission, $ownerId)) {
            $this->abort(403, 'Недостаточно прав для этого действия.');
        }
    }

    /** Ограничение частоты: при превышении — сообщение и редирект */
    protected function throttle(string $action, int $limit, int $window, string $redirectTo, string $id = ''): void
    {
        $result = RateLimiter::attempt($action, $limit, $window, $id);
        if ($result['allowed']) return;

        $retry = (int)$result['retry'];
        $wait = $retry >= 60 ? (int)ceil($retry / 60) . ' мин.' : $retry . ' сек.';
        Session::flash('error', 'Слишком много запросов. Повторите через ' . $wait);
        redirect($redirectTo);
    }

    /** Абсолютная ссылка для письма: site_url из настроек почты либо автоопределение */
    protected static function absoluteUrl(string $path, array $settings): string
    {
        $base = trim((string)($settings['site_url'] ?? ''));
        if ($base !== '') return rtrim($base, '/') . '/' . ltrim($path, '/');

        $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        return ($https ? 'https://' : 'http://') . $host . url($path);
    }
}