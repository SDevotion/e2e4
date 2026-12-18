<?php
declare(strict_types=1);

use App\Core\Gate;
use App\Models\ModerationLog;
use App\Models\Settings;
use App\Models\User;

/**
 * Раздел «Регистрация»: метод регистрации (полноценный/упрощённый) и
 * запрещённые домены — две отдельные страницы с переключением ссылками.
 *
 * Переиспользует хелперы соседних кейсов (грузятся раньше по алфавиту):
 * authRequest()/mailReadySettings() из authmodals.php и
 * adminDashLogin()/adminDashRender() из admindash.php.
 *
 * Лог модерации читается контрактом ModerationLog (таблица moderation_log).
 */

/** Запрос к контроллеру регистрации (метод) в дочернем процессе. */
function regAdminRequest(array $post, array $user): array
{
    return authRequest([
        'controller' => 'registration',
        'action'     => 'update',
        'session'    => ['user_id' => (int)$user['id'], 'auth_stamp' => (int)$user['password_changed_at'], '_token' => 't'],
        'post'       => $post + ['_token' => 't'],
    ]);
}

/** Запрос к контроллеру регистрации (домены) в дочернем процессе. */
function regDomainsRequest(array $post, array $user): array
{
    return authRequest([
        'controller' => 'registration',
        'action'     => 'updateDomains',
        'session'    => ['user_id' => (int)$user['id'], 'auth_stamp' => (int)$user['password_changed_at'], '_token' => 't'],
        'post'       => $post + ['_token' => 't'],
    ]);
}

test('регистрация: умолчания — полноценный метод и пустой список доменов', function () {
    assertSame(['method' => 'full', 'blocked_domains' => []], Settings::registration());
    // Почта не настроена — действующий метод упрощённый, активация не требуется.
    assertSame('simple', Settings::registrationMethod());
    assertFalse(Settings::registrationRequiresActivation());
});

test('регистрация: полноценный метод действует только при готовой почте', function () {
    Settings::saveRegistration(['method' => 'full', 'blocked_domains' => []]);
    assertSame('simple', Settings::registrationMethod(), 'без почты — упрощённый');
    assertFalse(Settings::registrationRequiresActivation());

    mailReadySettings();
    assertSame('full', Settings::registrationMethod(), 'с готовой почтой — полноценный');
    assertTrue(Settings::registrationRequiresActivation());

    Settings::saveRegistration(['method' => 'simple', 'blocked_domains' => []]);
    assertSame('simple', Settings::registrationMethod(), 'явный упрощённый остаётся упрощённым');
    assertFalse(Settings::registrationRequiresActivation());
});

test('регистрация: нормализация списка доменов', function () {
    $norm = Settings::normalizeDomains([' EXAMPLE.com ', '@spam.net', 'example.com', 'bad domain', 'a..b', '-x.com', 'ok.org', '']);
    assertSame(['example.com', 'spam.net', 'ok.org'], $norm);
});

test('регистрация: запрещён домен и его поддомены, но не похожие домены', function () {
    Settings::saveRegistration(['method' => 'simple', 'blocked_domains' => ['example.com']]);
    assertTrue(Settings::isBlockedEmailDomain('user@example.com'));
    assertTrue(Settings::isBlockedEmailDomain('USER@EXAMPLE.COM'));
    assertTrue(Settings::isBlockedEmailDomain('user@sub.example.com'));
    assertFalse(Settings::isBlockedEmailDomain('user@notexample.com'));
    assertFalse(Settings::isBlockedEmailDomain('user@example.com.evil.org'));
    assertFalse(Settings::isBlockedEmailDomain('user@allowed.com'));
    assertFalse(Settings::isBlockedEmailDomain('no-at-sign'));
});

