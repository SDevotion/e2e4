<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Единый I/O-шлюз.
 * - jsonRead/mutate   — произвольный JSON-файл (кэш + блокировка)
 * - read/transaction  — коллекции {auto_increment, items}
 * - recordGet/Put     — запись сущности по id, O(1)
 * - logAppend/logRead — append-only журнал, O(1) запись, компакция
 * - logSlice          — кэш нарезки страницы: промах кэша стоит O(15), а не O(N)
 */
final class FileDB
{
    private const LOG_COMPACT_BYTES = 262144;

    private static function path(string $relative): string
    {
        return STORAGE_PATH . '/' . ltrim($relative, '/');
    }

    public static function ensureDir(string $dir): void
    {
        if (!is_dir($dir)) mkdir($dir, 0775, true);
    }

    public static function put(string $relative, string $contents): void
    {
        $file = self::path($relative);
        self::ensureDir(dirname($file));
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, $contents, LOCK_EX);
        rename($tmp, $file);
    }

    public static function get(string $relative): ?string
    {
        $file = self::path($relative);
        return is_file($file) ? (string)file_get_contents($file) : null;
    }

    /** Дописывание строки в произвольный файл (логи) */
    public static function append(string $relative, string $line): void
    {
        $file = self::path($relative);
        self::ensureDir(dirname($file));
        $handle = fopen($file, 'ab');
        if ($handle === false) return;
        flock($handle, LOCK_EX);
        try {
            fwrite($handle, $line);
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public static function deleteFile(string $relative): bool
    {
        $file = self::path($relative);
        return is_file($file) && unlink($file);
    }

    public static function deleteDir(string $relative): bool
    {
        if (str_contains($relative, '..')) return false;
        $dir = self::path($relative);
        if (!is_dir($dir)) return false;

        $real = realpath($dir);
        $root = realpath(STORAGE_PATH);
        if ($real === false || $root === false || $real === $root) return false;
        if (!str_starts_with($real . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR)) return false;

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        return rmdir($real);
    }

    private static function invalidate(string $file, string $prefix): void
    {
        $key = Cache::fileKey($file, $prefix);
        if ($key !== null) Cache::forget($key);
    }

    // ---------- Произвольный JSON ----------

    public static function jsonRead(string $name): array
    {
        $file = self::path($name . '.json');
        $prefix = Cache::prefix() . ':json:' . $name;
        $key = Cache::fileKey($file, $prefix);
        if ($key !== null) {
            $cached = Cache::get($key);
            if (is_array($cached)) return $cached;
        }
        $raw = self::get($name . '.json');
        $data = $raw !== null ? json_decode($raw, true) : null;
        if (!is_array($data)) $data = [];
        if ($key !== null) Cache::set($key, $data);
        return $data;
    }

    public static function mutate(string $name, callable $mutator): mixed
    {
        $file = self::path($name . '.json');
        self::ensureDir(dirname($file));
        $handle = fopen($file, 'c+');
        if ($handle === false) throw new \RuntimeException('Не открыть файл: ' . $file);
        flock($handle, LOCK_EX);
        try {
            $raw = stream_get_contents($handle);
            $data = $raw !== false && $raw !== '' ? json_decode($raw, true) : null;
            if (!is_array($data)) $data = [];
            $result = $mutator($data);
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            fflush($handle);
            return $result;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
            self::invalidate($file, Cache::prefix() . ':json:' . $name);
        }
    }

    public static function jsonDelete(string $name): bool
    {
        $ok = self::deleteFile($name . '.json');
        self::invalidate(self::path($name . '.json'), Cache::prefix() . ':json:' . $name);
        return $ok;
    }

    // ---------- Коллекции ----------

    public static function read(string $collection): array
    {
        $data = self::jsonRead($collection);
        if (!isset($data['items']) || !is_array($data['items'])) $data['items'] = [];
        $data['auto_increment'] = (int)($data['auto_increment'] ?? 0);
        return $data;
    }

    public static function transaction(string $collection, callable $mutator): mixed
    {
        return self::mutate($collection, function (array &$data) use ($mutator) {
            if (!isset($data['items']) || !is_array($data['items'])) $data['items'] = [];
            $data['auto_increment'] = (int)($data['auto_increment'] ?? 0);
            return $mutator($data);
        });
    }

    public static function insert(string $collection, array $item): array
    {
        return self::transaction($collection, function (array &$data) use ($item): array {
            $item['id'] = ++$data['auto_increment'];
            $data['items'][] = $item;
            return $item;
        });
    }

    public static function update(string $collection, int $id, array $changes): ?array
    {
        return self::transaction($collection, function (array &$data) use ($id, $changes): ?array {
            foreach ($data['items'] as &$item) {
                if ((int)$item['id'] === $id) {
                    $item = array_merge($item, $changes);
                    return $item;
                }
            }
            return null;
        });
    }

    public static function delete(string $collection, int $id): bool
    {
        return self::transaction($collection, function (array &$data) use ($id): bool {
            foreach ($data['items'] as $i => $item) {
                if ((int)$item['id'] === $id) {
                    array_splice($data['items'], $i, 1);
                    return true;
                }
            }
            return false;
        });
    }

    public static function all(string $collection): array
    {
        return self::read($collection)['items'];
    }

    public static function find(string $collection, int $id): ?array
    {
        foreach (self::all($collection) as $item) {
            if ((int)$item['id'] === $id) return $item;
        }
        return null;
    }

    public static function where(string $collection, callable $predicate): array
    {
        return array_values(array_filter(self::all($collection), $predicate));
    }

    // ---------- Записи по id ----------

    public static function recordGet(string $dir, int $id): ?array
    {
        $data = self::jsonRead($dir . '/' . $id);
        return $data === [] ? null : $data;
    }

    public static function recordPut(string $dir, int $id, array $data): void
    {
        self::mutate($dir . '/' . $id, function (array &$stored) use ($data): void {
            $stored = $data;
        });
    }

    public static function recordDelete(string $dir, int $id): bool
    {
        return self::jsonDelete($dir . '/' . $id);
    }

    // ---------- Append-only журналы ----------

    private static function parseLog(string $raw): array
    {
        $rows = [];
        foreach (explode("\n", $raw) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $row = json_decode($line, true);
            if (!is_array($row) || !isset($row['id'])) continue;
            $id = (int)$row['id'];
            if (!empty($row['deleted'])) { unset($rows[$id]); continue; }
            $rows[$id] = $row;
        }
        return array_values($rows);
    }

    public static function logAppend(string $name, array $row): void
    {
        $file = self::path($name . '.jsonl');
        self::ensureDir(dirname($file));
        $handle = fopen($file, 'c+');
        if ($handle === false) throw new \RuntimeException('Не открыть журнал: ' . $file);
        flock($handle, LOCK_EX);
        try {
            fseek($handle, 0, SEEK_END);
            fwrite($handle, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            fflush($handle);

            if (ftell($handle) > self::LOG_COMPACT_BYTES) {
                rewind($handle);
                $rows = self::parseLog((string)stream_get_contents($handle));
                ftruncate($handle, 0);
                rewind($handle);
                foreach ($rows as $compactRow) {
                    fwrite($handle, json_encode($compactRow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
                }
                fflush($handle);
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
            self::invalidate($file, Cache::prefix() . ':log:' . $name);
        }
    }

    public static function logRead(string $name): array
    {
        $file = self::path($name . '.jsonl');
        $prefix = Cache::prefix() . ':log:' . $name;
        $key = Cache::fileKey($file, $prefix);
        if ($key === null) return [];
        $cached = Cache::get($key);
        if (is_array($cached)) return $cached;
        $rows = self::parseLog((string)self::get($name . '.jsonl'));
        Cache::set($key, $rows);
        return $rows;
    }

    /**
     * Нарезка страницы журнала. Кэшируется РЕЗУЛЬТАТ страницы (15 строк),
     * поэтому при попадании в кэш не читаем и не сортируем весь журнал.
     */
    public static function logSlice(string $name, int $page, int $perPage, ?callable $comparator = null, string $sortTag = ''): array
    {
        $file = self::path($name . '.jsonl');
        $version = Cache::fileVersion($file);
        if ($version === null) {
            return ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        }

        $key = Cache::prefix() . ':slice:' . $name . ':' . $sortTag . ':' . $perPage . ':' . $page . ':' . $version;
        $cached = Cache::get($key);
        if (is_array($cached)) return $cached;

        $rows = self::logRead($name); // полный разбор — только при промахе
        if ($comparator !== null) usort($rows, $comparator);
        $result = Paginator::paginate($rows, $page);
        Cache::set($key, $result);
        return $result;
    }

    public static function logDelete(string $name): bool
    {
        $ok = self::deleteFile($name . '.jsonl');
        self::invalidate(self::path($name . '.jsonl'), Cache::prefix() . ':log:' . $name);
        return $ok;
    }
}