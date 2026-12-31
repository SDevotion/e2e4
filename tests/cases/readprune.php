<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Post;
use App\Models\Reads;
use App\Models\Topic;

/**
 * v6.9 (perf): уборка меток на /unread выполняется по ЭПОХЕ, а не сканом
 * всех меток читателя на каждый GET.
 *
 * Контракты: после листания устаревших меток не остаётся (удалённые темы и
 * темы не новее baseline); маркер — подсказка, его потеря лишь возвращает
 * полную пробу; ревизию двигают только удаление темы и откат last_post_at.
 * Хелперы с префиксом rp*, чтобы не пересекаться с reads.php/readscan.php.
 */

/** Тема с $n сообщениями (отметки времени можно состарить). */
function rpTopic(int $n = 2, int $age = 0): int
{
    $topic = Topic::create(1, 10, 'Тема');
    $tid = (int)$topic['id'];
    for ($i = 1; $i <= $n; $i++) {
        $p = Post::create($tid, 10, 'сообщение ' . $i);
        Topic::onNewPost($tid, 10, (int)$p['id']);
    }
    if ($age > 0) rpAge($tid, $age);
    return $tid;
}

/** Состарить сообщения темы и пересчитать её сводку (last_post_at назад). */
function rpAge(int $tid, int $age): void
{
    Db::run('UPDATE posts SET created_at = ? WHERE topic_id = ?', [time() - $age, $tid]);
    Topic::refreshAfterDelete($tid);
}

function rpMarker(int $userId): ?string
{
    return Db::metaGet('reads:prune:' . $userId);
}

/** Сколько SQL-запросов стоил вызов. */
function rpQueries(callable $fn): int
{
    $q = Db::stats()['queries'];
    $fn();
    return Db::stats()['queries'] - $q;
}

test('pruneStale: повторный /unread не сканирует метки и не пишет', function () {
    seedForum();
    $tid = rpTopic(2);
    Reads::mark(99, $tid, 2);

    $first = rpQueries(static fn () => Reads::unreadPage(99, 1));
    assertTrue(rpMarker(99) !== null, 'эпоха уборки запомнена');

    $second = rpQueries(static fn () => Reads::unreadPage(99, 1));
    assertTrue($second < $first, 'проба по всем меткам больше не выполняется: ' . $first . ' → ' . $second);

    $changes = (int)Db::scalar('SELECT total_changes()');
    Reads::unreadPage(99, 1);
    Reads::unreadPage(99, 1);
    assertSame($changes, (int)Db::scalar('SELECT total_changes()'), 'повторные визиты не пишут в БД');
    assertSame(2, Reads::watermark(99, $tid), 'живая метка не тронута');
});

test('pruneStale: контракт сохранён — метка удалённой темы уходит при листании', function () {
    seedForum();
    $tid = rpTopic(1);
    Reads::mark(99, $tid, 1);
    Reads::unreadPage(99, 1); // прогрев маркера: эпоха обработана
    assertTrue(rpMarker(99) !== null);

    Topic::delete($tid);
    Reads::unreadPage(99, 1);
    assertFalse(isset(Reads::map(99)[$tid]), 'метка удалённой темы убрана, несмотря на маркер');
});

test('pruneStale: откат last_post_at назад снова запускает уборку', function () {
    seedForum();
    $tid = rpTopic(2);
    Reads::mark(99, $tid, 2);
    Reads::markAll(99); // baseline = now-1, граничная метка темы сохранена
    assertTrue(isset(Reads::map(99)[$tid]));
    Reads::unreadPage(99, 1);
    $marker = rpMarker(99);
    assertTrue($marker !== null);

    // Сообщения «переезжают» в прошлое: тема становится старше baseline.
    rpAge($tid, 7200);
    assertTrue((int)Topic::find($tid)['last_post_at'] < Reads::baseline(99));
    // Маркер хранит эпоху НА МОМЕНТ прошлой уборки; после отката он не
    // совпадает с текущей парой (ревизия, baseline) — значит проба нужна.
    $stampNow = Db::version(Reads::STALE_KEY) . ':' . Reads::baseline(99);
    assertTrue($marker !== $stampNow, 'эпоха изменилась — маркер устарел, проба снова нужна');

    Reads::unreadPage(99, 1);
    assertFalse(isset(Reads::map(99)[$tid]), 'метка темы старше baseline убрана');
});

