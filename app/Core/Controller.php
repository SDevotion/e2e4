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
     * JSON-ответ для форм в модальных окнах.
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
     * Ошибка формы в модальном окне: JSON 422 — окно само покажет ошибки
     * и старые значения. Формы этих действий живут только в модалках
     * (JS обязателен), поэтому ответ всегда JSON.
     * Пароли в old не попадают никогда.
     */
    protected function formFail(array $errors, array $old = []): never
    {
        $this->json(['ok' => false, 'errors' => array_values($errors), 'old' => $old], 422);
    }

    /**
     * Завершение с переходом: модалка получает адрес в JSON и переходит сама
     * (flash-сообщение доживёт до следующей страницы).
     */
    protected function formRedirect(string $path, bool $ok = true): never
    {
        $this->json(['ok' => $ok, 'redirect' => url($path)]);
    }

    /**
     * Уведомление по форме: модалка показывает сообщение сама (при $switch —
     * в другом окне, например «регистрация → активация»).
     */
    protected function formNotice(string $message, bool $ok, array $old = [], string $switch = ''): never
    {
        $payload = ['ok' => $ok, 'message' => $message, 'old' => $old];
        if ($switch !== '') $payload['switch'] = $switch;
        $this->json($payload);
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
     * Обычные формы (не модалки) и GET-переходы по ссылкам из писем
     * используют ветку flash + редирект.
     */
    protected function throttle(string $action, int $limit, int $window, string $redirectTo, string $id = ''): void
    {
        $result = RateLimiter::attempt($action, $limit, $window, $id);
        if ($result['allowed']) return;

        $this->throttleDeny((int)$result['retry'], $redirectTo);
    }

    /**
     * Ответ «слишком много запросов». Общий для throttle() и для лимитов,
     * которые проверяются через RateLimiter::status() ДО дорогой операции,
     * а инкрементируются только по неудаче (вход, H-3).
     */
    protected function throttleDeny(int $retry, string $redirectTo): never
    {
        $wait = $retry >= 60 ? (int)ceil($retry / 60) . ' мин.' : $retry . ' сек.';
        $message = 'Слишком много запросов. Повторите через ' . $wait;
        if (Request::wantsJson()) {
            $this->json(['ok' => false, 'errors' => [$message]], 429);
        }
        Session::flash('error', $message);
        redirect($redirectTo);
    }

    /**
     * Абсолютная ссылка для письма — ТОЛЬКО из настроенного site_url.
     * Host запроса не используем: он подделываем (password-reset poisoning —
     * жертва получает ссылку на домен атакующего и отдаёт ему токен).
     * Без настроенного site_url ссылку не строим (null) — письмо не отправляем.
     */
    protected static function absoluteUrl(string $path, array $settings): ?string
    {
        $base = trim((string)($settings['site_url'] ?? ''));
        if ($base === '') return null;
        return rtrim($base, '/') . '/' . ltrim($path, '/');
    }
}