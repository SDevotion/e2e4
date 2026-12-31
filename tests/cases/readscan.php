<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Post;
use App\Models\Reads;
use App\Models\Topic;

/**
 * v6.8 (perf): пол прочитанного (scan floor) — подсказка, убирающая
 * O(всех тем) скан на каждый запрос шапки у читателя-ветерана.
 *
 * Контракты: подсказка НЕ меняет ответ (потеря → полный скан), пишется
 * только при реальном продвижении границы, не переживает markAll/
 * forgetForUser и сбрасывается у всех при восстановлении сообщения.
 * Хелперы с префиксом rsf*, чтобы не пересекаться с reads.php.
 */

/** Тема с $n сообщениями; отметки времени можно состарить. */
function rsfTopic(int $n = 2, int $age = 0): int
{
    $topic = Topic::create(1, 10, 'Тема');
    $tid = (int)$topic['id'];
    for ($i = 1; $i <= $n; $i++) {
        $p = Post::create($tid, 10, 'сообщение ' . $i);
        Topic::onNewPost($tid, 10, (int)$p['id']);
    }
    if ($age > 0) {
        Db::run('UPDATE posts SET created_at = ? WHERE topic_id = ?', [time() - $age, $tid]);
        Topic::refreshAfterDelete($tid);
    }
    return $tid;
}

function rsfHint(int $userId): int
{
    return (int)(Db::metaGet('reads:scan:' . $userId) ?? 0);
}

test('scan floor: читатель-ветеран без baseline — полный скан, затем подсказка', function () {
    seedForum();
    $tid = rsfTopic(2);
    Reads::mark(99, $tid, 2);

    assertSame(0, Reads::baseline(99), 'ветеран ни разу не жал «отметить всё»');
    assertSame(0, rsfHint(99));
    assertFalse(Reads::hasUnread(99));
    assertTrue(rsfHint(99) > 0, 'доказали «прочитано всё» — граница запомнена');
    assertSame(0, Reads::countUnread(99));
});

test('scan floor: новое сообщение в ту же секунду остаётся непрочитанным', function () {
    seedForum();
    $tid = rsfTopic(1);
    Reads::mark(99, $tid, 1);
    assertFalse(Reads::hasUnread(99));
    $hint = rsfHint(99);
    assertTrue($hint > 0);

    // Сообщение создаётся В ТУ ЖЕ секунду (last_post_at = time() > hint).
    $p = Post::create($tid, 20, 'новое');
    Topic::onNewPost($tid, 20, (int)$p['id']);
    assertTrue(Reads::hasUnread(99), 'граница = time()-1 не прячет посты текущей секунды');
    assertSame(1, Reads::countUnread(99));
    assertSame(1, Reads::unreadPage(99, 1)['total']);
});

test('scan floor: дочитал новое — граница ушла вперёд, ответ прежний', function () {
    seedForum();
    $tid = rsfTopic(1);
    Reads::mark(99, $tid, 1);
    assertFalse(Reads::hasUnread(99));
    $first = rsfHint(99);

    $p = Post::create($tid, 20, 'новое');
    Topic::onNewPost($tid, 20, (int)$p['id']);
    assertTrue(Reads::hasUnread(99));

    Reads::mark(99, $tid, (int)$p['id']);
    assertFalse(Reads::hasUnread(99));
    assertTrue(rsfHint(99) >= $first);
    assertSame(0, Reads::countUnread(99));
    assertSame(0, Reads::unreadPage(99, 1)['total']);
});

test('scan floor: повторный запрос ничего не пишет (подсказка не продвигается)', function () {
    seedForum();
    $tid = rsfTopic(2);
    Reads::mark(99, $tid, 2);
    assertFalse(Reads::hasUnread(99));
    $hint = rsfHint(99);

    $before = (int)Db::scalar('SELECT total_changes()');
    assertFalse(Reads::hasUnread(99));
    assertFalse(Reads::hasUnread(99));
    assertSame(0, Reads::countUnread(99));
    assertSame($before, (int)Db::scalar('SELECT total_changes()'), 'ни одной записи в БД');
    assertSame($hint, rsfHint(99));
});

