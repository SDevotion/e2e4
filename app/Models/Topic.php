<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Cache;
use App\Core\FileDB;
use App\Core\Paginator;
use App\Core\Queue;

/**
 * Темы: запись на файл + append-only индекс раздела.
 *
 * v5 (perf): в запись темы и строку индекса денормализованы поля последнего
 * сообщения (last_post_author_id/created_at/page) — лента строит карточку без
 * чтения журнала posts/topic_{id}. liveIndex() кэшируется между запросами по
 * структурной версии индексов (liveVersion).
 *
 * v6: удаление темы каскадно убирает вложения (Attachment::deleteForTopic)
 * под блокировкой темы — единообразно для всех путей удаления (контроллер и
 * фоновый каскад user.purge), а не отдельным вызовом в контроллере.
 */
final class Topic
{
    private const DIR = 'topics';
    private const META = 'topics/meta';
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
            // Денормализация: лента строит карточку без чтения журнала постов.
            'last_post_author_id'  => (int)($topic['last_post_author_id'] ?? 0),
            'last_post_created_at' => (int)($topic['last_post_created_at'] ?? 0),
            'last_post_page'       => (int)($topic['last_post_page'] ?? 0),
        ];
    }

    private static function forgetLive(): void
    {
        self::$live = null;
    }

    /**
     * Структурная версия агрегата живых тем: mtime:size:inode каждого индекса
     * раздела. Меняется на каждую запись (append/мутация), даже внутри одного
     * процесса — в отличие от ContentVersion (дедуплицируется per-process).
     * Кэш liveIndex/ленты/непрочитанного ключуется ею.
     */
    public static function liveVersion(): string
    {
        $parts = [];
        foreach (Section::all() as $section) {
            $sid = (int)$section['id'];
            $parts[] = $sid . '=' . (Cache::fileVersion(STORAGE_PATH . '/' . self::indexName($sid) . '.jsonl') ?? '0');
        }
        return md5(implode('|', $parts));
    }

    /** @return array<int, array> id => строка живого индекса */
    public static function liveIndex(): array
    {
        if (self::$live !== null) return self::$live;

        // Агрегат живых тем кэшируется между запросами: любая запись контента
        // меняет версию индексов → пересчёт; между записями шапка/лента/
        // непрочитанные не сканируют индексы всех разделов заново.
        $key = Cache::prefix() . ':live:' . self::liveVersion();
        $cached = Cache::get($key);
        if (is_array($cached)) return self::$live = $cached;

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
                    'last_post_author_id'  => (int)($row['last_post_author_id'] ?? 0),
                    'last_post_created_at' => (int)($row['last_post_created_at'] ?? 0),
                    'last_post_page'       => (int)($row['last_post_page'] ?? 0),
                ];
            }
        }
        Cache::set($key, $rows);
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
                'last_post_author_id'  => 0,
                'last_post_created_at' => 0,
                'last_post_page'       => 0,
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
                $data['last_post_author_id']  = $userId;
                $data['last_post_created_at'] = $now;
                $data['last_post_page']       = intdiv(max(0, (int)$data['posts_count'] - 1), Paginator::PER_PAGE) + 1;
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

            // Заголовок виден в списке раздела/ленты — обновляем строку индекса,
            // чтобы их кэш инвалидировался сразу (а не ждал TTL).
            FileDB::logAppend(self::indexName((int)$topic['section_id']), self::indexRow($topic));
            self::forgetLive();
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
                $data['last_post_author_id']  = $last ? (int)$last['author_id'] : 0;
                $data['last_post_created_at'] = $last ? (int)$last['created_at'] : 0;
                $data['last_post_page']       = $last ? intdiv(max(0, count($rows) - 1), Paginator::PER_PAGE) + 1 : 0;
                HotTopics::rebuild($data, $rows, time());
                return $data;
            });

            FileDB::logAppend(self::indexName((int)$topic['section_id']), self::indexRow($topic));
            self::forgetLive();
            Stats::onTopicChanged($topic);
        });
    }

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

            FileDB::logAppend(self::indexName((int)$topic['section_id']), ['id' => $id, 'deleted' => true]);
            self::forgetLive();

            FileDB::logDelete('posts/topic_' . $id);
            FileDB::jsonDelete('posts/meta_' . $id);
            FileDB::jsonDelete('views/topic_' . $id);
            Poll::forget($id);

            // Вложения темы убираем здесь же, под блокировкой темы: это единое
            // правило каскада для всех путей удаления (контроллер, user.purge).
            // Файлы мягко удалённых сообщений уже лежат в trash/post_* и будут
            // вычищены gcTrash — deleteForTopic их не трогает (tombstone в индексе).
            Attachment::deleteForTopic($id);

            // Журналы тел — в корзину темы (7 дней), затем topic.purge дочистит.
            // Тела лежат в чанках posts/bodies_{id}_{c}.jsonl (+ legacy без чанка).
            $trashRel = 'trash/topic_' . $id . '_' . bin2hex(random_bytes(4));
            foreach (glob(STORAGE_PATH . '/posts/bodies_' . $id . '_*.jsonl') ?: [] as $chunkFile) {
                FileDB::rename('posts/' . basename($chunkFile), $trashRel . '/' . basename($chunkFile));
            }
            FileDB::rename('posts/bodies_' . $id . '.jsonl', $trashRel . '/bodies.jsonl');

            Queue::enqueue('topic.purge', [
                'topic_id'   => $id,
                'trash'      => $trashRel,
                'topic'      => $topic,
                'actor_id'   => $actorId,
                'actor_name' => $actorName,
            ]);

            User::adjustCounters((int)$topic['author_id'], -1, 0);
            foreach ($postsByAuthor as $authorId => $count) {
                User::adjustCounters((int)$authorId, 0, -$count);
            }
            Stats::onTopicDeleted($topic);

            FileDB::recordDelete(self::DIR, $id);
            return true;
        });
    }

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

    /**
     * Пере-записать строку индекса раздела без изменения счётчиков — инвалидация
     * кэша раздела/ленты после правки тела сообщения (превью) или заголовка.
     */
    public static function touchIndex(int $topicId): void
    {
        $topic = self::find($topicId);
        if (!$topic) return;
        FileDB::logAppend(self::indexName((int)$topic['section_id']), self::indexRow($topic));
        self::forgetLive();
    }

    public static function countBySection(int $sectionId): int
    {
        return count(FileDB::logRead(self::indexName($sectionId)));
    }

    public static function count(): int { return Stats::totals()['topics']; }
    public static function totalPosts(): int { return Stats::totals()['posts']; }
    public static function recent(int $limit = 5): array { return Stats::recent($limit); }
}