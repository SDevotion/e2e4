<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;
use App\Core\Markdown;
use App\Core\Paginator;

/**
 * Сообщения: append-only журнал метаданных + тела .md (+ кэш .html).
 *
 * Версия 2:
 *  - create(): тело пишется ПЕРЕД строкой журнала и через putNew (запрет перезаписи).
 *    Пост без тела невозможен; при переиспользовании id тело чужого поста не затирается.
 *  - updateBody()/delete() под withLock темы: конкурентные правки сериализуются,
 *    рассинхрон тела и метаданных исключён; delete() не создаёт tombstone для несуществующего поста.
 *  - Все операции проверяют существование темы под блокировкой (защита от гонки с удалением).
 */
final class Post
{
    public const MAX_BODY = 20000; // символов

    private static function log(int $topicId): string { return 'posts/topic_' . $topicId; }
    private static function meta(int $topicId): string { return 'posts/meta_' . $topicId; }
    private static function body(int $topicId, int $postId): string { return 'posts/topic_' . $topicId . '/' . $postId . '.md'; }
    private static function html(int $topicId, int $postId): string { return 'posts/topic_' . $topicId . '/' . $postId . '.html'; }

    public static function rows(int $topicId): array
    {
        $rows = FileDB::logRead(self::log($topicId));
        usort($rows, fn (array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']);
        return $rows;
    }

    public static function page(int $topicId, int $page): array
    {
        $result = FileDB::logSlice(
            self::log($topicId),
            $page,
            Paginator::PER_PAGE,
            fn (array $a, array $b): int => (int)$a['id'] <=> (int)$b['id'],
            'post'
        );

        foreach ($result['items'] as &$row) {
            $row['html'] = Markdown::renderFile(self::body($topicId, (int)$row['id']));
        }
        unset($row);

        return $result;
    }

    public static function pageOf(int $topicId, int $postId): int
    {
        foreach (self::rows($topicId) as $index => $row) {
            if ((int)$row['id'] === $postId) {
                return intdiv($index, Paginator::PER_PAGE) + 1;
            }
        }
        return 1;
    }

    public static function pages(int $topicId): int
    {
        return max(1, (int)ceil(self::count($topicId) / Paginator::PER_PAGE));
    }

    public static function create(int $topicId, int $authorId, string $body): array
    {
        return FileDB::withLock('topics/' . $topicId . '.json', function () use ($topicId, $authorId, $body): array {
            // Тема должна существовать под блокировкой — иначе гонка с удалением оставит сироту
            if (Topic::find($topicId) === null) {
                throw new \RuntimeException('Тема не найдена: ' . $topicId);
            }

            $id = FileDB::mutate(self::meta($topicId), function (array &$meta): int {
                $meta['next_id'] = (int)($meta['next_id'] ?? 0) + 1;
                return (int)$meta['next_id'];
            });

            $post = ['id' => $id, 'topic_id' => $topicId, 'author_id' => $authorId, 'created_at' => time()];

            // Тело ПЕРЕД строкой журнала: пост без тела невозможен.
            // putNew защищает от перезаписи существующего тела при переиспользовании id.
            FileDB::putNew(self::body($topicId, $id), $body);
            FileDB::logAppend(self::log($topicId), $post);

            User::adjustCounters($authorId, 0, 1);
            Reads::mark($authorId, $topicId, $id); // своё сообщение всегда прочитано
            return $post;
        });
    }

    public static function find(int $topicId, int $postId): ?array
    {
        foreach (self::rows($topicId) as $row) {
            if ((int)$row['id'] === $postId) {
                $row['body'] = FileDB::get(self::body($topicId, $postId)) ?? '';
                return $row;
            }
        }
        return null;
    }

    public static function isFirst(int $topicId, int $postId): bool
    {
        $rows = self::rows($topicId);
        return $rows !== [] && (int)$rows[0]['id'] === $postId;
    }

    public static function updateBody(int $topicId, int $postId, int $editorId, string $body): ?array
    {
        return FileDB::withLock('topics/' . $topicId . '.json', function () use ($topicId, $postId, $editorId, $body): ?array {
            $post = self::find($topicId, $postId);
            if (!$post) return null;

            unset($post['body']);
            $post['updated_at'] = time();
            $post['updated_by'] = $editorId;

            // Тело и метаданные обновляются под одной блокировкой темы:
            // конкурентные правки сериализуются, рассинхрон тела/строки журнала исключён
            FileDB::put(self::body($topicId, $postId), $body);
            FileDB::logAppend(self::log($topicId), $post);
            FileDB::deleteFile(self::html($topicId, $postId));
            return $post;
        });
    }

    public static function delete(int $topicId, int $postId): bool
    {
        return FileDB::withLock('topics/' . $topicId . '.json', function () use ($topicId, $postId): bool {
            $authorId = 0;
            $found = false;
            foreach (self::rows($topicId) as $row) {
                if ((int)$row['id'] === $postId) {
                    $authorId = (int)$row['author_id'];
                    $found = true;
                    break;
                }
            }
            if (!$found) return false; // не создаём tombstone для несуществующего поста

            FileDB::logAppend(self::log($topicId), ['id' => $postId, 'deleted' => true]);
            FileDB::deleteFile(self::body($topicId, $postId));
            FileDB::deleteFile(self::html($topicId, $postId));
            Report::forgetForPost($topicId, $postId);
            User::adjustCounters($authorId, 0, -1);
            return true;
        });
    }

    public static function count(int $topicId): int
    {
        return count(self::rows($topicId));
    }
}