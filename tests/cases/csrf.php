<?php
declare(strict_types=1);

use App\Core\Router;
use App\Core\Session;

/**
 * CSRF: регрессия «вечного 419» и сквозная проверка POST-пути.
 *
 * Баг: verifyCsrf() после boot(false) требовала PHP_SESSION_ACTIVE, но
 * read_and_close сразу закрывает сессию (статус NONE) — проверка отклоняла
 * ЛЮБОЙ POST, включая запросы с валидным токеном. Контроллерные тесты звали
 * контроллеры напрямую, минуя Router, поэтому дыра не ловилась.
 *
 * Три уровня покрытия:
 *  1. Session::verifyCsrf() на настоящих PHP-сессиях — эмуляция двух запросов
 *     (выдача токена в write-сессии → проверка в read_and_close-сессии);
 *  2. централизованный гейт Router::invoke() — 419 без токена / с неверным;
 *  3. сквозной HTTP-сценарий на встроенном сервере PHP: реальные cookie,
 *     установка, вход, смена первичного пароля, тема, выход. Без proc_open — пропуск.
 *     Этап 0: первичный пароль читается из журнала сервера (error_log),
 *     файл initial-admin.txt установщик больше не создаёт.
 *     Если loopback-коннект заблокирован окружением — HTTP-уровень пропускается.
 */

/** Полный сброс сессионного состояния (между тестами). */
function csrfSessionReset(): void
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
}

/** Конец «запроса» и начало нового: cookie есть, сессия не активна. */
function csrfNewRequest(?string $sid): void
{
    if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
    unset($_SESSION);
    // Явно задаём id «пришедшего» запроса: после write_close PHP удерживает
    // прежний id и игнорирует cookie, поэтому session_id('') здесь нельзя —
    // он заставит strict mode сгенерировать новый id вместо чтения сессии.
    session_id($sid ?? '');
    $_COOKIE = $sid !== null ? [session_name() => $sid] : [];
}

// ---------- Уровень 1: Session::verifyCsrf ----------

test('csrf: токен из прошлого запроса проходит проверку (регрессия вечного 419)', function () {
    csrfSessionReset();
    try {
        $token = Session::csrfToken();
        assertTrue($token !== '', 'токен должен быть выдан');
        $sid = session_id();

        csrfNewRequest($sid);
        assertTrue(Session::verifyCsrf($token), 'валидный токен обязан приниматься после read_and_close');
        assertSame(PHP_SESSION_NONE, session_status(), 'проверка не должна держать write-lock сессии');
    } finally {
        csrfSessionReset();
    }
});

test('csrf: гость без cookie — отказ, сессия не стартует', function () {
    csrfSessionReset();
    try {
        assertFalse(Session::verifyCsrf('любой-токен'));
        assertSame(PHP_SESSION_NONE, session_status());
        assertFalse(isset($_SESSION), 'гостю без cookie сессия не создаётся');
    } finally {
        csrfSessionReset();
    }
});

test('csrf: неверный, пустой и нестроковый токен отклоняются', function () {
    csrfSessionReset();
    try {
        $token = Session::csrfToken();
        csrfNewRequest(session_id());
        $wrong = ($token[0] === 'a' ? 'b' : 'a') . substr($token, 1);
        assertFalse(Session::verifyCsrf($wrong), 'неверный токен');
        assertFalse(Session::verifyCsrf(''), 'пустой токен');
        assertFalse(Session::verifyCsrf(null), 'null вместо токена');
        assertFalse(Session::verifyCsrf([$token]), 'массив вместо токена');
        assertTrue(Session::verifyCsrf($token), 'верный токен после серии отказов');
        assertTrue(Session::verifyCsrf($token), 'повторная проверка в том же запросе');
    } finally {
        csrfSessionReset();
    }
});

test('csrf: неизвестная cookie (strict mode) — отказ', function () {
    csrfSessionReset();
    try {
        csrfNewRequest(bin2hex(random_bytes(16)));
        assertFalse(Session::verifyCsrf('x'));
        assertFalse(isset($_SESSION['_token']), 'чужая cookie не должна подхватывать токен');
    } finally {
        csrfSessionReset();
    }
});

test('csrf: сессия без токена — отказ', function () {
    csrfSessionReset();
    try {
        Session::put('some', 'value');
        csrfNewRequest(session_id());
        assertFalse(Session::verifyCsrf('value'));
    } finally {
        csrfSessionReset();
    }
});

