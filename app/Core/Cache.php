<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Кэш с автовыбором драйвера: apcu → php (OPcache) → file (serialize).
 * Поверх — per-request кэш. Ключи версионируются mtime+size+inode.
 *
 * v3: запись кэша без fsync; GC из cron; opcache_invalidate при удалении.
 * v3.4: per-request счётчики hit/miss для наблюдаемости (агрегируются Profiler).
 * v4 (file/php): ключи хранятся не по отдельному файлу на ключ, а в фиксированном
 * наборе шард-файлов cache/b/{0..N-1} (карта ключ → [срок, значение]). Это убирает
 * лавинообразный рост числа файлов от версионных ключей (slice/logbase/logsorted
 * плодили файл на каждую версию): сколько бы ни было ключей/версий, файлов ровно
 * FILE_SHARDS. Просроченные записи выметает GC. APCu не меняется (TTL+LRU сами).
 */
final class Cache
{
    /** Шард-файлов файлового кэша: фиксированный потолок числа файлов. */
    private const FILE_SHARDS = 16;
    /** Срок жизни записи файлового кэша, секунд (как TTL APCu). */
    private const ENTRY_TTL = 600;

    private static array $local = [];
    private static ?string $driver = null;
    private static ?string $prefix = null;

    /** @var array<int, array<string, array{0:int,1:array}>> per-request карты шардов */
    private static array $buckets = [];

    private static int $hits = 0;
    private static int $misses = 0;

    public static function driver(): string
    {
        if (self::$driver !== null) return self::$driver;

        if (function_exists('apcu_fetch')
            && filter_var(ini_get('apc.enabled'), FILTER_VALIDATE_BOOL)
            && (PHP_SAPI !== 'cli' || filter_var(ini_get('apc.enable_cli'), FILTER_VALIDATE_BOOL))) {
            return self::$driver = 'apcu';
        }

        if (function_exists('opcache_get_status')) {
            $status = @opcache_get_status(false);
            if (is_array($status) && !empty($status['opcache_enabled'])) {
                return self::$driver = 'php';
            }
        }

        return self::$driver = 'file';
    }

    public static function prefix(): string
    {
        return self::$prefix ??= 'forum:' . md5(STORAGE_PATH);
    }

    public static function fileVersion(string $file): ?string
    {
        clearstatcache(true, $file);
        $mtime = @filemtime($file);
        if ($mtime === false) return null;
        return $mtime . ':' . (int)@filesize($file) . ':' . (int)@fileinode($file);
    }

