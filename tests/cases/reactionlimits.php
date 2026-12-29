<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Post;
use App\Models\Reaction;
use App\Models\Settings;
use App\Models\Topic;

/**
 * Лимиты реакций: потолок разных отметок на одном сообщении от одного
 * пользователя и квота диска на личные реакции. Оба проверяются внутри
 * транзакции записи; снятие своей отметки лимитов не требует.
 * Порядок чипов — по позиции каталога, а не по id реакции.
 */

function reactionLimitsUser(string $name): int
{
    Db::run(
        'INSERT INTO users(username, name_key, email, email_key, password_hash, created_at) VALUES(?,?,?,?,?,?)',
        [$name, $name, $name . '@example.com', $name . '@example.com', 'x', time()]
    );
    return (int)Db::pdo()->lastInsertId();
}

function reactionLimitsUp(int $size = 3, string $raw = 'abc'): array
{
    return ['ext' => 'png', 'size' => $size, 'width' => 1, 'height' => 1, 'raw' => $raw];
}

/** @return array{0:int,1:int,2:int} тема, сообщение, пользователь */
function reactionLimitsPost(string $name): array
{
    seedForum();
    $uid = reactionLimitsUser($name);
    $tid = (int)Topic::create(1, $uid, 'Тема')['id'];
    $pid = (int)Post::create($tid, $uid, 'тело')['id'];
    return [$tid, $pid, $uid];
}

test('reactions: настройки лимитов — умолчания и clamp', function () {
    $s = Settings::reactions();
    assertSame(Settings::REACT_DEFAULT_PER_POST, $s['max_per_post']);
    assertSame(Settings::REACT_DEFAULT_QUOTA, $s['personal_quota_kb']);
    $s['max_per_post'] = 9999;
    $s['personal_quota_kb'] = -5;
    Settings::saveReactions($s);
    $r = Settings::reactions();
    assertSame(Settings::REACT_PER_POST_MAX, $r['max_per_post'], 'clamp сверху');
    assertSame(Settings::REACT_QUOTA_MIN, $r['personal_quota_kb'], 'clamp снизу');
});

test('reactions: потолок отметок на сообщении соблюдается, снятие разрешено', function () {
    [$tid, $pid, $uid] = reactionLimitsPost('rl1');
    $s = Settings::reactions();
    $s['max_per_post'] = 2;
    Settings::saveReactions($s);
    $up = reactionLimitsUp();
    $a = (int)Reaction::create('Альфа', 0, true, 1, $up)['id'];
    $b = (int)Reaction::create('Бета', 0, true, 2, $up)['id'];
    $c = (int)Reaction::create('Гамма', 0, true, 3, $up)['id'];

    assertSame(true, Reaction::toggle($tid, $pid, $uid, $a));
    assertSame(true, Reaction::toggle($tid, $pid, $uid, $b));
    $third = Reaction::toggle($tid, $pid, $uid, $c);
    assertTrue(is_string($third), 'третья отметка отклонена');
    assertFalse(Reaction::markExists($tid, $pid, $uid, $c), 'отметки нет');

    // Снятие своей отметки лимит не проверяет.
    assertSame(false, Reaction::toggle($tid, $pid, $uid, $a));
    assertSame(true, Reaction::toggle($tid, $pid, $uid, $c), 'после снятия место освободилось');
});

test('reactions: max_per_post = 0 снимает потолок', function () {
    [$tid, $pid, $uid] = reactionLimitsPost('rl2');
    $s = Settings::reactions();
    $s['max_per_post'] = 0;
    Settings::saveReactions($s);
    $up = reactionLimitsUp();
    for ($i = 1; $i <= 5; $i++) {
        $rid = (int)Reaction::create('Р' . $i, 0, true, $i, $up)['id'];
        assertSame(true, Reaction::toggle($tid, $pid, $uid, $rid));
    }
    assertSame(5, (int)Db::scalar('SELECT COUNT(*) FROM post_reactions WHERE topic_id = ? AND post_id = ?', [$tid, $pid]));
});

test('reactions: квота диска ограничивает создание и замену личных', function () {
    $uid = reactionLimitsUser('rl3');
    $s = Settings::reactions();
    $s['personal_quota_kb'] = 1; // 1024 байта
    Settings::saveReactions($s);

    $first = Reaction::create('Первая', $uid, true, 0, reactionLimitsUp(600, 'aaa'));
    assertTrue(!empty($first['ok']), 'первая влезает');
    $id = (int)$first['id'];

    $second = Reaction::create('Вторая', $uid, true, 0, reactionLimitsUp(600, 'bbb'));
    assertFalse(!empty($second['ok']), 'вторая не влезает');
    assertTrue(str_contains((string)$second['error'], 'квота'), 'сообщение про квоту');

    // Замена считается без байтов заменяемой реакции.
    $tooBig = Reaction::update($id, [], reactionLimitsUp(1500, 'ccc'));
    assertFalse(!empty($tooBig['ok']), 'замена за квоту отклонена');
    assertSame(600, Reaction::find($id)['size'], 'размер прежний');
    $fits = Reaction::update($id, [], reactionLimitsUp(1000, 'ddd'));
    assertTrue(!empty($fits['ok']), 'замена в пределах квоты проходит');
    assertSame(1000, Reaction::find($id)['size']);
});

test('reactions: personal_quota_kb = 0 снимает квоту, глобальные не ограничены', function () {
    $uid = reactionLimitsUser('rl4');
    $s = Settings::reactions();
    $s['personal_quota_kb'] = 0;
    Settings::saveReactions($s);
    assertTrue(!empty(Reaction::create('Большая', $uid, true, 0, reactionLimitsUp(500000, 'x'))['ok']));
    assertTrue(!empty(Reaction::create('Глобальная', 0, true, 1, reactionLimitsUp(500000, 'y'))['ok']));
});

test('reactions: чипы идут по позиции каталога, а не по id', function () {
    [$tid, $pid, $uid] = reactionLimitsPost('rl5');
    $up = reactionLimitsUp();
    $late  = (int)Reaction::create('Поздняя', 0, true, 5, $up)['id'];
    $early = (int)Reaction::create('Ранняя', 0, true, 1, $up)['id'];
    Reaction::toggle($tid, $pid, $uid, $late);
    Reaction::toggle($tid, $pid, $uid, $early);

    $ids = array_column(Reaction::itemsFresh($tid, $pid), 'id');
    assertSame([$early, $late], $ids, 'позиция 1 раньше позиции 5, несмотря на id');
});