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
 * Формы живут только в модальных окнах (partials/auth/modals.php, ui.js):
 * запрос уходит fetch'ем с X-Requested-With, ошибки возвращаются JSON'ом
 * и показываются в окне, успех — переход по адресу из ответа. Вход
 * неактивированного аккаунта и регистрация с почтовой активацией
 * переключают на окно активации (switch). Страницы /login и /register —
 * точки входа: ui.js открывает на них окно сразу (JS обязателен).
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
            $this->formFail(['Заполните все поля.'], ['username' => $username]);
        }

        // Лимит на конкретный аккаунт: IP-лимит обходится распределённым ботнетом,
        // а этот — нет. Считаем по имени ДО проверки пароля и для несуществующих
        // имён тоже, чтобы лимит нельзя было обойти перебором имён.
        $this->throttle('login.account', 10, 900, '/login', mb_strtolower($username));

        $user = User::findByName($username);
        if (!$user || !password_verify($password, $user['password_hash'])) {
            $this->formFail(['Неверное имя пользователя или пароль.'], ['username' => $username]);
        }

        if (!empty($user['is_blocked'])) {
            $this->formFail(['Аккаунт заблокирован администрацией.']);
        }

        if (!User::isActivated($user)) {
            // Пароль верный — это владелец аккаунта, можно подсказать его e-mail.
            // Модалка переключится на окно активации.
            $this->formNotice(
                'Аккаунт не активирован. Перейдите по ссылке из письма или запросите новое письмо активации.',
                false,
                ['email' => (string)$user['email']],
                'activate'
            );
        }

        RateLimiter::clear('login');
        RateLimiter::clear('login.account', mb_strtolower($username));
        Auth::login($user);
        Session::flash('success', 'С возвращением, ' . $user['username'] . '!');
        $this->formRedirect($this->successTarget());
    }

    public function registerForm(): void
    {
        if (Auth::check()) redirect('/');
        $this->view('auth/register', ['title' => 'Регистрация']);
    }

    public function register(): void
    {
        $this->throttle('register', 3, 3600, '/register');

        $username = trim(Request::input('username'));
        $email    = trim(Request::input('email'));
        $password = Request::input('password');
        $confirm  = Request::input('password_confirm');

        $params = Settings::registrationParams();
        $errors = [];
        if (!preg_match(Settings::usernamePattern($params), $username)) {
            $errors[] = 'Имя: ' . Settings::usernameRuleText($params) . '.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Некорректный e-mail.';
        foreach (Settings::passwordLengthErrors($password) as $error) $errors[] = $error;
        if ($password !== $confirm)                     $errors[] = 'Пароли не совпадают.';
        if (!$errors && Settings::isBlockedEmailDomain($email)) $errors[] = 'Регистрация с этого почтового домена запрещена.';
        if (!$errors && User::findByName($username))    $errors[] = 'Это имя уже занято.';
        if (!$errors && User::findByEmail($email))      $errors[] = 'Этот e-mail уже зарегистрирован.';

        if ($errors) {
            $this->formFail($errors, ['username' => $username, 'email' => $email]);
        }

        // Метод регистрации из настроек: полноценный требует активации по e-mail
        // и возможен только при готовой почте; иначе — упрощённый (доступ сразу).
        $settings = Settings::mail();
        $requireActivation = Settings::registrationRequiresActivation();

        $user = User::create($username, $email, $password, !$requireActivation);

        // Всё, что было на форуме до регистрации, для новичка уже прочитано:
        // непрочитанными считаются только сообщения, появившиеся после регистрации
        Reads::markAll((int)$user['id']);

        if (!$requireActivation) {
            Auth::login($user);
            Session::flash('success', 'Добро пожаловать, ' . $user['username'] . '! Аккаунт создан.');
            $this->formRedirect($this->successTarget());
        }

        $result = ActivationController::sendLetter($user, $settings);
        if ($result['ok']) {
            $message = 'Аккаунт создан! Мы отправили на ' . $user['email'] . ' письмо со ссылкой активации. Ссылка действует ' . Settings::activationTtlText() . '. Не забудьте проверить папку «Спам».';
            $ok = true;
        } else {
            $message = 'Аккаунт создан, но письмо отправить не удалось. Запросите письмо активации повторно чуть позже или обратитесь к администрации.';
            $ok = false;
        }
        // Модалка переключится на окно активации с подставленным e-mail.
        $this->formNotice($message, $ok, ['email' => $email], 'activate');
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
     * при первом открытии окна и подставляет в скрытые поля всех форм.
     */
    public function csrf(): void
    {
        $this->json(['token' => Session::csrfToken()]);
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