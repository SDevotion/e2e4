<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\HotTopics;
use App\Models\Post;
use App\Models\Settings;
use App\Models\Topic;

/**
 * v6.10 (perf): сводка темы после удаления считается SQL-агрегатами, а не
 * проходом по всему журналу сообщений в PHP.
 *
 * Контракты: posts_count/last_* и кольцо горячести совпадают с прежним
 * проходом по журналу (включая равные и «переехавшие» отметки), журнал в
 * память не грузится, пустая тема обнуляет сводку, восстановление поднимает
 * last_post_id. Эталон в тестах считается прежним алгоритмом по всем строкам.
 * Хелперы с префиксом tr*, чтобы не пересекаться с hot.php/topiclist.php.
 */

/** Тема с $n сообщениями; отметки задаются функцией от номера (1-based). */
function trTopic(int $n, ?callable $at = null): int
{
    $topic = Topic::create(1, 10, 'Тема');
    $tid = (int)$topic['id'];
    for ($i = 1; $i <= $n; $i++) {
        $p = Post::create($tid, 10, 'сообщение ' . $i);
        Topic::onNewPost($tid, 10, (int)$p['id']);
        if ($at !== null) {
            Db::run('UPDATE posts SET created_at = ? WHERE topic_id = ? AND id = ?', [$at($i), $tid, $i]);
        }
    }
    setStatic(Post::class, 'sorted', []);
    return $tid;
}

/**
 * Эталон: прежний алгоритм — весь журнал в PHP, кольцо по фильтру периода,
 * сортировке и срезу хвоста. Возвращает ожидаемые поля сводки.
 */
function trExpected(int $tid, int $now): array
{
    $rows = Db::rows('SELECT id, author_id, created_at FROM posts WHERE topic_id = ? ORDER BY id', [$tid]);
    $topic = Topic::find($tid);
    $last = $rows !== [] ? $rows[count($rows) - 1] : null;
    $rules = HotTopics::rules();

    $times = [];
    foreach ($rows as $r) {
        $at = (int)$r['created_at'];
        if ($at > $now - (int)$rules['window']) $times[] = $at;
    }
    sort($times);

    return [
        'posts_count'          => count($rows),
        'last_post_id'         => $last ? (int)$last['id'] : 0,
        'last_post_at'         => $last ? (int)$last['created_at'] : (int)$topic['created_at'],
        'last_post_user_id'    => $last ? (int)$last['author_id'] : (int)$topic['author_id'],
        'last_post_author_id'  => $last ? (int)$last['author_id'] : 0,
        'last_post_created_at' => $last ? (int)$last['created_at'] : 0,
        'last_post_page'       => $last ? intdiv(max(0, count($rows) - 1), \App\Core\Paginator::PER_PAGE) + 1 : 0,
        'recent_posts'         => array_slice($times, -(int)$rules['posts']),
    ];
}

/** Сверка сводки темы с эталоном (все поля, что пишет refreshAfterDelete). */
function trAssertMatches(int $tid): void
{
    $now = time();
    $expected = trExpected($tid, $now);
    Topic::refreshAfterDelete($tid);
    $actual = Topic::find($tid);
    foreach ($expected as $k => $v) {
        assertSame($v, $actual[$k], 'поле ' . $k);
    }
}

test('refreshAfterDelete: сводка совпадает с проходом по журналу (большая тема)', function () {
    seedForum();
    hotConfigure(true, 10, 60, 60);
    // 400 сообщений: отметки «в прошлое», чтобы окно горячести было неполным.
    $tid = trTopic(400, static fn (int $i): int => time() - (400 - $i) * 30);
    trAssertMatches($tid);

    assertTrue(Post::delete($tid, 400));
    trAssertMatches($tid);
    assertTrue(Post::delete($tid, 1));
    trAssertMatches($tid);
});

test('refreshAfterDelete: журнал сообщений в память не грузится', function () {
    seedForum();
    hotConfigure(true, 10, 60, 60);
    $tid = trTopic(300);
    setStatic(Post::class, 'sorted', []);

    Topic::refreshAfterDelete($tid);
    assertSame([], getStatic(Post::class, 'sorted'), 'per-request журнал не наполнен — читались агрегаты');
    assertSame(300, (int)Topic::find($tid)['posts_count']);
});

