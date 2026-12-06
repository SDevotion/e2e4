<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;
use App\Core\Paginator;

/**
 * Темы: запись на файл + append-only индекс раздела.
 *
 * Версия 2.1:
 *  - Все изменяющие операции под withLock('topics/{id}.json').
 *  - create() использует recordCreate (запрет перезаписи при переиспользовании id).
 *  - delete() удаляет контент ДО записи темы — удаление повторяемо после сбоя.
 *  - ЕДИНЫЙ порядок захвата блокировок во всём приложении (защита от дедлоков):
 *      topics/{id}.json → topics/section_*.jsonl → posts/* → views/* → reports
 *      → users/* → reads/* → stats.json
 *    В частности, счётчики пользователей ВСЕГДА обновляются ДО статистики.
 */
final class Topic
{
    private const DIR = 'topics';
    private const META = 'topics/meta';

    private static function indexName(int $sectionId): string
    {
        return 'topics/section_' . $sectionId;
    }

    private static function indexRow(array $topic): array
    {
        return [
            'id'           => (int)$topic['id'],
            'last_post_at' => (int)$topic['last_post_at'],
            'is_pinned'    => !empty($topic['is_pinned']),
            'posts_count'  => (int)$topic['posts_count'],
            'last_post_id' => (int)($topic['last_post_id'] ?? 0),
        ];
    }

    public static function find(int $id): ?array
    {
        return FileDB::recordGet(self::DIR, $id);
    }

    public static function forSection(int $sectionId, int $page): array
    {
        $result = FileDB::logSlice(
            self::indexName($sectionId),
            $page,
            Paginator::PER_PAGE,
            fn (array $a, array $b): int =>
                ((int)!empty($b['is_pinned']) <=> (int)!empty($a['is_pinned']))
                ?: ((int)$b['last_post_at'] <=> (int)$a['last_post_at'])
                ?: ((int)$b['id'] <=> (int)$a['id']),
            'topic'
        );

        $items = [];
        foreach ($result['items'] as $row) {
            $topic = self::find((int)$row['id']);
            if ($topic) $items[] = $topic;
        }
        $result['items'] = $items;
        return $result;
    }

    public static function create(int $sectionId, int $authorId, string $title): array
    {
        $id = FileDB::mutate(self::META, function (array &$meta): int {
            $meta['next_id'] = (int)($meta['next_id'] ?? 0) + 1;
            return (int)$meta['next_id'];
        });

        return FileDB::withLock(self::DIR . '/' . $id . '.json', function () use ($id, $sectionId, $authorId, $title): array {
            $topic = [
                'id'                => $id,
                'section_id'        => $sectionId,
                'author_id'         => $authorId,
                'title'             => $title,
                'created_at'        => time(),
                'last_post_at'      => time(),
                'last_post_user_id' => $authorId,
                'posts_count'       => 0,
                'last_post_id'      => 0,
                'is_pinned'         => false,
                'is_closed'         => false,
            ];
            FileDB::recordCreate(self::DIR, $id, $topic);
            FileDB::logAppend(self::indexName($sectionId), self::indexRow($topic));
            // Порядок: users → stats (единый для всех операций, см. шапку класса)
            User::adjustCounters($authorId, 1, 0);
            Stats::onTopicCreated($topic);
            return $topic;
        });
    }

    public static function onNewPost(int $topicId, int $userId, int $postId): void
    {
        FileDB::withLock(self::DIR . '/' . $topicId . '.json', function () use ($topicId, $userId, $postId): void {
            if (!self::find($topicId)) return;

            $topic = FileDB::mutate(self::DIR . '/' . $topicId, function (array &$data) use ($userId, $postId): array {
                $data['posts_count'] = (int)$data['posts_count'] + 1;
                $data['last_post_at'] = time();
                $data['last_post_user_id'] = $userId;
                $data['last_post_id'] = max((int)($data['last_post_id'] ?? 0), $postId);
                return $data;
            });

            FileDB::logAppend(self::indexName((int)$topic['section_id']), self::indexRow($topic));
            Stats::onNewPost($topic);
        });
    }

