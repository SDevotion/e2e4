<?php
declare(strict_types=1);

use App\Core\FileDB;
use App\Core\View;
use App\Models\Feed;
use App\Models\HotTopics;
use App\Models\Post;
use App\Models\Settings;
use App\Models\Topic;

/** Настройки горячих тем — так их сохраняет админка. Время в минутах. */
function hotConfigure(bool $enabled = true, int $posts = 10, int $duration = 60, int $window = 60): void
{
    Settings::saveContent([
        'hot_enabled'  => $enabled,
        'hot_window'   => $window,
        'hot_posts'    => $posts,
        'hot_duration' => $duration,
    ]);
}

/** Тема с $count сообщениями, опубликованными «сейчас». */
function hotTopic(string $title, int $count = 1, int $sectionId = 1): array
{
    $topic = Topic::create($sectionId, 10, $title);
    for ($i = 0; $i < $count; $i++) {
        $post = Post::create((int)$topic['id'], 10, 'сообщение ' . $i);
        Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);
    }
    return Topic::find((int)$topic['id']);
}

/** Строка индекса раздела из текущего состояния записи темы. */
function hotSyncIndex(int $topicId): void
{
    $topic = Topic::find($topicId);
    FileDB::logAppend('topics/section_' . (int)$topic['section_id'], [
        'id'           => $topicId,
        'last_post_at' => (int)$topic['last_post_at'],
        'is_pinned'    => !empty($topic['is_pinned']),
        'posts_count'  => (int)$topic['posts_count'],
        'last_post_id' => (int)$topic['last_post_id'],
        'hot_until'    => (int)($topic['hot_until'] ?? 0),
    ]);
    setStatic(Topic::class, 'live', null);
}

/** Сдвиг «последнего сообщения» в прошлое — без sleep(). */
function hotAge(int $topicId, int $age): void
{
    $at = time() - $age;
    FileDB::mutate('topics/' . $topicId, static function (array &$d) use ($at): void {
        $d['last_post_at'] = $at;
    });
    hotSyncIndex($topicId);
}

/** Подмена кольца периода: метки времени сообщений «как будто тогда». */
function hotRing(int $topicId, array $times): void
{
    FileDB::mutate('topics/' . $topicId, static function (array &$d) use ($times): void {
        $d['recent_posts'] = $times;
    });
}

function hotFeedOrder(): array
{
    return array_map(static fn (array $i): int => (int)$i['topic_id'], Feed::page(1)['items']);
}

function hotSectionOrder(int $sectionId = 1): array
{
    return array_map(static fn (array $t): int => (int)$t['id'], Topic::forSection($sectionId, 1)['items']);
}

test('горячие: значения по умолчанию — 10 сообщений за 60 минут, горячая 60 минут', function () {
    seedForum();
    $settings = Settings::content();
    assertSame(true, $settings['hot_enabled']);
    assertSame(60, $settings['hot_window']);
    assertSame(10, $settings['hot_posts']);
    assertSame(60, $settings['hot_duration']);
    assertSame(3600, HotTopics::windowSeconds());
    assertSame(3600, HotTopics::durationSeconds());
});

test('горячие: норма не набрана — тема обычная', function () {
    seedForum();
    $topic = hotTopic('Девять сообщений', 9);

    assertSame(0, (int)$topic['hot_until'], 'до нормы срок не выставляется');
    assertFalse(HotTopics::isHot($topic));
    assertFalse(Feed::item((int)$topic['id'])['is_hot']);
});

test('горячие: десятое сообщение за период делает тему горячей', function () {
    seedForum();
    $topic = hotTopic('Десять сообщений', 10);

    assertTrue(HotTopics::isHot($topic));
    assertTrue((int)$topic['hot_until'] > time(), 'срок должен быть в будущем');
    assertTrue((int)$topic['hot_until'] <= time() + 3600, 'по умолчанию срок — 60 минут');
    assertTrue(Feed::item((int)$topic['id'])['is_hot'], 'карточка должна знать о горячести');
    assertTrue(Topic::liveIndex()[(int)$topic['id']]['hot_until'] > time(), 'срок должен попасть в индекс раздела');
});

test('горячие: ниже закреплённых, выше обычных — главная и раздел', function () {
    seedForum();
    $pinned = hotTopic('Закреплённая', 1);
    Topic::toggleFlag((int)$pinned['id'], 'is_pinned');
    hotAge((int)$pinned['id'], 7200);

    $hot = hotTopic('Горячая', 10);
    hotAge((int)$hot['id'], 1800); // обсуждение полчаса назад — ещё горячая

    $fresh = hotTopic('Свежая обычная', 1);

    $expected = [(int)$pinned['id'], (int)$hot['id'], (int)$fresh['id']];
    assertSame($expected, hotFeedOrder(), 'главная: закреплённая → горячая → обычная');
    assertSame($expected, hotSectionOrder(), 'раздел: тот же порядок');
});

