<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Session;
use App\Models\Reads;
use App\Models\Settings;
use App\Models\User;

/**
 * Вход и регистрация.
 *
 * Основные формы живут в модальных окнах (partials/auth/modals.php, ui.js):
 * запрос уходит fetch'ем с X-Requested-With, ошибки возвращаются JSON'ом
 * и показываются в окне, успех — переход по адресу из ответа.
 * Страницы /login и /register остались запасным путём без JS: обычная
 * отправка формы работает по-прежнему через flash + редирект.
 */
final class AuthController extends Controller
{
    public function loginForm(): void
    {
        if (Auth::check()) redirect('/');
        $this->view('auth/login', ['title' => 'Вход']);
    }

    public function login(): void
    {
        // bcrypt дорогой по CPU: без лимита брутфорс сжигает суточную квоту
        $this->throttle('login', 5, 900, '/login');

        $username = trim(Request::input('username'));
        $password = Request::input('password');

        if ($username === '' || $password === '') {
            $this->authFail(['Заполните все поля.'], ['username' => $username], '/login');
        }

        $user = User::findByName($username);
        if (!$user || !password_verify($password, $user['password_hash'])) {
            $this->authFail(['Неверное имя пользователя или пароль.'], ['username' => $username], '/login');
        }

        if (!empty($user['is_blocked'])) {
            $this->authFail(['Аккаунт заблокирован администрацией.'], [], '/login');
        }

        if (!User::isActivated($user)) {
            // Пароль верный — это владелец аккаунта, можно подсказать его e-mail
            Session::flash('error', 'Аккаунт не активирован. Перейдите по ссылке из письма или запросите новое письмо активации.');
            Session::flashOld(['email' => (string)$user['email']]);
            $this->authRedirect('/activate', false);
        }

        RateLimiter::clear('login');
        Auth::login($user);
        Session::flash('success', 'С возвращением, ' . $user['username'] . '!');
        $this->authRedirect($this->successTarget());
    }

    public function registerForm(): void
    {
        if (Auth::check()) redirect('/');
        $this->view('auth/register', ['title' => 'Регистрация', 'mailReady' => Settings::mailReady()]);
    }

    public function register(): void
    {
        $this->throttle('register', 3, 3600, '/register');

        $username = trim(Request::input('username'));
        $email    = trim(Request::input('email'));
        $password = Request::input('password');
        $confirm  = Request::input('password_confirm');

        $errors = [];
        if (!preg_match('/^[a-zA-Zа-яА-ЯёЁ0-9_]{3,20}$/u', $username)) {
            $errors[] = 'Имя: 3–20 символов, буквы, цифры и подчёркивание.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Некорректный e-mail.';
        if (mb_strlen($password) < 6)                   $errors[] = 'Пароль: минимум 6 символов.';
        if ($password !== $confirm)                     $errors[] = 'Пароли не совпадают.';
        if (!$errors && User::findByName($username))    $errors[] = 'Это имя уже занято.';
        if (!$errors && User::findByEmail($email))      $errors[] = 'Этот e-mail уже зарегистрирован.';

        if ($errors) {
            $this->authFail($errors, ['username' => $username, 'email' => $email], '/register');
        }

        // Активация по e-mail обязательна, только когда почта реально настроена,
        // иначе форум без SMTP стал бы недоступен для новых пользователей
        $settings = Settings::mail();
        $requireActivation = Settings::mailReady($settings);

        $user = User::create($username, $email, $password, !$requireActivation);

        // Всё, что было на форуме до регистрации, для новичка уже прочитано:
        // непрочитанными считаются только сообщения, появившиеся после регистрации
        Reads::markAll((int)$user['id']);

        if (!$requireActivation) {
            Auth::login($user);
            Session::flash('success', 'Добро пожаловать, ' . $user['username'] . '! Аккаунт создан.');
            $this->authRedirect($this->successTarget());
        }

        $result = ActivationController::sendLetter($user, $settings);
        if ($result['ok']) {
            Session::flash('success', 'Аккаунт создан! Мы отправили на ' . $user['email'] . ' письмо со ссылкой активации. Ссылка действует 3 дня. Не забудьте проверить папку «Спам».');
        } else {
            Session::flash('error', 'Аккаунт создан, но письмо отправить не удалось. Запросите письмо активации повторно чуть позже или обратитесь к администрации.');
        }
        Session::flashOld(['email' => $email]);
        $this->authRedirect('/activate');
    }

    public function logout(): void
    {
        Auth::logout();
        Session::flash('success', 'Вы вышли из аккаунта.');
        redirect('/');
    }

    /**
     * CSRF-токен для модальных окон входа/регистрации.
     * Гостевые страницы отдаются из micro-cache без сессии и Set-Cookie,
     * поэтому в разметке модалок токена нет — ui.js запрашивает его здесь
     * при первом открытии окна и подставляет в скрытые поля форм.
     */
    public function csrf(): void
    {
        $this->json(['token' => Session::csrfToken()]);
    }

    /**
     * Ошибка формы: запрос из модалки получает JSON (окно покажет ошибки
     * и старые значения само), обычная отправка — flash + редирект на страницу.
     * Пароли в old не попадают никогда.
     */
    private function authFail(array $errors, array $old, string $redirectTo): never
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
    private function authRedirect(string $path, bool $ok = true): never
    {
        if (Request::wantsJson()) {
            $this->json(['ok' => $ok, 'redirect' => url($path)]);
        }
        redirect($path);
    }

    /**
     * Куда вернуть после входа/регистрации: сохранённый intended → страница,
     * с которой открыли модалку (поле return) → главная. return принимается
     * только как внутренний путь: без схемы/хоста, '//' и управляющих символов.
     */
    private function successTarget(): string
    {
        $intended = (string)Session::get('intended', '');
        Session::forget('intended');
        if ($intended !== '') return $intended;

        $return = Request::input('return');
        $base = Request::basePath();
        if ($base !== '' && str_starts_with($return, $base)) {
            $return = substr($return, strlen($base));
        }
        if ($return !== '' && $return[0] === '/' && !str_starts_with($return, '//')
            && !str_contains($return, '\\') && !preg_match('/[\x00-\x1F\x7F]/', $return)) {
            return $return;
        }
        return '/';
    }
}