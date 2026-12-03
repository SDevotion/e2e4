<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Mailer;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Session;
use App\Models\PasswordReset;
use App\Models\Settings;
use App\Models\User;

final class PasswordResetController extends Controller
{
    public function requestForm(): void
    {
        if (Auth::check()) redirect('/profile');
        $this->view('auth/forgot', ['title' => 'Восстановление пароля']);
    }

    public function sendLink(): void
    {
        $this->throttle('reset.request', 3, 3600, '/forgot-password');

        $email = trim(Request::input('email'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Session::flash('error', 'Некорректный e-mail.');
            Session::flashOld(['email' => $email]);
            redirect('/forgot-password');
        }

        $settings = Settings::mail();
        if (!Settings::mailReady($settings)) {
            // Одинаково для всех адресов — не раскрывает, зарегистрирован ли e-mail
            Session::flash('error', 'Восстановление по почте временно недоступно: почтовый сервер не настроен администрацией.');
            redirect('/forgot-password');
        }

        $user = User::findByEmail($email);
        if ($user && empty($user['is_blocked'])) {
            // Дополнительный лимит на конкретный ящик — против спама в чужой ящик
            $limit = RateLimiter::attempt('reset.email', 2, 3600, mb_strtolower($email));
            if ($limit['allowed']) {
                $token = PasswordReset::issue((int)$user['id']);
                $link = $this->absoluteUrl('/reset-password/' . $token, $settings);
                $result = Mailer::send(
                    $settings,
                    (string)$user['email'],
                    'Восстановление пароля — Форум',
                    $this->letter((string)$user['username'], $link, $settings)
                );
                if (!$result['ok']) error_log('[password-reset] SMTP: ' . $result['error']);
            }
        }

        // Одинаковый ответ в любом случае — без перебора зарегистрированных адресов
        Session::flash('success', 'Если этот e-mail зарегистрирован, мы отправили письмо со ссылкой. Ссылка действует 1 час. Не забудьте проверить папку «Спам».');
        redirect('/forgot-password');
    }

    public function resetForm(string $token): void
    {
        if (Auth::check()) redirect('/profile');

        $user = PasswordReset::peek($token);
        if (!$user) {
            Session::flash('error', 'Ссылка недействительна или устарела. Запросите восстановление заново.');
            redirect('/forgot-password');
        }

        $this->view('auth/reset', ['title' => 'Новый пароль', 'token' => $token, 'username' => $user['username']]);
    }

    public function reset(string $token): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            Session::flash('error', 'Ссылка недействительна. Запросите восстановление заново.');
            redirect('/forgot-password');
        }
        $this->throttle('reset.perform', 5, 900, '/reset-password/' . $token);

        $password = Request::input('password');
        $confirm  = Request::input('password_confirm');

        $errors = [];
        if (mb_strlen($password) < 6) $errors[] = 'Пароль: минимум 6 символов.';
        if ($password !== $confirm)   $errors[] = 'Пароли не совпадают.';
        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            redirect('/reset-password/' . $token);
        }

        $user = PasswordReset::consume($token);
        if (!$user) {
            Session::flash('error', 'Ссылка недействительна или уже использована. Запросите восстановление заново.');
            redirect('/forgot-password');
        }

        $updated = User::setPassword((int)$user['id'], $password);
        RateLimiter::clear('login');
        Auth::login($updated);
        Session::flash('success', 'Пароль изменён. Вы вошли в аккаунт.');
        redirect('/');
    }

    private function letter(string $username, string $link, array $settings): string
    {
        $sign = trim((string)($settings['from_name'] ?? '')) ?: 'Форум';
        return "Здравствуйте, {$username}!\n\n"
            . "Для вашего аккаунта запрошено восстановление пароля на форуме.\n\n"
            . "Чтобы задать новый пароль, перейдите по ссылке:\n{$link}\n\n"
            . "Ссылка действует 1 час и может быть использована только один раз.\n\n"
            . "Если вы не запрашивали восстановление, просто проигнорируйте это письмо — пароль останется прежним.\n\n"
            . "--\n{$sign}";
    }

    /** Абсолютная ссылка для письма: site_url из настроек почты либо автоопределение */
    private function absoluteUrl(string $path, array $settings): string
    {
        $base = trim((string)($settings['site_url'] ?? ''));
        if ($base !== '') return rtrim($base, '/') . '/' . ltrim($path, '/');

        $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        return ($https ? 'https://' : 'http://') . $host . url($path);
    }
}