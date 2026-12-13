<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Кэш с автовыбором драйвера: apcu → php (OPcache) → file (serialize).
 * Поверх — per-request кэш. Ключи версионируются mtime+size+inode.
 *
 * v3: запись кэша без fsync; GC из cron; opcache_invalidate при удалении.
 * v3.4: per-request счётчики hit/miss для наблюдаемости (агрегируются Profiler).
 */
final class Cache
{
    private static array $local = [];
    private static ?string $driver = null;
    private static ?string $prefix = null;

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
        $value = $driver === 'apcu' ? self::apcuGet($key)
            : ($driver === 'php' ? self::phpGet($key) : self::fileGet($key));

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
        if ($driver === 'apcu') { apcu_store($key, $value, 600); return; }
        if ($driver === 'php') { self::phpSet($key, $value); return; }
        self::fileSet($key, $value);
    }

    public static function forget(string $key): void
    {
        unset(self::$local[$key]);

        if (self::driver() === 'apcu') { apcu_delete($key); return; }

        $file = self::cacheFile($key, self::driver() === 'php' ? 'php' : 'ser');
        if (is_file($file)) {
            @unlink($file);
            if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
        }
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
        $dir = STORAGE_PATH . '/cache';
        if (!is_dir($dir)) return;
        $cutoff = time() - 3600;
        $sets = [
            glob($dir . '/*.php') ?: [], glob($dir . '/*.ser') ?: [], glob($dir . '/*.tmp') ?: [],
            glob($dir . '/g/*/*.php') ?: [], glob($dir . '/g/*/*.ser') ?: [], glob($dir . '/g/*/*.tmp') ?: [],
        ];
        foreach ($sets as $files) {
            foreach ($files as $file) {
                if ((int)@filemtime($file) < $cutoff) {
                    @unlink($file);
                    if (str_ends_with($file, '.php') && function_exists('opcache_invalidate')) {
                        @opcache_invalidate($file, true);
                    }
                }
            }
        }
        foreach (glob($dir . '/g/*', GLOB_ONLYDIR) ?: [] as $g) {
            @rmdir($g); // пустые группы — убираем; непустые останутся
        }
    }

    // ---------- Драйверы ----------

    private static function apcuGet(string $key): ?array
    {
        $ok = false;
        $value = apcu_fetch($key, $ok);
        return $ok && is_array($value) ? $value : null;
    }

    private static function phpGet(string $key): ?array
    {
        $file = self::cacheFile($key, 'php');
        if (!is_file($file)) return null;
        $value = @include $file;
        return is_array($value) ? $value : null;
    }

    private static function phpSet(string $key, array $value): void
    {
        $file = self::cacheFile($key, 'php');
        FileDB::atomicWrite($file, "<?php return " . var_export($value, true) . ";\n", false);
        if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
    }

    private static function fileGet(string $key): ?array
    {
        $file = self::cacheFile($key, 'ser');
        if (!is_file($file)) return null;
        $raw = @file_get_contents($file);
        if ($raw === false) return null;
        $value = @unserialize($raw, ['allowed_classes' => false]);
        return is_array($value) ? $value : null;
    }

    private static function fileSet(string $key, array $value): void
    {
        $file = self::cacheFile($key, 'ser');
        FileDB::atomicWrite($file, serialize($value), false);
    }

    private static function cacheFile(string $key, string $ext): string
    {
        $group = self::groupForKey($key);
        if ($group !== '') {
            return self::groupDir($group) . '/' . sha1($key) . '.' . $ext;
        }
        return STORAGE_PATH . '/cache/' . sha1($key) . '.' . $ext;
    }

    /**
     * Группа производного кэша по структуре ключа (#8): версионные ключи
     * журналов/агрегатов кладём в подкаталог группы, чтобы при записи владельца
     * удалять весь мусор группы сразу (forgetGroup), а не копить до часового GC.
     * Плоские ключи (json-записи, http, unread) остаются как были.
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

    private static function groupDir(string $group): string
    {
        return STORAGE_PATH . '/cache/g/' . sha1($group);
    }

    /** Удалить все кэш-файлы группы (при записи владельца). APCu: TTL+LRU сами. */
    public static function forgetGroup(string $group): void
    {
        if (self::driver() === 'apcu') return;
        $dir = self::groupDir($group);
        if (!is_dir($dir)) return;
        foreach (glob($dir . '/*') ?: [] as $file) {
            if (!is_file($file)) continue;
            @unlink($file);
            if (str_ends_with($file, '.php') && function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            }
        }
        @rmdir($dir);
    }
}