test('csrf: запись после проверки открывает write-сессию (сценарий логина)', function () {
    csrfSessionReset();
    try {
        $token = Session::csrfToken();
        $sid = session_id();
        csrfNewRequest($sid);
        assertTrue(Session::verifyCsrf($token));
        Session::put('user_id', 42); // Auth::login пишет в сессию после гейта
        assertSame(PHP_SESSION_ACTIVE, session_status());
        csrfNewRequest($sid);
        assertSame(42, Session::get('user_id'), 'запись после read_and_close должна сохраниться');
    } finally {
        csrfSessionReset();
    }
});

// ---------- Уровень 2: централизованный гейт Router ----------

test('csrf: Router отклоняет POST без токена — 419', function () {
    csrfSessionReset();
    try {
        seedForum();
        $router = new Router();
        require APP_PATH . '/routes.php';
        ob_start();
        $router->dispatch('POST', '/login');
        $html = (string)ob_get_clean();
        assertSame(419, http_response_code());
        assertTrue(str_contains($html, '419'), 'страница ошибки 419');
    } finally {
        csrfSessionReset();
    }
});

test('csrf: Router отклоняет POST с неверным токеном — 419', function () {
    csrfSessionReset();
    try {
        seedForum();
        $token = Session::csrfToken();
        csrfNewRequest(session_id());
        $_POST = ['_token' => 'wrong-' . $token, 'username' => 'admin', 'password' => 'x'];
        $router = new Router();
        require APP_PATH . '/routes.php';
        ob_start();
        $router->dispatch('POST', '/login');
        $html = (string)ob_get_clean();
        assertSame(419, http_response_code());
        assertTrue(str_contains($html, '419'));
    } finally {
        csrfSessionReset();
    }
});

// ---------- Уровень 3: сквозной HTTP-сценарий ----------

function csrfHttpCopy(string $src, string $dst): void
{
    if (!is_dir($dst)) mkdir($dst, 0775, true);
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $item) {
        $target = $dst . '/' . $it->getSubPathname();
        if ($item->isDir()) { if (!is_dir($target)) mkdir($target, 0775, true); }
        else copy($item->getPathname(), $target);
    }
}

/**
 * HTTP без curl: streams + ручной jar cookie, редиректы не следуем.
 * @return array{status:int, headers:string[], body:string, setCookies:string[]}
 */
function csrfHttpReq(string $method, string $url, array $post = [], array $headers = [], array &$jar = []): array
{
    $h = $headers;
    if ($post !== []) $h[] = 'Content-Type: application/x-www-form-urlencoded';
    if ($jar !== []) {
        $pairs = [];
        foreach ($jar as $k => $v) $pairs[] = $k . '=' . $v;
        $h[] = 'Cookie: ' . implode('; ', $pairs);
    }
    $ctx = stream_context_create(['http' => [
        'method'          => $method,
        'header'          => implode("\r\n", $h),
        'content'         => $post === [] ? '' : http_build_query($post),
        'follow_location' => 0,
        'ignore_errors'   => true,
        'timeout'         => 20,
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) fail('HTTP-запрос не удался: ' . $method . ' ' . $url);
    $raw = $http_response_header ?? [];
    $status = 0;
    $setCookies = [];
    foreach ($raw as $line) {
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m)) $status = (int)$m[1];
        if (stripos($line, 'Set-Cookie:') === 0) {
            $setCookies[] = $line;
            $pair = explode(';', trim(substr($line, strlen('Set-Cookie:'))), 2)[0];
            if (str_contains($pair, '=')) {
                [$k, $v] = explode('=', $pair, 2);
                $jar[trim($k)] = trim($v);
            }
        }
    }
    return ['status' => $status, 'headers' => $raw, 'body' => $body, 'setCookies' => $setCookies];
}

function csrfHttpHeader(array $resp, string $name): string
{
    foreach ($resp['headers'] as $line) {
        if (stripos($line, $name . ':') === 0) return trim(substr($line, strlen($name) + 1));
    }
    return '';
}

if (!function_exists('proc_open')) {
    echo "  (пропуск сквозного HTTP-теста: proc_open недоступен)\n";
    return;
}

