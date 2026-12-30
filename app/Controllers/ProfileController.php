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
    private const ENCODING_ERROR = 'Текст содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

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

        // Имя и e-mail из формы не принимаются: они неизменяемы.
        $location = trim(Request::postText('location'));
        $website  = trim(Request::postText('website'));
        $about    = trim(Request::postText('about'));

        // Раньше невалидный UTF-8 в этих полях обнулял файл пользователя
        if (Request::invalidText() !== []) {
            Session::flash('error', self::ENCODING_ERROR);
            Session::flashOld(['location' => $location, 'website' => $website, 'about' => $about]);
            redirect('/profile');
        }

        $errors = [];
        if (mb_strlen($location) > 100) $errors[] = 'Город: до 100 символов.';
        if (mb_strlen($about) > 500)    $errors[] = 'О себе: до 500 символов.';
        if (mb_strlen($website) > 200)  $errors[] = 'Сайт: до 200 символов.';
        if ($website !== '' && (!filter_var($website, FILTER_VALIDATE_URL) || !preg_match('~^https?://~i', $website))) {
            $errors[] = 'Сайт: корректная ссылка, начинающаяся с http:// или https://.';
        }

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld(['location' => $location, 'website' => $website, 'about' => $about]);
            redirect('/profile');
        }

        User::updateProfile((int)Auth::id(), [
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

        // Пароли читаются сырыми и только из POST: они хэшируются и в JSON
        // не попадают; query не должен подменять поля формы мутации.
        $current = Request::post('current_password');
        $password = Request::post('password');
        $confirm  = Request::post('password_confirm');

        $errors = [];
        if (!password_verify($current, (string)$user['password_hash'])) $errors[] = 'Текущий пароль указан неверно.';
        foreach (\App\Models\Settings::passwordLengthErrors($password, 'Новый пароль') as $error) $errors[] = $error;
        if ($password !== $confirm)    $errors[] = 'Пароли не совпадают.';
        if (!$errors && $password === $current) $errors[] = 'Новый пароль совпадает с текущим.';

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            redirect('/profile');
        }

        $updated = User::setPassword((int)$user['id'], $password);
        PasswordReset::forgetForUser((int)$user['id']);

        Auth::login($updated);
        Session::flash('success', 'Пароль изменён.');
        redirect('/profile');
    }
}