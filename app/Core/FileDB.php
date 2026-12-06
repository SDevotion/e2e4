<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Единый I/O-шлюз. Версия 2 — безопасная запись.
 *
 * Принципы:
 *  1. Атомарность: любые изменения файла — только через tmp + fsync + rename.
 *     Читатель всегда видит либо старую, либо новую полную версию, никогда — пустую/обрезанную.
 *  2. Fail-closed: битый JSON НЕ сбрасывается в []. Оригинал сохраняется на месте,
 *     копия — в *.corrupt, операция прерывается исключением. Данные не затираются.
 *  3. Все результаты fwrite/fflush/flock/rename проверяются; частичная запись (ENOSPC)
 *     приводит к исключению, а не к тихой порче файла.
 *  4. Взаимная эксклюзия — на отдельном lock-файле (<file>.lock), а не на файле данных.
 *     Блокировки реентерабельны (вложенные вызовы в одном процессе) и с таймаутом
 *     (защита от вечного ожидания/дедлока). Рассчитано на локальную ФС (flock).
 *  5. Защита от переиспользования id: recordCreate/putNew отказываются перезаписывать
 *     существующий файл.
 *  6. Пути валидируются (запрет '..' и NUL) — запись/удаление только внутри STORAGE_PATH.
 *
 * Порядок захвата блокировок во избежание дедлоков: topics/{id}.json → posts/… → stats.
 *
 * - jsonRead/mutate   — произвольный JSON-файл (кэш + блокировка)
 * - read/transaction  — коллекции {auto_increment, items}
 * - recordGet/Put/Create — запись сущности по id, O(1)
 * - logAppend/logRead — append-only журнал, O(1) запись, атомарная компакция
 * - logSlice          — кэш нарезки страницы
 */
final class FileDB
{
    private const LOG_COMPACT_BYTES = 262144;
    private const LOCK_TIMEOUT_SEC = 5.0;
    private const TAIL_WINDOW = 8192;

    /** @var array<string, array{fh: resource, depth: int}> реентерабельные блокировки */
    private static array $locks = [];

    private static function path(string $relative): string
    {
        if ($relative === '' || str_contains($relative, "\0") || str_contains($relative, '..')) {
            throw new \InvalidArgumentException('Недопустимый путь хранилища: ' . $relative);
        }
        return STORAGE_PATH . '/' . ltrim($relative, '/');
    }

