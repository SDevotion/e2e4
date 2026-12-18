<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Счётчик просмотров в таблице views (этап 3B).
 *
 *  - Авторизованные: дедупликация в сессии (как раньше), инкремент в show().
 *  - Гости: БЕЗ cookie и без сессии. Дедупликация — на клиенте (localStorage),
 *    инкремент — лёгким GET-биконом /topic/{id}/view (ViewController).
 *    Боты без JS не накручивают просмотры и не создают сессий/cookie.
 *  - Инкремент — атомарный UPSERT; ContentVersion НЕ бампится (иначе гостевой
 *    micro-cache не попадал бы никогда). Файлы views/topic_{id}.json не нужны.
 *
 * v6 (perf): per-request карта счётчиков + getMany() — лента читает просмотры
 * всех тем страницы одним запросом вместо запроса на карточку. Инкремент
 * обновляет карту, чтобы значение в пределах запроса не расходилось с БД.
 */
final class ViewCounter
{
    private const TTL = 1800;
    private const SESSION_KEY = 'viewed_topics';

    /** @var array<int, int> topicId => просмотры (на запрос) */
    private static array $memo = [];

    public static function get(int $topicId): int
    {
        if ($topicId <= 0) return 0;
        if (isset(self::$memo[$topicId])) return self::$memo[$topicId];

        $views = (int)(Db::scalar('SELECT views FROM views WHERE topic_id = ?', [$topicId]) ?? 0);
        return self::$memo[$topicId] = $views;
    }

    /**
     * Пакетное чтение счётчиков (лента/списки): один запрос на страницу.
     * @param array<int,int> $topicIds
     * @return array<int,int> topicId => просмотры
     */
    public static function getMany(array $topicIds): array
    {
        $ids = [];
        foreach ($topicIds as $topicId) {
            $topicId = (int)$topicId;
            if ($topicId > 0 && !isset(self::$memo[$topicId])) $ids[$topicId] = true;
        }

        if ($ids !== []) {
            $ids = array_keys($ids);
            $in  = implode(',', array_fill(0, count($ids), '?'));
            foreach (Db::rows("SELECT topic_id, views FROM views WHERE topic_id IN ({$in})", $ids) as $row) {
                self::$memo[(int)$row['topic_id']] = (int)$row['views'];
            }
            // Тем без строки в views нет — фиксируем ноль, чтобы не ходить в БД.
            foreach ($ids as $topicId) {
                if (!isset(self::$memo[$topicId])) self::$memo[$topicId] = 0;
            }
        }

        $out = [];
        foreach ($topicIds as $topicId) {
            $topicId = (int)$topicId;
            if ($topicId > 0) $out[$topicId] = self::$memo[$topicId] ?? 0;
        }
        return $out;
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
        Db::run(
            'INSERT INTO views(topic_id, views) VALUES(?, 1)
             ON CONFLICT(topic_id) DO UPDATE SET views = views + 1',
            [$topicId]
        );

        if (isset(self::$memo[$topicId])) self::$memo[$topicId]++;
    }
}