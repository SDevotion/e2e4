<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Gate;
use App\Core\Paginator;
use App\Models\Feed;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\Reads;
use App\Models\Role;
use App\Models\ScheduledTopic;
use App\Models\Topic;
use App\Models\User;

/**
 * Новостные темы (is_news): миграция 23, флаг, право topic.news, карточка
 * ленты всегда показывает стартовое сообщение (контент заморожен), а ссылка
 * карточки — всегда landing (без ?page): любой переход строится из логики
 * непрочитанного (первое непрочитанное, не первое/последнее сообщение).
 * Отложенная публикация сохраняет и применяет флаг. Сортировка/счётчики/
 * непрочитанное — живые.
 */

/** Тема со стартовым сообщением автора $authorId и ответом автора $replierId. */
function newsTopicWithReply(int $authorId = 10, int $replierId = 20): array
{
    $topic = Topic::create(1, $authorId, 'Новостная тема');
    $first = Post::create((int)$topic['id'], $authorId, 'Стартовый текст новости');
    Topic::onNewPost((int)$topic['id'], $authorId, (int)$first['id']);
    $reply = Post::create((int)$topic['id'], $replierId, 'Ответ в новости');
    Topic::onNewPost((int)$topic['id'], $replierId, (int)$reply['id']);
    return ['topic' => Topic::find((int)$topic['id']), 'first' => $first, 'reply' => $reply];
}

test('новости: колонки is_news есть в topics и scheduled (миграция 23)', function () {
    seedForum();
    $cols = array_column(Db::rows('PRAGMA table_info(topics)'), 'name');
    assertTrue(in_array('is_news', $cols, true), 'topics.is_news создана');
    $cols = array_column(Db::rows('PRAGMA table_info(scheduled)'), 'name');
    assertTrue(in_array('is_news', $cols, true), 'scheduled.is_news создана');
});

test('новости: toggleFlag переключает is_news и бампает ревизии', function () {
    seedForum();
    $t  = Topic::create(1, 10, 'Тема');
    $id = (int)$t['id'];
    assertFalse(Topic::find($id)['is_news'], 'по умолчанию тема не новостная');

    $vTopic = Db::version('topic:' . $id);
    $vLive  = Db::version('topics:live');
    $on = Topic::toggleFlag($id, 'is_news');
    assertTrue($on['is_news']);
    assertTrue(Topic::find($id)['is_news']);
    assertTrue(Db::version('topic:' . $id) > $vTopic, 'ревизия темы растёт');
    assertTrue(Db::version('topics:live') > $vLive, 'ревизия агрегата растёт');
    assertTrue(Topic::liveIndex()[$id]['is_news'], 'liveIndex несёт флаг новости');

    $off = Topic::toggleFlag($id, 'is_news');
    assertFalse($off['is_news']);
    assertFalse(Topic::find($id)['is_news']);
    assertSame(null, Topic::toggleFlag($id, 'is_unknown'), 'неизвестный флаг не переключается');
});

test('новости: карточка ленты показывает стартовое сообщение после ответов', function () {
    seedForum();
    $data  = newsTopicWithReply();
    $topic = $data['topic'];
    Topic::toggleFlag((int)$topic['id'], 'is_news');

    $item = Feed::item((int)$topic['id']);
    assertTrue($item !== null);
    assertTrue($item['is_news']);
    assertSame((int)$data['first']['id'], (int)$item['post_id'], 'карточка ссылается на стартовое сообщение');
    assertSame(10, (int)$item['author_id'], 'автор карточки — автор стартового сообщения');
    assertSame((int)$data['first']['created_at'], (int)$item['created_at']);
    assertTrue(str_contains((string)$item['excerpt'], 'Стартовый текст новости'));
    assertFalse(str_contains((string)$item['excerpt'], 'Ответ в новости'));
    assertSame(1, (int)$item['replies'], 'счётчик ответов живой');
    // Ссылка — landing без ?page: переход решает логика непрочитанного.
    assertSame('/topic/' . (int)$topic['id'], $item['url'], 'ссылка новости — landing, не форсирует сообщение');

    // Новый ответ не меняет контент карточки; ссылка остаётся landing.
    $more = Post::create((int)$topic['id'], 30, 'Ещё один ответ');
    Topic::onNewPost((int)$topic['id'], 30, (int)$more['id']);
    $item = Feed::item((int)$topic['id']);
    assertSame((int)$data['first']['id'], (int)$item['post_id']);
    assertSame(10, (int)$item['author_id']);
    assertTrue(str_contains((string)$item['excerpt'], 'Стартовый текст новости'));
    assertFalse(str_contains((string)$item['excerpt'], 'Ещё один ответ'));
    assertSame(2, (int)$item['replies']);
    assertSame('/topic/' . (int)$topic['id'], $item['url'], 'ссылка не форсирует ни первое, ни последнее сообщение');

    // На «Непрочитанных» (landing) — та же ссылка без ?page.
    $landing = Feed::forTopics([Topic::find((int)$topic['id'])], true);
    assertSame('/topic/' . (int)$topic['id'], $landing[0]['url'], 'на «Непрочитанных» та же landing-ссылка');
});

