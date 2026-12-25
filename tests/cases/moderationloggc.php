<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\ModerationLog;

/**
 * Лог модерации в SQLite (этап 5B-2): уборка по retention и потолку записей,
 * отсутствие файловых журналов. Фикстуры уборки сеются прямо в таблицу
 * (created_at в прошлом).
 */

/** Строка лога для фикстур уборки: id и created_at задаются явно. */
function mlgcSeed(int $id, int $createdAt, string $details = 'запись'): void
{
    Db::run(
        'INSERT INTO moderation_log(id, action, actor_id, actor_name, details, topic_id, context, created_at)
         VALUES(?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, 'post.delete', 0, 'Система', $details, 0, null, $createdAt]
    );
}

test('лог модерации: gc удаляет устаревшие записи и оставляет свежие', function () {
    seedForum();
    $now = time();

    mlgcSeed(1, $now, 'свежая');
    mlgcSeed(2, $now - (ModerationLog::RETENTION_DAYS * 86400 + 3600), 'старая');

    $removed = ModerationLog::gc(true);
    assertSame(1, $removed, 'должна быть удалена ровно одна устаревшая запись');

    $ids = array_column(ModerationLog::rows(), 'id');
    assertTrue(in_array(1, $ids, true), 'свежая запись должна остаться');
    assertFalse(in_array(2, $ids, true), 'устаревшая запись должна быть удалена');
    assertTrue(ModerationLog::find('storage.gc') !== null, 'уборка сама пишется в лог');
});

test('лог модерации: gc без устаревших записей ничего не удаляет', function () {
    seedForum();
    mlgcSeed(1, time(), 'свежая');

    assertSame(0, ModerationLog::gc(true));
    assertTrue(in_array(1, array_column(ModerationLog::rows(), 'id'), true));
});

test('лог модерации: запись и чтение из SQLite, файлов moderation больше нет', function () {
    ModerationLog::record('topic.delete', 'Тема «X»', 12);
    ModerationLog::add('user.role', 7, 'admin', 'роль изменена', 0, ['old_role' => 'user']);

    $rows = ModerationLog::rows();
    assertSame(2, count($rows));
    assertSame([1, 2], array_column($rows, 'id'), 'порядок записи сохранён');
    assertSame(0, $rows[0]['actor_id']);
    assertSame('Система', $rows[0]['actor_name']);
    assertSame(12, $rows[0]['topic_id']);
    assertSame(['old_role' => 'user'], $rows[1]['context']);
    assertSame('user.role', ModerationLog::last('user.role')['action']);

    $page = ModerationLog::page(1);
    assertSame(2, $page['total']);
    assertSame('user.role', $page['items'][0]['action'], 'свежие сверху');

    assertFalse(is_file(STORAGE_PATH . '/moderation.jsonl'), 'журнал не создаётся');
    assertFalse(is_file(STORAGE_PATH . '/moderation/meta.json'), 'счётчик не создаётся');
    assertFalse(is_dir(STORAGE_PATH . '/moderation'), 'каталог домена не создаётся');
});