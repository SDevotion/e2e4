<?php
declare(strict_types=1);

use App\Core\Cache;
use App\Core\FileDB;
use App\Models\Attachment;
use App\Models\Post;
use App\Models\ScheduledTopic;
use App\Models\Settings;
use App\Models\Topic;
use App\Models\User;

/**
 * Правила вложений, добавленные при унификации с общей архитектурой:
 * лимиты «на сообщение/публикацию», каскады удаления, резерв при создании
 * отложенной публикации, markdown-исключение из панели, фильтр запрещённых
 * расширений и инвалидация кэша темы по журналу вложений.
 */

/** Фабрика черновика без $_FILES (имя уникально — не конфликтует с attachments.php). */
function arMake(int $userId, string $name = 'file.txt', int $size = 64, ?int $createdAt = null): array
{
    $id = FileDB::mutate('attachments/meta', function (array &$m): int {
        $m['next_id'] = (int)($m['next_id'] ?? 0) + 1;
        return (int)$m['next_id'];
    });
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: 'txt';
    $rec = [
        'id' => $id, 'user_id' => $userId, 'topic_id' => 0, 'post_id' => 0, 'scheduled_id' => 0,
        'name' => $name, 'ext' => $ext, 'size' => $size, 'is_image' => false,
        'width' => 0, 'height' => 0, 'thumb' => false, 'created_at' => $createdAt ?? time(),
    ];
    FileDB::recordCreate('attachments', $id, $rec);
    FileDB::put(Attachment::fileRel($id, $ext), str_repeat('x', $size));
    FileDB::logAppend('attachments/drafts_' . $userId, ['id' => $id]);
    return $rec;
}

function arTopic(int $authorId): array
{
    seedForum();
    $topic = Topic::create(1, $authorId, 'Тема');
    $post = Post::create((int)$topic['id'], $authorId, 'текст');
    Topic::onNewPost((int)$topic['id'], $authorId, (int)$post['id']);
    return [$topic, $post];
}

function arSmallLimits(): void
{
    Settings::saveAttachments([
        'enabled' => true, 'max_file_mb' => 5, 'max_total_mb' => 1, 'max_files' => 2,
        'extensions' => ['txt'], 'thumbs' => false, 'thumb_width' => 240, 'thumb_height' => 160,
        'image_max_width' => 1920, 'image_max_height' => 1080, 'resize_width' => 1280, 'resize_height' => 720,
    ]);
}

test('вложения: bind соблюдает лимит на сообщение с учётом уже привязанных', function () {
    arSmallLimits();
    [$topic, $post] = arTopic(10);
    $a = arMake(10); $b = arMake(10); $c = arMake(10);
    $n = Attachment::bind([$a['id'], $b['id'], $c['id']], 10, (int)$topic['id'], (int)$post['id']);
    assertSame(2, $n, 'max_files=2');
    assertSame(2, count(Attachment::forPost((int)$topic['id'], (int)$post['id'])));
    // повторная правка не накапливает сверх лимита
    $d = arMake(10);
    assertSame(0, Attachment::bind([$d['id']], 10, (int)$topic['id'], (int)$post['id']));
    assertSame(2, count(Attachment::forPost((int)$topic['id'], (int)$post['id'])));
});

test('вложения: reserve соблюдает лимит на публикацию', function () {
    arSmallLimits();
    $a = arMake(10); $b = arMake(10); $c = arMake(10);
    assertSame(2, Attachment::reserve([$a['id'], $b['id'], $c['id']], 10, 77));
    assertSame(2, count(Attachment::forScheduled(77)));
});

test('вложения: Topic::delete каскадно удаляет вложения темы', function () {
    [$topic, $post] = arTopic(10);
    $a = arMake(10);
    Attachment::bind([$a['id']], 10, (int)$topic['id'], (int)$post['id']);
    Topic::delete((int)$topic['id']);
    assertTrue(Attachment::find((int)$a['id']) === null);
    assertTrue(FileDB::get(Attachment::fileRel((int)$a['id'], 'txt')) === null);
});

test('вложения: user.purge убирает черновики и вложения тем автора', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $uid = (int)$user['id'];
    $topic = Topic::create(1, $uid, 'Тема');
    $post = Post::create((int)$topic['id'], $uid, 'текст');
    Topic::onNewPost((int)$topic['id'], $uid, (int)$post['id']);
    $bound = arMake($uid);
    Attachment::bind([$bound['id']], $uid, (int)$topic['id'], (int)$post['id']);
    $draft = arMake($uid);

    User::purge(['id' => $uid, 'username' => 'author', 'email' => 'a@example.com', 'role' => 'user', 'actor_id' => 0, 'actor_name' => '']);

    assertTrue(Attachment::find((int)$bound['id']) === null, 'привязанный файл удалён каскадом темы');
    assertTrue(Attachment::find((int)$draft['id']) === null, 'свободный черновик удалён в финале purge');
});

test('вложения: ScheduledTopic::create сразу закрепляет файлы под блокировкой', function () {
    seedForum();
    $user = User::create('author', 'a@example.com', 'secret123');
    $a = arMake((int)$user['id']);
    $item = ScheduledTopic::create([
        'section_id' => 1, 'author_id' => (int)$user['id'], 'author_name' => 'author',
        'title' => 'T', 'body' => 'B', 'publish_at' => time() + 3600, 'attachments' => [$a['id']],
    ]);
    assertSame(1, count(Attachment::forScheduled((int)$item['id'])));
    assertSame([], Attachment::forUser((int)$user['id']), 'черновик ушёл из свободных');
});

test('вложения: panelForPost не убирает файл при голом упоминании URL', function () {
    [$topic, $post] = arTopic(10);
    $a = arMake(10, 'one.txt');
    Attachment::bind([$a['id']], 10, (int)$topic['id'], (int)$post['id']);

    Post::updateBody((int)$topic['id'], (int)$post['id'], 10, 'смотри /attachment/' . $a['id']);
    resetLocalSnapshots();
    assertSame(1, count(Attachment::panelForPost((int)$topic['id'], (int)$post['id'])), 'голый URL — файл остаётся в панели');

    Post::updateBody((int)$topic['id'], (int)$post['id'], 10, '![](' . Attachment::url((int)$a['id']) . ')');
    resetLocalSnapshots();
    assertSame(0, count(Attachment::panelForPost((int)$topic['id'], (int)$post['id'])), 'markdown-картинка — файл убран из панели');
});

test('вложения: normalizeExtensions отбрасывает запрещённые форматы', function () {
    $exts = Settings::normalizeExtensions('jpg, php, svg, png, js');
    assertTrue(in_array('jpg', $exts, true));
    assertTrue(in_array('png', $exts, true));
    assertFalse(in_array('php', $exts, true));
    assertFalse(in_array('svg', $exts, true));
    assertFalse(in_array('js', $exts, true));
});

test('вложения: журнал темы вложений меняется при привязке/удалении (инвалидация кэша)', function () {
    [$topic, $post] = arTopic(10);
    $a = arMake(10);
    $journal = STORAGE_PATH . '/attachments/topic_' . (int)$topic['id'] . '.jsonl';
    $v0 = Cache::fileVersion($journal);
    Attachment::bind([$a['id']], 10, (int)$topic['id'], (int)$post['id']);
    clearstatcache();
    $v1 = Cache::fileVersion($journal);
    assertTrue($v1 !== $v0, 'привязка меняет версию журнала (ключ micro-cache темы)');
    Attachment::remove((int)$a['id']);
    clearstatcache();
    $v2 = Cache::fileVersion($journal);
    assertTrue($v2 !== $v1, 'удаление меняет версию журнала');
});