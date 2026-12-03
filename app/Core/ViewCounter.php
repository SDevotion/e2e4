<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Счётчик просмотров: крошечный файл на тему.
 * Просмотр засчитывается один раз на сессию в пределах TTL —
 * обновление страницы и переходы по страницам темы счётчик не накручивают.
 */
final class ViewCounter
{
    private const TTL = 1800; // 30 минут
    private const SESSION_KEY = 'viewed_topics';

    public static function get(int $topicId): int
    {
        return (int)(FileDB::jsonRead('views/topic_' . $topicId)['views'] ?? 0);
    }

    /** Учитывает просмотр, только если он новый для этой сессии */
    public static function touch(int $topicId): void
    {
        $now = time();
        $seen = Session::get(self::SESSION_KEY, []);
        if (!is_array($seen)) $seen = [];

        $last = (int)($seen[$topicId] ?? 0);
        if ($last > 0 && $now - $last < self::TTL) return;

        // Чистим устаревшие метки, чтобы сессия не разрасталась
        foreach ($seen as $id => $timestamp) {
            if ($now - (int)$timestamp >= self::TTL) unset($seen[$id]);
        }
        $seen[$topicId] = $now;
        Session::put(self::SESSION_KEY, $seen);

        FileDB::mutate('views/topic_' . $topicId, function (array &$data): void {
            $data['views'] = (int)($data['views'] ?? 0) + 1;
        });
    }
}