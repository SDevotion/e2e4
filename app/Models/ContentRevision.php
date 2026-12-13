<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;

/**
 * Снапшоты перезаписываемого текста: storage/revisions/post_{topic}_{post}/….md.
 * Лежит вне trash/ — не вычищается GC и попадает в ежедневный бэкап.
 * Сбой снапшота не должен ронять правку: error_log + null.
 *
 * v2: снапшот при ЛЮБОЙ правке (и своей, и чужой); история и откат.
 * Имя файла начинается с сортируемой отметки времени (секунды + микросекунды),
 * поэтому лексикографический порядок = хронологический даже в пределах секунды.
 * Храним не более MAX_PER_POST последних версий на сообщение.
 */
final class ContentRevision
{
    public const MAX_PER_POST = 20;

    public static function savePostBody(int $topicId, int $postId, string $body, int $editorId): ?string
    {
        $rel = 'revisions/post_' . $topicId . '_' . $postId . '/'
            . self::stamp() . '_' . $editorId . '_' . bin2hex(random_bytes(3)) . '.md';

        try {
            FileDB::putNew($rel, $body);
            self::prune($topicId, $postId);
            return $rel;
        } catch (\Throwable $e) {
            error_log('[ContentRevision] снапшот не сохранён: ' . $e->getMessage());
            return null;
        }
    }

    /** Сортируемая отметка: Ymd_His + микросекунды (порядок даже внутри секунды). */
    private static function stamp(): string
    {
        $now = microtime(true);
        return date('Ymd_His', (int)$now) . sprintf('_%06d', (int)round(($now - floor($now)) * 1e6));
    }

    /**
     * История версий сообщения, свежие сверху.
     * @return array<int, array{file:string,created_at:int,editor_id:int,body:string}>
     */
    public static function forPost(int $topicId, int $postId): array
    {
        $dir = 'revisions/post_' . $topicId . '_' . $postId;
        $out = [];
        foreach (glob(STORAGE_PATH . '/' . $dir . '/*.md') ?: [] as $path) {
            $file = basename($path);
            if (!preg_match('/^(\d{8}_\d{6})_\d{6}_(\d+)_([0-9a-f]+)\.md$/', $file, $m)) continue;
            $dt = \DateTimeImmutable::createFromFormat('Ymd_His', $m[1]);
            $out[] = [
                'file'       => $file,
                'created_at' => $dt ? $dt->getTimestamp() : 0,
                'editor_id'  => (int)$m[2],
                'body'       => FileDB::get($dir . '/' . $file) ?? '',
            ];
        }
        // имя начинается с сортируемой отметки времени — strcmp desc = свежие сверху
        usort($out, static fn (array $a, array $b): int => strcmp($b['file'], $a['file']));
        return $out;
    }

    /** Тело конкретной версии; null — если имя некорректно или файла нет. */
    public static function get(int $topicId, int $postId, string $file): ?string
    {
        if (!preg_match('/^\d{8}_\d{6}_\d{6}_\d+_[0-9a-f]+\.md$/', $file)) return null;
        return FileDB::get('revisions/post_' . $topicId . '_' . $postId . '/' . $file);
    }

    /**
     * Удалить конкретную версию (откат «съедает» восстановленную версию из
     * истории, чтобы она не дублировалась с текущим сообщением). Имя строго
     * валидируется — путь ограничен каталогом ревизий этого сообщения.
     */
    public static function delete(int $topicId, int $postId, string $file): bool
    {
        if (!preg_match('/^\d{8}_\d{6}_\d{6}_\d+_[0-9a-f]+\.md$/', $file)) return false;
        return FileDB::deleteFile('revisions/post_' . $topicId . '_' . $postId . '/' . $file);
    }

    /** Не более MAX_PER_POST версий: имя начинается с отметки времени, sort = хронология. */
    private static function prune(int $topicId, int $postId): void
    {
        $dir = STORAGE_PATH . '/revisions/post_' . $topicId . '_' . $postId;
        $files = glob($dir . '/*.md') ?: [];
        if (count($files) <= self::MAX_PER_POST) return;
        sort($files);
        foreach (array_slice($files, 0, count($files) - self::MAX_PER_POST) as $old) {
            @unlink($old);
        }
    }
}