    public static function ensureDir(string $dir): void
    {
        if (is_dir($dir)) return;
        // @ — гонка двух процессов: mkdir может вернуть false, потому что каталог уже создан
        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать каталог: ' . $dir);
        }
    }

    // ---------- Блокировки (на отдельном lock-файле) ----------

    /** @return resource */
    private static function acquireLock(string $file)
    {
        $lockFile = $file . '.lock';
        if (isset(self::$locks[$lockFile])) {
            self::$locks[$lockFile]['depth']++;
            return self::$locks[$lockFile]['fh'];
        }

        self::ensureDir(dirname($lockFile));
        $fh = @fopen($lockFile, 'c+');
        if ($fh === false) {
            throw new \RuntimeException('Не удалось открыть lock-файл: ' . $lockFile);
        }

        $deadline = microtime(true) + self::LOCK_TIMEOUT_SEC;
        while (!@flock($fh, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($fh);
                throw new \RuntimeException('Таймаут ожидания блокировки: ' . $lockFile);
            }
            usleep(10000); // 10 мс
        }

        self::$locks[$lockFile] = ['fh' => $fh, 'depth' => 1];
        return $fh;
    }

    private static function releaseLock(string $file): void
    {
        $lockFile = $file . '.lock';
        if (!isset(self::$locks[$lockFile])) return;
        if (--self::$locks[$lockFile]['depth'] > 0) return;

        $fh = self::$locks[$lockFile]['fh'];
        unset(self::$locks[$lockFile]);
        @flock($fh, LOCK_UN);
        @fclose($fh);
    }

    /**
     * Выполнить произвольную многофайловую операцию под блокировкой сущности.
     * $relative — путь К ФАЙЛУ с расширением: withLock('topics/5.json') использует
     * ту же блокировку, что и mutate('topics/5'), поэтому вложенные вызовы реентерабельны.
     */
    public static function withLock(string $relative, callable $fn): mixed
    {
        $file = self::path($relative);
        self::acquireLock($file);
        try {
            return $fn();
        } finally {
            self::releaseLock($file);
        }
    }

    // ---------- Низкоуровневая запись ----------

    /** @param resource $h */
    private static function writeAll($h, string $data, string $context): void
    {
        $len = strlen($data);
        for ($off = 0; $off < $len;) {
            $n = fwrite($h, substr($data, $off));
            if ($n === false || $n === 0) {
                throw new \RuntimeException('Ошибка записи (диск заполнен?): ' . $context);
            }
            $off += $n;
        }
    }

    /**
     * Атомарная запись абсолютного пути: tmp (эксклюзивное создание) → полная запись
     * → fflush → fsync → rename. Результат каждой операции проверяется.
     * Публичный — используется также файловым кэшем (Cache), где мьютекс не нужен.
     */
    public static function atomicWrite(string $file, string $contents): void
    {
        if (str_contains($file, "\0") || str_contains($file, '..')) {
            throw new \InvalidArgumentException('Недопустимый путь: ' . $file);
        }
        self::ensureDir(dirname($file));

        $tmp = $file . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $h = @fopen($tmp, 'xb');
        if ($h === false) {
            throw new \RuntimeException('Не удалось создать временный файл: ' . $tmp);
        }

        try {
            self::writeAll($h, $contents, $file);
            if (!fflush($h)) {
                throw new \RuntimeException('Не удалось сбросить буферы: ' . $file);
            }
            if (function_exists('fsync')) @fsync($h); // durability; на некоторых ФС недоступен
        } catch (\Throwable $e) {
            @fclose($h);
            @unlink($tmp);
            throw $e;
        }

        if (!@fclose($h)) {
            @unlink($tmp);
            throw new \RuntimeException('Не удалось закрыть временный файл: ' . $tmp);
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('Не удалось заменить файл: ' . $file);
        }
    }

    /** Чтение с различением «файла нет» (null) и «файл не читается» (исключение). */
    private static function getRaw(string $file): ?string
    {
        clearstatcache(true, $file);
        if (!is_file($file)) return null;
        $raw = @file_get_contents($file);
        if ($raw === false) {
            throw new \RuntimeException('Не удалось прочитать файл: ' . $file);
        }
        return $raw;
    }

    /** Сохранить улику порчи один раз; оригинал НЕ трогаем (fail-closed). */
    private static function preserveCorrupt(string $file, string $raw): void
    {
        $copy = $file . '.corrupt';
        if (!is_file($copy)) {
            @file_put_contents($copy, $raw); // best effort
        }
        error_log('[FileDB] повреждён файл, операция остановлена: ' . $file);
    }

    private static function decodeJson(string $raw, string $file): array
    {
        // Пустой файл — тоже порча: легитимная запись никогда не создаёт 0 байт ([] → "[]")
        if (trim($raw) === '') {
            self::preserveCorrupt($file, $raw);
            throw new \RuntimeException('Пустой/повреждённый JSON-файл: ' . $file);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            self::preserveCorrupt($file, $raw);
            throw new \RuntimeException('Повреждённый JSON-файл (данные сохранены, требуется восстановление): ' . $file);
        }
        return $data;
    }

    private static function encodeJson(array $data, string $file, int $flags): string
    {
        $json = json_encode($data, $flags);
        if ($json === false) {
            // например, невалидный UTF-8; файл при этом НЕ обнуляется — запись ещё не началась
            throw new \RuntimeException('Не удалось сериализовать JSON (' . json_last_error_msg() . '): ' . $file);
        }
        return $json;
    }

    private static function invalidate(string $file, string $prefix, ?string $oldKey = null): void
    {
        // гасим и старую, и новую версии ключа + per-request кэш по префиксу,
        // чтобы коллизия mtime+size+inode не оставила устаревшие данные
        if ($oldKey !== null) Cache::forget($oldKey);
        $key = Cache::fileKey($file, $prefix);
        if ($key !== null) Cache::forget($key);
        Cache::purgeLocal($prefix);
    }

    // ---------- Произвольные файлы ----------

    public static function put(string $relative, string $contents): void
    {
        $file = self::path($relative);
        self::acquireLock($file);
        try {
            self::atomicWrite($file, $contents);
        } finally {
            self::releaseLock($file);
        }
    }

    /** Запись только если файла ещё нет — защита от перезаписи при переиспользовании id. */
    public static function putNew(string $relative, string $contents): void
    {
        $file = self::path($relative);
        self::acquireLock($file);
        try {
            clearstatcache(true, $file);
            if (is_file($file)) {
                throw new \RuntimeException('Файл уже существует — перезапись запрещена: ' . $file);
            }
            self::atomicWrite($file, $contents);
        } finally {
            self::releaseLock($file);
        }
    }

    public static function get(string $relative): ?string
    {
        return self::getRaw(self::path($relative));
    }

    /** Дописывание строки в произвольный файл (логи). O_APPEND + блокировка + проверка записи. */
    public static function append(string $relative, string $line): void
    {
        $file = self::path($relative);
        self::acquireLock($file);
        try {
            self::ensureDir(dirname($file));
            $h = @fopen($file, 'ab');
            if ($h === false) {
                throw new \RuntimeException('Не удалось открыть файл для дозаписи: ' . $file);
            }
            try {
                self::writeAll($h, $line, $file);
                fflush($h);
                if (function_exists('fsync')) @fsync($h);
            } finally {
                fclose($h);
            }
        } finally {
            self::releaseLock($file);
        }
    }

    public static function deleteFile(string $relative): bool
    {
        $file = self::path($relative);
        self::acquireLock($file);
        try {
            clearstatcache(true, $file);
            if (!is_file($file)) return false;
            if (!@unlink($file)) {
                throw new \RuntimeException('Не удалось удалить файл: ' . $file);
            }
            return true;
        } finally {
            self::releaseLock($file);
        }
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
            $p = $item->getPathname();
            if ($item->isLink()) {
                @unlink($p); // симлинк не разворачиваем
            } elseif ($item->isDir()) {
                if (!@rmdir($p)) throw new \RuntimeException('Не удалось удалить каталог: ' . $p);
            } else {
                if (!@unlink($p)) throw new \RuntimeException('Не удалось удалить файл: ' . $p);
            }
        }
        return @rmdir($real);
    }

    /** Изредка убираем осиротевшие *.tmp (после сбоев записи). Вызывается из Installer. */
    public static function gcTmp(): void
    {
        if (random_int(1, 500) !== 1) return;
        $root = realpath(STORAGE_PATH);
        if ($root === false || !is_dir($root)) return;

        $cutoff = time() - 86400;
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isFile()
                && str_ends_with($item->getFilename(), '.tmp')
                && (int)@filemtime($item->getPathname()) < $cutoff) {
                @unlink($item->getPathname());
            }
        }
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

        $raw = self::getRaw($file);
        $data = $raw === null ? [] : self::decodeJson($raw, $file);

        // кэшируем, только если файл не изменился, пока мы читали (защита от отравления кэша)
        if ($key !== null && Cache::fileKey($file, $prefix) === $key) {
            Cache::set($key, $data);
        }
        return $data;
    }

    public static function mutate(string $name, callable $mutator): mixed
    {
        $file = self::path($name . '.json');
        $prefix = Cache::prefix() . ':json:' . $name;
        $oldKey = Cache::fileKey($file, $prefix);

        self::acquireLock($file);
        try {
            $raw = self::getRaw($file);
            $data = $raw === null ? [] : self::decodeJson($raw, $file);

            $result = $mutator($data);

            $json = self::encodeJson($data, $file, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            self::atomicWrite($file, $json); // файл данных не обнуляется ни на миг
            return $result;
        } finally {
            self::releaseLock($file);
            self::invalidate($file, $prefix, $oldKey);
        }
    }

    public static function jsonDelete(string $name): bool
    {
        $file = self::path($name . '.json');
        $prefix = Cache::prefix() . ':json:' . $name;
        $oldKey = Cache::fileKey($file, $prefix);
        $ok = self::deleteFile($name . '.json');
        self::invalidate($file, $prefix, $oldKey);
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

    /** Перезапись записи (миграции/восстановление). Для создания новых — recordCreate. */
    public static function recordPut(string $dir, int $id, array $data): void
    {
        self::mutate($dir . '/' . $id, function (array &$stored) use ($data): void {
            $stored = $data;
        });
    }

    /** Создание записи: отказ, если файл с таким id уже существует (защита от переиспользования id). */
    public static function recordCreate(string $dir, int $id, array $data): void
    {
        $file = self::path($dir . '/' . $id . '.json');
        $prefix = Cache::prefix() . ':json:' . $dir . '/' . $id;
        $oldKey = Cache::fileKey($file, $prefix);

        self::acquireLock($file);
        try {
            clearstatcache(true, $file);
            if (is_file($file)) {
                throw new \RuntimeException('Запись уже существует — перезапись запрещена: ' . $file);
            }
            $json = self::encodeJson($data, $file, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            self::atomicWrite($file, $json);
        } finally {
            self::releaseLock($file);
            self::invalidate($file, $prefix, $oldKey);
        }
    }

    public static function recordDelete(string $dir, int $id): bool
    {
        return self::jsonDelete($dir . '/' . $id);
    }

    // ---------- Append-only журналы ----------

    private static function parseLog(string $raw, string $file): array
    {
        $rows = [];
        foreach (explode("\n", $raw) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $row = json_decode($line, true);
            if (!is_array($row) || !isset($row['id'])) {
                // битые строки больше НЕ выбрасываются молча — fail-closed
                self::preserveCorrupt($file, $raw);
                throw new \RuntimeException('Повреждена строка журнала (данные сохранены): ' . $file);
            }
            $id = (int)$row['id'];
            if (!empty($row['deleted'])) { unset($rows[$id]); continue; }
            $rows[$id] = $row;
        }
        return array_values($rows);
    }

    /** Целостность хвоста журнала: оборванная последняя строка (сбой прошлой записи) → исключение. */
    private static function tailIsIntact(string $file): bool
    {
        clearstatcache(true, $file);
        $size = (int)@filesize($file);
        if ($size === 0) return true;

        $h = @fopen($file, 'rb');
        if ($h === false) throw new \RuntimeException('Не удалось прочитать журнал: ' . $file);
        try {
            $chunk = min($size, self::TAIL_WINDOW);
            fseek($h, -$chunk, SEEK_END);
            $tail = (string)fread($h, $chunk);
        } finally {
            fclose($h);
        }

        if (str_ends_with($tail, "\n")) return true; // последняя строка завершена

        $pos = strrpos($tail, "\n");
        if ($pos === false && $size > $chunk) {
            // последняя строка длиннее окна чтения — редкий случай, читаем целиком
            $raw = (string)self::getRaw($file);
            $pos = strrpos($raw, "\n");
            $tail = $raw;
        }
        $last = $pos === false ? $tail : substr($tail, $pos + 1);
        return trim($last) === '' || json_decode($last, true) !== null;
    }

    public static function logAppend(string $name, array $row): void
    {
        $file = self::path($name . '.jsonl');
        $prefix = Cache::prefix() . ':log:' . $name;
        $oldKey = Cache::fileKey($file, $prefix);

        self::acquireLock($file);
        try {
            $json = self::encodeJson($row, $file, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if (!self::tailIsIntact($file)) {
                self::preserveCorrupt($file, (string)self::getRaw($file));
                throw new \RuntimeException('Оборвана последняя строка журнала (данные сохранены): ' . $file);
            }

            // O(1)-дозапись; файл никогда не обнуляется
            self::ensureDir(dirname($file));
            $h = @fopen($file, 'ab');
            if ($h === false) throw new \RuntimeException('Не открыть журнал: ' . $file);
            try {
                self::writeAll($h, $json . "\n", $file);
                fflush($h);
                if (function_exists('fsync')) @fsync($h);
            } finally {
                fclose($h);
            }

            // Компакция — атомарной заменой (tmp+rename), а не ftruncate на месте
            clearstatcache(true, $file);
            if ((int)@filesize($file) > self::LOG_COMPACT_BYTES) {
                $rows = self::parseLog((string)self::getRaw($file), $file);
                $compact = '';
                foreach ($rows as $compactRow) {
                    $compact .= self::encodeJson($compactRow, $file, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                }
                self::atomicWrite($file, $compact);
            }
        } finally {
            self::releaseLock($file);
            self::invalidate($file, $prefix, $oldKey);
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

        $rows = self::parseLog((string)self::getRaw($file), $file);
        if (Cache::fileKey($file, $prefix) === $key) {
            Cache::set($key, $rows);
        }
        return $rows;
    }

    /**
     * Нарезка страницы журнала. Кэшируется РЕЗУЛЬТАТ страницы (15 строк).
     * Версия ключа включает inode, который меняется при каждой атомарной перезаписи,
     * поэтому коллизии «та же секунда + тот же размер» больше не дают устаревших данных.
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
        $file = self::path($name . '.jsonl');
        $prefix = Cache::prefix() . ':log:' . $name;
        $oldKey = Cache::fileKey($file, $prefix);
        $ok = self::deleteFile($name . '.jsonl');
        self::invalidate($file, $prefix, $oldKey);
        return $ok;
    }
}