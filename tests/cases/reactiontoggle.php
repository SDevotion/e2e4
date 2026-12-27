<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Post;
use App\Models\Reaction;
use App\Models\Settings;
use App\Models\Topic;

/**
 * Тумблер: правила постановки проверяются ВНУТРИ транзакции (guard), а не
 * снаружи. Иначе параллельное снятие отметки между проверкой и записью
 * превратило бы проверенное «снятие» в непроверенную постановку (закрытая
 * тема / скрытая или чужая приватная реакция).
 *
 * Лимит личных реакций проверяется под тем же BEGIN IMMEDIATE, что и вставка:
 * два параллельных создания не должны оба пройти проверку.
 */

/** Пользователь с валидными FK: NOT NULL без дефолта — см. миграцию 4. */
function reactionToggleUser(string $name): int
{
    Db::run(
        'INSERT INTO users(username, name_key, email, email_key, password_hash, created_at) VALUES(?,?,?,?,?,?)',
        [$name, $name, $name . '@example.com', $name . '@example.com', 'x', time()]
    );
    return (int)Db::pdo()->lastInsertId();
}

/** @return array{0:int,1:int,2:int,3:int} topicId, postId, userId, reactionId */
function reactionToggleSetup(string $user = 'rt1'): array
{
    seedForum();
    $uid = reactionToggleUser($user);
    $tid = (int)Topic::create(1, $uid, 'Тема')['id'];
    $pid = (int)Post::create($tid, $uid, 'тело')['id'];
    $up  = ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
    $rid = (int)Reaction::create('Лайк', 0, true, 1, $up)['id'];
    return [$tid, $pid, $uid, $rid];
}

test('reactions: guard тумблера исполняется внутри транзакции при постановке', function () {
    [$tid, $pid, $uid, $rid] = reactionToggleSetup();
    $calls = 0;
    $inTx  = null;
    $res = Reaction::toggle($tid, $pid, $uid, $rid, static function () use (&$calls, &$inTx): ?string {
        $calls++;
        $inTx = Db::inTransaction();
        return null;
    });
    assertSame(true, $res, 'отметка поставлена');
    assertSame(1, $calls, 'guard вызван ровно один раз');
    assertSame(true, $inTx, 'guard исполняется внутри write-транзакции');
    assertTrue(Reaction::markExists($tid, $pid, $uid, $rid));
});

test('reactions: отказ guard — отметки нет и ревизия темы не тронута', function () {
    [$tid, $pid, $uid, $rid] = reactionToggleSetup();
    $before = Db::version('topic:' . $tid);
    $res = Reaction::toggle($tid, $pid, $uid, $rid, static fn (): string => 'Тема закрыта — новые реакции недоступны.');
    assertSame('Тема закрыта — новые реакции недоступны.', $res, 'отказ возвращён строкой');
    assertFalse(Reaction::markExists($tid, $pid, $uid, $rid), 'отметка не появилась');
    assertSame($before, Db::version('topic:' . $tid), 'ревизия темы не бампилась');
});

test('reactions: снятие своей отметки guard не вызывает', function () {
    [$tid, $pid, $uid, $rid] = reactionToggleSetup();
    assertSame(true, Reaction::toggle($tid, $pid, $uid, $rid));
    $calls = 0;
    $res = Reaction::toggle($tid, $pid, $uid, $rid, static function () use (&$calls): string {
        $calls++;
        return 'запрещено';
    });
    assertSame(false, $res, 'отметка снята');
    assertSame(0, $calls, 'правила постановки к снятию не применяются');
    assertFalse(Reaction::markExists($tid, $pid, $uid, $rid));
});

test('reactions: закрытая тема — guard читает свежий флаг и отказывает', function () {
    [$tid, $pid, $uid, $rid] = reactionToggleSetup();
    Db::run('UPDATE topics SET is_closed = 1 WHERE id = ?', [$tid]);
    $guard = static function () use ($tid): ?string {
        $closed = Db::scalar('SELECT is_closed FROM topics WHERE id = ?', [$tid]);
        return (int)$closed === 1 ? 'Тема закрыта — новые реакции недоступны.' : null;
    };
    assertSame('Тема закрыта — новые реакции недоступны.', Reaction::toggle($tid, $pid, $uid, $rid, $guard));
    assertFalse(Reaction::markExists($tid, $pid, $uid, $rid));
});

test('reactions: лимит личных реакций соблюдается атомарно', function () {
    $uid = reactionToggleUser('rt2');
    $s = Settings::reactions();
    $s['personal_limit'] = 1;
    Settings::saveReactions($s);
    $up = ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];

    $first = Reaction::create('Первая', $uid, true, 0, $up);
    assertTrue(!empty($first['ok']), 'первая создана');
    $second = Reaction::create('Вторая', $uid, true, 0, $up);
    assertFalse(!empty($second['ok']), 'вторая отклонена');
    assertTrue(str_contains((string)$second['error'], 'лимит'), 'сообщение про лимит');
    assertSame(1, count(Reaction::personalFor($uid)), 'в каталоге ровно одна личная');
});

test('reactions: personal_limit=0 запрещает создание даже с правом', function () {
    $uid = reactionToggleUser('rt3');
    $s = Settings::reactions();
    $s['personal_limit'] = 0;
    Settings::saveReactions($s);
    $up = ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
    $r = Reaction::create('Нельзя', $uid, true, 0, $up);
    assertFalse(!empty($r['ok']));
    assertSame(0, count(Reaction::personalFor($uid)));
});

test('reactions: глобальный каталог лимитом личных не ограничен', function () {
    $s = Settings::reactions();
    $s['personal_limit'] = 0;
    Settings::saveReactions($s);
    $up = ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
    $r = Reaction::create('Глобальная', 0, true, 1, $up);
    assertTrue(!empty($r['ok']), 'админский каталог не зависит от personal_limit');
});