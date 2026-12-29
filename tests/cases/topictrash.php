<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Files;
use App\Core\Queue;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\Topic;

/**
 * Характеризационные тесты корзинной уборки тем (этап E.3).
 * Закрепляют ТЕКУЩЕЕ поведение ПЕРЕД выносом purgeTrash/gcTrash в TopicTrash:
 * payload задачи topic.purge (ключ, снапшот темы, актор), лог уборки с актором,
 * снятие жалоб, валидация ключа корзины перед DELETE, пропуск мусорных ключей
 * TTL-проходом, уборка legacy-каталога и пустая тема без записи корзины.
 *
 * Продакшн-код на момент добавления этих тестов не меняется.
 */

/** Payload задачи topic.purge для темы из очереди (или null). */
function ttPurgeTask(int $topicId): ?array
{
    foreach (Queue::pending(50) as $task) {
        if ((string)$task['type'] !== 'topic.purge') continue;
        $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];
        if ((int)($payload['topic_id'] ?? 0) === $topicId) return $payload;
    }
    return null;
}

test('корзина тем: delete снапшотит тела и кладёт задачу topic.purge с актором', function () {
    seedForum();
    $t = Topic::create(1, 10, 'Тема с телами');
    $id = (int)$t['id'];
    Post::create($id, 10, 'первое');
    Post::create($id, 10, 'второе');
    assertTrue(Topic::delete($id, 99, 'admin'));

    $key = (string)Db::scalar('SELECT trash_key FROM trash_topics WHERE topic_id = ?', [$id]);
    assertTrue(preg_match('/^topic_' . $id . '_[0-9a-f]{8}$/', $key) === 1, 'формат ключа корзины прежний');
    $bodies = json_decode((string)Db::scalar('SELECT bodies FROM trash_topics WHERE trash_key = ?', [$key]), true);
    assertSame([['id' => 1, 'body' => 'первое'], ['id' => 2, 'body' => 'второе']], $bodies, 'тела в порядке id');

    $payload = ttPurgeTask($id);
    assertTrue($payload !== null, 'задача topic.purge в очереди');
    assertSame('trash/' . $key, (string)$payload['trash']);
    assertSame('Тема с телами', (string)$payload['topic']['title']);
    assertSame(99, (int)$payload['actor_id']);
    assertSame('admin', (string)$payload['actor_name']);
});

test('корзина тем: purgeTrash снимает строку, пишет лог с актором и забывает жалобы', function () {
    seedForum();
    $t = Topic::create(1, 10, 'С жалобой');
    $id = (int)$t['id'];
    Post::create($id, 10, 'тело');
    // Жалоба на тему — строкой в reports (контракт Report::forgetForTopic).
    Db::run('INSERT INTO reports(type, target_id, topic_id, author_id, created_at) VALUES(?, ?, ?, ?, ?)',
        ['topic', $id, $id, 20, time()]);
    Topic::delete($id, 99, 'admin');
    $payload = ttPurgeTask($id);
    assertTrue($payload !== null);
    Topic::purgeTrash($payload);

    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM trash_topics WHERE topic_id = ?', [$id]));
    $row = ModerationLog::find('topic.purge');
    assertTrue($row !== null, 'лог уборки написан');
    assertSame(99, (int)$row['actor_id']);
    assertSame('admin', (string)$row['actor_name']);
    assertTrue(str_contains((string)$row['details'], 'С жалобой'));

    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM reports WHERE topic_id = ?', [$id]), 'жалобы темы сняты');
    $rep = ModerationLog::find('report.purge');
    assertTrue($rep !== null, 'снятие жалоб залогировано');
    assertSame(1, count($rep['context']['report_ids']));
});

test('корзина тем: purgeTrash с мусорным ключом не трогает строку и не пишет лог', function () {
    seedForum();
    Db::run('INSERT INTO trash_topics(trash_key, topic_id, bodies, deleted_at) VALUES(?, ?, ?, ?)',
        ['bad_key!', 777, '[]', time()]);
    Topic::purgeTrash(['trash' => 'trash/bad_key!', 'topic_id' => 0, 'topic' => []]);
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM trash_topics WHERE topic_id = ?', [777]), 'строка с мусорным ключом не удалена');
    assertTrue(ModerationLog::find('topic.purge') === null, 'лога уборки нет');

    // Путь вне trash/ игнорируется целиком.
    Topic::purgeTrash(['trash' => 'posts/bad_key!', 'topic_id' => 0, 'topic' => []]);
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM trash_topics WHERE topic_id = ?', [777]));
});

test('корзина тем: gcTrash пропускает мусорный ключ, валидный убирает', function () {
    seedForum();
    Db::run('INSERT INTO trash_topics(trash_key, topic_id, bodies, deleted_at) VALUES(?, ?, ?, ?)',
        ['bad_key!', 777, '[]', time() - 8 * 86400]);
    Db::run('INSERT INTO trash_topics(trash_key, topic_id, bodies, deleted_at) VALUES(?, ?, ?, ?)',
        ['topic_778_deadbeef', 778, '[]', time() - 8 * 86400]);
    assertSame(1, Topic::gcTrash(), 'убрана только запись с валидным ключом');
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM trash_topics WHERE topic_id = ?', [777]), 'мусорный ключ пропущен');
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM trash_topics WHERE topic_id = ?', [778]));
});

test('корзина тем: legacy-каталог убирается и gc-проходом, и purge без строки', function () {
    seedForum();
    // gc: строка + legacy-каталог уходят вместе.
    Files::put('trash/topic_779_deadbeef/legacy.json', '{}');
    Db::run('INSERT INTO trash_topics(trash_key, topic_id, bodies, deleted_at) VALUES(?, ?, ?, ?)',
        ['topic_779_deadbeef', 779, '[]', time() - 8 * 86400]);
    assertSame(1, Topic::gcTrash());
    assertFalse(is_dir(STORAGE_PATH . '/trash/topic_779_deadbeef'), 'legacy-каталог убран вместе со строкой');

    // purge: каталог без строки — тоже уборка, лог пишется.
    Files::put('trash/topic_780_deadbeef/legacy.json', '{}');
    Topic::purgeTrash(['trash' => 'trash/topic_780_deadbeef', 'topic_id' => 780, 'topic' => ['title' => 'Legacy']]);
    assertFalse(is_dir(STORAGE_PATH . '/trash/topic_780_deadbeef'));
    $row = ModerationLog::find('topic.purge');
    assertTrue($row !== null, 'уборка legacy-каталога залогирована');
    assertTrue(str_contains((string)$row['details'], 'Legacy'));
});

test('корзина тем: пустая тема — без записи корзины, purge без лога, актор по умолчанию Система', function () {
    seedForum();
    $t = Topic::create(1, 10, 'Пустая');
    $id = (int)$t['id'];
    assertTrue(Topic::delete($id));
    assertSame(0, (int)Db::scalar('SELECT COUNT(*) FROM trash_topics WHERE topic_id = ?', [$id]), 'тел нет — записи корзины нет');
    $payload = ttPurgeTask($id);
    assertTrue($payload !== null, 'задача purge ставится и для пустой темы');
    assertSame(ModerationLog::SYSTEM_ID, (int)$payload['actor_id']);
    assertSame(ModerationLog::SYSTEM_NAME, (string)$payload['actor_name']);
    Topic::purgeTrash($payload);
    assertTrue(ModerationLog::find('topic.purge') === null, 'нечего убирать — лога нет');
});