test('scan floor: непрочитанное есть — подсказка не пишется вовсе', function () {
    seedForum();
    $tid = rsfTopic(2);
    Reads::mark(99, $tid, 1);

    $before = (int)Db::scalar('SELECT total_changes()');
    assertTrue(Reads::hasUnread(99));
    assertSame(1, Reads::countUnread(99));
    assertSame($before, (int)Db::scalar('SELECT total_changes()'), 'чтение не пишет');
    assertSame(0, rsfHint(99));
});

test('scan floor: markAll перекрывает подсказку и убирает её', function () {
    seedForum();
    $tid = rsfTopic(2);
    Reads::mark(99, $tid, 2);
    assertFalse(Reads::hasUnread(99));
    assertTrue(rsfHint(99) > 0);

    Reads::markAll(99);
    assertSame(0, rsfHint(99), 'baseline заменил подсказку');
    assertTrue(Reads::baseline(99) > 0);
    assertFalse(Reads::hasUnread(99));

    $p = Post::create($tid, 20, 'после markAll');
    Topic::onNewPost($tid, 20, (int)$p['id']);
    assertTrue(Reads::hasUnread(99));
});

test('scan floor: forgetForUser убирает подсказку вместе с метками', function () {
    seedForum();
    $tid = rsfTopic(2);
    Reads::mark(99, $tid, 2);
    assertFalse(Reads::hasUnread(99));
    assertTrue(rsfHint(99) > 0);

    Reads::forgetForUser(99);
    assertSame(0, rsfHint(99));
    assertTrue(Reads::hasUnread(99), 'без меток тема снова непрочитана');
});

test('scan floor: подсказка без меток и baseline не используется (страховка)', function () {
    seedForum();
    $tid = rsfTopic(2);
    Reads::mark(99, $tid, 2);
    assertFalse(Reads::hasUnread(99));
    assertTrue(rsfHint(99) > 0);

    // Метки сняли в обход модели (бенчмарк/ручная чистка) — подсказка устарела.
    Db::run('DELETE FROM reads WHERE user_id = ?', [99]);
    assertTrue(Reads::hasUnread(99), 'полный скан вернулся, непрочитанное видно');
    assertSame(0, rsfHint(99), 'устаревшая подсказка снята');
});

test('scan floor: восстановление сообщения сбрасывает подсказку у всех', function () {
    seedForum();
    $tid = rsfTopic(2, 3600); // сообщения часовой давности
    Reads::mark(99, $tid, 1);
    Reads::mark(77, $tid, 1);
    assertTrue(Reads::hasUnread(99), 'второе сообщение не прочитано');

    // Модератор удаляет второе сообщение — тема дочитана, граница запомнена.
    assertTrue(Post::delete($tid, 2));
    Topic::refreshAfterDelete($tid);
    assertFalse(Reads::hasUnread(99));
    assertFalse(Reads::hasUnread(77));
    assertTrue(rsfHint(99) > 0);
    assertTrue(rsfHint(77) > 0);

    // Восстановление поднимает last_post_id, но last_post_at остаётся старым.
    assertTrue(Post::restore($tid, 2) !== null);
    Topic::refreshAfterDelete($tid);
    assertTrue((int)Topic::find($tid)['last_post_at'] < rsfHint(99) || rsfHint(99) === 0);
    assertSame(0, rsfHint(99), 'подсказка сброшена');
    assertSame(0, rsfHint(77), 'сброшена у всех, не только у инициатора');
    assertTrue(Reads::hasUnread(99), 'восстановленное сообщение снова непрочитанное');
    assertSame(1, Reads::countUnread(99));
    assertSame(1, Reads::unreadPage(99, 1)['total']);
});

test('scan floor: подсказка не меняет ответы при удалении тем и сообщений', function () {
    seedForum();
    $a = rsfTopic(2);
    $b = Topic::create(1, 10, 'Вторая');
    $bid = (int)$b['id'];
    $p = Post::create($bid, 10, 'тело');
    Topic::onNewPost($bid, 10, (int)$p['id']);
    Reads::mark(99, $a, 2);
    Reads::mark(99, $bid, (int)$p['id']);
    assertFalse(Reads::hasUnread(99));
    assertTrue(rsfHint(99) > 0);

    Topic::delete($bid);
    assertFalse(Reads::hasUnread(99));
    assertSame(0, Reads::countUnread(99));

    assertTrue(Post::delete($a, 2));
    Topic::refreshAfterDelete($a);
    assertFalse(Reads::hasUnread(99), 'удаление не создаёт непрочитанное');
    assertSame(0, Reads::countUnread(99));
});