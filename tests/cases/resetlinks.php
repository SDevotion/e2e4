<?php
declare(strict_types=1);

use App\Core\Controller;
use App\Core\RateLimiter;
use App\Models\Settings;
use App\Models\User;

/**
 * Безопасность ссылок в письмах (password-reset poisoning) и лимит входа на аккаунт.
 *
 * 1. absoluteUrl строит ссылку ТОЛЬКО из site_url; Host запроса игнорируется.
 *    Без site_url — null (письмо не отправляется), а не ссылка на Host атакующего.
 * 2. mailReady требует корректный site_url; регистрация без него — упрощённая.
 * 3. Вход лимитируется по связке IP+аккаунт (login.account), а не по имени
 *    отдельно: чужой перебор не запирает аккаунт владельцу (lockout-DoS, H-3),
 *    но подбор с одного адреса по-прежнему упирается в лимит.
 */

/** absoluteUrl — protected static; вызываем через рефлексию. */
function rlAbsoluteUrl(string $path, array $settings): ?string
{
    $m = new ReflectionMethod(Controller::class, 'absoluteUrl');
    $m->setAccessible(true);
    return $m->invoke(null, $path, $settings);
}

function rlMail(array $overrides = []): void
{
    Settings::saveMail(array_merge([
        'enabled' => true, 'host' => 'smtp.test', 'port' => 465, 'encryption' => 'ssl',
        'username' => 'u', 'password' => 'p', 'from_email' => 'forum@example.com',
        'from_name' => 'Форум', 'site_url' => 'https://forum.example',
    ], $overrides));
}

// ---------- Ссылки в письмах ----------

test('ссылки: absoluteUrl берёт site_url и игнорирует подменённый Host', function () {
    $_SERVER['HTTP_HOST'] = 'evil.com';
    $_SERVER['HTTPS'] = 'on';
    rlMail();
    $link = rlAbsoluteUrl('/reset-password/abc', Settings::mail());
    assertSame('https://forum.example/reset-password/abc', $link, 'ссылка из site_url, не из Host');
    unset($_SERVER['HTTP_HOST'], $_SERVER['HTTPS']);
});

test('ссылки: без site_url ссылка не строится (регрессия reset-poisoning)', function () {
    $_SERVER['HTTP_HOST'] = 'evil.com';
    rlMail(['site_url' => '']);
    $link = rlAbsoluteUrl('/reset-password/abc', Settings::mail());
    assertSame(null, $link, 'без site_url — null, а не ссылка на Host атакующего');
    unset($_SERVER['HTTP_HOST']);
});

test('ссылки: mailReady требует корректный site_url', function () {
    rlMail(['site_url' => '']);
    assertFalse(Settings::mailReady(), 'без site_url почта не готова');
    rlMail(['site_url' => 'ftp://forum.example']);
    assertFalse(Settings::mailReady(), 'не-http(s) site_url не годится');
    rlMail(['site_url' => 'https://forum.example']);
    assertTrue(Settings::mailReady(), 'корректный site_url — почта готова');
});

test('ссылки: validSiteUrl отсекает мусор', function () {
    assertTrue(Settings::validSiteUrl('https://forum.example'));
    assertTrue(Settings::validSiteUrl('http://forum.example/sub'));
    assertFalse(Settings::validSiteUrl(''));
    assertFalse(Settings::validSiteUrl('forum.example'));
    assertFalse(Settings::validSiteUrl('javascript:alert(1)'));
    assertFalse(Settings::validSiteUrl('ftp://forum.example'));
    assertFalse(Settings::validSiteUrl('https://' . str_repeat('a', 300)));
});

test('ссылки: регистрация без site_url откатывается на упрощённую', function () {
    Settings::saveRegistration(['method' => 'full', 'blocked_domains' => []]);
    rlMail(['site_url' => '']);
    assertSame('simple', Settings::registrationMethod(), 'нет site_url — нет активации по почте');
    assertFalse(Settings::registrationRequiresActivation());
    rlMail(['site_url' => 'https://forum.example']);
    assertSame('full', Settings::registrationMethod(), 'с site_url полноценная регистрация работает');
});

// ---------- Лимит входа на аккаунт ----------

/**
 * Ключ аккаунтного лимита — IP + имя в нижнем регистре (AuthController::accountKey).
 * IP берётся из child.php (job=authrequest): REMOTE_ADDR = '203.0.113.7'.
 */