test('горячие: тишина длиной в период подсчёта снимает статус раньше срока', function () {
    seedForum();
    hotConfigure(true, 10, 300); // горячая 5 часов — проверяем именно правило «тишины»
    $topic = hotTopic('Затихшая', 10);
    assertTrue(HotTopics::isHot($topic));

    hotAge((int)$topic['id'], HotTopics::windowSeconds() + 60);
    $topic = Topic::find((int)$topic['id']);

    assertTrue((int)$topic['hot_until'] > time(), 'срок ещё не истёк');
    assertFalse(HotTopics::isHot($topic), 'за период подсчёта не было сообщений — тема не горячая');
    assertFalse(Feed::item((int)$topic['id'])['is_hot']);
});

test('горячие: истёк срок — статус снят', function () {
    seedForum();
    $topic = hotTopic('Просроченная', 10);
    FileDB::mutate('topics/' . $topic['id'], static function (array &$d): void {
        $d['hot_until'] = time() - 10;
    });
    hotSyncIndex((int)$topic['id']);

    assertFalse(HotTopics::isHot(Topic::find((int)$topic['id'])));
    assertFalse(Feed::item((int)$topic['id'])['is_hot']);
});

test('горячие: выключено в админке — ни значка, ни подъёма', function () {
    seedForum();
    $hot = hotTopic('Горячая', 10);
    hotAge((int)$hot['id'], 60);
    $fresh = hotTopic('Свежая', 1);

    assertSame([(int)$hot['id'], (int)$fresh['id']], hotFeedOrder());

    hotConfigure(false, 10, 60);

    assertFalse(HotTopics::isHot(Topic::find((int)$hot['id'])));
    assertFalse(Feed::item((int)$hot['id'])['is_hot']);
    assertSame([(int)$fresh['id'], (int)$hot['id']], hotFeedOrder(), 'главная: обычный порядок по свежести');
    assertSame([(int)$fresh['id'], (int)$hot['id']], hotSectionOrder(), 'раздел: обычный порядок по свежести');
});

test('горячие: норма и срок берутся из настроек', function () {
    seedForum();
    hotConfigure(true, 3, 120); // 3 сообщения, горячая 120 минут
    $topic = hotTopic('Три сообщения', 3);

    assertTrue(HotTopics::isHot($topic));
    assertTrue((int)$topic['hot_until'] > time() + 3600, 'срок должен быть 2 часа');
    assertTrue((int)$topic['hot_until'] <= time() + 7200);
});

test('горячие: срок можно задать меньше часа', function () {
    seedForum();
    hotConfigure(true, 3, 15); // горячая 15 минут
    $topic = hotTopic('Пятнадцать минут', 3);

    assertTrue(HotTopics::isHot($topic));
    assertTrue((int)$topic['hot_until'] > time());
    assertTrue((int)$topic['hot_until'] <= time() + 900, 'срок именно 15 минут, а не час');
});

test('горячие: новое сообщение отсчитывает срок заново', function () {
    seedForum();
    hotConfigure(true, 3, 120);
    $topic = hotTopic('Продление', 3);

    FileDB::mutate('topics/' . $topic['id'], static function (array &$d): void {
        $d['hot_until'] = time() + 60;
    });

    $post = Post::create((int)$topic['id'], 10, 'ещё сообщение');
    Topic::onNewPost((int)$topic['id'], 10, (int)$post['id']);

    assertTrue((int)Topic::find((int)$topic['id'])['hot_until'] > time() + 3600, 'срок пересчитан от нового сообщения');
});

test('горячие: короткий период не считает старые сообщения', function () {
    seedForum();
    hotConfigure(true, 3, 60, 15); // период подсчёта 15 минут
    $topic = hotTopic('Короткий период', 2);
    $id    = (int)$topic['id'];

    hotRing($id, [time() - 1200, time() - 1200]); // оба сообщения 20 минут назад

    $post = Post::create($id, 10, 'новое');
    Topic::onNewPost($id, 10, (int)$post['id']);
    $topic = Topic::find($id);

    assertSame(1, count($topic['recent_posts']), 'сообщения вне периода не должны считаться');
    assertSame(0, (int)$topic['hot_until']);
    assertFalse(HotTopics::isHot($topic));
});

test('горячие: длинный период учитывает сообщения двухчасовой давности', function () {
    seedForum();
    hotConfigure(true, 3, 60, 180); // период подсчёта 3 часа
    $topic = hotTopic('Длинный период', 1);
    $id    = (int)$topic['id'];

    hotRing($id, [time() - 7200, time() - 7000]); // два сообщения 2 часа назад

    $post = Post::create($id, 10, 'третье');
    Topic::onNewPost($id, 10, (int)$post['id']);
    $topic = Topic::find($id);

    assertSame(3, count($topic['recent_posts']));
    assertTrue(HotTopics::isHot($topic), 'в периоде 3 часа норма набрана');
});