test('регистрация: запрещённый домен отклоняется — JSON и с XHR, и без него', function () {
    Settings::saveRegistration(['method' => 'simple', 'blocked_domains' => ['blocked.com']]);

    $r = authRequest(['action' => 'register', 'ajax' => true, 'post' => [
        'username' => 'spammer', 'email' => 'x@blocked.com', 'password' => 'secret123', 'password_confirm' => 'secret123',
    ]]);
    if ($r === []) return;
    assertSame(422, $r['status']);
    $data = json_decode($r['body'], true);
    assertSame(false, $data['ok']);
    assertTrue(str_contains($data['errors'][0], 'домена запрещена'));
    assertSame(0, $r['userId']);

    $r2 = authRequest(['action' => 'register', 'ajax' => true, 'post' => [
        'username' => 'spammer2', 'email' => 'x@mail.blocked.com', 'password' => 'secret123', 'password_confirm' => 'secret123',
    ]]);
    assertSame(422, $r2['status'], 'поддомен тоже запрещён');

    $r3 = authRequest(['action' => 'register', 'post' => [
        'username' => 'spammer3', 'email' => 'x@blocked.com', 'password' => 'secret123', 'password_confirm' => 'secret123',
    ]]);
    assertSame(422, $r3['status'], 'без XHR-заголовка ответ тоже JSON');
    $d3 = json_decode($r3['body'], true);
    assertTrue(str_contains($d3['errors'][0], 'домена запрещена'));
});

test('регистрация: разрешённый домен проходит, упрощённый метод даёт вход сразу', function () {
    mailReadySettings();
    Settings::saveRegistration(['method' => 'simple', 'blocked_domains' => ['blocked.com']]);

    $r = authRequest(['action' => 'register', 'ajax' => true, 'post' => [
        'username' => 'allowed', 'email' => 'x@allowed.com', 'password' => 'secret123', 'password_confirm' => 'secret123',
    ]]);
    if ($r === []) return;
    $data = json_decode($r['body'], true);
    assertSame(true, $data['ok']);
    assertTrue($r['userId'] > 0, 'упрощённый метод — вход сразу даже при готовой почте');
    assertFalse(isset($data['switch']));
});

test('регистрация: полноценный метод требует активации при готовой почте', function () {
    mailReadySettings();
    Settings::saveRegistration(['method' => 'full', 'blocked_domains' => []]);

    $r = authRequest(['action' => 'register', 'ajax' => true, 'post' => [
        'username' => 'fulluser', 'email' => 'full@example.com', 'password' => 'secret123', 'password_confirm' => 'secret123',
    ]]);
    if ($r === []) return;
    $data = json_decode($r['body'], true);
    assertSame(true, $data['ok']);
    assertSame('activate', $data['switch']);
    assertSame(0, $r['userId'], 'до активации не входим');
});

test('регистрация: страница метода — только метод и ссылка на домены', function () {
    seedForum();
    adminDashLogin(Gate::fullPermissions());
    Settings::saveRegistration(['method' => 'simple', 'blocked_domains' => ['spam.net']]);

    $html = adminDashRender('/admin/registration', 'admin/registration', [
        'title'     => 'Регистрация',
        'settings'  => Settings::registration(),
        'mailReady' => Settings::mailReady(),
        'effective' => Settings::registrationMethod(),
    ]);

    assertTrue(str_contains($html, 'Метод регистрации'), 'нет блока метода');
    assertTrue(str_contains($html, 'Полноценная регистрация'), 'нет полноценного метода');
    assertTrue(str_contains($html, 'Упрощённая регистрация'), 'нет упрощённого метода');
    assertTrue(str_contains($html, 'action="' . url('/admin/registration') . '"'), 'нет формы метода');
    assertTrue(str_contains($html, 'name="method" value="full"'), 'нет переключателя метода');
    assertTrue(str_contains($html, 'disabled'), 'без почты полноценный метод заблокирован');
    assertTrue(str_contains($html, 'href="' . url('/admin/registration/domains') . '"'), 'нет ссылки на домены');
    assertFalse(str_contains($html, 'name="blocked_domains"'), 'поле доменов не должно быть на странице метода');
});

test('регистрация: страница доменов — только домены и ссылка на метод', function () {
    seedForum();
    adminDashLogin(Gate::fullPermissions());
    Settings::saveRegistration(['method' => 'simple', 'blocked_domains' => ['spam.net']]);

    $html = adminDashRender('/admin/registration/domains', 'admin/registration_domains', [
        'title'    => 'Запрещённые домены',
        'settings' => Settings::registration(),
    ]);

    assertTrue(str_contains($html, 'Запрещённые домены'), 'нет заголовка');
    assertTrue(str_contains($html, 'spam.net'), 'нет сохранённого домена');
    assertTrue(str_contains($html, 'action="' . url('/admin/registration/domains') . '"'), 'нет формы доменов');
    assertTrue(str_contains($html, 'name="blocked_domains"'), 'нет поля доменов');
    assertTrue(str_contains($html, 'name="_token"'), 'нет CSRF-токена');
    assertTrue(str_contains($html, 'href="' . url('/admin/registration') . '"'), 'нет ссылки на метод');
    assertFalse(str_contains($html, 'name="method"'), 'переключатель метода не должен быть на странице доменов');
});

