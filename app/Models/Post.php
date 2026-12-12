<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;
use App\Core\Markdown;
use App\Core\Paginator;

/**
 * Сообщения: append-only журнал метаданных + тела .md (+ кэш .html).
 * v3: мемоизация отсортированных rows().
 * v3.1: deleteMany() — батч-удаление сообщений одного автора в теме:
 * один проход tombstone + один батч жалоб + один сдвиг счётчиков.
 * v3.9: delete()/deleteMany() отдают снятые жалобы через out-параметр —
 * вызывающий код пишет их в лог модерации.
 */
final class Post
{
    public const MAX_BODY = 20000;

    /** Настраиваемый лимит длины сообщения (символов) из раздела «Сообщения». */
    public static function maxBody(): int
    {
        return Settings::posts()['max_length'];
    }

    /** @var array<int, array> отсортированные строки по topicId (на запрос) */
    private static array $sorted = [];

    private static function log(int $topicId): string { return 'posts/topic_' . $topicId; }
    private static function meta(int $topicId): string { return 'posts/meta_' . $topicId; }
    private static function body(int $topicId, int $postId): string { return 'posts/topic_' . $topicId . '/' . $postId . '.md'; }
    private static function html(int $topicId, int $postId): string { return 'posts/topic_' . $topicId . '/' . $postId . '.html'; }

    public static function rows(int $topicId): array
    {
        if (isset(self::$sorted[$topicId])) return self::$sorted[$topicId];
        $rows = FileDB::logRead(self::log($topicId));
        usort($rows, fn (array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']);
        return self::$sorted[$topicId] = $rows;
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
            if (Topic::find($topicId) === null) {
                throw new \RuntimeException('Тема не найдена: ' . $topicId);
            }

            $id = FileDB::mutate(self::meta($topicId), function (array &$meta): int {
                $meta['next_id'] = (int)($meta['next_id'] ?? 0) + 1;
                return (int)$meta['next_id'];
            });

            $post = ['id' => $id, 'topic_id' => $topicId, 'author_id' => $authorId, 'created_at' => time()];

            FileDB::putNew(self::body($topicId, $id), $body);
            FileDB::logAppend(self::log($topicId), $post);
            unset(self::$sorted[$topicId]);

            User::adjustCounters($authorId, 0, 1);
            Reads::mark($authorId, $topicId, $id);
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

    /** Готовый HTML сообщения: рендер Markdown с кэшем .html рядом с .md. */
    public static function rendered(int $topicId, int $postId): string
    {
        return Markdown::renderFile(self::body($topicId, $postId));
    }

    /**
     * Первое сообщение темы с телом и отрендеренным HTML.
     * Нужно на каждой странице темы: карточка-лид видна всегда.
     */
    public static function first(int $topicId): ?array
    {
        $rows = self::rows($topicId);
        if ($rows === []) return null;

        $row = $rows[0];
        $id  = (int)$row['id'];
        $row['body'] = FileDB::get(self::body($topicId, $id)) ?? '';
        $row['html'] = Markdown::renderFile(self::body($topicId, $id));

        return $row;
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

            FileDB::put(self::body($topicId, $postId), $body);
            FileDB::logAppend(self::log($topicId), $post);
            FileDB::deleteFile(self::html($topicId, $postId));
            unset(self::$sorted[$topicId]);
            return $post;
        });
    }

    /**
     * @param array|null $forgottenReports сюда попадают id жалоб, снятых вместе с сообщением
     */
    public static function delete(int $topicId, int $postId, ?array &$forgottenReports = null): bool
    {
        return FileDB::withLock('topics/' . $topicId . '.json', function () use ($topicId, $postId, &$forgottenReports): bool {
            $authorId = 0;
            $found = false;
            foreach (self::rows($topicId) as $row) {
                if ((int)$row['id'] === $postId) {
                    $authorId = (int)$row['author_id'];
                    $found = true;
                    break;
                }
            }
            if (!$found) return false;

            FileDB::logAppend(self::log($topicId), ['id' => $postId, 'deleted' => true]);
            FileDB::deleteFile(self::body($topicId, $postId));
            FileDB::deleteFile(self::html($topicId, $postId));
            unset(self::$sorted[$topicId]);
            $forgottenReports = Report::forgetForPost($topicId, $postId);
            User::adjustCounters($authorId, 0, -1);
            return true;
        });
    }

    /**
     * Батч-удаление сообщений одного автора в теме (для фонового каскада).
     * Идемпотентен: повторный вызов с уже удалёнными id не меняет счётчики
     * (считаем только реально присутствующие в журнале строки).
     * Возвращает число удалённых сообщений.
     *
     * @param array|null $forgottenReports сюда попадают id снятых жалоб
     */
    public static function deleteMany(int $topicId, array $postIds, int $authorId, ?array &$forgottenReports = null): int
    {
        $set = array_flip(array_map('intval', $postIds));
        if ($set === []) return 0;

        return FileDB::withLock('topics/' . $topicId . '.json', function () use ($topicId, $set, $authorId, &$forgottenReports): int {
            $existing = [];
            foreach (self::rows($topicId) as $row) {
                $id = (int)$row['id'];
                if (isset($set[$id]) && (int)$row['author_id'] === $authorId) {
                    $existing[] = $id;
                }
            }
            if ($existing === []) return 0;

            foreach ($existing as $id) {
                FileDB::logAppend(self::log($topicId), ['id' => $id, 'deleted' => true]);
                FileDB::deleteFile(self::body($topicId, $id));
                FileDB::deleteFile(self::html($topicId, $id));
            }
            unset(self::$sorted[$topicId]);

            $forgottenReports = Report::forgetForPostBatch($topicId, $existing);
            User::adjustCounters($authorId, 0, -count($existing));
            return count($existing);
        });
    }

    public static function count(int $topicId): int
    {
        return count(self::rows($topicId));
    }
}