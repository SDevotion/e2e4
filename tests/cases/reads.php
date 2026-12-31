<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Post;
use App\Models\Reads;
use App\Models\Topic;

/**
 * Этап 3B: метки прочитанного живут в таблицах reads / read_baseline.
 * Белоящичные проверки формата переведены с файлов на таблицы. Этап 3C-1:
 * темы и сообщения тоже в таблицах topics/posts (этапы 3C-1/3C-2).
 */

test('liveIndex: содержит живые темы и не содержит удалённые', function () {
    seedForum();
    $t1 = Topic::create(1, 10, 'Первая тема');
    $t2 = Topic::create(1, 10, 'Вторая тема');
    $p = Post::create((int)$t1['id'], 10, 'тело');
    Topic::onNewPost((int)$t1['id'], 10, (int)$p['id']);

    $live = Topic::liveIndex();
    assertTrue(isset($live[(int)$t1['id']]), 'первая тема должна быть в индексе');
    assertTrue(isset($live[(int)$t2['id']]), 'вторая тема должна быть в индексе');
    assertSame(1, $live[(int)$t1['id']]['last_post_id']);

    Topic::delete((int)$t2['id']);
    assertFalse(isset(Topic::liveIndex()[(int)$t2['id']]), 'удалённая тема должна исчезнуть');
});

test('unreadPage: непрочитанные, полные записи, markAll обнуляет', function () {
    seedForum();
    for ($i = 0; $i < 3; $i++) {
        $t = Topic::create(1, 10, 'Тема ' . $i);
        $p = Post::create((int)$t['id'], 10, 'текст');
        Topic::onNewPost((int)$t['id'], 10, (int)$p['id']);
    }

    $r = Reads::unreadPage(99, 1);
    assertSame(3, $r['total']);
    assertSame(3, count($r['items']));
    assertTrue(isset($r['items'][0]['title']), 'элементы страницы — полные записи тем');

    assertSame(3, Reads::markAll(99));
    assertSame(0, Reads::unreadPage(99, 1)['total']);
    assertSame(0, Reads::markAll(99), 'повторный markAll ничего не двигает');
});

test('markAll: baseline + граничные метки текущей секунды, без карты всех тем', function () {
    seedForum();
    for ($i = 0; $i < 20; $i++) {
        $t = Topic::create(1, 10, 'Тема ' . $i);
        $p = Post::create((int)$t['id'], 10, 'текст');
        Topic::onNewPost((int)$t['id'], 10, (int)$p['id']);
    }

    assertSame(20, Reads::markAll(99));

    $baseline = Reads::baseline(99);
    assertTrue($baseline > 0);
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM read_baseline WHERE user_id = ?', [99]));

    // Метки остались ТОЛЬКО у тем границы (last_post_at > baseline) — это снимок
    // «прочитано до этого id» для тем текущей секунды. Тем старше baseline нет;
    // в обычную секунду граничных тем нет вовсе, и запись остаётся O(1).
    $boundary = (int)Db::scalar('SELECT COUNT(*) FROM topics WHERE last_post_at > ?', [$baseline]);
    assertSame($boundary, (int)Db::scalar('SELECT COUNT(*) FROM reads WHERE user_id = ?', [99]));
    assertSame(0, (int)Db::scalar(
        'SELECT COUNT(*) FROM reads r JOIN topics t ON t.id = r.topic_id
          WHERE r.user_id = ? AND t.last_post_at <= ?',
        [99, $baseline]
    ));
    // Граничная метка покрывает текущий last_post_id — всё прочитано.
    assertSame(0, Reads::countUnread(99));
});

test('baseline: новое сообщение после отметки снова непрочитанное', function () {
    seedForum();
    $t = Topic::create(1, 10, 'Тема');
    $p = Post::create((int)$t['id'], 10, 'первый');
    Topic::onNewPost((int)$t['id'], 10, (int)$p['id']);

    Reads::markAll(99);
    assertSame(0, Reads::unreadPage(99, 1)['total']);

    // имитируем более позднее сообщение
    Db::run('INSERT INTO posts(topic_id, id, author_id, created_at, body) VALUES(?, 2, 10, ?, ?)',
        [(int)$t['id'], time() + 10, 'второй']);
    Db::run('UPDATE topics SET last_post_id = 2, last_post_at = ?, posts_count = 2 WHERE id = ?',
        [time() + 10, (int)$t['id']]);
    Topic::touchIndex((int)$t['id']);
    setStatic(Topic::class, 'live', null);

    assertSame(1, Reads::unreadPage(99, 1)['total']);
});

