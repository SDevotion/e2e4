<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;

/**
 * Снапшоты перезаписываемого текста в таблице post_revisions (этап 3C-3).
 *
 * Одна строка на версию: (topic_id, post_id, id, file, body, editor_id,
 * created_at, attachments). Журнал revisions/post_{t}_{p}.jsonl больше не
 * создаётся и не читается; компакция не нужна — retention выполняется одним
 * DELETE. История лежит вне корзины: её не вычищает GC, и она попадает в
 * бэкап (снапшот БД, категория revisions).
 *
 * id — монотонная микросекундная отметка (уникальна в пределах сообщения,
 * порядок = хронология); file — публичный токен версии в прежнем формате
 * имени, поэтому ссылки истории и откат не меняются.
 *
 * v2: снапшот при ЛЮБОЙ правке (и своей, и чужой); история и откат.
 * v4: вместе с текстом снапшотим состав вложений версии (attachments).
 * v5 (этап 3C-3): SQLite вместо журнала; сбой снапшота не роняет правку —
 * error_log + null.
 */
final class ContentRevision
{
    public const MAX_PER_POST = 20;

    private const FILE_RE = '/^\d{8}_\d{6}_\d{6}_\d+_[0-9a-f]+\.md$/';

    public static function savePostBody(int $topicId, int $postId, string $body, int $editorId, array $attachments = []): ?string
    {
        $file = self::stamp() . '_' . $editorId . '_' . bin2hex(random_bytes(3)) . '.md';

        try {
            return Db::tx(static function () use ($topicId, $postId, $body, $editorId, $attachments, $file): string {
                // Монотонный уникальный id: микросекунды, но больше уже живых
                // (защита от двух снапшотов в одну микросекунду).
                $id = (int)round(microtime(true) * 1e6);
                $max = (int)(Db::scalar(
                    'SELECT COALESCE(MAX(id), 0) FROM post_revisions WHERE topic_id = ? AND post_id = ?',
                    [$topicId, $postId]
                ) ?? 0);
                if ($max >= $id) $id = $max + 1;

                Db::run(
                    'INSERT INTO post_revisions(topic_id, post_id, id, file, body, editor_id, created_at, attachments)
                     VALUES(?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $topicId, $postId, $id, $file, $body, $editorId, time(),
                        json_encode($attachments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]
                );
                self::prune($topicId, $postId);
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
        foreach (Db::rows(
            'SELECT file, created_at, editor_id, body, attachments FROM post_revisions
              WHERE topic_id = ? AND post_id = ? ORDER BY id DESC',
            [$topicId, $postId]
        ) as $row) {
            $attachments = json_decode((string)$row['attachments'], true);
            $out[] = [
                'file'        => (string)$row['file'],
                'created_at'  => (int)$row['created_at'],
                'editor_id'   => (int)$row['editor_id'],
                'body'        => (string)$row['body'],
                'attachments' => is_array($attachments) ? $attachments : [],
            ];
        }
        return $out;
    }

    /** Тело конкретной версии; null — если имя некорректно или версии нет. */
    public static function get(int $topicId, int $postId, string $file): ?string
    {
        if (!preg_match(self::FILE_RE, $file)) return null;
        $body = Db::scalar(
            'SELECT body FROM post_revisions WHERE topic_id = ? AND post_id = ? AND file = ?',
            [$topicId, $postId, $file]
        );
        return $body === null ? null : (string)$body;
    }

    /**
     * Удалить конкретную версию (откат «съедает» восстановленную версию из
     * истории, чтобы она не дублировалась с текущим сообщением). Имя строго
     * валидируется.
     */
    public static function delete(int $topicId, int $postId, string $file): bool
    {
        if (!preg_match(self::FILE_RE, $file)) return false;
        return Db::run(
            'DELETE FROM post_revisions WHERE topic_id = ? AND post_id = ? AND file = ?',
            [$topicId, $postId, $file]
        ) > 0;
    }

    /** Не более MAX_PER_POST версий: id монотонен, старые — с наименьшим id. */
    private static function prune(int $topicId, int $postId): void
    {
        Db::run(
            'DELETE FROM post_revisions
              WHERE topic_id = ? AND post_id = ?
                AND id NOT IN (SELECT id FROM post_revisions WHERE topic_id = ? AND post_id = ?
                                ORDER BY id DESC LIMIT ' . self::MAX_PER_POST . ')',
            [$topicId, $postId, $topicId, $postId]
        );
    }
}