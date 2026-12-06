<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Cache;
use App\Core\FileDB;

/**
 * Топ авторов по количеству созданных тем.
 *
 * Агрегат storage/stats/authors.json: { "<userId>": topicsCount }.
 * Обновляется из User::adjustCounters АБСОЛЮТНЫМ значением счётчика тем
 * (идемпотентно: повторный вызов и ленивая инициализация не двоют счёт).
 * Список кэшируется по версии файла (mtime+size+inode) — как остальные списки,
 * поэтому скан всех пользователей на каждый запрос не нужен.
 *
 * На существующей базе агрегат строится один раз — лениво при первом
 * sync()/top() либо явно через Authors::rebuild().
 */
final class Authors
{
    private const FILE = 'stats/authors';

    private static function path(): string
    {
        return STORAGE_PATH . '/' . self::FILE . '.json';
    }

    /** Записать актуальное число тем автора (0 — убрать из агрегата). */
    public static function sync(int $userId, int $topicsCount): void
    {
        if ($userId <= 0) return;
        self::ensure();

        FileDB::mutate(self::FILE, static function (array &$data) use ($userId, $topicsCount): void {
            $key = (string)$userId;
            if ($topicsCount > 0) $data[$key] = $topicsCount;
            else unset($data[$key]);
        }, false);
    }

    /** Убрать автора из агрегата (удаление аккаунта). */
    public static function forget(int $userId): void
    {
        if ($userId <= 0) return;
        clearstatcache(true, self::path());
        if (!is_file(self::path())) return; // не создаём пустой агрегат раньше инициализации

        FileDB::mutate(self::FILE, static function (array &$data) use ($userId): void {
            unset($data[(string)$userId]);
        }, false);
    }

    /** @return array<int, array{id:int, username:string, topics_count:int}> */
    public static function top(int $limit = 5): array
    {
        $key = Cache::fileKey(self::path(), Cache::prefix() . ':authors:top:' . $limit);
        if ($key !== null) {
            $cached = Cache::get($key);
            if (is_array($cached)) return $cached;
        }

        clearstatcache(true, self::path());
        $map = is_file(self::path()) ? FileDB::jsonRead(self::FILE) : self::rebuild();

        $out = [];
        if ($map !== []) {
            arsort($map, SORT_NUMERIC);
            foreach ($map as $userId => $count) {
                if (count($out) >= $limit) break;
                $user = User::find((int)$userId);
                if ($user === null) continue; // удалённый аккаунт в топе не показываем
                $out[] = [
                    'id'           => (int)$userId,
                    'username'     => (string)$user['username'],
                    'topics_count' => (int)$count,
                ];
            }
        }

        if ($key !== null) Cache::set($key, $out);
        return $out;
    }

    /** Полный пересчёт агрегата по записям пользователей. @return array<string,int> */
    public static function rebuild(): array
    {
        $map = [];
        foreach (User::ids() as $id) {
            $user = User::find((int)$id);
            if ($user === null) continue;
            $count = (int)($user['topics_count'] ?? 0);
            if ($count > 0) $map[(string)(int)$id] = $count;
        }

        FileDB::mutate(self::FILE, static function (array &$data) use ($map): void {
            $data = $map;
        }, false);

        return $map;
    }

    private static function ensure(): void
    {
        clearstatcache(true, self::path());
        if (is_file(self::path())) return;
        self::rebuild();
    }
}