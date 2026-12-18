<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Cache;
use App\Core\Db;

/**
 * Топ авторов по количеству созданных тем: таблица authors (этап 5C).
 *
 * Агрегат storage/stats/authors.json больше не нужен: строка на автора,
 * обновляется из User::adjustCounters АБСОЛЮТНЫМ значением счётчика тем.
 * Список — запрос с JOIN по users (удалённый аккаунт не показывается даже
 * если строка агрегата пережила каскад), кэш инвалидируется ревизией
 * versions('authors'), а не mtime файла.
 */
final class Authors
{
    private const VERSION_KEY = 'authors';

    public static function sync(int $userId, int $topicsCount): void
    {
        if ($userId <= 0) return;

        Db::tx(static function () use ($userId, $topicsCount): void {
            if ($topicsCount > 0) {
                Db::run(
                    'INSERT INTO authors(user_id, topics_count) VALUES(?, ?)
                     ON CONFLICT(user_id) DO UPDATE SET topics_count = excluded.topics_count',
                    [$userId, $topicsCount]
                );
            } else {
                Db::run('DELETE FROM authors WHERE user_id = ?', [$userId]);
            }
            Db::bumpVersion(Authors::VERSION_KEY);
        });
    }

    public static function forget(int $userId): void
    {
        if ($userId <= 0) return;

        Db::tx(static function () use ($userId): void {
            if (Db::run('DELETE FROM authors WHERE user_id = ?', [$userId]) > 0) {
                Db::bumpVersion(Authors::VERSION_KEY);
            }
        });
    }

    /** @return array<int, array{id:int, username:string, topics_count:int}> */
    public static function top(int $limit = 5): array
    {
        $limit = max(0, $limit);
        if ($limit === 0) return [];

        $key = Cache::prefix() . ':authors:top:' . $limit . ':' . Db::version(self::VERSION_KEY);
        $cached = Cache::get($key);
        if (is_array($cached)) return $cached;

        $out = [];
        foreach (Db::rows(
            'SELECT a.user_id, a.topics_count, u.username
               FROM authors a JOIN users u ON u.id = a.user_id
              ORDER BY a.topics_count DESC, a.user_id ASC LIMIT ' . $limit
        ) as $row) {
            $out[] = [
                'id'           => (int)$row['user_id'],
                'username'     => (string)$row['username'],
                'topics_count' => (int)$row['topics_count'],
            ];
        }

        Cache::set($key, $out);
        return $out;
    }

    /** Полный пересчёт агрегата по счётчикам пользователей. @return array<string,int> */
    public static function rebuild(): array
    {
        $map = [];
        Db::tx(static function () use (&$map): void {
            Db::run('DELETE FROM authors');
            foreach (Db::rows('SELECT id, topics_count FROM users WHERE topics_count > 0 ORDER BY id') as $row) {
                $id = (int)$row['id'];
                $count = (int)$row['topics_count'];
                $map[(string)$id] = $count;
                Db::run('INSERT INTO authors(user_id, topics_count) VALUES(?, ?)', [$id, $count]);
            }
            Db::bumpVersion(Authors::VERSION_KEY);
        });

        return $map;
    }
}