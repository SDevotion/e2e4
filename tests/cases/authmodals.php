<?php
declare(strict_types=1);

use App\Core\FileDB;
use App\Core\Request;
use App\Core\Session;
use App\Core\View;
use App\Models\Feed;
use App\Models\PasswordReset;
use App\Models\Settings;
use App\Models\User;

/**
 * Контроллеры авторизации завершают запрос через exit, поэтому гоняем их
 * в дочернем процессе (job authrequest). Спецификацию кладём в test/authreq.
 * Если proc_open недоступен — тест пропускается, как тесты конкурентности.
 */
function authRequest(array $spec): array
{
    FileDB::mutate('test/authreq', static function (array &$data) use ($spec): void {
        $data = $spec;
    });
    $runs = runChildren('authrequest', 1, 1);
    if ($runs === []) return [];
    assertChildrenOk($runs);
    return childResult($runs[0]);
}

function mailReadySettings(): void
{
    Settings::saveMail([
        'enabled' => true, 'host' => 'smtp.example.com', 'port' => 465, 'encryption' => 'ssl',
        'username' => 'u', 'password' => 'p', 'from_email' => 'forum@example.com',
        'from_name' => 'Форум', 'site_url' => 'https://forum.example',
    ]);
}

// ---------- Чистые/рендер-тесты (в процессе) ----------

test('модалки: Request::wantsJson распознаёт X-Requested-With', function () {
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    assertTrue(Request::wantsJson());
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'xmlhttprequest';
    assertTrue(Request::wantsJson(), 'регистр заголовка не важен');
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'fetch';
    assertFalse(Request::wantsJson());
    unset($_SERVER['HTTP_X_REQUESTED_WITH']);
    assertFalse(Request::wantsJson());
});

test('модалки: гостевая страница содержит окна и не стартует сессию', function () {
    Session::close();
    seedForum();
    $feed = Feed::page(1);
    $html = View::render('home/index', [
        'title' => 'Главная', 'items' => $feed['items'], 'pagination' => $feed,
        'reads' => [], 'readsBaseline' => 0,
    ]);

    assertTrue(str_contains($html, 'data-auth-modal="login"'), 'нет окна входа');
    assertTrue(str_contains($html, 'data-auth-modal="register"'), 'нет окна регистрации');
    assertTrue(str_contains($html, 'data-auth-modal="forgot"'), 'нет окна восстановления');
    assertTrue(str_contains($html, 'data-auth-modal="activate"'), 'нет окна активации');
    assertFalse(str_contains($html, 'data-auth-modal="reset"'), 'окно сброса — только на странице сброса');
    assertTrue(str_contains($html, 'data-csrf-url="' . url('/auth/csrf') . '"'), 'нет адреса ленивого CSRF');
    assertTrue(str_contains($html, 'name="_token" value="" data-auth-token'), 'токен в разметке должен быть пуст');
    assertSame(PHP_SESSION_NONE, session_status(), 'гостевой рендер не должен стартовать сессию');
});

test('модалки: страницы входа помечены data-auth-page, страница сброса получает окно с токеном', function () {
    Session::close();
    assertTrue(str_contains(View::render('auth/login', ['title' => 'Вход']), 'data-auth-page="login"'));
    assertTrue(str_contains(View::render('auth/register', ['title' => 'Регистрация', 'mailReady' => false]), 'data-auth-page="register"'));
    assertTrue(str_contains(View::render('auth/forgot', ['title' => 'Восстановление']), 'data-auth-page="forgot"'));
    assertTrue(str_contains(View::render('auth/activate', ['title' => 'Активация']), 'data-auth-page="activate"'));

    $user = User::create('resetman', 'reset@example.com', 'secret123');
    $token = PasswordReset::issue((int)$user['id']);
    $html = View::render('auth/reset', [
        'title' => 'Новый пароль', 'token' => $token, 'username' => $user['username'],
        'resetToken' => $token, 'resetUsername' => $user['username'],
    ]);
    assertTrue(str_contains($html, 'data-auth-page="reset"'));
    assertTrue(str_contains($html, 'data-auth-modal="reset"'), 'нет окна сброса');
    assertTrue(str_contains($html, 'action="' . url('/reset-password/' . $token) . '"'), 'нет токена в форме сброса');
});