test('горячие: период тишины равен периоду подсчёта', function () {
    seedForum();
    hotConfigure(true, 3, 300, 15);
    $topic = hotTopic('Тишина 15 минут', 3);
    assertTrue(HotTopics::isHot($topic));

    hotAge((int)$topic['id'], 16 * 60);
    $topic = Topic::find((int)$topic['id']);

    assertTrue((int)$topic['hot_until'] > time(), 'срок 5 часов ещё не истёк');
    assertFalse(HotTopics::isHot($topic), '15 минут тишины достаточно, чтобы погасить тему');
});

test('горячие: смена периода в админке сразу пересортировывает раздел', function () {
    seedForum();
    hotConfigure(true, 3, 60, 60);
    $hot = hotTopic('Горячая', 3);
    hotAge((int)$hot['id'], 1200); // 20 минут назад
    $fresh = hotTopic('Свежая', 1);

    assertSame([(int)$hot['id'], (int)$fresh['id']], hotSectionOrder(), 'период 60 минут — тема горячая');

    hotConfigure(true, 3, 60, 15);

    assertFalse(HotTopics::isHot(Topic::find((int)$hot['id'])));
    assertSame([(int)$fresh['id'], (int)$hot['id']], hotSectionOrder(), 'период 15 минут — тема погасла');
    assertSame([(int)$fresh['id'], (int)$hot['id']], hotFeedOrder(), 'главная тоже');
});

test('горячие: удаление сообщений пересобирает период', function () {
    seedForum();
    $topic = hotTopic('Удаление', 10);
    $id    = (int)$topic['id'];
    $rows  = Post::rows($id);

    // Первое сообщение «старое», остальные удаляем — свежих не остаётся
    FileDB::logAppend('posts/topic_' . $id, [
        'id'         => (int)$rows[0]['id'],
        'topic_id'   => $id,
        'author_id'  => (int)$rows[0]['author_id'],
        'created_at' => time() - 7200,
    ]);
    setStatic(Post::class, 'sorted', []);

    for ($i = 1; $i < count($rows); $i++) {
        Post::delete($id, (int)$rows[$i]['id']);
    }
    Topic::refreshAfterDelete($id);

    $topic = Topic::find($id);
    assertSame([], $topic['recent_posts'], 'кольцо должно опустеть');
    assertFalse(HotTopics::isHot($topic));
});

test('горячие: значок рисуется в блоке значков карточки', function () {
    seedForum();
    $topic = hotTopic('Со значком', 10);

    $html = View::partial('partials/feed/item', [
        'item' => Feed::item((int)$topic['id']), 'reads' => [], 'readsBaseline' => 0,
    ]);
    assertTrue(str_contains($html, 'fa-fire'), 'нет значка горячей темы');
    assertTrue(str_contains($html, 'Горячая тема'), 'нет подписи значка');

    hotConfigure(false, 10, 60);
    $html = View::partial('partials/feed/item', [
        'item' => Feed::item((int)$topic['id']), 'reads' => [], 'readsBaseline' => 0,
    ]);
    assertFalse(str_contains($html, 'fa-fire'), 'выключено — значка быть не должно');
});

test('горячие: прежний срок в часах переводится в минуты', function () {
    seedForum();
    FileDB::mutate('settings/content', static function (array &$d): void {
        $d = ['hot_enabled' => true, 'hot_window' => 60, 'hot_posts' => 10, 'hot_hours' => 3];
    });

    $settings = Settings::content();
    assertSame(180, $settings['hot_duration'], '3 часа = 180 минут');
    assertSame(10800, HotTopics::rules()['ttl']);

    $topic = hotTopic('Старые настройки', 10);
    assertTrue((int)$topic['hot_until'] > time() + 7200, 'срок должен быть 3 часа');

    Settings::saveContent($settings);
    $stored = FileDB::jsonRead('settings/content');
    assertFalse(isset($stored['hot_hours']), 'старый ключ не должен остаться после сохранения');
    assertSame(180, (int)$stored['hot_duration']);
});

test('горячие: настройки нормализуются при чтении', function () {
    seedForum();
    Settings::saveContent(['hot_enabled' => true, 'hot_window' => 0, 'hot_posts' => 0, 'hot_duration' => 999999]);
    $settings = Settings::content();

    assertSame(Settings::HOT_MIN_WINDOW, $settings['hot_window']);
    assertSame(Settings::HOT_MIN_POSTS, $settings['hot_posts']);
    assertSame(Settings::HOT_MAX_DURATION, $settings['hot_duration']);
});