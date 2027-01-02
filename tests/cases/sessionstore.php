<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Session;
use App\Core\SessionStore;

/**
 * SessionStore: create_sid()/validateId() (обязательны с PHP 9.0).
 *
 * validateId() включает настоящий use_strict_mode: без него валидатор PHP —
 * заглушка, принимающая любой id из cookie, и неизвестная cookie НЕ换新ялась
 * на новый id. Здесь закреплены: формат/уникальность create_sid, состояния
 * validateId (неизвестный/живой/протухший/пустые данные) и ротация id на
 * уровне Session при неизвестной и протухшей cookie.
 */

/** Конец «запроса» и начало нового: cookie есть, сессия не активна. */
function ssNewRequest(?string $sid): void
{
    if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
    unset($_SESSION);
    // После write_close PHP удерживает прежний id и игнорирует cookie,
    // поэтому id «пришедшего» запроса задаём явно.
    session_id($sid ?? '');
    $_COOKIE = $sid !== null ? [session_name() => $sid] : [];
}

/** Полный сброс сессионного состояния. */
function ssReset(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
    session_id('');
    unset($_SESSION);
    $_COOKIE = [];
}

test('сессии: create_sid — 32 hex-символа, id уникальны', function () {
    $store = new SessionStore();
    $ids = [];
    for ($i = 0; $i < 50; $i++) {
        $id = $store->create_sid();
        assertTrue(preg_match('/^[0-9a-f]{32}$/', $id) === 1, 'id — 32 hex-символа');
        $ids[$id] = true;
    }
    assertSame(50, count($ids), 'id не повторяются');
});

test('сессии: validateId — неизвестный и протухший невалидны, живой валиден', function () {
    $store = new SessionStore();
    $unknown = bin2hex(random_bytes(16));
    assertFalse($store->validateId($unknown), 'неизвестный id невалиден');

    $live = $store->create_sid();
    $store->write($live, 'user_id|i:42;');
    assertTrue($store->validateId($live), 'живая строка валидна');
    assertSame('user_id|i:42;', $store->read($live));

    Db::run('UPDATE sessions SET expires_at = ? WHERE id = ?', [time() - 1, $live]);
    assertFalse($store->validateId($live), 'протухшая строка невалидна');
    assertSame('', $store->read($live), 'read протухшей сессии — пустая строка');
});

test('сессии: validateId — строка с пустыми данными валидна', function () {
    $store = new SessionStore();
    $id = $store->create_sid();
    $store->write($id, '');
    assertTrue($store->validateId($id), 'существующая сессия с пустыми данными валидна');
    assertSame('', $store->read($id));
});

test('сессии: strict mode отклоняет неизвестную cookie — выдаётся новый id', function () {
    ssReset();
    try {
        $unknown = bin2hex(random_bytes(16));
        ssNewRequest($unknown);
        Session::get('user_id');
        $sid = session_id();
        assertTrue($sid !== '', 'сессия открыта');
        assertTrue($sid !== $unknown, 'неизвестный id заменён новым (validateId + create_sid)');
    } finally {
        ssReset();
    }
});

test('сессии: живая cookie сохраняет id, протухшая заменяется новым', function () {
    ssReset();
    try {
        Session::put('user_id', 7);
        $sid = session_id();

        ssNewRequest($sid); // write_close записал строку в sessions
        assertSame(7, Session::get('user_id'));
        assertSame($sid, session_id(), 'живой id не ротируется на чтении');

        ssNewRequest($sid);
        Db::run('UPDATE sessions SET expires_at = ? WHERE id = ?', [time() - 1, $sid]);
        assertSame(null, Session::get('user_id'), 'протухшая сессия пуста');
        assertTrue(session_id() !== $sid, 'протухший id заменён новым');
    } finally {
        ssReset();
    }
});