    public static function fileKey(string $file, string $prefix): ?string
    {
        $version = self::fileVersion($file);
        return $version === null ? null : $prefix . ':' . $version;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, self::$local)) {
            self::$hits++;
            return self::$local[$key];
        }

        $driver = self::driver();
        if ($driver === 'apcu') {
            $value = self::apcuGet($key);
        } else {
            $map = self::loadBucket(self::shardFor($key));
            $entry = $map[$key] ?? null;
            $value = (is_array($entry) && (int)$entry[0] > time()) ? $entry[1] : null;
        }

        if ($value === null) {
            self::$misses++;
            return $default;
        }
        self::$hits++;
        return self::$local[$key] = $value;
    }

    public static function set(string $key, mixed $value): void
    {
        self::$local[$key] = $value;
        if (!is_array($value)) return;

        $driver = self::driver();
        if ($driver === 'apcu') { apcu_store($key, $value, self::ENTRY_TTL); return; }

        $shard = self::shardFor($key);
        FileDB::withLock(self::bucketRel($shard), static function () use ($shard, $key, $value): void {
            $map = self::loadBucket($shard, true);
            $map[$key] = [time() + self::ENTRY_TTL, $value];
            self::writeBucket($shard, $map);
        });
    }

    public static function forget(string $key): void
    {
        unset(self::$local[$key]);

        if (self::driver() === 'apcu') { apcu_delete($key); return; }

        $shard = self::shardFor($key);
        FileDB::withLock(self::bucketRel($shard), static function () use ($shard, $key): void {
            $map = self::loadBucket($shard, true);
            if (!array_key_exists($key, $map)) return;
            unset($map[$key]);
            self::writeBucket($shard, $map);
        });
    }

    public static function purgeLocal(string $prefix): void
    {
        foreach (self::$local as $k => $_) {
            if (str_starts_with((string)$k, $prefix)) unset(self::$local[$k]);
        }
    }

    /** Счётчики текущего запроса (для Profiler/дашборда). */
    public static function counters(): array
    {
        $total = self::$hits + self::$misses;
        return [
            'hits'    => self::$hits,
            'misses'  => self::$misses,
            'total'   => $total,
            'percent' => $total > 0 ? self::$hits / $total * 100 : 0.0,
        ];
    }

    /** Уборка протухшего кэша. $force=true — из cron. */
    public static function gc(bool $force = false): void
    {
        if (!$force && random_int(1, 100) !== 1) return;

        if (self::driver() === 'apcu') return; // TTL+LRU сами

        $now = time();
        for ($shard = 0; $shard < self::FILE_SHARDS; $shard++) {
            FileDB::withLock(self::bucketRel($shard), static function () use ($shard, $now): void {
                $map = self::loadBucket($shard, true);
                $kept = [];
                $changed = false;
                foreach ($map as $k => $entry) {
                    if (is_array($entry) && (int)$entry[0] > $now) $kept[$k] = $entry;
                    else $changed = true;
                }
                if ($changed) self::writeBucket($shard, $kept);
            });
        }
        // Восстановимый кэш рендера — отдельными файлами на тему; чистим по давности.
        foreach (glob(STORAGE_PATH . '/cache/render_*.ser') ?: [] as $file) {
            if ((int)@filemtime($file) < $now - 7 * 86400) @unlink($file);
        }
    }

    // ---------- Драйверы ----------

    private static function apcuGet(string $key): ?array
    {
        $ok = false;
        $value = apcu_fetch($key, $ok);
        return $ok && is_array($value) ? $value : null;
    }

    private static function shardFor(string $key): int
    {
        return crc32($key) % self::FILE_SHARDS;
    }

    private static function bucketRel(int $shard): string
    {
        return 'cache/b/' . $shard . (self::driver() === 'php' ? '.php' : '.ser');
    }

    /** @return array<string, array{0:int,1:array}> */
    private static function loadBucket(int $shard, bool $fresh = false): array
    {
        if (!$fresh && isset(self::$buckets[$shard])) return self::$buckets[$shard];

        $file = STORAGE_PATH . '/' . self::bucketRel($shard);
        $map = [];
        if (is_file($file)) {
            if (self::driver() === 'php') {
                $value = @include $file;
                if (is_array($value)) $map = $value;
            } else {
                $raw = @file_get_contents($file);
                if ($raw !== false) {
                    $value = @unserialize($raw, ['allowed_classes' => false]);
                    if (is_array($value)) $map = $value;
                }
            }
        }
        return self::$buckets[$shard] = $map;
    }

    private static function writeBucket(int $shard, array $map): void
    {
        self::$buckets[$shard] = $map;
        $file = STORAGE_PATH . '/' . self::bucketRel($shard);
        if (self::driver() === 'php') {
            FileDB::atomicWrite($file, "<?php return " . var_export($map, true) . ";\n", false);
            if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
        } else {
            FileDB::atomicWrite($file, serialize($map), false);
        }
    }

    /**
     * Группа производного кэша по структуре ключа (#8): версионные ключи
     * журналов/агрегатов помечаются группой, чтобы при записи владельца
     * удалять весь мусор группы сразу (forgetGroup), а не копить до GC.
     */
    private static function groupForKey(string $key): string
    {
        $p = self::prefix() . ':';
        if (!str_starts_with($key, $p)) return '';
        $rest = substr($key, strlen($p));

        if (str_starts_with($rest, 'logbase:')
            || str_starts_with($rest, 'logsorted:')
            || str_starts_with($rest, 'slice:')) {
            $parts = explode(':', $rest, 3);
            return isset($parts[1]) && $parts[1] !== '' ? 'log:' . $parts[1] : '';
        }
        if (str_starts_with($rest, 'queue:pending:')) return 'log:queue';
        if (str_starts_with($rest, 'authors:top:'))   return 'authors';
        if (str_starts_with($rest, 'live:') || str_starts_with($rest, 'feed:')) return 'agg';
        return '';
    }

    /** Удалить все записи группы (при записи владельца). APCu: TTL+LRU сами. */
    public static function forgetGroup(string $group): void
    {
        // per-request мемо группы тоже сбрасываем (иначе get вернёт устаревшее)
        foreach (self::$local as $k => $_) {
            if (self::groupForKey((string)$k) === $group) unset(self::$local[$k]);
        }
        if (self::driver() === 'apcu') return;
        for ($shard = 0; $shard < self::FILE_SHARDS; $shard++) {
            FileDB::withLock(self::bucketRel($shard), static function () use ($shard, $group): void {
                $map = self::loadBucket($shard, true);
                $changed = false;
                foreach ($map as $k => $_) {
                    if (self::groupForKey((string)$k) === $group) { unset($map[$k]); $changed = true; }
                }
                if ($changed) self::writeBucket($shard, $map);
            });
        }
    }
}