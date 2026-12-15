<?php
declare(strict_types=1);

use App\Core\FileDB;
use App\Models\ModerationLog;

/**
 * Уборка лога модерации: записи старше RETENTION_DAYS снимаются, свежие
 * остаются; журнал компактируется (не растёт вечно).
 */

test('лог модерации: gc удаляет устаревшие записи и оставляет свежие', function () {
    seedForum();
    $now = time();

    // next_id поднимаем, чтобы служебная запись gc не столкнулась с id ниже.
    FileDB::mutate('moderation/meta', static function (array &$m): void {
        $m['next_id'] = 100;
    });
    FileDB::logAppend('moderation', [
        'id' => 1, 'action' => 'post.delete', 'actor_id' => 0, 'actor_name' => 'Система',
        'details' => 'свежая', 'topic_id' => 0, 'created_at' => $now,
    ]);
    FileDB::logAppend('moderation', [
        'id' => 2, 'action' => 'post.delete', 'actor_id' => 0, 'actor_name' => 'Система',
        'details' => 'старая', 'topic_id' => 0,
        'created_at' => $now - (ModerationLog::RETENTION_DAYS * 86400 + 3600),
    ]);

    $removed = ModerationLog::gc(true);
    assertSame(1, $removed, 'должна быть удалена ровно одна устаревшая запись');

    $ids = array_column(FileDB::logRead('moderation'), 'id');
    assertTrue(in_array(1, $ids, true), 'свежая запись должна остаться');
    assertFalse(in_array(2, $ids, true), 'устаревшая запись должна быть удалена');
});

test('лог модерации: gc без устаревших записей ничего не удаляет', function () {
    seedForum();
    FileDB::mutate('moderation/meta', static function (array &$m): void {
        $m['next_id'] = 100;
    });
    FileDB::logAppend('moderation', [
        'id' => 1, 'action' => 'post.delete', 'actor_id' => 0, 'actor_name' => 'Система',
        'details' => 'свежая', 'topic_id' => 0, 'created_at' => time(),
    ]);

    assertSame(0, ModerationLog::gc(true));
    assertTrue(in_array(1, array_column(FileDB::logRead('moderation'), 'id'), true));
});