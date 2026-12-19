<?php
declare(strict_types=1);

use App\Core\Gate;
use App\Models\EmailVerification;
use App\Models\ModerationLog;
use App\Models\Settings;
use App\Models\User;

/**
 * «Параметры регистрации»: разрешённые символы и длина имени, длина пароля,
 * срок действия ссылки активации. Отдельная группа settings (regparams);
 * метод/домены (registration) не затрагиваются.
 *
 * Переиспользует хелперы соседних кейсов: authRequest()/mailReadySettings()
 * (authmodals.php), adminDashLogin()/adminDashRender() (admindash.php).
 */

function regParamsRequest(array $post, array $user): array
{
    // Настоящий HTTP POST всегда строковый, а Request::input() не-строки
    // отклоняет по дизайну. Спецификация едет в ребёнка через JSON, который
    // сохраняет типы, — поэтому скаляры приводим к строкам здесь (массивы
    // вроде name_chars[] не трогаем). Иначе числовые поля молча заменялись
    // бы дефолтами, и тест проверял бы не то, что отправил.
    foreach ($post as $key => $value) {
        if (is_scalar($value)) $post[$key] = (string)$value;
    }
    return authRequest([
        'controller' => 'registration',
        'action'     => 'updateParams',
        'session'    => ['user_id' => (int)$user['id'], 'auth_stamp' => (int)$user['password_changed_at'], '_token' => 't'],
        'post'       => $post + ['_token' => 't'],
    ]);
}

test('параметры: умолчания повторяют прежние константы', function () {
    assertSame([
        'name_chars'       => ['latin', 'cyrillic', 'digits', 'underscore'],
        'name_min'         => 3,
        'name_max'         => 20,
        'pass_min'         => 6,
        'pass_max'         => 72,
        'activation_hours' => 72,
    ], Settings::registrationParams());
});

test('параметры: нормализация — clamp, минимум не больше максимума, пустые символы → дефолт', function () {
    Settings::saveRegistrationParams([
        'name_chars' => ['latin', 'bogus', 'latin'],
        'name_min' => 50, 'name_max' => 10,
        'pass_min' => 100, 'pass_max' => 2,
        'activation_hours' => 99999,
    ]);
    $p = Settings::registrationParams();
    assertSame(['latin'], $p['name_chars']);
    assertSame(10, $p['name_max']);
    assertTrue($p['name_min'] <= $p['name_max'], 'минимум имени ограничен максимумом');
    assertTrue($p['pass_min'] <= $p['pass_max'], 'минимум пароля ограничен максимумом');
    assertSame(720, $p['activation_hours']);

    Settings::saveRegistrationParams(['name_chars' => []]);
    assertSame(['latin', 'cyrillic', 'digits', 'underscore'], Settings::registrationParams()['name_chars']);
});

test('параметры: regex имени следует настройкам', function () {
    $default = Settings::usernamePattern();
    assertSame(1, preg_match($default, 'user_1'));
    assertSame(1, preg_match($default, 'Пользователь'));
    assertSame(0, preg_match($default, 'bad name'));
    assertSame(0, preg_match($default, 'ab'));

    Settings::saveRegistrationParams(['name_chars' => ['latin', 'hyphen'], 'name_min' => 2, 'name_max' => 8]);
    $p = Settings::usernamePattern();
    assertSame(1, preg_match($p, 'a-b'));
    assertSame(0, preg_match($p, 'a_b'), 'подчёркивание выключено');
    assertSame(0, preg_match($p, 'юзер'), 'кириллица выключена');
});

test('параметры: регистрация соблюдает длину имени и символы', function () {
    Settings::saveRegistrationParams(['name_chars' => ['latin'], 'name_min' => 5, 'name_max' => 10]);
    $r = authRequest(['action' => 'register', 'ajax' => true, 'post' => [
        'username' => 'abc', 'email' => 'a@example.com', 'password' => 'secret123', 'password_confirm' => 'secret123',
    ]]);
    if ($r === []) return;
    assertSame(422, $r['status'], 'короткое имя отклонено');
    $data = json_decode($r['body'], true);
    assertTrue(str_contains($data['errors'][0], 'Имя:'));

    $r2 = authRequest(['action' => 'register', 'ajax' => true, 'post' => [
        'username' => 'юзерname', 'email' => 'b@example.com', 'password' => 'secret123', 'password_confirm' => 'secret123',
    ]]);
    assertSame(422, $r2['status'], 'кириллица запрещена настройкой');
});

