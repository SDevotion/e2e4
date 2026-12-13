<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Cache;
use App\Core\FileDB;
use App\Core\Paginator;

/**
 * Непрочитанное: «водяная метка» на пользователя — storage/reads/user_{id}.json.
 *
 * v4: BASELINE вместо материализации всех меток (markAll — O(1)).
 * v5 (perf): countUnread() кэшируется между запросами (ключ = структурная версия
 * индексов + версия файла меток), чтобы шапка не сканировала все темы на каждый
 * pageview авторизованного.
 */
final class Reads
{
    private const BASELINE_KEY = 0;

    private static function file(int $userId): string
    {
        return 'reads/user_' . $userId;
    }

    /** Карта topic_id => последний прочитанный post_id (без служебного ключа 0). */
    public static function map(int $userId): array
    {
        if ($userId <= 0) return [];
        $map = [];
        foreach (FileDB::jsonRead(self::file($userId)) as $topicId => $postId) {
            $tid = (int)$topicId;
            if ($tid <= 0) continue;
            $map[$tid] = (int)$postId;
        }
        return $map;
    }

    public static function baseline(int $userId): int
    {
        if ($userId <= 0) return 0;
        return (int)(FileDB::jsonRead(self::file($userId))[self::BASELINE_KEY] ?? 0);
    }

    public static function watermark(int $userId, int $topicId): int
    {
        return self::map($userId)[$topicId] ?? 0;
    }

    public static function isUnread(array $topic, array $map, int $baseline): bool
    {
        if ((int)($topic['last_post_at'] ?? 0) <= $baseline) return false;
        $id = (int)($topic['id'] ?? 0);
        return (int)($topic['last_post_id'] ?? 0) > (int)($map[$id] ?? 0);
    }

    public static function mark(int $userId, int $topicId, int $postId): void
    {
        if ($userId <= 0 || $topicId <= 0 || $postId <= 0) return;
        if (self::watermark($userId, $topicId) >= $postId) return;

        FileDB::mutate(self::file($userId), function (array &$data) use ($topicId, $postId): void {
            if ((int)($data[$topicId] ?? 0) < $postId) {
                $data[$topicId] = $postId;
            }
        }, false);
    }

    public static function markAll(int $userId): int
    {
        if ($userId <= 0) return 0;

        $baseline = self::baseline($userId);
        $map = self::map($userId);
        $count = 0;

        foreach (Topic::liveIndex() as $topicId => $row) {
            if ($row['last_post_id'] <= 0) continue;
            if ($row['last_post_at'] <= $baseline) continue;
            if ($row['last_post_id'] <= ($map[$topicId] ?? 0)) continue;
            $count++;
        }

        $now = time();
        FileDB::mutate(self::file($userId), static function (array &$data) use ($now): void {
            $data = [self::BASELINE_KEY => $now];
        }, false);

        return $count;
    }

    /**
     * Количество непрочитанных тем для шапки. Кэшируется между запросами:
     * ключ = структурная версия индексов (новая запись контента) + версия файла
     * меток пользователя (mark). Раньше каждый pageview авторизованного
     * сканировал все темы форума.
     */
    public static function countUnread(int $userId): int
    {
        if ($userId <= 0) return 0;

        $readsFile = STORAGE_PATH . '/reads/user_' . $userId . '.json';
        $key = Cache::prefix() . ':unread:' . $userId . ':' . Topic::liveVersion()
            . ':' . (Cache::fileVersion($readsFile) ?? '0');
        $cached = Cache::get($key);
        if (is_array($cached) && isset($cached['n'])) return (int)$cached['n'];

        $baseline = self::baseline($userId);
        $map = self::map($userId);
        $count = 0;

        foreach (Topic::liveIndex() as $topicId => $row) {
            if ($row['last_post_id'] <= 0) continue;
            if ($row['last_post_at'] <= $baseline) continue;
            if ($row['last_post_id'] > ($map[$topicId] ?? 0)) $count++;
        }

        Cache::set($key, ['n' => $count]);
        return $count;
    }

    public static function forgetForUser(int $userId): void
    {
        if ($userId <= 0) return;
        FileDB::jsonDelete(self::file($userId));
    }

    public static function unreadPage(int $userId, int $page): array
    {
        if ($userId <= 0) return Paginator::paginate([], $page);

        $baseline = self::baseline($userId);
        $map = self::map($userId);
        $live = Topic::liveIndex();

        $stale = [];
        foreach ($map as $topicId => $postId) {
            if (!isset($live[$topicId])) { $stale[] = $topicId; continue; }
            if ($live[$topicId]['last_post_at'] <= $baseline) $stale[] = $topicId;
        }

        $candidates = [];
        foreach ($live as $topicId => $row) {
            if ($row['last_post_at'] <= $baseline) continue;
            if ($row['last_post_id'] > ($map[$topicId] ?? 0)) {
                $candidates[] = $row;
            }
        }

        if ($stale !== []) {
            FileDB::mutate(self::file($userId), static function (array &$data) use ($stale): void {
                foreach ($stale as $topicId) unset($data[$topicId]);
            }, false);
        }

        usort($candidates, fn (array $a, array $b): int =>
            ($b['last_post_at'] <=> $a['last_post_at']) ?: ($b['id'] <=> $a['id'])
        );

        $result = Paginator::paginate($candidates, $page);

        $items = [];
        foreach ($result['items'] as $row) {
            $topic = Topic::find((int)$row['id']);
            if ($topic) $items[] = $topic;
        }
        $result['items'] = $items;
        return $result;
    }
}