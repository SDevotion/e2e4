<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Gate;
use App\Core\Mailer;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Session;
use App\Models\EmailVerification;
use App\Models\Settings;
use App\Models\User;

final class AuthController extends Controller
{
    /** Лимиты входа: IP (мягкий, против перебора списков) + username (жёсткий). */
    private const LOGIN_IP_MAX      = 30;
    private const LOGIN_IP_WINDOW   = 3600;  // 30 неудач/IP/час
    private const LOGIN_USER_MAX    = 8;
    private const LOGIN_USER_WINDOW = 900;   // 8 неудач/логин/15 мин

    public function loginForm(): void
    {
        if (Auth::check()) redirect('/');
        $this->view('auth/login', ['title' => 'Вход']);
    }

    public function login(): void
    {
        if (Auth::check()) redirect('/');

        $isAjax   = Request::wantsJson();
        $username = trim((string)Request::input('username', ''));
        $password = (string)Request::input('password', '');
        $remember = Request::input('remember') === '1';
        $returnTo = Request::input('return_to', '/');

        // --- Двухуровневый троттлинг (H-2/H-3) ---
        // 1. IP-лимит: проверяется ПЕРВЫМ, до любого обращения к таблице users.
        //    Закрывает DoS на чужие аккаунты и массовый перебор по списку логинов.
        $ip = Request::ip();
        $ipResult = RateLimiter::attempt('login.ip:' . $ip, self::LOGIN_IP_MAX, self::LOGIN_IP_WINDOW);
        if (!$ipResult['allowed']) {
            $message = 'Слишком много попыток входа с этого адреса. Повторите через '
                . $this->formatRetryAfter($ipResult['retryAfter']) . '.';
            if ($isAjax) {
                http_response_code(429);
                header('Content-Type: application/json; charset=utf-8');
                header('Retry-After: ' . $ipResult['retryAfter']);
                echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
                exit;
            }
            Session::flash('error', $message);
            redirect('/login');
        }

        // 2. Username-лимит: проверяется ВТОРЫМ, но ДО сверки пароля.
        //    Закрывает целевой перебор конкретного аккаунта.
        $userKey = 'login.user:' . mb_strtolower($username);
        $userResult = RateLimiter::attempt($userKey, self::LOGIN_USER_MAX, self::LOGIN_USER_WINDOW);
        if (!$userResult['allowed']) {
            $message = 'Слишком много попыток входа. Повторите через '
                . $this->formatRetryAfter($userResult['retryAfter']) . '.';
            if ($isAjax) {
                http_response_code(429);
                header('Content-Type: application/json; charset=utf-8');
                header('Retry-After: ' . $userResult['retryAfter']);
                echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
                exit;
            }
            Session::flash('error', $message);
            redirect('/login');
        }

        // --- Только теперь проверяем учётные данные ---
        $user = User::findByUsername($username);
        if ($user === null || !password_verify($password, (string)$user['password_hash'])) {
            $message = 'Неверное имя пользователя или пароль.';
            if ($isAjax) {
                http_response_code(422);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
                exit;
            }
            Session::flash('error', $message);
            Session::flashOld(['username' => $username]);
            redirect('/login');
        }

        // Успешный вход — сбрасываем оба лимита
        RateLimiter::clear('login.ip:' . $ip);
        RateLimiter::clear($userKey);

        if (!empty($user['is_blocked'])) {
            $message = 'Аккаунт заблокирован администрацией.';
            if ($isAjax) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
                exit;
            }
            Session::flash('error', $message);
            redirect('/login');
        }

        // Требуется активация?
        if (Settings::registrationRequiresActivation() && empty($user['activated_at'])) {
            $message = 'Подтвердите адрес электронной почты перед входом.';
            if ($isAjax) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'error'    => $message,
                    'activate' => true,
                    'email'    => $user['email'],
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
            Session::flash('error', $message);
            redirect('/login');
        }

        // Смена первичного пароля ещё не выполнена?
        if (!empty($user['must_change_password'])) {
            $message = 'Для безопасности необходимо сменить временный пароль.';
            if ($isAjax) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'error'       => $message,
                    'must_change' => true,
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
            Session::flash('error', $message);
            redirect('/login');
        }