test('модалки: залогиненному окна не рендерятся', function () {
    seedForum();
    $user = User::create('member', 'member@example.com', 'secret123');
    $feed = Feed::page(1);
    $r = authRequest([
        'view' => 'home/index',
        'viewData' => ['title' => 'Главная', 'items' => $feed['items'], 'pagination' => $feed, 'reads' => [], 'readsBaseline' => 0],
        'session' => ['user_id' => (int)$user['id'], 'auth_stamp' => 0],
    ]);
    if ($r === []) return;
    assertFalse(str_contains($r['body'], 'data-auth-modals'), 'окна не должны рендериться вошедшему');
});

// ---------- AJAX-ответы контроллеров (дочерний процесс) ----------

test('модалки: AJAX-вход с неверным паролем — JSON 422 без редиректа и без flash', function () {
    User::create('alice', 'alice@example.com', 'secret123');
    $r = authRequest(['action' => 'login', 'ajax' => true, 'post' => ['username' => 'alice', 'password' => 'wrong']]);
    if ($r === []) return;
    assertSame(422, $r['status']);
    $data = json_decode($r['body'], true);
    assertSame(false, $data['ok']);
    assertTrue(str_contains($data['errors'][0], 'Неверное имя'));
    assertSame('alice', $data['old']['username']);
    assertFalse(isset($data['redirect']));
    assertSame([], $r['flash']);
});

test('модалки: AJAX-вход — успех и возврат на исходную страницу', function () {
    User::create('bob', 'bob@example.com', 'secret123');
    $r = authRequest(['action' => 'login', 'ajax' => true, 'post' => [
        'username' => 'bob', 'password' => 'secret123', 'return' => '/topic/5?page=2#post-9',
    ]]);
    if ($r === []) return;
    assertSame(200, $r['status']);
    $data = json_decode($r['body'], true);
    assertSame(true, $data['ok']);
    assertSame('/topic/5?page=2#post-9', $data['redirect']);
    assertTrue($r['userId'] > 0);
    assertTrue(str_contains($r['flash']['success'][0] ?? '', 'С возвращением'));
});

test('модалки: return с чужим хостом/управляющими символами отбрасывается', function () {
    User::create('carol', 'carol@example.com', 'secret123');
    foreach (['https://evil.example/x', '//evil.example', '/\\evil.example', "/topic/1\r\nX-Injected: 1"] as $bad) {
        $r = authRequest(['action' => 'login', 'ajax' => true, 'post' => [
            'username' => 'carol', 'password' => 'secret123', 'return' => $bad,
        ]]);
        if ($r === []) return;
        $data = json_decode($r['body'], true);
        assertSame('/', $data['redirect'], 'небезопасный return должен давать главную: ' . $bad);
    }
});

test('модалки: intended важнее return', function () {
    User::create('dave', 'dave@example.com', 'secret123');
    $r = authRequest(['action' => 'login', 'ajax' => true, 'session' => ['intended' => '/profile'], 'post' => [
        'username' => 'dave', 'password' => 'secret123', 'return' => '/topic/9',
    ]]);
    if ($r === []) return;
    $data = json_decode($r['body'], true);
    assertSame('/profile', $data['redirect']);
});

test('модалки: вход без XHR-заголовка — всё равно JSON, без flash', function () {
    User::create('eve', 'eve@example.com', 'secret123');
    $r = authRequest(['action' => 'login', 'post' => ['username' => 'eve', 'password' => 'nope']]);
    if ($r === []) return;
    assertSame(422, $r['status'], 'формы только в модалках — ответ всегда JSON');
    $data = json_decode($r['body'], true);
    assertSame(false, $data['ok']);
    assertTrue(str_contains($data['errors'][0], 'Неверное имя'));
    assertSame('eve', $data['old']['username']);
    assertSame([], $r['flash']);
});

