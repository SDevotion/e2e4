<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Files;
use App\Core\Legacy;
use App\Core\Installer;
use App\Models\ContentRevision;
use App\Models\Poll;
use App\Models\Post;
use App\Models\ScheduledTopic;
use App\Models\Topic;
use App\Models\User;

/**
 * Путь обновления: разовый импорт файловых доменов в SQLite (этапы 3C-1/3C-2/3C-3/3D/3E).
 * Проверяем то, что решает судьбу данных при апгрейде живого форума:
 * retention ревизий, tombstone в журнале метаданных, отметку правки, fallback
 * недостающих полей темы из строки индекса раздела, маркеры идемпотентности
 * и порядок импортёров внутри migrateStorage.
 *
 * Легаси-фикстуры создаются legacy-слоем (Legacy) и файловым помощником (Files) — тем же форматом, что и старый код.
 */

/** Вызов приватного статического импортёра установщика. */
function impInvoke(string $method): void
{
    $m = new ReflectionMethod(Installer::class, $method);
    $m->setAccessible(true);
    $m->invoke(null);
}

/** Токен версии в прежнем формате имени файла (валиден для get/delete). */
function impToken(int $i): string
{
    return '20240101_120000_' . str_pad((string)$i, 6, '0', STR_PAD_LEFT) . '_7_abcdef.md';
}

test('импорт: журнал ревизий переносится с retention и уходит в .bak', function () {
    seedForum();
    for ($i = 1; $i <= ContentRevision::MAX_PER_POST + 5; $i++) {
        Legacy::logAppend('revisions/post_5_2', [
            'id'          => 1700000000000000 + $i,
            'file'        => impToken($i),
            'body'        => 'версия ' . $i,
            'editor_id'   => 7,
            'created_at'  => 1700000000 + $i,
            'attachments' => [],
        ]);
    }
    assertTrue(is_file(STORAGE_PATH . '/revisions/post_5_2.jsonl'), 'legacy-журнал на месте');

    impInvoke('importLegacyRevisions');

    $list = ContentRevision::forPost(5, 2);
    assertSame(ContentRevision::MAX_PER_POST, count($list), 'retention применён при импорте');
    assertSame('версия 25', $list[0]['body'], 'самая свежая сверху');
    assertSame('версия 6', $list[count($list) - 1]['body'], 'старые вычищены');
    assertSame(7, $list[0]['editor_id']);
    assertFalse(is_file(STORAGE_PATH . '/revisions/post_5_2.jsonl'), 'журнал сохранён как .bak');
    assertTrue(Db::metaGet('revisions_imported') !== null, 'маркер выставлен');
});

test('импорт: импортированный токен годится для чтения и удаления версии', function () {
    seedForum();
    Legacy::logAppend('revisions/post_5_2', [
        'id' => 1700000000000001, 'file' => impToken(1), 'body' => 'тело версии',
        'editor_id' => 7, 'created_at' => 1700000001, 'attachments' => [],
    ]);
    impInvoke('importLegacyRevisions');

    assertSame('тело версии', ContentRevision::get(5, 2, impToken(1)), 'ссылка истории не поменялась');
    assertTrue(ContentRevision::delete(5, 2, impToken(1)));
    assertSame([], ContentRevision::forPost(5, 2));
});

test('импорт: tombstone не переносится, отметка правки сохраняется', function () {
    seedForum();
    $u   = User::create('author', 'a@example.com', 'secret123');
    $uid = (int)$u['id'];
    $t   = Topic::create(1, $uid, 'Тема');
    $tid = (int)$t['id'];

    Legacy::logAppend('posts/topic_' . $tid, ['id' => 1, 'topic_id' => $tid, 'author_id' => $uid, 'created_at' => time() - 100]);
    Legacy::logAppend('posts/topic_' . $tid, ['id' => 1, 'deleted' => true]); // мягко удалено до апгрейда
    Legacy::logAppend('posts/topic_' . $tid, [
        'id' => 2, 'topic_id' => $tid, 'author_id' => $uid, 'created_at' => time() - 50,
        'updated_at' => time() - 40, 'updated_by' => $uid,
    ]);
    Legacy::logAppend('posts/bodies_' . $tid . '_0', ['id' => 1, 'body' => 'удалённое']);
    Legacy::logAppend('posts/bodies_' . $tid . '_0', ['id' => 2, 'body' => 'живое']);

    impInvoke('importLegacyPosts');
    resetLocalSnapshots();

    assertSame(1, Post::count($tid), 'удалённое сообщение не воскресло');
    assertTrue(Post::find($tid, 1) === null);
    $row = Post::find($tid, 2);
    assertTrue($row !== null);
    assertSame('живое', $row['body']);
    assertSame($uid, (int)$row['updated_by'], 'кто правил — сохранено');
    assertTrue((int)$row['updated_at'] > 0, 'когда правил — сохранено');
});

