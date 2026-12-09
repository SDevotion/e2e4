<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;
use App\Core\Paginator;
use App\Core\Queue;

/**
 * Темы: запись на файл + append-only индекс раздела.
 *
 * v3.1: delete() — O(1) в запросе: тела перемещаются в trash одним rename,
 * запись темы и индекс скрываются сразу; тяжёлая очистка trash и жалоб —
 * фоновая задача purgeTrash(). Счётчики/статистика обновляются синхронно.
 * liveIndex() — агрегат живых тем для ленты главной, Reads и User::purge.
 *
 * v3.9: инициатор удаления едет в payload очереди, purgeTrash() пишет
 * в лог модерации окончательное удаление файлов и снятые жалобы.
 *
 * v4: горячие темы (HotTopics). В записи темы живут recent_posts (кольцо
 * меток времени окна подсчёта) и hot_until; hot_until дублируется в строке
 * индекса, чтобы списки сортировали без чтения сообщений.
 *
 * Порядок блокировок: topics/{id}.json → topics/section_*.jsonl → posts/* →
 * views/* → reports → users/* → reads/* → stats.json.
 */
final class Topic
{
    private const DIR = 'topics';
    private const META = 'topics/meta';

    /**
     * «Горячесть» зависит от времени, а кэш logSlice версионируется файлом
     * индекса. Добавляем в ключ сортировки минутный бакет: угасание темы
     * без новых записей подхватывается максимум за минуту. Включение
     * «горячести» мгновенно — новое сообщение меняет версию индекса.
     */
    private const HOT_SORT_BUCKET = 60;

