<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpCache;
use App\Core\RememberMe;
use App\Core\Session;
use App\Models\User;

/**
 * Remember-me: постоянная cookie восстанавливает сессию, когда та пуста/истекла.
 * Хранение — auth_tokens(kind='remember'), в БД только SHA-256. Гостей без
 * cookie ленивый инвариант не трогает. Смена пароля/выход гасят токены.
 */

/** «Новый запрос»: сессии нет, session-cookie нет, remember-cookie задана. */
function rmNewRequest(?string $token): void
{
    Session::close();
    unset($_SESSION);
    session_id('');
    unset($_COOKIE[session_name()]);
    if ($token !== null) {
        $_COOKIE[RememberMe::COOKIE_NAME] = $token;
    } else {
        unset($_COOKIE[RememberMe::COOKIE_NAME]);
    }
    setStatic(Auth::class, 'resolved', false);
    setStatic(Auth::class, 'cached', null);
    setStatic(Auth::class, 'cachedId', 0);
}

function rmCount(int $userId): int
{
    return (int)Db::scalar('SELECT COUNT(*) FROM auth_tokens WHERE kind = ? AND user_id = ?', ['remember', $userId]);
}

test('remember: issue кладёт только хэш токена и ставит cookie', function () {
    $user = User::create('rmuser', 'rm@example.com', 'secret123');
    $uid = (int)$user['id'];
    $token = RememberMe::issue($uid);

    assertTrue(preg_match('/^[a-f0-9]{64}$/', $token) === 1, 'токен — 64 hex');
    assertSame(1, rmCount($uid));
    $hash = (string)Db::scalar('SELECT hash FROM auth_tokens WHERE kind = ? AND user_id = ?', ['remember', $uid]);
    assertSame(hash('sha256', $token), $hash, 'в БД лежит хэш, не сам токен');
    assertSame($token, $_COOKIE[RememberMe::COOKIE_NAME] ?? null, 'cookie выставлена');
    $exp = (int)Db::scalar('SELECT expires_at FROM auth_tokens WHERE kind = ? AND hash = ?', ['remember', $hash]);
    assertTrue($exp >= time() + RememberMe::TTL - 5, 'срок ~30 дней');
});

test('remember: attempt входит по cookie без сессии', function () {
    $user = User::create('rmboot', 'rmboot@example.com', 'secret123');
    $uid = (int)$user['id'];
    $token = RememberMe::issue($uid);

    rmNewRequest($token);
    $got = Auth::user();
    assertTrue($got !== null, 'сессия восстановлена по cookie');
    assertSame($uid, (int)$got['id']);
    assertSame($uid, (int)Session::get('user_id'), 'user_id положен в сессию');
    assertTrue(Auth::check());
});

test('remember: истёкший токен не входит и гасит cookie', function () {
    $user = User::create('rmexp', 'rmexp@example.com', 'secret123');
    $token = RememberMe::issue((int)$user['id']);
    Db::run('UPDATE auth_tokens SET expires_at = ? WHERE kind = ?', [time() - 10, 'remember']);

    rmNewRequest($token);
    assertTrue(Auth::user() === null, 'истёкший токен не входит');
    assertFalse(isset($_COOKIE[RememberMe::COOKIE_NAME]), 'cookie погашена');
});

test('remember: заблокированный аккаунт по cookie не входит', function () {
    $user = User::create('rmblock', 'rmblock@example.com', 'secret123');
    $uid = (int)$user['id'];
    $token = RememberMe::issue($uid);
    User::setBlocked($uid, true);

    rmNewRequest($token);
    assertTrue(Auth::user() === null, 'заблокированный не входит');
    assertSame(0, rmCount($uid), 'токен снят');
});

test('remember: смена пароля гасит все токены пользователя', function () {
    $user = User::create('rmpass', 'rmpass@example.com', 'secret123');
    $uid = (int)$user['id'];
    $token = RememberMe::issue($uid);
    assertSame(1, rmCount($uid));

    User::setPassword($uid, 'newsecret456');
    assertSame(0, rmCount($uid), 'смена пароля сняла remember-токены');

    rmNewRequest($token);
    assertTrue(Auth::user() === null, 'старый токен больше не входит');
});