test('импорт: недостающие поля темы берутся из строки индекса раздела', function () {
    seedForum();
    // Запись темы до денормализации: нет last_post_id/hot_until/is_pinned.
    Legacy::recordPut('topics', 9, [
        'id' => 9, 'section_id' => 1, 'author_id' => 10, 'title' => 'Legacy',
        'created_at' => time() - 200, 'last_post_at' => time() - 100, 'posts_count' => 3,
    ]);
    Legacy::logAppend('topics/section_1', [
        'id' => 9, 'last_post_at' => time() - 100, 'is_pinned' => true,
        'posts_count' => 3, 'last_post_id' => 7, 'hot_until' => time() + 600,
    ]);

    impInvoke('importLegacyTopics');

    $t = Topic::find(9);
    assertTrue($t !== null, 'тема импортирована');
    assertSame('Legacy', $t['title']);
    assertSame(3, $t['posts_count']);
    assertSame(7, $t['last_post_id'], 'last_post_id восстановлен из индекса');
    assertTrue($t['is_pinned'], 'закрепление восстановлено из индекса');
    assertTrue($t['hot_until'] > time(), 'горячесть восстановлена из индекса');
    assertSame(1, Topic::countBySection(1));
});

test('импорт: маркеры выставлены, повторный вызов ничего не дублирует', function () {
    seedForum();
    Legacy::recordPut('topics', 9, [
        'id' => 9, 'section_id' => 1, 'author_id' => 10, 'title' => 'Legacy',
        'created_at' => time() - 200, 'last_post_at' => time() - 100, 'posts_count' => 0,
    ]);

    impInvoke('importLegacyTopics');
    impInvoke('importLegacyPosts');
    impInvoke('importLegacyRevisions');

    assertTrue(Db::metaGet('topics_imported') !== null);
    assertTrue(Db::metaGet('posts_imported') !== null);
    assertTrue(Db::metaGet('revisions_imported') !== null);
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM topics WHERE id = 9'));

    impInvoke('importLegacyTopics');
    impInvoke('importLegacyPosts');
    impInvoke('importLegacyRevisions');
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM topics WHERE id = 9'), 'идемпотентно');
});

test('импорт: migrateStorage прогоняет все импортёры за один проход', function () {
    seedForum();
    Legacy::recordPut('topics', 9, [
        'id' => 9, 'section_id' => 1, 'author_id' => 10, 'title' => 'Legacy',
        'created_at' => time() - 200, 'last_post_at' => time() - 100, 'posts_count' => 1,
    ]);
    Legacy::logAppend('posts/topic_9', ['id' => 1, 'topic_id' => 9, 'author_id' => 10, 'created_at' => time() - 100]);
    Legacy::logAppend('posts/bodies_9_0', ['id' => 1, 'body' => 'тело']);
    Legacy::logAppend('revisions/post_9_1', [
        'id' => 1700000000000001, 'file' => impToken(1), 'body' => 'старое тело',
        'editor_id' => 10, 'created_at' => 1700000001, 'attachments' => [],
    ]);

    impInvoke('migrateStorage');
    resetLocalSnapshots();

    assertTrue(Db::metaGet('storage_migrated') !== null);
    assertTrue(Db::metaGet('topics_imported') !== null);
    assertTrue(Db::metaGet('posts_imported') !== null);
    assertTrue(Db::metaGet('revisions_imported') !== null);

    assertTrue(Topic::find(9) !== null, 'тема перенесена');
    assertSame(1, Post::count(9), 'сообщение перенесено');
    assertSame('тело', Post::bodyGet(9, 1));
    assertSame('старое тело', ContentRevision::get(9, 1, impToken(1)), 'ревизия перенесена');

    impInvoke('migrateStorage'); // маркер: второй проход — no-op
    assertSame(1, Post::count(9));
});