    /** @var array<int, array>|null */
    private static ?array $live = null;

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
            'hot_until'    => (int)($topic['hot_until'] ?? 0),
        ];
    }

    private static function forgetLive(): void
    {
        self::$live = null;
    }

    /** @return array<int, array> id => {id, section_id, last_post_id, last_post_at, is_pinned, hot_until} */
    public static function liveIndex(): array
    {
        if (self::$live !== null) return self::$live;

        $rows = [];
        foreach (Section::all() as $section) {
            $sid = (int)$section['id'];
            foreach (FileDB::logRead(self::indexName($sid)) as $row) {
                $id = (int)$row['id'];
                $rows[$id] = [
                    'id'           => $id,
                    'section_id'   => $sid,
                    'last_post_id' => (int)($row['last_post_id'] ?? 0),
                    'last_post_at' => (int)$row['last_post_at'],
                    'is_pinned'    => !empty($row['is_pinned']),
                    'hot_until'    => (int)($row['hot_until'] ?? 0),
                ];
            }
        }
        return self::$live = $rows;
    }

    public static function find(int $id): ?array
    {
        return FileDB::recordGet(self::DIR, $id);
    }

    public static function forSection(int $sectionId, int $page): array
    {
        $now   = time();
        $rules = HotTopics::rules();
        // Окно подсчёта в ключе сортировки: смена настройки в админке
        // пересортировывает раздел сразу, не дожидаясь смены версии индекса.
        $sortTag = $rules['enabled']
            ? 'topic:hot' . $rules['window'] . ':' . intdiv($now, self::HOT_SORT_BUCKET)
            : 'topic';

        $result = FileDB::logSlice(
            self::indexName($sectionId),
            $page,
            Paginator::PER_PAGE,
            fn (array $a, array $b): int =>
                (HotTopics::rank($b, $now, $rules) <=> HotTopics::rank($a, $now, $rules))
                ?: ((int)$b['last_post_at'] <=> (int)$a['last_post_at'])
                ?: ((int)$b['id'] <=> (int)$a['id']),
            $sortTag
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
                'recent_posts'      => [],
                'hot_until'         => 0,
            ];
            FileDB::recordCreate(self::DIR, $id, $topic);
            FileDB::logAppend(self::indexName($sectionId), self::indexRow($topic));
            self::forgetLive();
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
                $now = time();
                $data['posts_count'] = (int)$data['posts_count'] + 1;
                $data['last_post_at'] = $now;
                $data['last_post_user_id'] = $userId;
                $data['last_post_id'] = max((int)($data['last_post_id'] ?? 0), $postId);
                HotTopics::track($data, $now);
                return $data;
            });

            FileDB::logAppend(self::indexName((int)$topic['section_id']), self::indexRow($topic));
            self::forgetLive();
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
            self::forgetLive();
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
            self::forgetLive();
            Stats::onTopicMoved($topic, $from);
            return $topic;
        });
    }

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
                HotTopics::rebuild($data, $rows, time());
                return $data;
            });

            FileDB::logAppend(self::indexName((int)$topic['section_id']), self::indexRow($topic));
            self::forgetLive();
            Stats::onTopicChanged($topic);
        });
    }

    /**
     * Удаление темы: O(1) в запросе.
     * Контент тел перемещается в trash (rename), журнал/мета/просмотры удаляются,
     * тема скрывается из индекса и записи. Очистка trash и жалоб — фоновая задача.
     *
     * Актор необязателен: если не передан (веб-запрос), берётся из сессии.
     * В фоне (CLI) без явного актора будет «Система».
     */
    public static function delete(int $id, int $actorId = 0, string $actorName = ''): bool
    {
        if ($actorId === 0 && $actorName === '') {
            [$actorId, $actorName] = ModerationLog::actor();
        }

        return FileDB::withLock(self::DIR . '/' . $id . '.json', function () use ($id, $actorId, $actorName): bool {
            $topic = self::find($id);
            if (!$topic) return false;

            $postsByAuthor = [];
            foreach (FileDB::logRead('posts/topic_' . $id) as $row) {
                $authorId = (int)$row['author_id'];
                $postsByAuthor[$authorId] = ($postsByAuthor[$authorId] ?? 0) + 1;
            }

            // Скрываем из списка сразу
            FileDB::logAppend(self::indexName((int)$topic['section_id']), ['id' => $id, 'deleted' => true]);
            self::forgetLive();

            // Журнал/мета/просмотры — O(1)
            FileDB::logDelete('posts/topic_' . $id);
            FileDB::jsonDelete('posts/meta_' . $id);
            FileDB::jsonDelete('views/topic_' . $id);
            Poll::forget($id); // опрос темы и его голоса

            // Тела — в trash одним rename (рекурсивное удаление — в фоне)
            $trashRel = 'trash/topic_' . $id . '_' . bin2hex(random_bytes(4));
            FileDB::rename('posts/topic_' . $id, $trashRel);

            // Фоновая очистка trash + жалоб (идемпотентно)
            Queue::enqueue('topic.purge', [
                'topic_id'   => $id,
                'trash'      => $trashRel,
                'topic'      => $topic,
                'actor_id'   => $actorId,
                'actor_name' => $actorName,
            ]);

            // Счётчики и статистика — синхронно (точность UI)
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

    /** Фоновая задача: удалить trash-каталог и жалобы темы. Идемпотентно. */
    public static function purgeTrash(array $payload): void
    {
        $trash   = (string)($payload['trash'] ?? '');
        $topicId = (int)($payload['topic_id'] ?? 0);
        $topic   = is_array($payload['topic'] ?? null) ? $payload['topic'] : [];
        $title   = (string)($topic['title'] ?? ('#' . $topicId));

        $deleted = false;
        if ($trash !== '' && str_starts_with($trash, 'trash/')) {
            $deleted = FileDB::deleteDir($trash);
        }
        if ($deleted) {
            ModerationLog::recordAs(
                $payload,
                'topic.purge',
                'Тема «' . $title . '»: файлы сообщений окончательно удалены из корзины',
                0,
                ['topic_id' => $topicId, 'trash' => $trash]
            );
        }

        if ($topicId > 0) {
            $reports = Report::forgetForTopic($topicId);
            if ($reports !== []) {
                ModerationLog::recordAs(
                    $payload,
                    'report.purge',
                    'Снято жалоб: ' . count($reports) . ' (' . ModerationLog::idList($reports) . ') — удалена тема «' . $title . '»',
                    0,
                    ['topic_id' => $topicId, 'report_ids' => $reports]
                );
            }
        }
    }

    public static function countBySection(int $sectionId): int
    {
        return count(FileDB::logRead(self::indexName($sectionId)));
    }

    public static function count(): int { return Stats::totals()['topics']; }
    public static function totalPosts(): int { return Stats::totals()['posts']; }
    public static function recent(int $limit = 5): array { return Stats::recent($limit); }
}