function rlAccountKey(string $username, string $ip = '203.0.113.7'): string
{
    return $ip . '|' . mb_strtolower($username);
}

test('вход: перебор с одного адреса блокирует его даже с верным паролем', function () {
    if (!function_exists('proc_open')) { echo "    (пропуск: proc_open недоступен)\n"; return; }
    User::create('victim', 'victim@example.com', 'correct-pass-123');
    $r = authRequest([
        'controller' => 'auth', 'action' => 'login', 'ajax' => true,
        'post' => ['username' => 'victim', 'password' => 'correct-pass-123'],
        'throttle' => [['action' => 'login.account', 'limit' => 10, 'window' => 900, 'id' => rlAccountKey('victim'), 'n' => 10]],
    ]);
    if ($r === []) return;
    assertSame(429, $r['status'], 'подбор с этого адреса заблокирован, несмотря на верный пароль');
});

test('вход: чужой перебор не запирает аккаунт владельцу (lockout-DoS)', function () {
    if (!function_exists('proc_open')) { echo "    (пропуск: proc_open недоступен)\n"; return; }
    User::create('victim', 'victim@example.com', 'correct-pass-123');
    $r = authRequest([
        'controller' => 'auth', 'action' => 'login', 'ajax' => true,
        'post' => ['username' => 'victim', 'password' => 'correct-pass-123'],
        'throttle' => [['action' => 'login.account', 'limit' => 10, 'window' => 900, 'id' => rlAccountKey('victim', '198.51.100.5'), 'n' => 10]],
    ]);
    if ($r === []) return;
    assertSame(200, $r['status'], 'неудачи с чужого адреса не блокируют вход владельца');
});

test('вход: лимит на аккаунт не задевает другого пользователя', function () {
    if (!function_exists('proc_open')) { echo "    (пропуск: proc_open недоступен)\n"; return; }
    User::create('victim', 'victim@example.com', 'correct-pass-123');
    User::create('other', 'other@example.com', 'correct-pass-456');
    $r = authRequest([
        'controller' => 'auth', 'action' => 'login', 'ajax' => true,
        'post' => ['username' => 'other', 'password' => 'correct-pass-456'],
        'throttle' => [['action' => 'login.account', 'limit' => 10, 'window' => 900, 'id' => rlAccountKey('victim'), 'n' => 10]],
    ]);
    if ($r === []) return;
    assertSame(200, $r['status'], 'чужой перебор не блокирует вход другого пользователя');
});

test('вход: успешный вход сбрасывает счётчик аккаунта', function () {
    if (!function_exists('proc_open')) { echo "    (пропуск: proc_open недоступен)\n"; return; }
    User::create('victim', 'victim@example.com', 'correct-pass-123');
    $r = authRequest([
        'controller' => 'auth', 'action' => 'login', 'ajax' => true,
        'post' => ['username' => 'victim', 'password' => 'correct-pass-123'],
        'throttle' => [['action' => 'login.account', 'limit' => 10, 'window' => 900, 'id' => rlAccountKey('victim'), 'n' => 9]],
    ]);
    if ($r === []) return;
    assertSame(200, $r['status'], 'верный пароль в пределах лимита входит');
    $after = RateLimiter::attempt('login.account', 10, 900, rlAccountKey('victim'));
    assertTrue($after['allowed'], 'после успешного входа счётчик аккаунта сброшен');
});

test('вход: неудачи копятся, успешные попытки квоту не съедают', function () {
    $key = rlAccountKey('victim');
    RateLimiter::clear('login.account', $key);
    for ($i = 0; $i < 9; $i++) RateLimiter::hit('login.account', 900, $key);
    $state = RateLimiter::status('login.account', 10, $key);
    assertSame(9, $state['count'], 'hit() считает попытки');
    assertFalse($state['blocked'], 'до лимита не блокирует');
    RateLimiter::hit('login.account', 900, $key);
    $state = RateLimiter::status('login.account', 10, $key);
    assertTrue($state['blocked'], 'на лимите блокирует');
    assertTrue($state['retry'] > 0, 'retry-after положительный');
    RateLimiter::clear('login.account', $key);
    $state = RateLimiter::status('login.account', 10, $key);
    assertFalse($state['blocked'], 'clear() снимает блок');
});