test('импорт: опрос, голоса и снапшоты переносятся из файлов', function () {
    seedForum();
    Files::put('polls/topic_9.json', json_encode([
        'topic_id' => 9, 'author_id' => 10, 'question' => 'Legacy вопрос?',
        'options' => [['id' => 1, 'text' => 'A'], ['id' => 2, 'text' => 'B']],
        'multiple' => false, 'max_choices' => 1, 'allow_change' => true,
        'duration' => 0, 'created_at' => time() - 500, 'updated_at' => time() - 400,
        'ends_at' => 0, 'counts' => [1 => 2, 2 => 1], 'voters' => 3,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    Files::put('polls/votes_9.json', json_encode([10 => [1], 20 => [1], 30 => [2]]));
    Files::put('revisions/poll_9/20240101_120000_000001_edit.json', json_encode([
        'poll' => ['question' => 'Старый вопрос?', 'options' => [['id' => 1, 'text' => 'A']]],
        'votes' => [10 => [1]], 'reason' => 'edit', 'saved_at' => 1700000000,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    impInvoke('importLegacyPolls');

    $poll = Poll::find(9);
    assertTrue($poll !== null, 'опрос импортирован');
    assertSame('Legacy вопрос?', $poll['question']);
    assertTrue($poll['allow_revoke'], 'legacy allow_change прочитан как allow_revoke');
    assertSame(3, $poll['voters']);
    assertSame(2, (int)$poll['counts'][1]);
    assertSame([1], Poll::votes(9)[10]);
    assertSame(3, count(Poll::votes(9)));
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM poll_snapshots WHERE topic_id = 9'));
    assertFalse(is_file(STORAGE_PATH . '/polls/topic_9.json'), 'определение сохранено как .bak');
    assertFalse(is_file(STORAGE_PATH . '/polls/votes_9.json'), 'голоса сохранены как .bak');
    assertFalse(is_dir(STORAGE_PATH . '/revisions/poll_9'), 'каталог снапшотов сохранён как .bak');

    impInvoke('importLegacyPolls'); // маркер: повторный импорт — no-op
    assertSame(3, count(Poll::votes(9)), 'голоса не задвоились');
});

test('импорт: отложенные публикации переносятся вместе со статусами', function () {
    seedForum();
    Legacy::recordPut('scheduled', 3, [
        'id' => 3, 'kind' => 'topic', 'target_topic_id' => 0, 'section_id' => 1,
        'author_id' => 10, 'author_name' => 'author', 'title' => 'Legacy черновик',
        'body' => 'Текст', 'poll' => null, 'attachments' => [], 'is_pinned' => true,
        'is_closed' => false, 'publish_at' => time() + 3600, 'status' => 'pending',
        'topic_id' => 0, 'post_id' => 0, 'error' => '',
        'created_at' => time() - 100, 'updated_at' => time() - 100,
    ]);
    Legacy::recordPut('scheduled', 4, [
        'id' => 4, 'kind' => 'post', 'target_topic_id' => 7, 'section_id' => 1,
        'author_id' => 10, 'author_name' => 'author', 'title' => '', 'body' => 'Ответ',
        'poll' => null, 'attachments' => [], 'is_pinned' => false, 'is_closed' => false,
        'publish_at' => time() - 500, 'status' => 'published', 'topic_id' => 7, 'post_id' => 2,
        'error' => '', 'created_at' => time() - 900, 'updated_at' => time() - 500,
    ]);
    Legacy::logAppend('scheduled/index', ['id' => 3, 'author_id' => 10, 'section_id' => 1, 'publish_at' => time() + 3600, 'status' => 'pending', 'kind' => 'topic', 'target_topic_id' => 0]);
    Legacy::logAppend('scheduled/index', ['id' => 4, 'author_id' => 10, 'section_id' => 1, 'publish_at' => time() - 500, 'status' => 'published', 'kind' => 'post', 'target_topic_id' => 7]);
    Legacy::mutate('scheduled/meta', static function (array &$d): void { $d['next_id'] = 4; });

    impInvoke('importLegacyScheduled');

    $draft = ScheduledTopic::find(3);
    assertTrue($draft !== null, 'черновик импортирован');
    assertSame('Legacy черновик', $draft['title']);
    assertSame('pending', $draft['status']);
    assertTrue($draft['is_pinned']);
    assertSame(null, $draft['poll']);
    assertSame(1, ScheduledTopic::countPendingBySection(1));
    assertSame([], ScheduledTopic::due(), 'срок ещё не настал');

    $done = ScheduledTopic::find(4);
    assertSame('published', $done['status'], 'история со статусом сохранена');
    assertSame(2, (int)$done['post_id']);
    assertSame(2, count(ScheduledTopic::page(1)['items']));

    assertFalse(is_file(STORAGE_PATH . '/scheduled/3.json'), 'запись сохранена как .bak');
    assertFalse(is_file(STORAGE_PATH . '/scheduled/index.jsonl'), 'индекс сохранён как .bak');
    assertTrue(Db::metaGet('scheduled_imported') !== null);

    // Счётчик id продолжен: новая запись не занимает освободившиеся id.
    $fresh = ScheduledTopic::create([
        'section_id' => 1, 'author_id' => 10, 'author_name' => 'author', 'title' => 'Новая',
        'body' => 'текст', 'poll' => null, 'is_pinned' => false, 'is_closed' => false,
        'publish_at' => time() + 3600,
    ]);
    assertTrue((int)$fresh['id'] > 4, 'id не переиспользуется');

    impInvoke('importLegacyScheduled'); // маркер: повторный импорт — no-op
    assertSame(3, (int)Db::scalar('SELECT COUNT(*) FROM scheduled'));
});