<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;

/**
 * Снапшоты перезаписываемого текста: storage/revisions/post_{topic}_{post}/….md.
 * Лежит вне trash/ — не вычищается GC и попадает в ежедневный бэкап.
 * Сбой снапшота не должен ронять правку: error_log + null.
 */
final class ContentRevision
{
    public static function savePostBody(int $topicId, int $postId, string $body, int $editorId): ?string
    {
        $rel = 'revisions/post_' . $topicId . '_' . $postId . '/'
            . date('Ymd_His') . '_' . $editorId . '_' . bin2hex(random_bytes(3)) . '.md';

        try {
            FileDB::putNew($rel, $body);
            return $rel;
        } catch (\Throwable $e) {
            error_log('[ContentRevision] снапшот не сохранён: ' . $e->getMessage());
            return null;
        }
    }
}