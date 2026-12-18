<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Files;
use App\Core\Legacy;
use App\Core\Installer;
use App\Models\Attachment;
use App\Models\Post;
use App\Models\ScheduledTopic;
use App\Models\Topic;
use App\Models\User;

/** Фабрика вложения без $_FILES: строка таблицы (этап 4A) + бинарник-файл. */
function attMake(int $userId, string $name = 'file.txt', int $size = 64, ?int $createdAt = null): array
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: 'txt';
    $rec = [
        'id' => 0, 'user_id' => $userId, 'topic_id' => 0, 'post_id' => 0, 'scheduled_id' => 0,
        'name' => $name, 'ext' => $ext, 'size' => $size, 'is_image' => false,
        'width' => 0, 'height' => 0, 'thumb' => false, 'created_at' => $createdAt ?? time(),
    ];
    Db::run(
        'INSERT INTO attachments(user_id, topic_id, post_id, scheduled_id, name, ext, size,
                is_image, width, height, thumb, created_at)
         VALUES(?, 0, 0, 0, ?, ?, ?, 0, 0, 0, 0, ?)',
        [$userId, $name, $ext, $size, $rec['created_at']]
    );
    $rec['id'] = (int)Db::pdo()->lastInsertId();
    Files::put(Attachment::fileRel($rec['id'], $ext), str_repeat('x', $size));
    return $rec;
}

/** Тема + первое сообщение + ответ; вложения цепляются к ответу. */
function attTopic(int $authorId): array
{
    seedForum();
    $topic = Topic::create(1, $authorId, 'Тема');
    Post::create((int)$topic['id'], $authorId, 'первое');
    Topic::onNewPost((int)$topic['id'], $authorId, 1);
    $reply = Post::create((int)$topic['id'], $authorId, 'ответ');
    Topic::onNewPost((int)$topic['id'], $authorId, (int)$reply['id']);
    return [$topic, $reply];
}

test('вложения: bind привязывает свои черновики, чужие и повторные пропускает', function () {
    [$topic, $reply] = attTopic(10);
    $a = attMake(10);
    $b = attMake(10);
    $foreign = attMake(20);

    $n = Attachment::bind([$a['id'], $b['id'], $foreign['id']], 10, (int)$topic['id'], (int)$reply['id']);
    assertSame(2, $n);
    assertSame(2, count(Attachment::forPost((int)$topic['id'], (int)$reply['id'])));
    assertSame([], Attachment::forUser(10), 'черновики привязаны — список пуст');
    assertSame(1, count(Attachment::forUser(20)), 'чужой черновик не тронут');

    $again = Attachment::bind([$a['id']], 10, (int)$topic['id'], (int)$reply['id']);
    assertSame(0, $again, 'уже привязанное повторно не привязывается');
});

test('вложения: panelForPost скрывает вставленные в текст', function () {
    [$topic, $reply] = attTopic(10);
    $a = attMake(10, 'one.txt');
    $b = attMake(10, 'two.txt');
    Attachment::bind([$a['id'], $b['id']], 10, (int)$topic['id'], (int)$reply['id']);

    Post::updateBody((int)$topic['id'], (int)$reply['id'], 10, 'смотри ![](' . Attachment::url((int)$a['id']) . ')');
    resetLocalSnapshots();

    $panel = Attachment::panelForPost((int)$topic['id'], (int)$reply['id']);
    assertSame(1, count($panel));
    assertSame($b['id'], $panel[0]['id']);
});

test('вложения: reserve убирает из черновиков, gcDrafts не трогает закреплённые', function () {
    $old = time() - 30 * 86400;
    $reserved = attMake(10, 'keep.txt', 64, $old);
    $stale    = attMake(10, 'drop.txt', 64, $old);

    assertSame(1, Attachment::reserve([$reserved['id']], 10, 77));
    $left = Attachment::forUser(10);
    assertSame(1, count($left), 'закреплённый ушёл из черновиков, свободный остался');
    assertSame($stale['id'], $left[0]['id']);
    assertSame(1, count(Attachment::forScheduled(77)));

    Attachment::gcDrafts(10);
    assertTrue(Attachment::find((int)$reserved['id']) !== null, 'закреплённый файл не удалён GC');
    assertTrue(Attachment::find((int)$stale['id']) === null, 'устаревший свободный черновик удалён');
});