test('refreshAfterDelete: равные отметки на границе окна не меняют кольцо', function () {
    seedForum();
    hotConfigure(true, 5, 60, 60);
    // Все 40 сообщений в одну секунду: на границе нормы равные отметки.
    $at = time() - 10;
    $tid = trTopic(40, static fn (int $i): int => $at);
    trAssertMatches($tid);
    assertSame(5, count(Topic::find($tid)['recent_posts']), 'кольцо обрезано по норме');
});

test('refreshAfterDelete: отметки вне порядка id (сообщения «переехали»)', function () {
    seedForum();
    hotConfigure(true, 4, 60, 60);
    // Первое сообщение свежее остальных, часть — вне окна: id и created_at
    // расходятся, поэтому отбор идёт по created_at, а не по id.
    $tid = trTopic(20, static function (int $i): int {
        if ($i === 1) return time() - 5;
        if ($i <= 6) return time() - 7200;
        return time() - 100 + $i;
    });
    trAssertMatches($tid);
});

test('refreshAfterDelete: граница периода — отметка ровно на cutoff не входит', function () {
    seedForum();
    hotConfigure(true, 10, 60, 60);
    $now = time();
    $tid = trTopic(3, static fn (int $i): int => $i === 1 ? $now - 3600 : $now - 60);
    trAssertMatches($tid);
    $ring = Topic::find($tid)['recent_posts'];
    assertFalse(in_array($now - 3600, $ring, true), 'отметка на границе окна исключена (строгое >)');
});

test('refreshAfterDelete: удаление всех сообщений обнуляет сводку', function () {
    seedForum();
    hotConfigure(true, 3, 60, 60);
    $tid = trTopic(5);
    // Тема создана «в прошлом»: у пустой темы last_post_at откатывается к
    // created_at, и правило «тишины» гасит горячесть. Если тема создана
    // только что, пустая тема остаётся в окне — это прежнее поведение.
    Db::run('UPDATE topics SET created_at = ? WHERE id = ?', [time() - 7200, $tid]);
    for ($i = 1; $i <= 5; $i++) assertTrue(Post::delete($tid, $i));
    trAssertMatches($tid);

    $t = Topic::find($tid);
    assertSame(0, (int)$t['posts_count']);
    assertSame(0, (int)$t['last_post_id']);
    assertSame(0, (int)$t['last_post_page']);
    assertSame([], $t['recent_posts']);
    assertSame((int)$t['created_at'], (int)$t['last_post_at'], 'пустая тема откатывается к дате создания');
    assertFalse(HotTopics::isHot($t));
});

test('refreshAfterDelete: норма больше числа сообщений — кольцо короче нормы', function () {
    seedForum();
    hotConfigure(true, 50, 60, 60);
    $tid = trTopic(7);
    trAssertMatches($tid);
    assertSame(7, count(Topic::find($tid)['recent_posts']));
});

test('refreshAfterDelete: восстановление сообщения поднимает last_post_id', function () {
    seedForum();
    hotConfigure(true, 10, 60, 60);
    $tid = trTopic(6, static fn (int $i): int => time() - 3600 + $i);
    assertTrue(Post::delete($tid, 6));
    Topic::refreshAfterDelete($tid);
    assertSame(5, (int)Topic::find($tid)['last_post_id']);

    assertTrue(Post::restore($tid, 6) !== null);
    trAssertMatches($tid);
    assertSame(6, (int)Topic::find($tid)['last_post_id']);
});

test('refreshAfterDelete: горячесть гаснет, когда свежих сообщений не осталось', function () {
    seedForum();
    hotConfigure(true, 3, 60, 60);
    $tid = trTopic(6);
    assertTrue(HotTopics::isHot(Topic::find($tid)), 'после 6 сообщений тема горячая');

    // Свежие удаляем, оставшиеся уводим за период.
    for ($i = 4; $i <= 6; $i++) assertTrue(Post::delete($tid, $i));
    Db::run('UPDATE posts SET created_at = ? WHERE topic_id = ?', [time() - 7200, $tid]);
    setStatic(Post::class, 'sorted', []);
    Topic::refreshAfterDelete($tid);

    $t = Topic::find($tid);
    assertSame([], $t['recent_posts']);
    assertFalse(HotTopics::isHot($t));
    assertSame(3, (int)$t['posts_count']);
});