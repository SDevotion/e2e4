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

    /**
     * JSON-ответ для форм в модальных окнах (Request::wantsJson()).
     * Завершает запрос. INVALID_UTF8_SUBSTITUTE — старые значения форм
     * приходят из сырого ввода и могут содержать битую кодировку.
     */
    protected function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        exit;
    }

    /**
     * Ошибка формы: запрос из модального окна получает JSON (окно покажет
     * ошибки и старые значения само), обычная отправка — flash + редирект.
     * Пароли в old не попадают никогда.
     */
    protected function formFail(array $errors, array $old, string $redirectTo): never
    {
        if (Request::wantsJson()) {
            $this->json(['ok' => false, 'errors' => array_values($errors), 'old' => $old], 422);
        }
        foreach ($errors as $error) Session::flash('error', $error);
        if ($old !== []) Session::flashOld($old);
        redirect($redirectTo);
    }

    /**
     * Завершение с переходом: модалка получает адрес в JSON и переходит сама
     * (flash-сообщение доживёт до следующей страницы), без JS — обычный редирект.
     */
    protected function formRedirect(string $path, bool $ok = true): never
    {
        if (Request::wantsJson()) {
            $this->json(['ok' => $ok, 'redirect' => url($path)]);
        }
        redirect($path);
    }

    /**
     * Уведомление по форме: модалка показывает сообщение сама (при $switch —
     * в другом окне, например «регистрация → активация»); без JS — flash + редирект.
     */
    protected function formNotice(string $message, bool $ok, string $redirectTo, array $old = [], string $switch = ''): never
    {
        if (Request::wantsJson()) {
            $payload = ['ok' => $ok, 'message' => $message, 'old' => $old];
            if ($switch !== '') $payload['switch'] = $switch;
            $this->json($payload);
        }
        Session::flash($ok ? 'success' : 'error', $message);
        if ($old !== []) Session::flashOld($old);
        redirect($redirectTo);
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

    /**
     * Ограничение частоты: при превышении — сообщение и редирект;
     * для запроса из модального окна — JSON 429 (окно покажет ошибку само).
     */
    protected function throttle(string $action, int $limit, int $window, string $redirectTo, string $id = ''): void
    {
        $result = RateLimiter::attempt($action, $limit, $window, $id);
        if ($result['allowed']) return;

        $retry = (int)$result['retry'];
        $wait = $retry >= 60 ? (int)ceil($retry / 60) . ' мин.' : $retry . ' сек.';
        $message = 'Слишком много запросов. Повторите через ' . $wait;
        if (Request::wantsJson()) {
            $this->json(['ok' => false, 'errors' => [$message]], 429);
        }
        Session::flash('error', $message);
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