test('вложения: syncScheduled убирает убранные из списка и закрепляет новые', function () {
    $a = attMake(10, 'a.txt');
    $b = attMake(10, 'b.txt');
    Attachment::reserve([$a['id'], $b['id']], 10, 55);
    assertSame(2, count(Attachment::forScheduled(55)));

    $c = attMake(10, 'c.txt');
    Attachment::syncScheduled([$a['id'], $c['id']], 10, 55);

    $ids = array_column(Attachment::forScheduled(55), 'id');
    sort($ids);
    $expected = [$a['id'], $c['id']];
    sort($expected);
    assertSame($expected, $ids);
    assertTrue(Attachment::find((int)$b['id']) === null, 'убранный файл удалён');
});

test('вложения: отложенная публикация привязывает закреплённые файлы к сообщению', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $a = attMake((int)$user['id'], 'doc.txt');
    $item = ScheduledTopic::create([
        'section_id' => 1, 'author_id' => (int)$user['id'], 'author_name' => 'author',
        'title' => 'Отложенная', 'body' => 'Текст', 'publish_at' => time() - 5,
        'attachments' => [$a['id']],
    ]);
    Attachment::reserve([$a['id']], (int)$user['id'], (int)$item['id']);

    $result = ScheduledTopic::publishOne((int)$item['id']);
    assertTrue($result['ok']);
    assertSame(1, count(Attachment::forPost((int)$result['topic_id'], (int)$result['post_id'])));
    assertSame([], Attachment::forScheduled((int)$item['id']), 'после выпуска закреплённых нет');
    assertSame((int)$result['post_id'], (int)Attachment::find((int)$a['id'])['post_id']);
});

test('вложения: удаление отложенной публикации удаляет закреплённые файлы', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $a = attMake((int)$user['id']);
    $item = ScheduledTopic::create([
        'section_id' => 1, 'author_id' => (int)$user['id'], 'author_name' => 'author',
        'title' => 'T', 'body' => 'B', 'publish_at' => time() + 3600, 'attachments' => [$a['id']],
    ]);
    Attachment::reserve([$a['id']], (int)$user['id'], (int)$item['id']);

    ScheduledTopic::delete((int)$item['id']);
    assertTrue(Attachment::find((int)$a['id']) === null);
    assertTrue(Files::get(Attachment::fileRel((int)$a['id'], 'txt')) === null);
});

test('вложения: отмена отложенной публикации (раздел удалён) удаляет файлы', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $a = attMake((int)$user['id']);
    $item = ScheduledTopic::create([
        'section_id' => 999, 'author_id' => (int)$user['id'], 'author_name' => 'author',
        'title' => 'T', 'body' => 'B', 'publish_at' => time() - 5, 'attachments' => [$a['id']],
    ]);
    Attachment::reserve([$a['id']], (int)$user['id'], (int)$item['id']);

    $done = ScheduledTopic::publishDue();
    assertSame(1, $done['failed']);
    assertTrue(Attachment::find((int)$a['id']) === null, 'файлы отменённой публикации удалены');
});

