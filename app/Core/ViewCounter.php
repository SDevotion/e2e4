<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Счётчик просмотров.
 *
 * v3.3:
 *  - Авторизованные: дедупликация в сессии (как раньше), инкремент в show().
 *  - Гости: БЕЗ cookie и без сессии. Дедупликация — на клиенте (localStorage),
 *    инкремент — лёгким GET-биконом /topic/{id}/view (ViewController).
 *    Боты без JS не накручивают просмотры и не создают сессий/cookie.
 *  - Инкремент счётчика — без fsync (восстановимый счётчик).
 */
final class ViewCounter
{
    private const TTL = 1800;
    private const SESSION_KEY = 'viewed_topics';

    public static function get(int $topicId): int
    {
        return (int)(FileDB::jsonRead('views/topic_' . $topicId)['views'] ?? 0);
    }

    /** Учитывает просмотр авторизованного пользователя (раз на сессию в TTL). */
    public static function touch(int $topicId): void
    {
        if (!Auth::check()) return; // гости — через бикон

        $now = time();
        $seen = Session::get(self::SESSION_KEY, []);
        if (!is_array($seen)) $seen = [];

        $last = (int)($seen[$topicId] ?? 0);
        if ($last > 0 && $now - $last < self::TTL) return;

        foreach ($seen as $id => $ts) {
            if ($now - (int)$ts >= self::TTL) unset($seen[$id]);
        }
        $seen[$topicId] = $now;
        Session::put(self::SESSION_KEY, $seen);

        self::increment($topicId);
    }

    /** Инкремент от гостевого бикона (дедуп на клиенте + rate-limit в контроллере). */
    public static function ping(int $topicId): void
    {
        if ($topicId <= 0) return;
        self::increment($topicId);
    }

    private static function increment(int $topicId): void
    {
        FileDB::mutate('views/topic_' . $topicId, function (array &$data): void {
            $data['views'] = (int)($data['views'] ?? 0) + 1;
        }, false);
    }
}