    public static function toggleFlag(int $id, string $flag): ?array
    {
        if (!in_array($flag, ['is_pinned', 'is_closed'], true)) return null;

        return FileDB::withLock(self::DIR . '/' . $id . '.json', function () use ($id, $flag): ?array {
            if (!self::find($id)) return null;

            $topic = FileDB::mutate(self::DIR . '/' . $id, function (array &$data) use ($flag): array {
                $data[$flag] = empty($data[$flag]);
                return $data;
            });
            FileDB::logAppend(self::indexName((int)$topic['section_id']), self::indexRow($topic));
            return $topic;
        });
    }

    public static function moveTo(int $id, int $sectionId): ?array
    {
        return FileDB::withLock(self::DIR . '/' . $id . '.json', function () use ($id, $sectionId): ?array {
            $topic = self::find($id);
            if (!$topic) return null;
            $from = (int)$topic['section_id'];

            $topic = FileDB::mutate(self::DIR . '/' . $id, function (array &$data) use ($sectionId): array {
                $data['section_id'] = $sectionId;
                return $data;
            });

            FileDB::logAppend(self::indexName($from), ['id' => $id, 'deleted' => true]);
            FileDB::logAppend(self::indexName($sectionId), self::indexRow($topic));
            Stats::onTopicMoved($topic, $from);
            return $topic;
        });
    }

    /** Переименование темы (при редактировании первого сообщения) */
    public static function rename(int $id, string $title): ?array
    {
        return FileDB::withLock(self::DIR . '/' . $id . '.json', function () use ($id, $title): ?array {
            if (!self::find($id)) return null;

            $topic = FileDB::mutate(self::DIR . '/' . $id, function (array &$data) use ($title): array {
                $data['title'] = $title;
                return $data;
            });

            Stats::onTopicChanged($topic);
            return $topic;
        });
    }

    public static function refreshAfterDelete(int $topicId): void
    {
        FileDB::withLock(self::DIR . '/' . $topicId . '.json', function () use ($topicId): void {
            if (!self::find($topicId)) return;

            $rows = FileDB::logRead('posts/topic_' . $topicId);
            usort($rows, fn (array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']);
            $last = $rows !== [] ? $rows[count($rows) - 1] : null;

            $topic = FileDB::mutate(self::DIR . '/' . $topicId, function (array &$data) use ($rows, $last): array {
                $data['posts_count'] = count($rows);
                $data['last_post_at'] = $last ? (int)$last['created_at'] : (int)$data['created_at'];
                $data['last_post_user_id'] = $last ? (int)$last['author_id'] : (int)$data['author_id'];
                $data['last_post_id'] = $last ? (int)$last['id'] : 0;
                return $data;
            });

            FileDB::logAppend(self::indexName((int)$topic['section_id']), self::indexRow($topic));
            Stats::onTopicChanged($topic);
        });
    }

    public static function delete(int $id): bool
    {
        return FileDB::withLock(self::DIR . '/' . $id . '.json', function () use ($id): bool {
            $topic = self::find($id);
            if (!$topic) return false;

            // Считаем сообщения по авторам до удаления журнала — для счётчиков профиля
            $postsByAuthor = [];
            foreach (FileDB::logRead('posts/topic_' . $id) as $row) {
                $authorId = (int)$row['author_id'];
                $postsByAuthor[$authorId] = ($postsByAuthor[$authorId] ?? 0) + 1;
            }

            // Контент удаляем ДО записи темы: при сбое посередине удаление можно повторить
            FileDB::logDelete('posts/topic_' . $id);
            FileDB::jsonDelete('posts/meta_' . $id);
            FileDB::deleteDir('posts/topic_' . $id);
            FileDB::jsonDelete('views/topic_' . $id);
            Report::forgetForTopic($id);
            FileDB::logAppend(self::indexName((int)$topic['section_id']), ['id' => $id, 'deleted' => true]);

            // Порядок: users → stats
            User::adjustCounters((int)$topic['author_id'], -1, 0);
            foreach ($postsByAuthor as $authorId => $count) {
                User::adjustCounters((int)$authorId, 0, -$count);
            }
            Stats::onTopicDeleted($topic);

            // Запись темы — последней
            FileDB::recordDelete(self::DIR, $id);
            return true;
        });
    }

    public static function countBySection(int $sectionId): int
    {
        return count(FileDB::logRead(self::indexName($sectionId)));
    }

    public static function count(): int { return Stats::totals()['topics']; }
    public static function totalPosts(): int { return Stats::totals()['posts']; }
    public static function recent(int $limit = 5): array { return Stats::recent($limit); }
}