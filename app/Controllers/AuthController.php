<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\RateLimiter;
use App\Core\RememberMe;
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
 *
 * Лимиты входа (IP и IP+аккаунт) считаются ТОЛЬКО по неудачам: проверка
 * status() до bcrypt, инкремент hit() после. Успешные входы квоту не съедают
 * (NAT-офисы не запираются) и IP-счётчик не сбрасывают: прежний clear('login')
 * после успеха позволял атакующему с одним валидным аккаунтом обнулять IP-лимит
 * и продолжать перебор чужих паролей. Сброс IP-лимита после активации/сброса
 * пароля (владение e-mail доказано) остаётся в соответствующих контроллерах.
 *
 * Тайминг-оракул: для несуществующего имени password_verify выполняется по
 * фиктивному bcrypt-хэшу той же стоимости — время ответа не выдаёт наличие
 * аккаунта.
 */
final class AuthController extends Controller
{
    /** Лимиты входа: по IP (защита bcrypt) и по IP+аккаунту (защита от подбора). */
    private const IP_LIMIT       = 5;
    private const IP_WINDOW      = 900;
    private const ACCOUNT_LIMIT  = 10;
    private const ACCOUNT_WINDOW = 900;

    /** Порог глобального счётчика неудач по имени: только сигнал в журнал, не блок. */
    private const ACCOUNT_ALERT  = 50;

    /** Ленивый CSRF-токен модалок: щедрый лимит на IP против размножения гостевых сессий. */
    private const CSRF_LIMIT  = 60;
    private const CSRF_WINDOW = 60;

    /**
     * Фиктивный хэш для password_verify при несуществующем имени. Это реальный
     * bcrypt-хэш случайной неизвестной строки, стоимость 10 = PASSWORD_DEFAULT.
     * Проверка всегда выполняется полностью: без неё ответ для неизвестного
     * имени был бы заметно быстрее (оракул существования аккаунта).
     * При смене алгоритма/стоимости PASSWORD_DEFAULT — перегенерировать.
     */
    private const DUMMY_HASH = '$2a$10$YYnAIUl0mwQ6ryI3zskFS.Ap81Apev0VlsDOBOXO9yox4MrXDXhNC';

    public function loginForm(): void
    {
        if (Auth::check()) redirect('/');
        $this->view('auth/login', ['title' => 'Вход']);
    }

    public function login(): void
    {
        // bcrypt дорогой по CPU: IP-лимит остаётся первым и до проверки пароля.
        // Считаем только неудачи (hit ниже) — успешные входы квоту не трогают.
        $ipState = RateLimiter::status('login', self::IP_LIMIT);
        if ($ipState['blocked']) {
            $this->throttleDeny((int)$ipState['retry'], '/login');
        }

        $username = trim(Request::input('username'));
        $password = Request::input('password');

        if ($username === '' || $password === '') {
            $this->formFail(['Заполните все поля.'], ['username' => $username]);
        }

        // Ключ — IP + имя, а не имя отдельно (H-3): чужие неудачи больше не
        // запирают аккаунт владельцу (lockout-DoS). Проверяем ДО password_verify
        // (защита CPU от ботнета), а растёт счётчик ТОЛЬКО по неудачам —
        // успешные входы квоту не съедают. Несуществующие имена считаются
        // так же, как настоящие: лимит нельзя обойти перебором имён.
        $account = self::accountKey($username);
        $state = RateLimiter::status('login.account', self::ACCOUNT_LIMIT, $account);
        if ($state['blocked']) {
            $this->throttleDeny((int)$state['retry'], '/login');
        }

        $user = User::findByName($username);
        // Проверка ВСЕГДА выполняется (фиктивный хэш для неизвестного имени) —
        // порядок важен: сначала verify, потом проверка существования.
        $hash  = $user !== null ? (string)$user['password_hash'] : self::DUMMY_HASH;
        $valid = password_verify($password, $hash);
        if ($user === null || !$valid) {
            RateLimiter::hit('login', self::IP_WINDOW);
            RateLimiter::hit('login.account', self::ACCOUNT_WINDOW, $account);
            self::noteAccountFailure($username);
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

        // IP-счётчик НЕ сбрасываем (см. шапку класса): сброс по успеху давал
        // обход лимита через собственный валидный аккаунт. Аккаунтный ключ
        // сбрасывать безопасно — он привязан к IP+имени, владелец доказан.
        RateLimiter::clear('login.account', $account);
        Auth::login($user);
        // «Запомнить меня»: постоянная cookie поверх сессионного входа.
        if (Request::input('remember') === '1') {
            RememberMe::issue((int)$user['id']);
        }
        Session::flash('success', 'С возвращением, ' . $user['username'] . '!');
        $this->formRedirect($this->successTarget());
    }

    /** Ключ аккаунтного лимита входа: IP + имя в нижнем регистре (H-3). */
    private static function accountKey(string $username): string
    {
        return RateLimiter::clientIp() . '|' . mb_strtolower(trim($username));
    }

    /**
     * Глобальный счётчик неудач по имени — телеметрия распределённого подбора.
     * Ничего не блокирует (иначе вернулся бы lockout-DoS), но пишет в журнал
     * сигнал «по аккаунту стучатся с разных адресов»: остаточный риск после
     * отказа от блокировки по имени — подбор, ограниченный только IP-лимитом.
     */
    private static function noteAccountFailure(string $username): void
    {
        $total = RateLimiter::hit('login.account.global', self::ACCOUNT_WINDOW, mb_strtolower($username));
        if ($total !== self::ACCOUNT_ALERT) return;

        $safe = (string)preg_replace('/[\x00-\x1F\x7F]/', '', $username);
        error_log('[forum] login: ' . self::ACCOUNT_ALERT . ' неудач по аккаунту "' . $safe
            . '" за окно — вероятен распределённый подбор (лимит на адрес: '
            . self::IP_LIMIT . '/' . self::IP_WINDOW . 'с)');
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

        // UNIQUE-гонка: между проверками выше и INSERT параллельная регистрация
        // могла занять имя/e-mail. User::create превращает нарушение UNIQUE в
        // RuntimeException — показываем ошибку формы, а не отдаём 500.
        try {
            $user = User::create($username, $email, $password, !$requireActivation);
        } catch (\RuntimeException $e) {
            $errors = [];
            if (User::findByName($username)) $errors[] = 'Это имя уже занято.';
            if (User::findByEmail($email))   $errors[] = 'Этот e-mail уже зарегистрирован.';
            if ($errors === [])              $errors[] = 'Это имя или e-mail уже заняты.';
            $this->formFail($errors, ['username' => $username, 'email' => $email]);
            return;
        }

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
     *
     * Каждый запрос без токена создаёт гостевую сессию (строку в sessions):
     * без лимита эндпоинт — дешёвый способ раздувать БД. 60/мин на IP щедро
     * для нормального использования; ui.js переживает 429 и повторит запрос
     * при следующем открытии окна.
     */
    public function csrf(): void
    {
        $limit = RateLimiter::attempt('auth.csrf', self::CSRF_LIMIT, self::CSRF_WINDOW);
        if (!$limit['allowed']) {
            $this->json(['ok' => false, 'errors' => ['Слишком много запросов. Повторите через ' . (int)$limit['retry'] . ' сек.']], 429);
        }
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