        Auth::login((int)$user['id'], $remember);
        Session::regenerateId();

        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok'       => true,
                'redirect' => $this->safeReturn($returnTo),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        redirect($this->safeReturn($returnTo));
    }

    public function registerForm(): void
    {
        if (Auth::check()) redirect('/');
        $method = Settings::registrationMethod();
        $this->view('auth/register', [
            'title'             => 'Регистрация',
            'method'            => $method,
            'requiresActivation' => $method === 'full',
        ]);
    }

    public function register(): void
    {
        if (Auth::check()) redirect('/');

        $isAjax = Request::wantsJson();
        $method = Settings::registrationMethod();

        $username = trim((string)Request::input('username', ''));
        $email    = trim(mb_strtolower((string)Request::input('email', '')));
        $password = (string)Request::input('password', '');
        $confirm  = (string)Request::input('password_confirmation', '');
        $returnTo = Request::input('return_to', '/');

        $errors = [];
        if (mb_strlen($username) < 2 || mb_strlen($username) > 30) {
            $errors[] = 'Имя пользователя: от 2 до 30 символов.';
        }
        if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $username)) {
            $errors[] = 'Имя пользователя: только латинские буквы, цифры, дефис и подчёркивание.';
        }
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Укажите корректный адрес электронной почты.';
        }
        if (Settings::isBlockedEmailDomain($email)) {
            $errors[] = 'Регистрация с этим почтовым доменом запрещена.';
        }
        if (mb_strlen($password) < 6) {
            $errors[] = 'Пароль: минимум 6 символов.';
        }
        if ($password !== $confirm) {
            $errors[] = 'Пароли не совпадают.';
        }
        if (User::findByUsername($username) !== null) {
            $errors[] = 'Это имя пользователя уже занято.';
        }
        if (User::findByEmail($email) !== null) {
            $errors[] = 'Этот адрес электронной почты уже зарегистрирован.';
        }

        if ($errors) {
            if ($isAjax) {
                http_response_code(422);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['errors' => $errors], JSON_UNESCAPED_UNICODE);
                exit;
            }
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld(['username' => $username, 'email' => $email]);
            redirect('/register');
        }

        $requiresActivation = $method === 'full' && Settings::mailReady();
        $userId = User::create($username, $email, $password, !$requiresActivation);

        if ($requiresActivation) {
            $token = EmailVerification::create($userId);
            Mailer::queueActivation($email, $username, $token);

            if ($isAjax) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'ok'       => true,
                    'activate' => true,
                    'message'  => 'Письмо для подтверждения отправлено на ' . $email . '.',
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
            Session::flash('success', 'Письмо для подтверждения отправлено на ' . $email . '.');
            redirect('/login');
        }

        // Упрощённая регистрация: сразу вход
        Auth::login($userId);
        Session::regenerateId();

        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok'       => true,
                'redirect' => $this->safeReturn($returnTo),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        Session::flash('success', 'Добро пожаловать, ' . e($username) . '! Аккаунт создан.');
        redirect($this->safeReturn($returnTo));
    }

    public function logout(): void
    {
        Auth::logout();
        Session::destroy();
        redirect('/');
    }

    /** CSRF-токен для модальных окон на гостевых страницах (кэшируются без сессии). */
    public function csrf(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['token' => Session::csrfToken()], JSON_UNESCAPED_UNICODE);
        exit;
    }

    private function safeReturn(string $path): string
    {
        if ($path === '' || $path[0] !== '/') return '/';
        if (preg_match('#^/[a-zA-Z0-9/_\-\.%]*$#', $path) !== 1) return '/';
        return $path;
    }

    /** Человекочитаемый формат оставшегося времени блокировки. */
    private function formatRetryAfter(int $seconds): string
    {
        if ($seconds <= 0) return 'несколько секунд';
        if ($seconds < 60) return $seconds . ' сек.';
        $minutes = (int)ceil($seconds / 60);
        return $minutes . ' мин.';
    }
}