test('markAll: пост той же секунды после отметки остаётся непрочитанным', function () {
    seedForum();
    $t = Topic::create(1, 10, 'Тема');
    $p = Post::create((int)$t['id'], 10, 'первый');
    Topic::onNewPost((int)$t['id'], 10, (int)$p['id']);

    Reads::markAll(99);
    assertSame(0, Reads::unreadPage(99, 1)['total']);

    // Сообщение в граничную секунду отметки (baseline + 1), но ПОСЛЕ отметки:
    // id больше снятой граничной метки — тема снова непрочитана. Раньше
    // baseline = time() при строгом «>» навсегда прятал такие сообщения.
    $ts = Reads::baseline(99) + 1;
    Db::run('INSERT INTO posts(topic_id, id, author_id, created_at, body) VALUES(?, 2, 10, ?, ?)',
        [(int)$t['id'], $ts, 'второй']);
    Db::run('UPDATE topics SET last_post_id = 2, last_post_at = ?, posts_count = 2 WHERE id = ?',
        [$ts, (int)$t['id']]);
    Topic::touchIndex((int)$t['id']);
    setStatic(Topic::class, 'live', null);
    setStatic(Reads::class, 'maps', []);

    assertSame(1, Reads::unreadPage(99, 1)['total']);
});

test('unreadPage: ленивая уборка меток удалённых тем', function () {
    seedForum();
    $t = Topic::create(1, 10, 'Удаляемая');
    $p = Post::create((int)$t['id'], 10, 'x');
    Topic::onNewPost((int)$t['id'], 10, (int)$p['id']);

    Reads::mark(99, (int)$t['id'], (int)$p['id']);
    assertTrue(isset(Reads::map(99)[(int)$t['id']]));

    Topic::delete((int)$t['id']);
    Reads::unreadPage(99, 1);
    assertFalse(isset(Reads::map(99)[(int)$t['id']]), 'метка удалённой темы должна быть убрана');
});

test('Reads::mark: метка движется только вперёд', function () {
    seedForum();
    Reads::mark(7, 1, 10);
    Reads::mark(7, 1, 5);
    assertSame(10, Reads::watermark(7, 1));
    Reads::mark(7, 1, 12);
    assertSame(12, Reads::watermark(7, 1));
});

test('isUnread: учитывает baseline и метку темы', function () {
    $topic = ['id' => 5, 'last_post_id' => 10, 'last_post_at' => 1000];
    assertTrue(Reads::isUnread($topic, [], 0));
    assertFalse(Reads::isUnread($topic, [], 1000), 'тема старше baseline прочитана');
    assertFalse(Reads::isUnread($topic, [5 => 10], 0), 'метка покрывает last_post_id');
    assertTrue(Reads::isUnread($topic, [5 => 9], 0));
});

test('метки без baseline работают как раньше', function () {
    // Строка метки без записи baseline — прежнее поведение «нулевого» baseline.
    Db::run('INSERT INTO reads(user_id, topic_id, last_post_id) VALUES(?, ?, ?)', [5, 3, 7]);
    assertSame(0, Reads::baseline(5));
    assertSame([3 => 7], Reads::map(5));
    assertSame(7, Reads::watermark(5, 3));
});

test('mapFor: срез меток только по темам страницы, полная карта не грузится', function () {
    seedForum();
    $t1 = Topic::create(1, 10, 'A');
    $p1 = Post::create((int)$t1['id'], 10, 'x');
    Topic::onNewPost((int)$t1['id'], 10, (int)$p1['id']);
    $t2 = Topic::create(1, 10, 'B');
    $p2 = Post::create((int)$t2['id'], 10, 'y');
    Topic::onNewPost((int)$t2['id'], 10, (int)$p2['id']);

    Reads::mark(99, (int)$t1['id'], (int)$p1['id']);
    Reads::mark(99, (int)$t2['id'], (int)$p2['id']);

    // Запрошена одна тема + несуществующая: в срезе только найденная метка.
    assertSame([(int)$t1['id'] => (int)$p1['id']], Reads::mapFor(99, [(int)$t1['id'], 777]));
    assertSame([], Reads::mapFor(0, [(int)$t1['id']]));
    assertSame([], Reads::mapFor(99, []));

    // Частичный срез не отравляет watermark и полную карту по другой теме.
    assertSame((int)$p2['id'], Reads::watermark(99, (int)$t2['id']));
    assertSame(2, count(Reads::map(99)));
});

test('mapFor: срез из уже загруженной полной карты видит последующий mark', function () {
    seedForum();
    $t = Topic::create(1, 10, 'A');
    $p = Post::create((int)$t['id'], 10, 'x');
    Topic::onNewPost((int)$t['id'], 10, (int)$p['id']);
    Reads::mark(99, (int)$t['id'], (int)$p['id']);

    Reads::map(99); // полная карта загружена на этом запросе
    Reads::mark(99, (int)$t['id'], (int)$p['id'] + 5);
    assertSame([(int)$t['id'] => (int)$p['id'] + 5], Reads::mapFor(99, [(int)$t['id']]));
});