test('pruneStale: смена baseline в обход модели тоже перечитывается', function () {
    seedForum();
    $tid = rpTopic(2);
    Reads::mark(99, $tid, 2);
    Reads::unreadPage(99, 1);
    assertTrue(rpMarker(99) !== null);

    // baseline поднят напрямую (бенчмарк/ручная правка) — маркер обязан
    // заметить смену второго компонента, а не только ревизии удалений.
    Db::run('INSERT INTO read_baseline(user_id, ts) VALUES(?, ?)', [99, time() + 60]);
    setStatic(Reads::class, 'baselines', []);
    Reads::unreadPage(99, 1);
    assertFalse(isset(Reads::map(99)[$tid]), 'метки старше нового baseline убраны');
});

test('pruneStale: markAll оставляет маркер согласованным (проба не нужна)', function () {
    seedForum();
    $tid = rpTopic(2);
    Reads::mark(99, $tid, 2);
    Reads::unreadPage(99, 1);

    Reads::markAll(99);
    $marker = rpMarker(99);
    assertTrue($marker !== null);
    assertTrue(str_ends_with($marker, ':' . Reads::baseline(99)), 'маркер знает новый baseline');

    $changes = (int)Db::scalar('SELECT total_changes()');
    Reads::unreadPage(99, 1);
    assertSame($changes, (int)Db::scalar('SELECT total_changes()'), 'после markAll проба не нужна');
});

test('pruneStale: потеря маркера лишь возвращает полную пробу', function () {
    seedForum();
    $tid = rpTopic(1);
    Reads::mark(99, $tid, 1);
    Reads::unreadPage(99, 1);
    Topic::delete($tid);

    // Маркер стёрт (чистка meta) — уборка всё равно обязана сработать.
    Db::run('DELETE FROM meta WHERE key = ?', ['reads:prune:99']);
    Reads::unreadPage(99, 1);
    assertFalse(isset(Reads::map(99)[$tid]));
});

test('pruneStale: forgetForUser убирает маркер уборки', function () {
    seedForum();
    $tid = rpTopic(1);
    Reads::mark(99, $tid, 1);
    Reads::unreadPage(99, 1);
    assertTrue(rpMarker(99) !== null);

    Reads::forgetForUser(99);
    assertTrue(rpMarker(99) === null);
});

test('pruneStale: маркер не меняет выдачу непрочитанного', function () {
    seedForum();
    $read = rpTopic(2);
    Reads::mark(99, $read, 2);
    $unread = rpTopic(2);
    Reads::mark(99, $unread, 1);

    $cold = Reads::unreadPage(99, 1);
    $warm = Reads::unreadPage(99, 1);
    assertSame($cold['total'], $warm['total']);
    assertSame(1, $warm['total']);
    assertSame(
        array_map(static fn (array $t): int => (int)$t['id'], $cold['items']),
        array_map(static fn (array $t): int => (int)$t['id'], $warm['items'])
    );
    assertSame([$unread], array_map(static fn (array $t): int => (int)$t['id'], $warm['items']));
    assertSame($warm['total'], Reads::countUnread(99), 'total страницы совпадает с countUnread');
});

test('pruneStale: создание сообщений не двигает эпоху уборки', function () {
    seedForum();
    $tid = rpTopic(1);
    Reads::mark(99, $tid, 1);
    Reads::unreadPage(99, 1);
    $marker = rpMarker(99);

    $p = Post::create($tid, 20, 'новый ответ');
    Topic::onNewPost($tid, 20, (int)$p['id']);
    assertSame($marker, rpMarker(99), 'обычная жизнь форума не делает пробу горячей');

    $changes = (int)Db::scalar('SELECT total_changes()');
    Reads::unreadPage(99, 1);
    assertSame($changes, (int)Db::scalar('SELECT total_changes()'));
});