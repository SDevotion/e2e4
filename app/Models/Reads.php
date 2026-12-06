<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;
use App\Core\Paginator;

/**
 * Непрочитанное: «водяная метка» на пользователя — storage/reads/user_{id}.json.
 *
 * v4: BASELINE вместо материализации всех меток.
 *   Файл: { "0": <baseline timestamp>, "<topicId>": <lastReadPostId>, ... }
 *   Тема считается прочитанной, если last_post_at <= baseline ИЛИ
 *   last_post_id <= метка темы.
 *
 *   Это убирает O(N)-запись на каждую регистрацию и на «отметить всё прочитанным»:
 *   раньше markAll писал карту по ВСЕМ темам форума каждому пользователю
 *   (20k тем × 5k юзеров = 100M записей). Теперь это одна запись {0: ts}.
 *
 *   Обратная совместимость: старые файлы без ключа 0 → baseline=0 → поведение
 *   прежнее (метки уже материализованы). Избыточные метки (темы старше baseline)
 *   убираются лениво в unreadPage().
 *
 * Запись меток — без fsync (восстановимые данные).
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

    /** Всё, что было на форуме до этого момента, считается прочитанным. */
    public static function baseline(int $userId): int
    {
        if ($userId <= 0) return 0;
        return (int)(FileDB::jsonRead(self::file($userId))[self::BASELINE_KEY] ?? 0);
    }

    public static function watermark(int $userId, int $topicId): int
    {
        return self::map($userId)[$topicId] ?? 0;
    }

    /** Признак непрочитанного для строки темы (используется в списках). */
    public static function isUnread(array $topic, array $map, int $baseline): bool
    {
        if ((int)($topic['last_post_at'] ?? 0) <= $baseline) return false;
        $id = (int)($topic['id'] ?? 0);
        return (int)($topic['last_post_id'] ?? 0) > (int)($map[$id] ?? 0);
    }

    /** Отметить прочитанным до post_id включительно; назад не откатывается */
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

    /**
     * Отметить прочитанными все текущие темы — O(1): сдвигаем baseline и чистим карту.
     * Возвращает число тем, где реально было непрочитанное (для сообщения в UI).
     */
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
     * Количество непрочитанных тем для шапки. O(индекса), без записи и без
     * загрузки записей тем — в отличие от unreadPage().
     */
    public static function countUnread(int $userId): int
    {
        if ($userId <= 0) return 0;

        $baseline = self::baseline($userId);
        $map = self::map($userId);
        $count = 0;

        foreach (Topic::liveIndex() as $topicId => $row) {
            if ($row['last_post_id'] <= 0) continue;
            if ($row['last_post_at'] <= $baseline) continue;
            if ($row['last_post_id'] > ($map[$topicId] ?? 0)) $count++;
        }

        return $count;
    }

    /** Удаление всех меток пользователя (при удалении аккаунта) */
    public static function forgetForUser(int $userId): void
    {
        if ($userId <= 0) return;
        FileDB::jsonDelete(self::file($userId));
    }

    /**
     * Страница непрочитанных тем, свежие сверху.
     * Скан — по индексу живых тем; полные записи — только для текущей страницы.
     */
    public static function unreadPage(int $userId, int $page): array
    {
        if ($userId <= 0) return Paginator::paginate([], $page);

        $baseline = self::baseline($userId);
        $map = self::map($userId);
        $live = Topic::liveIndex();

        // Ленивая уборка: метки удалённых тем и метки, избыточные при baseline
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