test('csrf: сквозной HTTP — установка, вход, смена первичного пароля, тема, выход', function () {
    // Пре-проверка: может ли процесс вообще подключиться к собственному
    // loopback-листенеру. На части хостингов loopback-коннект заблокирован —
    // тогда HTTP-уровень честно пропускаем (это не регрессия форума).
    $cap = @stream_socket_server('tcp://127.0.0.1:0', $ce, $cs);
    if ($cap === false) {
        echo "  (пропуск HTTP-теста: нет loopback-сокета: {$cs})\n";
        return;
    }
    $capName = stream_socket_get_name($cap, false);
    $capPort = (int)substr($capName, strrpos($capName, ':') + 1);
    $capConn = @fsockopen('127.0.0.1', $capPort, $e1, $e2, 1.0);
    if ($capConn === false) {
        fclose($cap);
        echo "  (пропуск HTTP-теста: loopback-коннект заблокирован окружением)\n";
        return;
    }
    fclose($capConn);
    @stream_socket_accept($cap, 0.1);
    fclose($cap);

    $dst = sys_get_temp_dir() . '/e2e4-csrf-http-' . bin2hex(random_bytes(6));
    mkdir($dst . '/sess', 0775, true);
    csrfHttpCopy(BASE_PATH . '/app', $dst . '/app');
    csrfHttpCopy(BASE_PATH . '/public', $dst . '/public');

    $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($probe === false) fail('не удалось получить свободный порт: ' . $errstr);
    $name = stream_socket_get_name($probe, false);
    $port = (int)substr($name, strrpos($name, ':') + 1);
    fclose($probe);

    // error_log в файл: установщик выдаёт первичный пароль администратора
    // в журнал сервера (этап 0), оттуда его и читает шаг 5.
    $proc = proc_open(
        [PHP_BINARY, '-d', 'display_errors=0', '-d', 'error_log=' . $dst . '/error.log',
         '-d', 'session.save_path=' . $dst . '/sess',
         '-S', '127.0.0.1:' . $port, '-t', 'public', 'public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes, $dst
    );
    if (!is_resource($proc)) fail('не удалось запустить встроенный сервер PHP');
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $base = 'http://127.0.0.1:' . $port;
    try {
        $up = false;
        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline) {
            $st = proc_get_status($proc);
            if (!$st['running']) break;
            $conn = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.3);
            if ($conn) { fclose($conn); $up = true; break; }
            usleep(50000);
        }
        if (!$up) {
            fail('сервер не поднялся за 20с: ' . (string)stream_get_contents($pipes[2]) . (string)stream_get_contents($pipes[1]));
        }

        $jar = [];

        // 1. Гостевая главная: 200 и без Set-Cookie (ленивые сессии)
        $r = csrfHttpReq('GET', $base . '/', [], [], $jar);
        assertSame(200, $r['status'], 'главная должна открыться');
        assertSame([], $r['setCookies'], 'гостевая GET не должна выдавать cookie');

        // 2. POST без токена — 419
        $r = csrfHttpReq('POST', $base . '/login', ['username' => 'admin', 'password' => 'x'], [], $jar);
        assertSame(419, $r['status'], 'POST без CSRF-токена обязан отклоняться');

        // 3. Выдача токена модальному окну
        $r = csrfHttpReq('GET', $base . '/auth/csrf', [], [], $jar);
        assertSame(200, $r['status']);
        $token = (string)(json_decode($r['body'], true)['token'] ?? '');
        assertTrue((bool)preg_match('/^[0-9a-f]{64}$/', $token), 'токен — 64 hex');
        assertTrue(isset($jar[session_name()]), 'сессия выдана cookie');
        $cookieLine = implode(' ', $r['setCookies']);
        assertTrue(stripos($cookieLine, 'httponly') !== false, 'cookie HttpOnly');
        assertTrue(stripos($cookieLine, 'samesite=lax') !== false, 'cookie SameSite=Lax');

        // 4. Неверный токен — 419
        $r = csrfHttpReq('POST', $base . '/login',
            ['username' => 'admin', 'password' => 'x', '_token' => str_repeat('0', 64)], [], $jar);
        assertSame(419, $r['status'], 'неверный токен обязан отклоняться');

        // 5. Первоначальный пароль — из журнала установщика, не admin123;
        //    файл initial-admin.txt больше не создаётся.
        $credFile = $dst . '/storage/initial-admin.txt';
        clearstatcache(true, $credFile);
        assertFalse(is_file($credFile), 'файл реквизитов не создаётся — пароль выдаётся в журнал сервера');
        $initial = '';
        $logDeadline = microtime(true) + 3;
        while (microtime(true) < $logDeadline) {
            clearstatcache(true, $dst . '/error.log');
            if (is_file($dst . '/error.log')
                && preg_match('/первоначальный пароль:\s*([0-9a-f]{16})/u', (string)file_get_contents($dst . '/error.log'), $m)) {
                $initial = $m[1];
                break;
            }
            usleep(50000);
        }
        assertTrue($initial !== '' && $initial !== 'admin123', 'первичный пароль случайный, не admin123');

        // 6. Дефолтный admin123 больше не работает
        $r = csrfHttpReq('POST', $base . '/login',
            ['username' => 'admin', 'password' => 'admin123', '_token' => $token],
            ['X-Requested-With: XMLHttpRequest'], $jar);
        assertSame(422, $r['status'], 'admin123 обязан отклоняться');

        // 7. Вход с первичным паролем (РЕГРЕССИЯ CSRF: был вечный 419)
        $r = csrfHttpReq('POST', $base . '/login',
            ['username' => 'admin', 'password' => $initial, '_token' => $token],
            ['X-Requested-With: XMLHttpRequest'], $jar);
        assertSame(200, $r['status'], 'валидный токен обязан приниматься: ' . substr($r['body'], 0, 200));
        assertTrue((json_decode($r['body'], true)['ok'] ?? false) === true, 'ответ ok:true');

        // 8. Первичный пароль не сменён — админка и запись закрыты гейтом
        $r = csrfHttpReq('GET', $base . '/admin', [], [], $jar);
        assertSame(302, $r['status'], 'админка закрыта до смены пароля');
        assertTrue(str_contains(csrfHttpHeader($r, 'Location'), '/profile'), 'гейт ведёт в профиль');
        $r = csrfHttpReq('POST', $base . '/section/1/new-topic',
            ['title' => 'До смены', 'body' => 'тело', '_token' => $token], [], $jar);
        assertSame(302, $r['status'], 'создание темы закрыто до смены пароля');
        assertTrue(str_contains(csrfHttpHeader($r, 'Location'), '/profile'), 'гейт ведёт в профиль');

        // 9. Смена первичного пароля
        $newPass = 'N3w-Secure-Pass!';
        $r = csrfHttpReq('POST', $base . '/profile/password',
            ['current_password' => $initial, 'password' => $newPass, 'password_confirm' => $newPass, '_token' => $token],
            [], $jar);
        assertSame(302, $r['status'], 'смена пароля — редирект в профиль: ' . substr($r['body'], 0, 200));
        clearstatcache(true, $credFile);
        assertFalse(is_file($credFile), 'файл с первичным паролем не появляется и после смены');

        // 10. После смены админка и профиль доступны
        $r = csrfHttpReq('GET', $base . '/admin', [], [], $jar);
        assertSame(200, $r['status'], 'админка доступна после смены пароля');
        $r = csrfHttpReq('GET', $base . '/profile', [], [], $jar);
        assertSame(200, $r['status'], 'профиль доступен');

        // 11. Создание темы обычным POST (не AJAX): редирект на тему
        $marker = 'CSRF_E2E_' . bin2hex(random_bytes(4));
        $r = csrfHttpReq('POST', $base . '/section/1/new-topic',
            ['title' => 'Тема CSRF-теста', 'body' => 'Тело ' . $marker, '_token' => $token], [], $jar);
        assertSame(302, $r['status'], 'создание темы — редирект');
        $loc = csrfHttpHeader($r, 'Location');
        assertTrue((bool)preg_match('~/topic/(\d+)$~', $loc, $m), 'Location ведёт на тему: ' . $loc);
        $topicId = (int)$m[1];

        // 12. Тема и тело видны
        $r = csrfHttpReq('GET', $base . '/topic/' . $topicId, [], [], $jar);
        assertSame(200, $r['status']);
        assertTrue(str_contains($r['body'], $marker), 'тело темы на странице');

        // 13. Ответ без токена — 419 даже с валидной сессией
        $r = csrfHttpReq('POST', $base . '/topic/' . $topicId . '/reply', ['body' => 'без токена'], [], $jar);
        assertSame(419, $r['status'], 'POST без токена отклоняется и у авторизованных');

        // 14. Выход: без токена — 419; с токеном — 302; профиль снова закрыт
        $r = csrfHttpReq('POST', $base . '/logout', [], [], $jar);
        assertSame(419, $r['status']);
        $r = csrfHttpReq('POST', $base . '/logout', ['_token' => $token], [], $jar);
        assertSame(302, $r['status']);
        $r = csrfHttpReq('GET', $base . '/profile', [], [], $jar);
        assertSame(302, $r['status'], 'после выхода профиль закрыт');
    } finally {
        @stream_get_contents($pipes[1]);
        @stream_get_contents($pipes[2]);
        @fclose($pipes[1]);
        @fclose($pipes[2]);
        $st = proc_get_status($proc);
        if ($st['running']) @proc_terminate($proc);
        $deadline = microtime(true) + 3;
        while (microtime(true) < $deadline) {
            $st = proc_get_status($proc);
            if (!$st['running']) break;
            usleep(50000);
        }
        @proc_close($proc);
        rrmdir($dst);
    }
});