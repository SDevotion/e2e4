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
use App\Models\Settings;
use App\Models\User;

/**
 * Активация аккаунта по e-mail: после регистрации уходит письмо со ссылкой,
 * переход по ссылке активирует аккаунт и выполняет вход.
 * Повторная отправка письма — в модальном окне активации (страница /activate
 * открывает его сразу): контроллер отвечает JSON-уведомлением, JS обязателен.
 *
 * v3.8: письмо ставится в очередь (Mailer::queue) — SMTP не блокирует запрос.
 */
final class ActivationController extends Controller
{
    public function form(): void
    {
        if (Auth::check()) redirect('/');
        $this->view('auth/activate', ['title' => 'Активация аккаунта']);
    }

    public function resend(): void
    {
        if (Auth::check()) redirect('/');
        $this->throttle('activation.resend', 3, 3600, '/activate');

        $email = trim(Request::input('email'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->formFail(['Некорректный e-mail.'], ['email' => $email]);
        }

        $settings = Settings::mail();
        if (!Settings::mailReady($settings)) {
            $this->formFail(['Отправка писем временно недоступна: почтовый сервер не настроен администрацией.']);
        }

        $user = User::findByEmail($email);
        if ($user && empty($user['is_blocked']) && !User::isActivated($user)) {
            // Дополнительный лимит на конкретный ящик — против спама в чужой ящик
            $limit = RateLimiter::attempt('activation.email', 2, 3600, mb_strtolower($email));
            if ($limit['allowed']) {
                self::sendLetter($user, $settings);
            }
        }

        // Одинаковый ответ в любом случае — без перебора зарегистрированных адресов
        $this->formNotice('Если этот e-mail зарегистрирован и ждёт активации, мы отправили письмо со ссылкой. Ссылка действует ' . Settings::activationTtlText() . '. Не забудьте проверить папку «Спам».', true);
    }

    public function activate(string $token): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            Session::flash('error', 'Ссылка недействительна. Запросите письмо активации заново.');
            redirect('/activate');
        }
        $this->throttle('activation.perform', 10, 900, '/activate');

        $user = EmailVerification::consume($token);
        if (!$user) {
            Session::flash('error', 'Ссылка недействительна или устарела. Запросите письмо активации заново.');
            redirect('/activate');
        }

        if (User::isActivated($user)) {
            Session::flash('success', 'Аккаунт уже активирован. Войдите с вашим паролем.');
            redirect('/login');
        }

        $updated = User::setActivated((int)$user['id'], true);
        RateLimiter::clear('login');

        if (Auth::check()) {
            // Ссылку могли открыть в чужой активной сессии — не подменяем её
            Session::flash('success', 'Аккаунт ' . $user['username'] . ' активирован. Войдите с вашим паролем.');
            redirect('/login');
        }

        Auth::login($updated);
        Session::flash('success', 'Аккаунт активирован. Добро пожаловать, ' . $user['username'] . '!');
        redirect('/');
    }

    /** Выдача токена и постановка письма в очередь. Вызывается при регистрации и повторной отправке */
    public static function sendLetter(array $user, array $settings): array
    {
        $token = EmailVerification::issue((int)$user['id']);
        $link = self::absoluteUrl('/activate/' . $token, $settings);
        if ($link === null) {
            error_log('[activation] site_url не настроен — письмо активации не отправлено (защита от подмены Host).');
            return ['ok' => false, 'error' => 'site_url не настроен'];
        }
        $result = Mailer::queue(
            $settings,
            (string)$user['email'],
            'Активация аккаунта — Форум',
            self::letter((string)$user['username'], $link, $settings)
        );
        if (!$result['ok']) error_log('[activation] mail queue: ' . $result['error']);
        return $result;
    }

    private static function letter(string $username, string $link, array $settings): string
    {
        $sign = trim((string)($settings['from_name'] ?? '')) ?: 'Форум';
        return "Здравствуйте, {$username}!\n\n"
            . "Вы зарегистрировались на форуме. Чтобы активировать аккаунт, перейдите по ссылке:\n{$link}\n\n"
            . 'Ссылка действует ' . Settings::activationTtlText() . " и может быть использована только один раз.\n\n"
            . "Если вы не регистрировались на форуме, просто проигнорируйте это письмо — аккаунт не будет активирован.\n\n"
            . "--\n{$sign}";
    }
}