test('параметры: регистрация соблюдает минимум и максимум пароля', function () {
    Settings::saveRegistrationParams(['pass_min' => 10, 'pass_max' => 12]);
    $r = authRequest(['action' => 'register', 'ajax' => true, 'post' => [
        'username' => 'shortpass', 'email' => 's@example.com', 'password' => 'secret123', 'password_confirm' => 'secret123',
    ]]);
    if ($r === []) return;
    assertSame(422, $r['status'], '9 символов < минимума 10');

    $r2 = authRequest(['action' => 'register', 'ajax' => true, 'post' => [
        'username' => 'longpass', 'email' => 'l@example.com', 'password' => 'secret123456789', 'password_confirm' => 'secret123456789',
    ]]);
    assertSame(422, $r2['status'], 'длиннее максимума 12');

    $r3 = authRequest(['action' => 'register', 'ajax' => true, 'post' => [
        'username' => 'goodpass', 'email' => 'g@example.com', 'password' => 'secret12345', 'password_confirm' => 'secret12345',
    ]]);
    $d3 = json_decode($r3['body'], true);
    assertSame(true, $d3['ok'], '11 символов в пределах 10–12 проходит');
});

test('параметры: пароль ограничен 72 байтами bcrypt', function () {
    $cyr = str_repeat('я', 40); // 80 байт
    $errors = Settings::passwordLengthErrors($cyr);
    assertTrue($errors !== [], '80 байт отклонены');
    assertTrue(str_contains(implode(' ', $errors), '72 байта'));

    assertSame([], Settings::passwordLengthErrors(str_repeat('a', 72)), '72 латинских байта допустимы');
    assertTrue(Settings::passwordLengthErrors(str_repeat('a', 73)) !== [], '73 байта отклонены');
});

test('параметры: сброс пароля соблюдает настройки', function () {
    Settings::saveRegistrationParams(['pass_min' => 10]);
    $user = User::create('resetuser', 'reset@example.com', 'secret123');
    $token = \App\Models\PasswordReset::issue((int)$user['id']);
    $r = authRequest(['controller' => 'reset', 'action' => 'reset', 'ajax' => true,
        'args' => [$token], 'post' => ['password' => 'secret123', 'password_confirm' => 'secret123']]);
    if ($r === []) return;
    assertSame(422, $r['status'], '9 символов < минимума 10 при сбросе');
});

test('параметры: срок активации — текст и фактический TTL токена', function () {
    assertSame('3 дня', Settings::activationTtlText(72));
    assertSame('1 день', Settings::activationTtlText(24));
    assertSame('2 дня', Settings::activationTtlText(48));
    assertSame('1 час', Settings::activationTtlText(1));
    assertSame('5 часов', Settings::activationTtlText(5));
    assertSame('25 часов', Settings::activationTtlText(25));

    Settings::saveRegistrationParams(['activation_hours' => 1]);
    $user = User::create('actuser', 'act@example.com', 'secret123');
    $before = time();
    EmailVerification::issue((int)$user['id']);
    $expires = (int)\App\Core\Db::scalar('SELECT expires_at FROM auth_tokens WHERE kind = ? AND user_id = ?', ['activation', (int)$user['id']]);
    assertTrue($expires >= $before + 3600 && $expires <= $before + 3605, 'TTL токена = 1 час из настроек');
});

test('параметры: страница содержит все поля и навигацию', function () {
    seedForum();
    adminDashLogin(Gate::fullPermissions());
    $html = adminDashRender('/admin/registration/params', 'admin/registration_params', [
        'title' => 'Параметры регистрации', 'settings' => Settings::registrationParams(),
    ]);
    assertTrue(str_contains($html, 'action="' . url('/admin/registration/params') . '"'));
    assertTrue(str_contains($html, 'name="name_chars[]"'));
    foreach (['name_min', 'name_max', 'pass_min', 'pass_max', 'activation_hours'] as $field) {
        assertTrue(str_contains($html, 'name="' . $field . '"'), 'нет поля ' . $field);
    }
    assertTrue(str_contains($html, 'name="_token"'));
    assertTrue(str_contains($html, 'href="' . url('/admin/registration') . '"'));
    assertTrue(str_contains($html, 'href="' . url('/admin/registration/domains') . '"'));
});

