<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;

/**
 * Непрочитанное: «водяная метка» на пользователя — storage/reads/user_{id}.json.
 * Карта topic_id => id последнего прочитанного сообщения.
 * Метка движется только вперёд.
 *
 * Версия 2: markAll() делает СЛИЯНИЕ, а не полную замену карты — конкурентные отметки
 * и метки тем, созданных во время скана, не теряются. Метки удалённых тем убираются
 * лениво в unreadTopics().
 */
final class Reads
{
    private static function file(int $userId): string
    {
        return 'reads/user_' . $userId;
    }

    /** Карта topic_id => последний прочитанный post_id */
    public static function map(int $userId): array
    {
        if ($userId <= 0) return [];
        $map = [];
        foreach (FileDB::jsonRead(self::file($userId)) as $topicId => $postId) {
            $map[(int)$topicId] = (int)$postId;
        }
        return $map;
    }

    public static function watermark(int $userId, int $topicId): int
    {
        return self::map($userId)[$topicId] ?? 0;
    }

    /** Отметить прочитанным до post_id включительно; назад не откатывается */
    public static function mark(int $userId, int $topicId, int $postId): void
    {
        if ($userId <= 0 || $topicId <= 0 || $postId <= 0) return;
        if (self::watermark($userId, $topicId) >= $postId) return; // нечего обновлять

        FileDB::mutate(self::file($userId), function (array &$data) use ($topicId, $postId): void {
            if ((int)($data[$topicId] ?? 0) < $postId) {
                $data[$topicId] = $postId;
            }
        });
    }

    /**
     * Отметить прочитанными все текущие темы (до их last_post_id).
     * Возвращает число тем, где метка реально продвинулась.
     *
     * Версия 2: слияние вместо замены ($data = $fresh в старой версии стирал
     * конкурентные отметки и мог обнулить всю карту при повреждённом topics/meta).
     */
    public static function markAll(int $userId): int
    {
        if ($userId <= 0) return 0;
        $nextId = (int)(FileDB::jsonRead('topics/meta')['next_id'] ?? 0);

        $marks = [];
        for ($id = 1; $id <= $nextId; $id++) {
            $topic = FileDB::recordGet('topics', $id);
            if (!$topic) continue;
            $lastId = (int)($topic['last_post_id'] ?? 0);
            if ($lastId > 0) $marks[$id] = $lastId;
        }

        $count = 0;
        FileDB::mutate(self::file($userId), function (array &$data) use ($marks, &$count): void {
            foreach ($marks as $topicId => $postId) {
                $old = (int)($data[$topicId] ?? 0);
                if ($old < $postId) $count++;
                $data[$topicId] = max($old, $postId); // только вперёд, существующие метки сохраняются
            }
            // метки удалённых тем НЕ затираем здесь — их убирает ленивая уборка в unreadTopics()
        });
        return $count;
    }

    /** Удаление всех меток пользователя (при удалении аккаунта) */
    public static function forgetForUser(int $userId): void
    {
        if ($userId <= 0) return;
        FileDB::jsonDelete(self::file($userId));
    }

    /** Темы с непрочитанными сообщениями, свежие сверху */
    public static function unreadTopics(int $userId): array
    {
        if ($userId <= 0) return [];
        $map = self::map($userId);
        $nextId = (int)(FileDB::jsonRead('topics/meta')['next_id'] ?? 0);

        $topics = [];
        $stale = [];
        for ($id = 1; $id <= $nextId; $id++) {
            $topic = FileDB::recordGet('topics', $id);
            if (!$topic) {
                if (isset($map[$id])) $stale[] = $id;
                continue;
            }
            if ((int)($topic['last_post_id'] ?? 0) > ($map[$id] ?? 0)) {
                $topics[] = $topic;
            }
        }

        // Ленивая уборка меток удалённых тем
        if ($stale !== []) {
            FileDB::mutate(self::file($userId), function (array &$data) use ($stale): void {
                foreach ($stale as $topicId) unset($data[$topicId]);
            });
        }

        usort($topics, fn (array $a, array $b): int =>
            ((int)$b['last_post_at'] <=> (int)$a['last_post_at']) ?: ((int)$b['id'] <=> (int)$a['id'])
        );
        return $topics;
    }
}