test('модалки: AJAX-регистрация — ошибки валидации JSON 422, пароли не возвращаются', function () {
    $r = authRequest(['action' => 'register', 'ajax' => true, 'post' => [
        'username' => 'x', 'email' => 'bad', 'password' => '123', 'password_confirm' => '456',
    ]]);
    if ($r === []) return;
    assertSame(422, $r['status']);
    $data = json_decode($r['body'], true);
    assertSame(false, $data['ok']);
    assertTrue(count($data['errors']) >= 3);
    assertSame('x', $data['old']['username']);
    assertFalse(isset($data['old']['password']));
    assertFalse(isset($data['old']['password_confirm']));
});

test('модалки: регистрация без почты — сразу вход и возврат', function () {
    $r = authRequest(['action' => 'register', 'ajax' => true, 'post' => [
        'username' => 'newbie', 'email' => 'new@example.com', 'password' => 'secret123',
        'password_confirm' => 'secret123', 'return' => '/section/1',
    ]]);
    if ($r === []) return;
    $data = json_decode($r['body'], true);
    assertSame(true, $data['ok']);
    assertSame('/section/1', $data['redirect']);
    assertTrue($r['userId'] > 0);
});

test('модалки: регистрация с почтой — переключение на окно активации', function () {
    mailReadySettings();
    $r = authRequest(['action' => 'register', 'ajax' => true, 'post' => [
        'username' => 'newbie2', 'email' => 'new2@example.com', 'password' => 'secret123',
        'password_confirm' => 'secret123',
    ]]);
    if ($r === []) return;
    $data = json_decode($r['body'], true);
    assertSame(true, $data['ok']);
    assertSame('activate', $data['switch']);
    assertTrue(str_contains($data['message'], 'письмо'));
    assertSame('new2@example.com', $data['old']['email']);
    assertFalse(isset($data['redirect']));
    assertSame(0, $r['userId'], 'до активации не входим');
});

test('модалки: вход неактивированного — окно активации с e-mail', function () {
    User::create('sleeper', 'sleep@example.com', 'secret123', false);
    $r = authRequest(['action' => 'login', 'ajax' => true, 'post' => ['username' => 'sleeper', 'password' => 'secret123']]);
    if ($r === []) return;
    $data = json_decode($r['body'], true);
    assertSame(false, $data['ok']);
    assertSame('activate', $data['switch']);
    assertSame('sleep@example.com', $data['old']['email']);
});

test('модалки: лимит входа — JSON 429', function () {
    User::create('victim', 'victim@example.com', 'secret123');
    $r = authRequest(['action' => 'login', 'ajax' => true, 'post' => ['username' => 'victim', 'password' => 'bad'],
        'throttle' => [['action' => 'login', 'limit' => 5, 'window' => 900, 'n' => 5]]]);
    if ($r === []) return;
    assertSame(429, $r['status']);
    $data = json_decode($r['body'], true);
    assertSame(false, $data['ok']);
    assertTrue(str_contains($data['errors'][0], 'Слишком много'));
});

test('модалки: /auth/csrf выдаёт токен и отдаёт тот же токен в той же сессии', function () {
    $r = authRequest(['controller' => 'auth', 'action' => 'csrf', 'method' => 'GET', 'uri' => '/auth/csrf']);
    if ($r === []) return;
    assertSame(200, $r['status']);
    $data = json_decode($r['body'], true);
    assertTrue(preg_match('/^[a-f0-9]{64}$/', $data['token']) === 1);

    $r2 = authRequest(['action' => 'csrf', 'method' => 'GET', 'session' => ['_token' => $data['token']]]);
    $data2 = json_decode($r2['body'], true);
    assertSame($data['token'], $data2['token']);
});

