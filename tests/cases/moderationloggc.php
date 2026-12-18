<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Legacy;
use App\Core\Installer;
use App\Models\ModerationLog;

/**
 * Лог модерации в SQLite (этап 5B-2): уборка по retention и потолку записей,
 * отсутствие файловых журналов и разовый импорт legacy-moderation.jsonl.
 *
 * Фикстуры уборки сеются прямо в таблицу (created_at в прошлом), legacy-фикстуры
 * импорта — legacy-слоем (Legacy), тем же форматом, что и старый код.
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

/** Вызов приватного статического импортёра установщика. */
function mlgcInvoke(string $method): void
{
    $m = new ReflectionMethod(Installer::class, $method);
    $m->setAccessible(true);
    $m->invoke(null);
}

/** Строка legacy-журнала moderation.jsonl. */
function mlgcLegacy(int $id, array $over = []): array
{
    return array_merge([
        'id'         => $id,
        'action'     => 'post.delete',
        'actor_id'   => 7,
        'actor_name' => 'admin',
        'details'    => 'Сообщение #2',
        'topic_id'   => 5,
        'created_at' => 1700000000 + $id,
    ], $over);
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

test('импорт: журнал лога переносится с контекстом и уходит в .bak', function () {
    seedForum();
    Legacy::logAppend('moderation', mlgcLegacy(1, ['context' => ['post_id' => 2]]));
    Legacy::logAppend('moderation', mlgcLegacy(2, ['action' => 'topic.delete', 'details' => 'Тема #5']));
    // Повторная строка id 2 — last-wins, как в журнале.
    Legacy::logAppend('moderation', mlgcLegacy(2, ['action' => 'topic.delete', 'details' => 'изменено']));
    Legacy::logAppend('moderation', mlgcLegacy(3));
    Legacy::logAppend('moderation', ['id' => 3, 'deleted' => true]);
    Legacy::mutate('moderation/meta', static function (array &$m): void { $m['next_id'] = 50; });
    assertTrue(is_file(STORAGE_PATH . '/moderation.jsonl'), 'legacy-журнал на месте');

    mlgcInvoke('importLegacyModeration');

    $rows = ModerationLog::rows();
    assertSame([1, 2], array_column($rows, 'id'), 'снятая запись не воскресает');
    assertSame(['post_id' => 2], $rows[0]['context'], 'контекст сохранён');
    assertSame(7, $rows[0]['actor_id']);
    assertSame('admin', $rows[0]['actor_name']);
    assertSame(5, $rows[0]['topic_id']);
    assertSame(1700000001, $rows[0]['created_at']);
    assertSame('изменено', $rows[1]['details'], 'last-wins применён');
    assertTrue(ModerationLog::find('topic.delete') !== null);

    assertFalse(is_file(STORAGE_PATH . '/moderation.jsonl'), 'журнал сохранён как .bak');
    assertFalse(is_file(STORAGE_PATH . '/moderation/meta.json'), 'счётчик сохранён как .bak');
    assertTrue(glob(STORAGE_PATH . '/moderation.jsonl.*.bak') !== [], 'бэкап журнала есть');
    assertTrue(Db::metaGet('moderation_imported') !== null, 'маркер выставлен');

    ModerationLog::record('topic.pin', 'Тема #5', 5);
    $ids = array_column(ModerationLog::rows(), 'id');
    assertSame(51, end($ids), 'id продолжается от legacy next_id, а не от max(id)');
});

test('импорт: повторный вызов идемпотентен, id не переиспользуются', function () {
    seedForum();
    Legacy::logAppend('moderation', mlgcLegacy(1));
    Legacy::logAppend('moderation', mlgcLegacy(2));
    Legacy::mutate('moderation/meta', static function (array &$m): void { $m['next_id'] = 2; });

    mlgcInvoke('importLegacyModeration');
    ModerationLog::record('topic.pin', 'Тема #5', 5);
    assertSame(3, (int)Db::scalar('SELECT COUNT(*) FROM moderation_log'));

    mlgcInvoke('importLegacyModeration');
    assertSame(3, (int)Db::scalar('SELECT COUNT(*) FROM moderation_log'), 'дублей нет');
    ModerationLog::record('topic.unpin', 'Тема #5', 5);
    $ids = array_column(ModerationLog::rows(), 'id');
    assertSame(4, end($ids), 'счётчик не откатился');
});