<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\FileDB;
use App\Core\Installer;
use App\Core\Router;
use App\Core\Session;
use App\Models\Topic;
use App\Models\User;

/**
 * Первичный администратор и Secure-cookie.
 *
 * 1. Установщик создаёт admin со СЛУЧАЙНЫМ паролем (не admin123), флагом
 *    must_change_password и файлом storage/initial-admin.txt для владельца.
 * 2. Смена пароля снимает флаг и удаляет файл с первичными реквизитами.
 * 3. Гейт Router: пока первичный пароль не сменён, доступ только к профилю/
 *    смене пароля/выходу (JSON-ветка — 403; редиректы — в сквозном csrf-тесте).
 * 4. Session::isHttps() — флаг Secure для session-cookie.
 */

/** Сессионное состояние как после входа пользователя $user. */
function iaLoginSession(array $user): void
{
    if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
    unset($_SESSION);
    Session::start();
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['auth_stamp'] = (int)($user['password_changed_at'] ?? 0);
    $_COOKIE[session_name()] = session_id();
    iaResetAuthMemo();
}

function iaResetAuthMemo(): void
{
    setStatic(Auth::class, 'resolved', false);
    setStatic(Auth::class, 'cached', null);
    setStatic(Auth::class, 'cachedId', 0);
}

