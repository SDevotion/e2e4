<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;

/**
 * Снапшоты перезаписываемого текста: журнал revisions/post_{topic}_{post}.jsonl.
 * Одна запись на версию ({id, file, body, editor_id, created_at, attachments};
 * tombstone {id, deleted:true}) — один файл на сообщение вместо отдельного .md
 * на каждую версию. Лежит вне trash/ — не вычищается GC и попадает в ежедневный
 * бэкап. Сбой снапшота не должен ронять правку: error_log + null.
 *
 * v2: снапшот при ЛЮБОЙ правке (и своей, и чужой); история и откат.
 * v3 (журнал): id — монотонная микросекундная отметка (уникальна, порядок =
 * хронология); публичный токен версии file сохраняет прежний формат имени.
 * Храним не более MAX_PER_POST последних версий на сообщение (prune + компакция).
 * v4: вместе с текстом снапшотим состав вложений версии (attachments) — история
 * показывает файлы каждой правки, даже если их позже удалили.
 */
final class ContentRevision
{
    public const MAX_PER_POST = 20;

    private const FILE_RE = '/^\d{8}_\d{6}_\d{6}_\d+_[0-9a-f]+\.md$/';

    private static function log(int $topicId, int $postId): string
    {
        return 'revisions/post_' . $topicId . '_' . $postId;
    }

    public static function savePostBody(int $topicId, int $postId, string $body, int $editorId, array $attachments = []): ?string
    {
        $log  = self::log($topicId, $postId);
        $file = self::stamp() . '_' . $editorId . '_' . bin2hex(random_bytes(3)) . '.md';

        try {
            return FileDB::withLock($log . '.jsonl', function () use ($log, $file, $body, $editorId, $attachments): string {
                // Монотонный уникальный id: микросекунды, но не меньше уже живых + 1
                // (защита от двух снапшотов в одну микросекунду под блокировкой).
                $id = (int) round(microtime(true) * 1e6);
                foreach (FileDB::logRead($log) as $row) {
                    if ((int)$row['id'] >= $id) $id = (int)$row['id'] + 1;
                }
                FileDB::logAppend($log, [
                    'id'          => $id,
                    'file'        => $file,
                    'body'        => $body,
                    'editor_id'   => $editorId,
                    'created_at'  => time(),
                    'attachments' => $attachments,
                ]);
                self::prune($log);
                return $file;
            });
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
     * @return array<int, array{file:string,created_at:int,editor_id:int,body:string,attachments:array}>
     */
    public static function forPost(int $topicId, int $postId): array
    {
        $out = [];
        foreach (FileDB::logRead(self::log($topicId, $postId)) as $row) {
            $out[] = [
                'file'        => (string)($row['file'] ?? ''),
                'created_at'  => (int)($row['created_at'] ?? 0),
                'editor_id'   => (int)($row['editor_id'] ?? 0),
                'body'        => (string)($row['body'] ?? ''),
                'attachments' => is_array($row['attachments'] ?? null) ? $row['attachments'] : [],
            ];
        }
        // file начинается с сортируемой отметки времени — strcmp desc = свежие сверху
        usort($out, static fn (array $a, array $b): int => strcmp($b['file'], $a['file']));
        return $out;
    }

    /** Тело конкретной версии; null — если имя некорректно или версии нет. */
    public static function get(int $topicId, int $postId, string $file): ?string
    {
        if (!preg_match(self::FILE_RE, $file)) return null;
        foreach (FileDB::logRead(self::log($topicId, $postId)) as $row) {
            if (($row['file'] ?? '') === $file) return (string)($row['body'] ?? '');
        }
        return null;
    }

    /**
     * Удалить конкретную версию (откат «съедает» восстановленную версию из
     * истории, чтобы она не дублировалась с текущим сообщением). Имя строго
     * валидируется; удаление — tombstone в журнале этого сообщения.
     */
    public static function delete(int $topicId, int $postId, string $file): bool
    {
        if (!preg_match(self::FILE_RE, $file)) return false;
        $log = self::log($topicId, $postId);
        foreach (FileDB::logRead($log) as $row) {
            if (($row['file'] ?? '') === $file) {
                FileDB::logAppend($log, ['id' => (int)$row['id'], 'deleted' => true]);
                return true;
            }
        }
        return false;
    }

    /** Не более MAX_PER_POST версий: id монотонен, старые — с наименьшим id. */
    private static function prune(string $log): void
    {
        $rows = FileDB::logRead($log);
        if (count($rows) <= self::MAX_PER_POST) return;

        usort($rows, static fn (array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']);
        foreach (array_slice($rows, 0, count($rows) - self::MAX_PER_POST) as $old) {
            FileDB::logAppend($log, ['id' => (int)$old['id'], 'deleted' => true]);
        }
        FileDB::compactLog($log); // убираем tombstone — журнал остаётся ≤ MAX_PER_POST строк
    }
}