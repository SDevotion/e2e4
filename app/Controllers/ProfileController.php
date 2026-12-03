<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Session;
use App\Models\PasswordReset;
use App\Models\User;

final class ProfileController extends Controller
{
    /** Публичный профиль /user/{id} */
    public function show(string $id): void
    {
        $profile = User::find((int)$id);
        if (!$profile) $this->abort(404, 'Пользователь не найден.');

        $this->view('profile/show', [
            'title'       => 'Профиль: ' . $profile['username'],
            'profile'     => $profile,
            'canSeeEmail' => auth_id() === (int)$profile['id'] || can('admin.users'),
        ]);
    }

    /** Свои настройки /profile */
    public function edit(): void
    {
        $this->requireAuth();
        $this->view('profile/edit', ['title' => 'Мой профиль', 'user' => Auth::user()]);
    }

    public function update(): void
    {
        $this->requireAuth();
        $this->throttle('profile.update', 10, 300, '/profile', (string)Auth::id());
        $user = Auth::user();

        $email    = trim(Request::input('email'));
        $location = trim(Request::input('location'));
        $website  = trim(Request::input('website'));
        $about    = trim(Request::input('about'));

        $errors = [];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Некорректный e-mail.';
        if (mb_strlen($location) > 100) $errors[] = 'Город: до 100 символов.';
        if (mb_strlen($about) > 500)    $errors[] = 'О себе: до 500 символов.';
        if (mb_strlen($website) > 200)  $errors[] = 'Сайт: до 200 символов.';
        if ($website !== '' && (!filter_var($website, FILTER_VALIDATE_URL) || !preg_match('~^https?://~i', $website))) {
            $errors[] = 'Сайт: корректная ссылка, начинающаяся с http:// или https://.';
        }
        if (!$errors && mb_strtolower($email) !== mb_strtolower((string)$user['email'])) {
            $exists = User::findByEmail($email);
            if ($exists && (int)$exists['id'] !== (int)$user['id']) $errors[] = 'Этот e-mail уже зарегистрирован.';
        }

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld(['email' => $email, 'location' => $location, 'website' => $website, 'about' => $about]);
            redirect('/profile');
        }

        User::updateProfile((int)$user['id'], [
            'email'    => $email,
            'location' => $location,
            'website'  => $website,
            'about'    => $about,
        ]);
        Session::flash('success', 'Профиль обновлён.');
        redirect('/profile');
    }

    public function password(): void
    {
        $this->requireAuth();
        $this->throttle('profile.password', 5, 900, '/profile', (string)Auth::id());
        $user = Auth::user();

        $current = Request::input('current_password');
        $password = Request::input('password');
        $confirm  = Request::input('password_confirm');

        $errors = [];
        if (!password_verify($current, (string)$user['password_hash'])) $errors[] = 'Текущий пароль указан неверно.';
        if (mb_strlen($password) < 6)  $errors[] = 'Новый пароль: минимум 6 символов.';
        if ($password !== $confirm)    $errors[] = 'Пароли не совпадают.';
        if (!$errors && $password === $current) $errors[] = 'Новый пароль совпадает с текущим.';

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            redirect('/profile');
        }

        $updated = User::setPassword((int)$user['id'], $password);
        PasswordReset::forgetForUser((int)$user['id']);

        // Обновляем метку текущей сессии; все остальные сессии станут недействительны
        Auth::login($updated);
        Session::flash('success', 'Пароль изменён.');
        redirect('/profile');
    }
}