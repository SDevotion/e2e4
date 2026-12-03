<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Session;
use App\Models\Reads;
use App\Models\User;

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
            Session::flash('error', 'Заполните все поля.');
            Session::flashOld(['username' => $username]);
            redirect('/login');
        }

        $user = User::findByName($username);
        if (!$user || !password_verify($password, $user['password_hash'])) {
            Session::flash('error', 'Неверное имя пользователя или пароль.');
            Session::flashOld(['username' => $username]);
            redirect('/login');
        }

        if (!empty($user['is_blocked'])) {
            Session::flash('error', 'Аккаунт заблокирован администрацией.');
            redirect('/login');
        }

        RateLimiter::clear('login');
        Auth::login($user);
        Session::flash('success', 'С возвращением, ' . $user['username'] . '!');
        $intended = (string)Session::get('intended', '/');
        Session::forget('intended');
        redirect($intended);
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
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld(['username' => $username, 'email' => $email]);
            redirect('/register');
        }

        $user = User::create($username, $email, $password);

        // Всё, что было на форуме до регистрации, для новичка уже прочитано:
        // непрочитанными считаются только сообщения, появившиеся после регистрации
        Reads::markAll((int)$user['id']);

        Auth::login($user);
        Session::flash('success', 'Добро пожаловать, ' . $user['username'] . '! Аккаунт создан.');
        redirect('/');
    }

    public function logout(): void
    {
        Auth::logout();
        Session::flash('success', 'Вы вышли из аккаунта.');
        redirect('/');
    }
}