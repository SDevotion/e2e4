<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Mailer;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Session;
use App\Models\EmailVerification;
use App\Models\PasswordReset;
use App\Models\Settings;
use App\Models\User;

/**
 * Восстановление пароля. Формы живут в модальных окнах (partials/auth/modals.php):
 * запрос из модалки (X-Requested-With) получает JSON — уведомление показывается
 * в окне, успех — переход по адресу из ответа. Без JS — flash + редирект.
 *
 * v3.8: письмо восстановления ставится в очередь (Mailer::queue) — SMTP вне запроса.
 */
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
            $this->formFail(['Некорректный e-mail.'], ['email' => $email], '/forgot-password');
        }

        $settings = Settings::mail();
        if (!Settings::mailReady($settings)) {
            // Одинаково для всех адресов — не раскрывает, зарегистрирован ли e-mail
            $this->formFail(['Восстановление по почте временно недоступно: почтовый сервер не настроен администрацией.'], [], '/forgot-password');
        }

        $user = User::findByEmail($email);
        if ($user && empty($user['is_blocked'])) {
            // Дополнительный лимит на конкретный ящик — против спама в чужой ящик
            $limit = RateLimiter::attempt('reset.email', 2, 3600, mb_strtolower($email));
            if ($limit['allowed']) {
                $token = PasswordReset::issue((int)$user['id']);
                $link = self::absoluteUrl('/reset-password/' . $token, $settings);
                if ($link === null) {
                    error_log('[password-reset] site_url не настроен — письмо со ссылкой не отправлено (защита от подмены Host).');
                } else {
                    $result = Mailer::queue(
                        $settings,
                        (string)$user['email'],
                        'Восстановление пароля — Форум',
                        $this->letter((string)$user['username'], $link, $settings)
                    );
                    if (!$result['ok']) error_log('[password-reset] mail queue: ' . $result['error']);
                }
            }
        }

        // Одинаковый ответ в любом случае — без перебора зарегистрированных адресов
        $this->formNotice('Если этот e-mail зарегистрирован, мы отправили письмо со ссылкой. Ссылка действует 1 час. Не забудьте проверить папку «Спам».', true, '/forgot-password');
    }

    public function resetForm(string $token): void
    {
        if (Auth::check()) redirect('/profile');

        $user = PasswordReset::peek($token);
        if (!$user) {
            Session::flash('error', 'Ссылка недействительна или устарела. Запросите восстановление заново.');
            redirect('/forgot-password');
        }

        $this->view('auth/reset', [
            'title' => 'Новый пароль', 'token' => $token, 'username' => $user['username'],
            // Для модального окна сброса в каркасе (рендерится только на этой странице)
            'resetToken' => $token, 'resetUsername' => (string)$user['username'],
        ]);
    }

    public function reset(string $token): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            $this->formFail(['Ссылка недействительна. Запросите восстановление заново.'], [], '/forgot-password');
        }
        $this->throttle('reset.perform', 5, 900, '/reset-password/' . $token);

        $password = Request::input('password');
        $confirm  = Request::input('password_confirm');

        $errors = [];
        if (mb_strlen($password) < 6) $errors[] = 'Пароль: минимум 6 символов.';
        if ($password !== $confirm)   $errors[] = 'Пароли не совпадают.';
        if ($errors) {
            $this->formFail($errors, [], '/reset-password/' . $token);
        }

        $user = PasswordReset::consume($token);
        if (!$user) {
            // Модалка переключится на окно восстановления; без JS — редирект
            $this->formNotice('Ссылка недействительна или уже использована. Запросите восстановление заново.', false, '/forgot-password', [], 'forgot');
        }

        $updated = User::setPassword((int)$user['id'], $password);

        // Ссылка из письма доказывает владение e-mail:
        // если аккаунт ещё ждал активации, активируем его заодно
        $activated = !User::isActivated($user);
        if ($activated) {
            $updated = User::setActivated((int)$user['id'], true);
            EmailVerification::forgetForUser((int)$user['id']);
        }

        RateLimiter::clear('login');
        Auth::login($updated);
        Session::flash('success', $activated
            ? 'Пароль изменён, аккаунт активирован. Вы вошли.'
            : 'Пароль изменён. Вы вошли в аккаунт.');
        $this->formRedirect('/');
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
}