test('модалки: восстановление — одинаковое уведомление для любого e-mail', function () {
    mailReadySettings();
    User::create('known', 'known@example.com', 'secret123');
    $r1 = authRequest(['controller' => 'reset', 'action' => 'sendLink', 'ajax' => true, 'post' => ['email' => 'known@example.com']]);
    $r2 = authRequest(['controller' => 'reset', 'action' => 'sendLink', 'ajax' => true, 'post' => ['email' => 'unknown@example.com']]);
    if ($r1 === [] || $r2 === []) return;
    $d1 = json_decode($r1['body'], true);
    $d2 = json_decode($r2['body'], true);
    assertSame(true, $d1['ok']);
    assertSame($d1['message'], $d2['message'], 'ответ не должен раскрывать регистрацию');
    assertTrue(str_contains($d1['message'], 'Если этот e-mail зарегистрирован'));
    assertFalse(isset($d1['redirect']));
});

test('модалки: восстановление — некорректный e-mail и ненастроенная почта', function () {
    $r = authRequest(['controller' => 'reset', 'action' => 'sendLink', 'ajax' => true, 'post' => ['email' => 'oops']]);
    if ($r === []) return;
    assertSame(422, $r['status']);
    $data = json_decode($r['body'], true);
    assertTrue(str_contains($data['errors'][0], 'Некорректный e-mail'));

    $r2 = authRequest(['controller' => 'reset', 'action' => 'sendLink', 'ajax' => true, 'post' => ['email' => 'x@example.com']]);
    $data2 = json_decode($r2['body'], true);
    assertSame(422, $r2['status']);
    assertTrue(str_contains($data2['errors'][0], 'почтовый сервер не настроен'));
});

test('модалки: сброс пароля — вход и redirect, токен одноразовый', function () {
    $user = User::create('forgetful', 'f@example.com', 'oldpass123');
    $token = PasswordReset::issue((int)$user['id']);

    $bad = authRequest(['controller' => 'reset', 'action' => 'reset', 'args' => [$token], 'ajax' => true,
        'post' => ['password' => '123', 'password_confirm' => '456']]);
    if ($bad === []) return;
    assertSame(422, $bad['status']);

    $r = authRequest(['controller' => 'reset', 'action' => 'reset', 'args' => [$token], 'ajax' => true,
        'uri' => '/reset-password/' . $token, 'post' => ['password' => 'newpass123', 'password_confirm' => 'newpass123']]);
    $data = json_decode($r['body'], true);
    assertSame(true, $data['ok']);
    assertSame('/', $data['redirect']);
    assertTrue($r['userId'] > 0);

    $again = authRequest(['controller' => 'reset', 'action' => 'reset', 'args' => [$token], 'ajax' => true,
        'post' => ['password' => 'newpass123', 'password_confirm' => 'newpass123']]);
    $data2 = json_decode($again['body'], true);
    assertSame(false, $data2['ok']);
    assertSame('forgot', $data2['switch'], 'повторное использование токена — на окно восстановления');
});

test('модалки: повторная активация — уведомление в окне', function () {
    mailReadySettings();
    $r = authRequest(['controller' => 'activation', 'action' => 'resend', 'ajax' => true, 'post' => ['email' => 'any@example.com']]);
    if ($r === []) return;
    $data = json_decode($r['body'], true);
    assertSame(true, $data['ok']);
    assertTrue(str_contains($data['message'], 'Если этот e-mail зарегистрирован'));
});

test('модалки: восстановление без XHR-заголовка — всё равно JSON', function () {
    mailReadySettings();
    $r = authRequest(['controller' => 'reset', 'action' => 'sendLink', 'post' => ['email' => 'x@example.com']]);
    if ($r === []) return;
    assertSame(200, $r['status'], 'формы только в модалках — ответ всегда JSON');
    $data = json_decode($r['body'], true);
    assertSame(true, $data['ok']);
    assertTrue(str_contains($data['message'], 'Если этот e-mail'));
    assertSame([], $r['flash']);
});