function iaSessionReset(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
    $sid = session_id();
    if ($sid !== '') {
        $file = (session_save_path() ?: sys_get_temp_dir()) . '/sess_' . $sid;
        if (is_file($file)) @unlink($file);
        session_id('');
    }
    unset($_SESSION);
    $_COOKIE = [];
    unset($_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTPS'], $_SERVER['REQUEST_SCHEME'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
    iaResetAuthMemo();
}

// ---------- Установщик ----------

test('первичный админ: случайный пароль вместо admin123, флаг смены и файл реквизитов', function () {
    iaSessionReset();
    try {
        Installer::run();

        $admin = User::findByName('admin');
        assertTrue($admin !== null, 'администратор создан');
        assertSame('admin', (string)$admin['role']);
        assertTrue(!empty($admin['must_change_password']), 'флаг обязательной смены пароля выставлен');
        assertFalse(password_verify('admin123', (string)$admin['password_hash']), 'admin123 больше не подходит');

        $file = STORAGE_PATH . '/initial-admin.txt';
        assertTrue(is_file($file), 'файл с первичными реквизитами записан');
        $contents = (string)file_get_contents($file);
        assertTrue(str_contains($contents, 'Логин:  admin'), 'в файле есть логин');
        assertTrue((bool)preg_match('/^Пароль:\s*(\S+)/m', $contents, $m), 'в файле есть пароль');
        $initial = $m[1];
        assertSame(16, strlen($initial), 'пароль — 16 hex-символов');
        assertTrue(ctype_xdigit($initial), 'пароль — hex');
        assertTrue(password_verify($initial, (string)$admin['password_hash']), 'пароль из файла подходит');

        assertTrue(Topic::find(1) !== null, 'приветственная тема на месте — seed не сломан');
    } finally {
        iaSessionReset();
    }
});

// ---------- Смена пароля снимает флаг и убирает файл ----------

test('первичный админ: setPassword снимает флаг и удаляет файл реквизитов', function () {
    iaSessionReset();
    try {
        $user = User::create('admin', 'admin@example.com', 'initial-pass-123');
        FileDB::mutate('users/' . (int)$user['id'], function (array &$data): void {
            $data['must_change_password'] = true;
        });
        FileDB::putNew('initial-admin.txt', 'Пароль: initial-pass-123');

        $updated = User::setPassword((int)$user['id'], 'brand-new-pass-456');
        assertTrue($updated !== null);
        $fresh = User::find((int)$user['id']);
        assertFalse(isset($fresh['must_change_password']), 'флаг снят');
        assertTrue((int)$fresh['password_changed_at'] > 0, 'отметка смены пароля обновлена');
        assertTrue(password_verify('brand-new-pass-456', (string)$fresh['password_hash']));
        assertFalse(is_file(STORAGE_PATH . '/initial-admin.txt'), 'файл реквизитов удалён');
    } finally {
        iaSessionReset();
    }
});

test('первичный админ: смена пароля обычным пользователем не трогает файл реквизитов', function () {
    iaSessionReset();
    try {
        FileDB::putNew('initial-admin.txt', 'Пароль: initial-pass-123');
        $user = User::create('alice', 'alice@example.com', 'secret123');
        User::setPassword((int)$user['id'], 'another-pass-789');
        assertTrue(is_file(STORAGE_PATH . '/initial-admin.txt'), 'чужая смена пароля файл не удаляет');
    } finally {
        iaSessionReset();
    }
});

test('первичный админ: смена пароля гасит сессии с прежней отметкой', function () {
    iaSessionReset();
    try {
        $user = User::create('admin', 'admin@example.com', 'initial-pass-123');
        iaLoginSession($user);
        assertTrue(Auth::user() !== null, 'до смены пароля сессия валидна');

        User::setPassword((int)$user['id'], 'brand-new-pass-456');
        iaResetAuthMemo();
        assertTrue(Auth::user() === null, 'после смены пароля старая auth_stamp недействительна');
    } finally {
        iaSessionReset();
    }
});

// ---------- Гейт Router (JSON-ветка; редиректы — в сквозном csrf-тесте) ----------

test('первичный админ: гейт Router — 403 JSON для несменённого пароля', function () {
    iaSessionReset();
    try {
        seedForum();
        $user = User::create('admin', 'admin@example.com', 'initial-pass-123');
        FileDB::mutate('users/' . (int)$user['id'], function (array &$data): void {
            $data['must_change_password'] = true;
        });
        iaLoginSession($user);
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $_POST = ['_token' => Session::csrfToken(), 'body' => 'попытка ответа'];

        $router = new Router();
        require APP_PATH . '/routes.php';
        $route = $router->resolve('POST', '/topic/1/reply');
        assertTrue($route !== null);

        ob_start();
        $router->invoke('POST', $route);
        $out = (string)ob_get_clean();

        assertSame(403, http_response_code(), 'гейт обязан вернуть 403');
        $json = json_decode($out, true);
        assertTrue(($json['ok'] ?? null) === false, 'ok:false');
        assertTrue(str_contains((string)($json['redirect'] ?? ''), '/profile'), 'редирект в профиль');
    } finally {
        iaSessionReset();
    }
});

// ---------- Secure-cookie ----------

test('secure-cookie: isHttps доверяет серверным индикаторам, а не X-Forwarded-Proto', function () {
    iaSessionReset();
    try {
        assertFalse(Session::isHttps(), 'plain HTTP — не HTTPS');

        $_SERVER['HTTPS'] = 'on';
        assertTrue(Session::isHttps(), 'HTTPS=on');
        $_SERVER['HTTPS'] = 'off';
        assertFalse(Session::isHttps(), 'HTTPS=off — не HTTPS');
        unset($_SERVER['HTTPS']);

        $_SERVER['REQUEST_SCHEME'] = 'https';
        assertTrue(Session::isHttps(), 'REQUEST_SCHEME=https');
        unset($_SERVER['REQUEST_SCHEME']);

        // XFP ставит прокси/CDN и он подделываем: доверять ему нельзя — иначе
        // за прокси с XFP=https клиент по HTTP получит Secure-cookie, не вернёт
        // её и словит 419 на логине. Регрессия того самого бага.
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        assertFalse(Session::isHttps(), 'X-Forwarded-Proto=https сам по себе НЕ включает Secure');
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
        assertFalse(Session::isHttps(), 'X-Forwarded-Proto=http — не HTTPS');
    } finally {
        iaSessionReset();
    }
});