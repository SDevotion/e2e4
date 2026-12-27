<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Post;
use App\Models\Reaction;
use App\Models\Settings;
use App\Models\Topic;

/**
 * Рантайм реакций: контракт тумблера при исчезновении родителя и списки.
 *
 * INSERT OR IGNORE гасит только UNIQUE/NOT NULL/CHECK/PK — нарушение FK
 * приходит исключением. Тумблер обязан ловить его и отдавать null
 * («родителя больше нет»), а не ронять запрос.
 *
 * personalPage считает и режет страницу в SQL (форма как у Paginator),
 * usageCounts(ids) считает только нужные реакции — без N+1 на страницу.
 */

/** Пользователь с валидными FK: NOT NULL без дефолта — см. миграцию 4. */
function reactionRuntimeUser(string $name): int
{
    Db::run(
        'INSERT INTO users(username, name_key, email, email_key, password_hash, created_at) VALUES(?,?,?,?,?,?)',
        [$name, $name, $name . '@example.com', $name . '@example.com', 'x', time()]
    );
    return (int)Db::pdo()->lastInsertId();
}

test('reactions: тумблер на исчезнувшее сообщение возвращает null, а не бросает', function () {
    seedForum();
    $uid = reactionRuntimeUser('rr1');
    $up = ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
    $rid = (int)Reaction::create('Лайк', 0, true, 1, $up)['id'];

    // Сообщения 999 в теме 1 нет: FK не даст вставить отметку.
    assertSame(null, Reaction::toggle(1, 999, $uid, $rid), 'null вместо исключения');
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM post_reactions'), 'отметки нет');
});

test('reactions: тумблер на исчезнувшую реакцию возвращает null', function () {
    seedForum();
    $uid = reactionRuntimeUser('rr2');
    $tid = (int)Topic::create(1, $uid, 'Тема')['id'];
    $pid = (int)Post::create($tid, $uid, 'тело')['id'];
    assertSame(null, Reaction::toggle($tid, $pid, $uid, 999999), 'null вместо исключения');
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM post_reactions'), 'отметки нет');
});

test('reactions: personalPage режет страницу в SQL и не берёт глобальные', function () {
    $uid = reactionRuntimeUser('rr3');
    $s = Settings::reactions();
    $s['personal_limit'] = 40;
    Settings::saveReactions($s);
    $up = ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];

    Reaction::create('Глобальная', 0, true, 1, $up);
    $ids = [];
    for ($i = 1; $i <= 20; $i++) {
        $ids[] = (int)Reaction::create('Личная ' . $i, $uid, true, 0, $up)['id'];
    }

    $p1 = Reaction::personalPage(1);
    assertSame(20, $p1['total'], 'глобальная не считается');
    assertSame(2, $p1['pages']);
    assertSame(1, $p1['page']);
    assertSame(15, count($p1['items']), 'страница по PER_PAGE');
    assertSame(max($ids), $p1['items'][0]['id'], 'свежие сверху');
    assertSame($uid, $p1['items'][0]['owner_id']);
    assertSame('rr3', $p1['items'][0]['username'], 'имя автора подтянуто JOIN');

    $p2 = Reaction::personalPage(2);
    assertSame(5, count($p2['items']), 'остаток на второй странице');
    assertSame(2, $p2['page']);
    // Страницы не пересекаются и вместе дают весь каталог.
    $seen = array_merge(array_column($p1['items'], 'id'), array_column($p2['items'], 'id'));
    assertSame(20, count(array_unique($seen)));

    // Номер за границей зажимается, как у Paginator::paginate.
    $p9 = Reaction::personalPage(9);
    assertSame(2, $p9['page']);
    assertSame(5, count($p9['items']));
    $p0 = Reaction::personalPage(0);
    assertSame(1, $p0['page']);
});

test('reactions: personalPage пустого каталога — одна пустая страница', function () {
    $p = Reaction::personalPage(1);
    assertSame(0, $p['total']);
    assertSame(1, $p['pages']);
    assertSame(1, $p['page']);
    assertSame([], $p['items']);
});

test('reactions: usageCounts по списку id считает только своё', function () {
    seedForum();
    $uid = reactionRuntimeUser('rr4');
    $tid = (int)Topic::create(1, $uid, 'Тема')['id'];
    $pid = (int)Post::create($tid, $uid, 'тело')['id'];
    $up = ['ext' => 'png', 'size' => 3, 'width' => 1, 'height' => 1, 'raw' => 'abc'];
    $rA = (int)Reaction::create('Альфа', 0, true, 1, $up)['id'];
    $rB = (int)Reaction::create('Бета', 0, true, 2, $up)['id'];
    $rC = (int)Reaction::create('Гамма', 0, true, 3, $up)['id'];
    Reaction::toggle($tid, $pid, $uid, $rA);
    Reaction::toggle($tid, $pid, $uid, $rB);

    $scoped = Reaction::usageCounts([$rA, $rC]);
    assertSame(1, $scoped[$rA] ?? 0);
    assertFalse(isset($scoped[$rB]), 'чужой id не считается');
    assertFalse(isset($scoped[$rC]), 'без отметок — нет в карте');
    assertSame([], Reaction::usageCounts([]), 'пустой список — пустая карта');

    // Эквивалентность поштучному подсчёту и полному батчу.
    $all = Reaction::usageCounts();
    foreach ([$rA, $rB, $rC] as $id) {
        assertSame(Reaction::usageCount($id), $all[$id] ?? 0);
        assertSame(Reaction::usageCount($id), Reaction::usageCounts([$id])[$id] ?? 0);
    }
});