test('регистрация: крошки обеих страниц и ссылка раздела на главной', function () {
    seedForum();
    assertSame(['Панель администрации', 'Регистрация'], array_column(\App\ViewModels\Breadcrumbs::build('/admin/registration'), 'title'));
    $domainsCrumbs = \App\ViewModels\Breadcrumbs::build('/admin/registration/domains');
    assertSame(['Панель администрации', 'Регистрация', 'Запрещённые домены'], array_column($domainsCrumbs, 'title'));
    assertSame('/admin/registration', $domainsCrumbs[1]['url']);

    adminDashLogin(Gate::fullPermissions());
    $html = adminDashRender('/admin', 'admin/dashboard', ['title' => 'Сводка', 'cpu' => \App\Core\Profiler::today()]);
    assertTrue(str_contains($html, 'href="' . url('/admin/registration') . '"'), 'нет ссылки раздела на главной');
    assertTrue(str_contains($html, 'Регистрация'), 'нет названия раздела');
});

test('регистрация: контроллер не включает полноценный метод без почты', function () {
    seedForum();
    $user = adminDashLogin(Gate::fullPermissions());
    Settings::saveRegistration(['method' => 'simple', 'blocked_domains' => []]);

    $r = regAdminRequest(['method' => 'full'], $user);
    if ($r === []) return;
    assertTrue(str_contains($r['flash']['error'][0] ?? '', 'требует настроенного'), 'нет ошибки о почте');
    assertSame('simple', Settings::registration()['method'], 'метод не должен был смениться на полноценный');
});

test('регистрация: сохранение метода не трогает домены, пишет лог', function () {
    seedForum();
    $user = adminDashLogin(Gate::fullPermissions());
    mailReadySettings();
    Settings::saveRegistration(['method' => 'full', 'blocked_domains' => ['keep.com']]);

    $r = regAdminRequest(['method' => 'simple'], $user);
    if ($r === []) return;
    assertTrue(str_contains($r['flash']['success'][0] ?? '', 'Метод регистрации сохранён'), 'нет flash успеха');

    $saved = Settings::registration();
    assertSame('simple', $saved['method']);
    assertSame(['keep.com'], $saved['blocked_domains'], 'домены не должны измениться');

    $actions = ModerationLog::actions();
    assertTrue(in_array('registration.settings', $actions, true), 'нет записи в логе модерации');
});

test('регистрация: сохранение доменов не трогает метод, нормализует, пишет лог', function () {
    seedForum();
    $user = adminDashLogin(Gate::fullPermissions());
    mailReadySettings();
    Settings::saveRegistration(['method' => 'full', 'blocked_domains' => []]);

    $r = regDomainsRequest(['blocked_domains' => "Example.com\n@spam.net\nexample.com"], $user);
    if ($r === []) return;
    assertTrue(str_contains($r['flash']['success'][0] ?? '', 'доменов сохранён'), 'нет flash успеха');

    $saved = Settings::registration();
    assertSame('full', $saved['method'], 'метод не должен измениться');
    assertSame(['example.com', 'spam.net'], $saved['blocked_domains']);

    $actions = ModerationLog::actions();
    assertTrue(in_array('registration.settings', $actions, true), 'нет записи в логе модерации');
});

test('регистрация: контроллер отклоняет некорректные домены', function () {
    seedForum();
    $user = adminDashLogin(Gate::fullPermissions());

    $r = regDomainsRequest(['blocked_domains' => "ok.com\nbad domain\na..b"], $user);
    if ($r === []) return;
    assertTrue(str_contains($r['flash']['error'][0] ?? '', 'Некорректные домены'), 'нет ошибки о доменах');
    assertSame([], Settings::registration()['blocked_domains'], 'список не должен был сохраниться');
});