test('новости: больше страницы новых сообщений — посадка на первое непрочитанное', function () {
    seedForum();
    $data   = newsTopicWithReply(); // стартовое id 1 (автор 10), ответ id 2 (автор 20)
    $newsId = (int)$data['topic']['id'];
    Topic::toggleFlag($newsId, 'is_news');

    // Пользователь прочитал только стартовое сообщение.
    Reads::mark(77, $newsId, (int)$data['first']['id']);

    // Больше страницы новых ответов.
    $lastId = (int)$data['reply']['id'];
    for ($i = 0; $i < Paginator::PER_PAGE + 5; $i++) {
        $p = Post::create($newsId, 20, 'Ответ ' . $i);
        Topic::onNewPost($newsId, 20, (int)$p['id']);
        $lastId = (int)$p['id'];
    }

    // Ссылка карточки — без ?page: решение принимает логика непрочитанного.
    $item = Feed::item($newsId);
    assertSame('/topic/' . $newsId, $item['url'], 'ссылка новости не форсирует страницу/сообщение');
    assertTrue(Reads::isUnread(Topic::find($newsId), Reads::map(77), Reads::baseline(77)), 'есть непрочитанное');

    // Посадка (TopicController::landing) — первое непрочитанное, а не последнее.
    $ctrl = (new ReflectionClass(\App\Controllers\TopicController::class))->newInstanceWithoutConstructor();
    $m = new ReflectionMethod($ctrl, 'landing');
    $m->setAccessible(true);
    [$page, $anchor] = $m->invoke($ctrl, $newsId, 77);
    assertSame((int)$data['reply']['id'], $anchor, 'посадка на первое непрочитанное (id 2), не на последнее');
    assertSame(1, $page, 'первое непрочитанное — на 1-й странице');
    assertTrue($anchor < $lastId, 'это не последнее сообщение темы');
});

test('новости: снятие флага возвращает последнее сообщение в карточку', function () {
    seedForum();
    $data  = newsTopicWithReply();
    $topic = $data['topic'];
    Topic::toggleFlag((int)$topic['id'], 'is_news');
    Topic::toggleFlag((int)$topic['id'], 'is_news');

    $item = Feed::item((int)$topic['id']);
    assertFalse($item['is_news']);
    assertSame((int)$data['reply']['id'], (int)$item['post_id']);
    assertSame(20, (int)$item['author_id']);
    assertTrue(str_contains((string)$item['excerpt'], 'Ответ в новости'));
});

test('новости: порядок ленты и непрочитанное не меняются', function () {
    seedForum();
    $data   = newsTopicWithReply();
    $newsId = (int)$data['topic']['id'];
    Topic::toggleFlag($newsId, 'is_news');

    $other = Topic::create(1, 10, 'Обычная тема');
    $p = Post::create((int)$other['id'], 10, 'текст');
    Topic::onNewPost((int)$other['id'], 10, (int)$p['id']);
    // Детерминированный «возраст» без sleep — как в tests/cases/feed.php.
    Db::run('UPDATE topics SET last_post_at = ? WHERE id = ?', [time() - 3600, (int)$other['id']]);
    Topic::touchIndex((int)$other['id']);

    // Ответ в новостную тему двигает её по свежести, как обычную.
    $reply = Post::create($newsId, 20, 'Свежий ответ');
    Topic::onNewPost($newsId, 20, (int)$reply['id']);

    $order = array_map(static fn (array $i): int => (int)$i['topic_id'], Feed::page(1)['items']);
    assertSame([$newsId, (int)$other['id']], $order, 'новость поднимается ответом, как обычная тема');
    assertTrue(Reads::isUnread(Topic::find($newsId), [], 0), 'новые ответы зажигают непрочитанное');
});

test('новости: правка стартового сообщения обновляет карточку', function () {
    seedForum();
    $data  = newsTopicWithReply();
    $topic = $data['topic'];
    Topic::toggleFlag((int)$topic['id'], 'is_news');

    Post::updateBody((int)$topic['id'], (int)$data['first']['id'], 10, 'Обновлённый стартовый текст');
    $item = Feed::item((int)$topic['id']);
    assertTrue(str_contains((string)$item['excerpt'], 'Обновлённый стартовый текст'));
    assertSame((int)$data['first']['id'], (int)$item['post_id']);
});