test('remember: выход гасит токен текущего устройства', function () {
    $user = User::create('rmout', 'rmout@example.com', 'secret123');
    $uid = (int)$user['id'];
    $token = RememberMe::issue($uid);
    Auth::login($user);

    Auth::logout();
    assertSame(0, rmCount($uid), 'выход снял токен');
    assertFalse(isset($_COOKIE[RememberMe::COOKIE_NAME]), 'cookie очищена');
});

test('remember: подделанная cookie не входит', function () {
    User::create('rmfake', 'rmfake@example.com', 'secret123');
    rmNewRequest(str_repeat('z', 64));
    assertTrue(Auth::user() === null);
    assertFalse(isset($_COOKIE[RememberMe::COOKIE_NAME]), 'мусорная cookie погашена');
});

test('remember: гость без cookie — сессия не стартует', function () {
    rmNewRequest(null);
    assertTrue(Auth::user() === null);
    assertSame(PHP_SESSION_NONE, session_status(), 'гостю без cookie сессия не создаётся');
});

test('remember: скользящий срок продлевается при входе', function () {
    $user = User::create('rmslide', 'rmslide@example.com', 'secret123');
    $uid = (int)$user['id'];
    $token = RememberMe::issue($uid);
    $hash = hash('sha256', $token);
    // Искусственно укорачиваем срок и старим выдачу.
    Db::run('UPDATE auth_tokens SET expires_at = ?, created_at = ? WHERE kind = ? AND hash = ?',
        [time() + 100, time() - 1000, 'remember', $hash]);

    rmNewRequest($token);
    assertTrue(Auth::user() !== null);
    $exp = (int)Db::scalar('SELECT expires_at FROM auth_tokens WHERE kind = ? AND hash = ?', ['remember', $hash]);
    assertTrue($exp >= time() + RememberMe::TTL - 5, 'срок продлён до 30 дней');
    assertSame(1, rmCount($uid), 'ротации нет — токен тот же');
});

test('remember: держатель cookie не попадает в гостевой micro-cache', function () {
    $user = User::create('rmcache', 'rmcache@example.com', 'secret123');
    $token = RememberMe::issue((int)$user['id']);

    rmNewRequest($token);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/';
    assertFalse(HttpCache::eligible(), 'remember-cookie исключает гостевой кэш');

    rmNewRequest(null);
    assertTrue(HttpCache::eligible(), 'без cookie главная кэшируется как гостевая');
});

test('remember: потолок токенов на пользователя', function () {
    $user = User::create('rmcap', 'rmcap@example.com', 'secret123');
    $uid = (int)$user['id'];
    for ($i = 0; $i < 12; $i++) {
        RememberMe::issue($uid);
    }
    assertSame(10, rmCount($uid), 'не больше 10 устройств');
});

test('remember: вход с галочкой создаёт токен, без галочки — нет', function () {
    $user = User::create('rmform', 'rmform@example.com', 'secret123');
    $uid = (int)$user['id'];

    $r = authRequest(['action' => 'login', 'ajax' => true, 'post' => [
        'username' => 'rmform', 'password' => 'secret123', 'remember' => '1',
    ]]);
    if ($r === []) return; // proc_open недоступен — пропуск, как в authmodals
    assertSame(200, $r['status']);
    assertSame(1, rmCount($uid), 'галочка создала remember-токен');

    Db::run('DELETE FROM auth_tokens WHERE kind = ?', ['remember']);
    $r2 = authRequest(['action' => 'login', 'ajax' => true, 'post' => [
        'username' => 'rmform', 'password' => 'secret123',
    ]]);
    if ($r2 === []) return;
    assertSame(0, rmCount($uid), 'без галочки remember-токена нет');
});