test('вложения: удаление сообщения уносит файлы в корзину, восстановление возвращает', function () {
    [$topic, $reply] = attTopic(10);
    $a = attMake(10, 'pic.png');
    Attachment::bind([$a['id']], 10, (int)$topic['id'], (int)$reply['id']);
    $rel = Attachment::fileRel((int)$a['id'], 'png');
    assertTrue(Files::get($rel) !== null);

    Post::delete((int)$topic['id'], (int)$reply['id']);
    resetLocalSnapshots();
    assertSame([], Attachment::forPost((int)$topic['id'], (int)$reply['id']));
    assertTrue(Attachment::find((int)$a['id']) === null, 'запись удалена из живых');
    assertTrue(Files::get($rel) === null, 'бинарник ушёл из живых');
    $trashRel = 'trash/post_' . (int)$topic['id'] . '_' . (int)$reply['id'];
    assertTrue(Files::get($trashRel . '/attachments.json') !== null, 'манифест в корзине');
    assertTrue(Files::get($trashRel . '/attachments/' . (int)$a['id'] . '.png') !== null, 'бинарник в корзине');

    $restored = Post::restore((int)$topic['id'], (int)$reply['id']);
    assertTrue($restored !== null);
    resetLocalSnapshots();
    assertSame(1, count(Attachment::forPost((int)$topic['id'], (int)$reply['id'])));
    assertTrue(Attachment::find((int)$a['id']) !== null);
    assertTrue(Files::get($rel) !== null, 'бинарник вернулся');
});

test('вложения: окончательная уборка корзины удаляет файлы сообщения', function () {
    [$topic, $reply] = attTopic(10);
    $a = attMake(10, 'pic.png');
    Attachment::bind([$a['id']], 10, (int)$topic['id'], (int)$reply['id']);
    Post::delete((int)$topic['id'], (int)$reply['id']);
    resetLocalSnapshots();

    $trashRel = 'trash/post_' . (int)$topic['id'] . '_' . (int)$reply['id'];
    touch(STORAGE_PATH . '/' . $trashRel, time() - 8 * 86400);
    clearstatcache();
    Files::gcTrash(true);

    assertTrue(!is_dir(STORAGE_PATH . '/' . $trashRel), 'каталог корзины удалён');
    assertTrue(Files::get(Attachment::fileRel((int)$a['id'], 'png')) === null);
    assertTrue(Attachment::find((int)$a['id']) === null);
    assertTrue(Post::restore((int)$topic['id'], (int)$reply['id']) === null);
});

test('вложения: удаление темы удаляет привязанные файлы', function () {
    [$topic, $reply] = attTopic(10);
    $a = attMake(10);
    Attachment::bind([$a['id']], 10, (int)$topic['id'], (int)$reply['id']);

    Attachment::deleteForTopic((int)$topic['id']);
    assertTrue(Attachment::find((int)$a['id']) === null);
    assertTrue(Files::get(Attachment::fileRel((int)$a['id'], 'txt')) === null);
});

test('вложения: gc убирает устаревшие черновики и сирот, бережёт живые и закреплённые', function () {
    [$topic, $reply] = attTopic(10);
    $old = time() - 30 * 86400;

    $liveBound = attMake(10, 'live.txt');
    Attachment::bind([$liveBound['id']], 10, (int)$topic['id'], (int)$reply['id']);
    $freshDraft = attMake(10, 'fresh.txt');
    $staleDraft = attMake(10, 'stale.txt', 64, $old);

    $orphanBound = attMake(10, 'orphan.txt');
    Db::run('UPDATE attachments SET topic_id = 999, post_id = 999 WHERE id = ?', [(int)$orphanBound['id']]);

    $user = User::create('author', 'a@example.com', 'secret123');
    $pendingItem = ScheduledTopic::create([
        'section_id' => 1, 'author_id' => (int)$user['id'], 'author_name' => 'author',
        'title' => 'T', 'body' => 'B', 'publish_at' => time() + 3600,
    ]);
    $reservedLive = attMake((int)$user['id'], 'reserved-live.txt', 64, $old);
    Attachment::reserve([$reservedLive['id']], (int)$user['id'], (int)$pendingItem['id']);
    $reservedOrphan = attMake(10, 'reserved-orphan.txt', 64, $old);
    Attachment::reserve([$reservedOrphan['id']], 10, 424242);

    Attachment::gc(true);
    resetLocalSnapshots();

    assertTrue(Attachment::find((int)$liveBound['id']) !== null, 'живая привязка сохранена');
    assertTrue(Attachment::find((int)$freshDraft['id']) !== null, 'свежий черновик сохранён');
    assertTrue(Attachment::find((int)$reservedLive['id']) !== null, 'закреплённый за pending сохранён');
    assertTrue(Attachment::find((int)$staleDraft['id']) === null, 'устаревший черновик удалён');
    assertTrue(Attachment::find((int)$orphanBound['id']) === null, 'сирота привязки удалён');
    assertTrue(Attachment::find((int)$reservedOrphan['id']) === null, 'сирота закрепления удалён');
});