test('параметры: крошки страницы', function () {
    seedForum();
    $crumbs = \App\ViewModels\Breadcrumbs::build('/admin/registration/params');
    assertSame(['Панель администрации', 'Регистрация', 'Параметры регистрации'], array_column($crumbs, 'title'));
    assertSame('/admin/registration', $crumbs[1]['url']);
});

test('параметры: контроллер сохраняет валидные значения и пишет лог', function () {
    seedForum();
    $user = adminDashLogin(Gate::fullPermissions());
    $r = regParamsRequest([
        'name_chars' => ['latin', 'digits'], 'name_min' => 4, 'name_max' => 16,
        'pass_min' => 8, 'pass_max' => 64, 'activation_hours' => 48,
    ], $user);
    if ($r === []) return;
    assertTrue(str_contains($r['flash']['success'][0] ?? '', 'Параметры регистрации сохранены'));
    $p = Settings::registrationParams();
    assertSame(['latin', 'digits'], $p['name_chars']);
    assertSame(4, $p['name_min']);
    assertSame(16, $p['name_max']);
    assertSame(8, $p['pass_min']);
    assertSame(64, $p['pass_max']);
    assertSame(48, $p['activation_hours']);
    assertTrue(in_array('registration.settings', ModerationLog::actions(), true));
});

test('параметры: контроллер отклоняет пустые символы и min больше max', function () {
    seedForum();
    $user = adminDashLogin(Gate::fullPermissions());
    $before = Settings::registrationParams();

    $r = regParamsRequest(['name_chars' => [], 'name_min' => 20, 'name_max' => 5, 'pass_min' => 60, 'pass_max' => 10, 'activation_hours' => 72], $user);
    if ($r === []) return;
    assertTrue(($r['flash']['error'] ?? []) !== [], 'нет ошибок');
    assertSame($before, Settings::registrationParams(), 'ничего не должно сохраниться');
});

test('параметры: контроллер отклоняет выход за границы', function () {
    seedForum();
    $user = adminDashLogin(Gate::fullPermissions());
    $r = regParamsRequest(['name_chars' => ['latin'], 'name_min' => 1, 'name_max' => 999, 'pass_min' => 6, 'pass_max' => 72, 'activation_hours' => 0], $user);
    if ($r === []) return;
    assertTrue(($r['flash']['error'] ?? []) !== []);
    assertSame(20, Settings::registrationParams()['name_max'], 'максимум имени не изменился');
});

test('параметры: не трогают метод и домены, и наоборот', function () {
    seedForum();
    $user = adminDashLogin(Gate::fullPermissions());
    Settings::saveRegistration(['method' => 'simple', 'blocked_domains' => ['keep.com']]);

    $r = regParamsRequest(['name_chars' => ['latin'], 'name_min' => 3, 'name_max' => 20, 'pass_min' => 6, 'pass_max' => 72, 'activation_hours' => 72], $user);
    if ($r === []) return;
    $reg = Settings::registration();
    assertSame('simple', $reg['method']);
    assertSame(['keep.com'], $reg['blocked_domains']);

    Settings::saveRegistrationParams(['name_chars' => ['digits'], 'name_min' => 2, 'name_max' => 9, 'pass_min' => 5, 'pass_max' => 40, 'activation_hours' => 12]);
    $r2 = authRequest(['controller' => 'registration', 'action' => 'update',
        'session' => ['user_id' => (int)$user['id'], 'auth_stamp' => (int)$user['password_changed_at'], '_token' => 't'],
        'post' => ['method' => 'simple', '_token' => 't']]);
    if ($r2 === []) return;
    $p = Settings::registrationParams();
    assertSame(['digits'], $p['name_chars'], 'параметры не сброшены сохранением метода');
    assertSame(12, $p['activation_hours']);
});

test('параметры: модалка регистрации отражает настройки', function () {
    seedForum();
    Settings::saveRegistrationParams(['name_chars' => ['latin', 'hyphen'], 'name_min' => 4, 'name_max' => 12, 'pass_min' => 8, 'pass_max' => 40]);
    $html = \App\Core\View::partial('partials/auth/modals', []);
    assertTrue(str_contains($html, '4–12 символов: латинские буквы, дефис'), 'подсказка имени из настроек');
    assertTrue(str_contains($html, 'minlength="8"'), 'minlength пароля из настроек');
    assertTrue(str_contains($html, 'maxlength="40"'), 'maxlength пароля из настроек');
    assertTrue(str_contains($html, 'minlength="4"'), 'minlength имени из настроек');
});