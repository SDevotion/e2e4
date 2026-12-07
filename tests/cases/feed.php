<?php
declare(strict_types=1);

use App\Core\FileDB;
use App\Core\Paginator;
use App\Models\Feed;
use App\Models\Post;
use App\Models\Topic;

/**
 * Тема с сообщением и заданным «возрастом» последнего сообщения.
 * Время правится прямо в записи и индексе (как в tests/cases/reads.php),
 * чтобы порядок в ленте был детерминированным без sleep().
 */
function feedTopic(string $title, int $age, int $sectionId = 1): array
{
    $topic = Topic::create($sectionId, 10, $title);
    $post  = Post::create((int)$topic['id'], 10, 'текст: ' . $title);
    Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);

    $at = time() - $age;
    FileDB::mutate('topics/' . $topic['id'], static function (array &$d) use ($at): void {
        $d['last_post_at'] = $at;
    });
    FileDB::logAppend('topics/section_' . $sectionId, [
        'id'           => (int)$topic['id'],
        'last_post_at' => $at,
        'is_pinned'    => false,
        'posts_count'  => 1,
        'last_post_id' => (int)$post['id'],
    ]);
    setStatic(Topic::class, 'live', null);

    return Topic::find((int)$topic['id']);
}

/** Порядок topic_id на странице ленты главной. */
function feedOrder(int $page = 1): array
{
    return array_map(static fn (array $item): int => (int)$item['topic_id'], Feed::page($page)['items']);
}

test('главная: закреплённая тема выше более свежих', function () {
    seedForum();
    $old = feedTopic('Старая закреплённая', 3600);
    $mid = feedTopic('Средняя', 1800);
    $new = feedTopic('Свежая', 60);

    Topic::toggleFlag((int)$old['id'], 'is_pinned');

    assertTrue(Topic::liveIndex()[(int)$old['id']]['is_pinned'], 'liveIndex должен отдавать флаг закрепления');
    assertSame([(int)$old['id'], (int)$new['id'], (int)$mid['id']], feedOrder(), 'закреплённая должна быть первой');

    $items = Feed::page(1)['items'];
    assertTrue($items[0]['is_pinned'], 'карточка первой темы должна быть закреплённой');
    assertFalse($items[1]['is_pinned'], 'остальные темы не закреплены');
});

test('главная: несколько закреплённых — между собой по свежести', function () {
    seedForum();
    $pinnedOld = feedTopic('Закреплённая старая', 7200);
    $pinnedNew = feedTopic('Закреплённая свежая', 3600);
    $fresh     = feedTopic('Обычная свежая', 60);
    $mid       = feedTopic('Обычная средняя', 1800);

    Topic::toggleFlag((int)$pinnedOld['id'], 'is_pinned');
    Topic::toggleFlag((int)$pinnedNew['id'], 'is_pinned');

    assertSame(
        [(int)$pinnedNew['id'], (int)$pinnedOld['id'], (int)$fresh['id'], (int)$mid['id']],
        feedOrder(),
        'сначала закреплённые по свежести, затем обычные по свежести'
    );
});

test('главная: открепление возвращает порядок по свежести', function () {
    seedForum();
    $old = feedTopic('Старая', 3600);
    $new = feedTopic('Свежая', 60);

    Topic::toggleFlag((int)$old['id'], 'is_pinned');
    assertSame([(int)$old['id'], (int)$new['id']], feedOrder());

    Topic::toggleFlag((int)$old['id'], 'is_pinned');
    assertFalse(Topic::liveIndex()[(int)$old['id']]['is_pinned'], 'флаг должен сняться в индексе');
    assertSame([(int)$new['id'], (int)$old['id']], feedOrder(), 'после открепления — обычная свежесть');
});

test('главная: закреплённая тема без сообщений в ленту не попадает', function () {
    seedForum();
    $empty = Topic::create(1, 10, 'Пустая закреплённая');
    Topic::toggleFlag((int)$empty['id'], 'is_pinned');
    $real = feedTopic('С сообщением', 60);

    assertSame([(int)$real['id']], feedOrder(), 'пустые темы не показываются даже закреплёнными');
});

test('главная: закрепление не ломает пагинацию', function () {
    seedForum();
    $total = Paginator::PER_PAGE + 3;
    $ids = [];
    for ($i = 0; $i < $total; $i++) {
        $topic = feedTopic('Тема ' . $i, ($total - $i) * 60); // позже созданные — свежее
        $ids[] = (int)$topic['id'];
    }
    $pinnedId = $ids[0]; // самая старая
    Topic::toggleFlag($pinnedId, 'is_pinned');

    $page1 = Feed::page(1);
    $page2 = Feed::page(2);

    assertSame($total, $page1['total']);
    assertSame(2, $page1['pages']);
    assertSame($pinnedId, (int)$page1['items'][0]['topic_id'], 'закреплённая — первая на первой странице');
    assertSame(Paginator::PER_PAGE, count($page1['items']));
    assertSame(3, count($page2['items']));

    $all = array_merge(feedOrder(1), feedOrder(2));
    assertSame($total, count(array_unique($all)), 'темы не должны дублироваться между страницами');
    assertFalse(in_array($pinnedId, feedOrder(2), true), 'закреплённая не должна повторяться на второй странице');
});

test('раздел и главная: закреплённая тема первая в обоих списках', function () {
    seedForum();
    $old = feedTopic('Старая закреплённая', 3600);
    feedTopic('Свежая', 60);
    Topic::toggleFlag((int)$old['id'], 'is_pinned');

    $section = Topic::forSection(1, 1);
    assertSame((int)$old['id'], (int)$section['items'][0]['id'], 'в разделе закреплённая первая');
    assertSame((int)$old['id'], feedOrder()[0], 'на главной та же тема первая');
});

test('перемещение: закреплённая тема остаётся сверху главной', function () {
    seedForum();
    $old = feedTopic('Закреплённая в S1', 3600);
    feedTopic('Свежая в S2', 60, 2);
    Topic::toggleFlag((int)$old['id'], 'is_pinned');

    Topic::moveTo((int)$old['id'], 2);

    assertSame((int)$old['id'], feedOrder()[0], 'после переноса тема остаётся закреплённой на главной');
    assertTrue(Topic::liveIndex()[(int)$old['id']]['is_pinned']);
    assertSame(2, Topic::liveIndex()[(int)$old['id']]['section_id']);
});