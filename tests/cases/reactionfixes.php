<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Request;
use App\Models\Post;
use App\Models\Reaction;
use App\Models\Role;
use App\Models\Topic;

/**
 * Регрессии батча фиксов реакций:
 *  - версия содержимого в адресе иконки (мутабельный URL нельзя кэшировать надолго);
 *  - квота глобального каталога: личные реакции не вытесняются пикером;
 *  - желаемое состояние тумблера: повтор не инвертирует результат;
 *  - название только из невидимых символов отклоняется, emoji не ломается;
 *  - мутация не принимает значения из query-строки;
 *  - тумблер бампает и ревизию раздела (лента раздела показывает счётчики).
 */

function reactionFixesUser(string $name): int
{
    Db::run(
        'INSERT INTO users(username, name_key, email, email_key, password_hash, created_at) VALUES(?,?,?,?,?,?)',
        [$name, $name, $name . '@example.com', $name . '@example.com', 'x', time()]
    );
    return (int)Db::pdo()->lastInsertId();
}

function reactionFixesUpload(): array
{
    return ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
}

test('reactions: адрес иконки несёт версию содержимого', function () {
    $id = (int)Reaction::create('Иконка', 0, true, 1, reactionFixesUpload())['id'];
    $r = Reaction::find($id);
    $v = Reaction::version($r);
    assertTrue($v !== '', 'версия заполнена при создании');
    assertTrue(str_contains(Reaction::url($id, $v), '?v=' . $v));
    assertFalse(str_contains(Reaction::url($id), '?v='), 'без версии — прежний адрес');
});

test('reactions: большой глобальный каталог не вытесняет личные из пикера', function () {
    $uid = reactionFixesUser('rfx1');
    $up = reactionFixesUpload();
    for ($i = 1; $i <= 80; $i++) Reaction::create('Глобальная ' . $i, 0, true, $i, $up);
    $own = (int)Reaction::create('Моя', $uid, true, 0, $up)['id'];
    // Свои личные в пикере — только с правом reaction.personal.
    Role::create('rfxpersonal', 'Личные реакции', 1, ['reaction.personal' => true]);
    Db::run('UPDATE users SET role = ? WHERE id = ?', ['rfxpersonal', $uid]);

    Reaction::flush();
    $ids = array_column(Reaction::availableFor($uid), 'id');
    assertTrue(in_array($own, $ids, true), 'личная реакция доступна в пикере');
    assertTrue(count($ids) <= 100, 'потолок пикера соблюдён');
});

test('reactions: желаемое состояние делает повтор безопасным', function () {
    seedForum();
    $uid = reactionFixesUser('rfx2');
    $tid = (int)Topic::create(1, $uid, 'Тема')['id'];
    $pid = (int)Post::create($tid, $uid, 'тело')['id'];
    $rid = (int)Reaction::create('Лайк', 0, true, 1, reactionFixesUpload())['id'];

    assertSame(true, Reaction::toggle($tid, $pid, $uid, $rid, null, true));
    assertSame(true, Reaction::toggle($tid, $pid, $uid, $rid, null, true), 'повтор не снимает');
    assertTrue(Reaction::markExists($tid, $pid, $uid, $rid));

    assertSame(false, Reaction::toggle($tid, $pid, $uid, $rid, null, false));
    assertSame(false, Reaction::toggle($tid, $pid, $uid, $rid, null, false), 'повтор не ставит');
    assertFalse(Reaction::markExists($tid, $pid, $uid, $rid));

    // Без desired контракт тумблера прежний.
    assertSame(true, Reaction::toggle($tid, $pid, $uid, $rid));
    assertSame(false, Reaction::toggle($tid, $pid, $uid, $rid));
});

test('reactions: название из невидимых символов отклоняется, emoji проходит', function () {
    assertTrue(Reaction::titleError('Лайк') === null);
    assertTrue(Reaction::titleError("\u{200B}\u{200B}") !== null, 'zero-width — не название');
    assertTrue(Reaction::titleError("\u{00A0}\u{00A0}") !== null, 'nbsp — не название');
    assertTrue(Reaction::titleError('👍🏽') === null, 'emoji с модификатором не ломается');
    assertTrue(Reaction::titleError('А') !== null, 'короткое — по-прежнему ошибка длины');
});

test('reactions: мутация не берёт значение из query-строки', function () {
    $post = $_POST; $get = $_GET;
    try {
        $_POST = []; $_GET = ['enabled' => '1'];
        assertSame('', Request::post('enabled'), 'снятый чекбокс не подменяется query');
        assertSame('1', Request::input('enabled'), 'input() сохраняет прежнее поведение');
        $_POST = ['enabled' => '1'];
        assertSame('1', Request::post('enabled'));
    } finally {
        $_POST = $post; $_GET = $get;
    }
});

test('reactions: тумблер бампает ревизию раздела темы', function () {
    seedForum();
    $uid = reactionFixesUser('rfx3');
    $tid = (int)Topic::create(1, $uid, 'Тема')['id'];
    $pid = (int)Post::create($tid, $uid, 'тело')['id'];
    $rid = (int)Reaction::create('Лайк', 0, true, 1, reactionFixesUpload())['id'];

    $before = Db::version('section:1');
    Reaction::toggle($tid, $pid, $uid, $rid);
    assertTrue(Db::version('section:1') > $before, 'лента раздела инвалидируется сразу');
});