<?php
declare(strict_types=1);

use App\Core\Session;

/**
 * Регрессия H-1/H-2: чтения не переоткрывают сессию.
 *
 * PHP при повторном session_start() в том же запросе переотправляет
 * Set-Cookie с тем же id: PS(id) переживает закрытие сессии, а send_cookie
 * взводится заново. Раньше каждое чтение (Auth::user(), can(), csrf_field(),
 * old()) после read_and_close стартовало сессию снова — на странице темы это
 * давало ~12 одинаковых Set-Cookie на сообщение и ломало клиенты с лимитом
 * на число заголовков (http.client — 100, Node/undici — 16 КБ).
 *
 * Наблюдаемый признак лишнего старта без HTTP: с неизвестной cookie strict
 * mode на каждом session_start() выдаёт НОВЫЙ id. Если чтения переоткрывают
 * сессию — session_id() «уезжает» на каждом чтении.
 *
 * Обратная сторона того же инварианта: сброшенный извне $_SESSION или сменённый
 * session_id()/cookie — это «новый запрос», и чтение обязано сходить в хранилище
 * (сценарий логина: verifyCsrf → put → следующий запрос).
 */

/** Конец «запроса» и начало нового: cookie есть, сессия не активна. */
function scNewRequest(?string $sid): void
{
    if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
    unset($_SESSION);
    // После write_close PHP удерживает прежний id и игнорирует cookie,
    // поэтому id «пришедшего» запроса задаём явно.
    session_id($sid ?? '');
    $_COOKIE = $sid !== null ? [session_name() => $sid] : [];
}

/** Полный сброс сессионного состояния. */
function scReset(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
    session_id('');
    unset($_SESSION);
    $_COOKIE = [];
}

test('сессия: серия чтений не переоткрывает сессию (H-1)', function () {
    scReset();
    try {
        // Неизвестный id: strict mode выдаст новый — и на каждом лишнем
        // session_start() выдал бы ещё один.
        scNewRequest(bin2hex(random_bytes(16)));
        Session::get('user_id');
        $sid = session_id();
        assertTrue($sid !== '', 'первое чтение открывает сессию');

        for ($i = 0; $i < 25; $i++) {
            Session::get('user_id');
            Session::old('body');
            Session::oldArray('poll');
        }

        assertSame($sid, session_id(), 'повторные чтения не должны создавать новую сессию');
        assertSame(PHP_SESSION_NONE, session_status(), 'чтения не держат write-lock');
    } finally {
        scReset();
    }
});

test('сессия: чтение после сброса $_SESSION перечитывает хранилище', function () {
    scReset();
    try {
        Session::put('user_id', 42);
        $sid = session_id();

        scNewRequest($sid);
        assertSame(42, Session::get('user_id'), 'данные прочитаны из хранилища');

        // «Новый запрос» с тем же id: $_SESSION сброшен извне — данные в памяти
        // больше не наши, чтение обязано перечитать сессию, а не отдать null.
        scNewRequest($sid);
        assertSame(42, Session::get('user_id'), 'чтение после unset($_SESSION) перечитывает сессию');
    } finally {
        scReset();
    }
});

test('сессия: смена cookie перечитывает данные другой сессии', function () {
    scReset();
    try {
        Session::put('user_id', 1);
        $a = session_id();

        scReset();
        Session::put('user_id', 2);
        $b = session_id();
        assertTrue($a !== $b, 'сессии разные');

        scNewRequest($b);
        assertSame(2, Session::get('user_id'));

        scNewRequest($a);
        assertSame(1, Session::get('user_id'), 'чужая cookie не отдаёт данные прежней сессии');
    } finally {
        scReset();
    }
});

test('сессия: гость без cookie — чтения не стартуют сессию', function () {
    scReset();
    try {
        for ($i = 0; $i < 10; $i++) {
            Session::get('user_id');
            Session::old('body');
        }
        assertSame(PHP_SESSION_NONE, session_status());
        assertFalse(isset($_SESSION), 'гостю без cookie сессия не создаётся');
    } finally {
        scReset();
    }
});