test('новости: пустая новостная тема — карточка без превью, в ленту не попадает', function () {
    seedForum();
    $empty = Topic::create(1, 10, 'Пустая новость');
    Topic::toggleFlag((int)$empty['id'], 'is_news');

    $item = Feed::item((int)$empty['id']);
    assertTrue($item !== null);
    assertSame('', $item['excerpt']);
    assertSame(10, (int)$item['author_id']);
    assertSame(0, (int)$item['post_id']);
    assertSame([], Feed::page(1)['items'], 'темы без сообщений в ленту не попадают');
});

test('новости: право topic.news в реестре, дефолты и fallback админа', function () {
    $defs = Gate::definitions();
    assertTrue(isset($defs['topic.news']), 'право заведено в реестре');
    assertSame('bool', $defs['topic.news']['type']);
    assertSame('forum', $defs['topic.news']['group']);
    assertSame('Новостная тема', $defs['topic.news']['label']);
    assertSame(false, Gate::emptyPermissions()['topic.news']);
    assertSame(true, Gate::fullPermissions()['topic.news']);

    Role::create('newsuser', 'Пользователь', 1, Gate::emptyPermissions());
    Role::create('admin', 'Администратор', 3, ['topic.create' => true]); // без topic.news в JSON

    $user  = ['id' => 1, 'role' => 'newsuser', 'is_blocked' => 0];
    $admin = ['id' => 2, 'role' => 'admin', 'is_blocked' => 0];
    assertFalse(Gate::allows($user, 'topic.news'), 'новой роли право не выдаётся');
    assertTrue(Gate::allows($admin, 'topic.news'), 'admin получает новое право без миграции (fallback)');
    assertFalse(Gate::allows(null, 'topic.news'));

    assertSame(true, Gate::normalize(['topic.news' => '1'], 'newsuser')['topic.news']);
    assertSame(false, Gate::normalize([], 'newsuser')['topic.news']);
});

test('новости: действия заведены в логе модерации', function () {
    assertTrue(isset(ModerationLog::ACTIONS['topic.news']), 'topic.news в ACTIONS');
    assertTrue(isset(ModerationLog::ACTIONS['topic.unnews']), 'topic.unnews в ACTIONS');
    ModerationLog::add('topic.news', 1, 'admin', 'Тема «X»', 5);
    $row = ModerationLog::find('topic.news');
    assertTrue($row !== null);
    assertSame('topic.news', $row['action']);
});

test('новости: отложенная публикация сохраняет и применяет is_news', function () {
    seedForum();
    $user = User::create('newsauthor', 'news@example.com', 'secret123');
    $item = ScheduledTopic::create([
        'section_id'  => 1,
        'author_id'   => (int)$user['id'],
        'author_name' => 'newsauthor',
        'title'       => 'Отложенная новость',
        'body'        => 'Текст новости',
        'poll'        => null,
        'is_pinned'   => false,
        'is_closed'   => false,
        'is_news'     => true,
        'publish_at'  => time() - 5,
    ]);
    assertTrue(ScheduledTopic::find((int)$item['id'])['is_news'], 'флаг сохранён в черновике');

    $done = ScheduledTopic::publishDue();
    assertSame(1, $done['published']);
    assertSame(0, $done['failed']);
    $fresh = ScheduledTopic::find((int)$item['id']);
    $topic = Topic::find((int)$fresh['topic_id']);
    assertTrue($topic !== null);
    assertTrue($topic['is_news'], 'флаг новости применён при публикации');

    $card = Feed::item((int)$topic['id']);
    assertTrue(str_contains((string)$card['excerpt'], 'Текст новости'));
});

test('новости: replace черновика меняет is_news', function () {
    seedForum();
    $item = ScheduledTopic::create([
        'section_id'  => 1,
        'author_id'   => 10,
        'author_name' => 'a',
        'title'       => 'T',
        'body'        => 'B',
        'poll'        => null,
        'is_pinned'   => false,
        'is_closed'   => false,
        'is_news'     => true,
        'publish_at'  => time() + 3600,
    ]);
    $updated = ScheduledTopic::replace((int)$item['id'], [
        'section_id' => 1, 'title' => 'T', 'body' => 'B', 'poll' => null,
        'is_pinned'  => false, 'is_closed' => false, 'is_news' => false,
        'publish_at' => time() + 3600,
    ]);
    assertFalse($updated['is_news']);
    assertFalse(ScheduledTopic::find((int)$item['id'])['is_news']);
});