test('вложения: категория бэкапа attachments включена по умолчанию', function () {
    assertTrue(array_key_exists('attachments', \App\Models\Settings::BACKUP_CATEGORIES));
    $backup = \App\Models\Settings::backup();
    assertTrue(!empty($backup['include']['attachments']), 'вложения входят в копию по умолчанию');
});

test('вложения: снапшот ревизии хранит состав вложений версии', function () {
    [$topic, $reply] = attTopic(10);
    $a = attMake(10, 'one.png');
    $b = attMake(10, 'two.txt');
    Attachment::bind([$a['id'], $b['id']], 10, (int)$topic['id'], (int)$reply['id']);

    $snap = Attachment::snapshotForPost((int)$topic['id'], (int)$reply['id']);
    assertSame(2, count($snap));
    assertSame($a['id'], $snap[0]['id']);
    assertTrue(array_key_exists('is_image', $snap[0]) && array_key_exists('thumb', $snap[0]));

    // правка текста архивирует прежнюю версию вместе со снапшотом вложений
    $file = \App\Models\ContentRevision::savePostBody((int)$topic['id'], (int)$reply['id'], 'старый текст', 10, $snap);
    assertTrue($file !== null);
    resetLocalSnapshots();

    $revs = \App\Models\ContentRevision::forPost((int)$topic['id'], (int)$reply['id']);
    assertSame(1, count($revs));
    assertSame(2, count($revs[0]['attachments']));
    assertSame($a['id'], $revs[0]['attachments'][0]['id']);

    // удаляем файл после снапшота — ревизия всё равно помнит его имя/размер
    Attachment::remove((int)$a['id']);
    resetLocalSnapshots();
    $revs = \App\Models\ContentRevision::forPost((int)$topic['id'], (int)$reply['id']);
    assertSame('one.png', $revs[0]['attachments'][0]['name']);
});

test('вложения: legacy-записи импортируются в таблицу, бинарники остаются файлами', function () {
    seedForum();
    Legacy::recordCreate('attachments', 5, [
        'id' => 5, 'user_id' => 10, 'topic_id' => 0, 'post_id' => 0, 'scheduled_id' => 0,
        'name' => 'legacy.txt', 'ext' => 'txt', 'size' => 4, 'is_image' => false,
        'width' => 0, 'height' => 0, 'thumb' => false, 'created_at' => time() - 100,
    ]);
    Files::put(Attachment::fileRel(5, 'txt'), 'data');
    Legacy::logAppend('attachments/drafts_10', ['id' => 5]);
    Legacy::mutate('attachments/meta', static function (array &$m): void { $m['next_id'] = 5; });

    $m = new ReflectionMethod(Installer::class, 'importLegacyAttachments');
    $m->setAccessible(true);
    $m->invoke(null);

    $a = Attachment::find(5);
    assertTrue($a !== null, 'запись импортирована');
    assertSame('legacy.txt', $a['name']);
    assertSame(10, $a['user_id']);
    assertSame(1, count(Attachment::forUser(10)), 'черновик виден через индекс таблицы');
    assertTrue(Files::get(Attachment::fileRel(5, 'txt')) !== null, 'бинарник остался файлом');
    assertFalse(is_file(STORAGE_PATH . '/attachments/5.json'), 'запись сохранена как .bak');
    assertFalse(is_file(STORAGE_PATH . '/attachments/drafts_10.jsonl'), 'журнал сохранён как .bak');
    assertFalse(is_file(STORAGE_PATH . '/attachments/meta.json'), 'счётчик id сохранён как .bak');

    $fresh = attMake(10, 'fresh.txt');
    assertTrue((int)$fresh['id'] > 5, 'id не переиспользуется после импорта');

    $m->invoke(null); // маркер: повторный импорт — no-op
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM attachments WHERE id = 5'));
});