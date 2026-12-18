<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Legacy-слой: чтение старых файловых журналов и JSON (этап 5E-3b).
 *
 * Данные форума живут в SQLite. Этот класс нужен ровно для двух вещей:
 *  1) разовый импорт старых установок (Installer::importLegacy*);
 *  2) задача очереди log.compact, поставленная ещё прежней версией кода.
 * Прикладной код к нему не обращается — только импортёр, воркер и тесты,
 * которые сеют legacy-фикстуры.
 *
 * Семантика чтения побайтово повторяет прежний файловый слой: fail-closed на
 * битом JSON и на битой завершённой строке журнала (копия .corrupt + исключение),
 * оборванный хвост журнала игнорируется до завершения строки, tombstone удаляет
 * строку, последняя запись по id побеждает. Отличия от прежнего слоя осознанные:
 *  - нет per-request снапшотов и кэша: импорт разовый, читаем с диска свежо;
 *  - logAppend не планирует компакцию: legacy-журнал читается один раз и
 *    уезжает в .bak, расти ему больше некуда.
 *
 * Запись (logAppend/mutate/compactLog/recordPut/recordCreate) идёт через Files:
 * атомарный tmp+rename, проверка I/O и общий реестр замков. recordCreate
 * сохраняет защиту от переиспользования id.
 */
final class Legacy
{
    private static function path(string $relative): string
    {
        if ($relative === '' || str_contains($relative, "\0") || str_contains($relative, '..')) {
            throw new \InvalidArgumentException('Недопустимый путь хранилища: ' . $relative);
        }
        return STORAGE_PATH . '/' . ltrim($relative, '/');
    }

    private static function rawGet(string $file): ?string
    {
        clearstatcache(true, $file);
        if (!is_file($file)) return null;
        $raw = @file_get_contents($file);
        if ($raw === false) {
            throw new \RuntimeException('Не удалось прочитать файл: ' . $file);
        }
        return $raw;
    }

    private static function preserveCorrupt(string $file, string $raw): void
    {
        $copy = $file . '.corrupt';
        if (!is_file($copy)) {
            @file_put_contents($copy, $raw);
        }
        error_log('[Legacy] повреждён файл, операция остановлена: ' . $file);
    }

    private static function decodeJson(string $raw, string $file): array
    {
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
            throw new \RuntimeException('Не удалось сериализовать JSON (' . json_last_error_msg() . '): ' . $file);
        }
        return $json;
    }

    private static function jsonFlags(string $name): int
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        foreach (['reads/', 'views/', 'ratelimit/', 'queue/', 'logs/', 'posts/meta_'] as $prefix) {
            if (str_starts_with($name, $prefix)) return $flags;
        }
        if (in_array($name, ['content_version', 'users/index', 'topics/meta', 'reports/meta', 'moderation/meta', 'attachments/meta'], true)) {
            return $flags;
        }
        return $flags | JSON_PRETTY_PRINT;
    }

    // ---------- Чтение ----------

    /** Сырое содержимое файла хранилища (снапшоты корзины, .md, манифесты). */
    public static function get(string $relative): ?string
    {
        return self::rawGet(self::path($relative));
    }

    /** JSON-запись по имени без расширения; нет файла — пустой массив. */
    public static function jsonRead(string $name): array
    {
        $file = self::path($name . '.json');
        $raw = self::rawGet($file);
        return $raw === null ? [] : self::decodeJson($raw, $file);
    }

    /** Запись сущности по id: {dir}/{id}.json; нет записи — null. */
    public static function recordGet(string $dir, int $id): ?array
    {
        $data = self::jsonRead($dir . '/' . $id);
        return $data === [] ? null : $data;
    }

    /** Коллекция целиком (legacy-формат {items: [...]}): список элементов. */
    public static function all(string $collection): array
    {
        $data = self::jsonRead($collection);
        return isset($data['items']) && is_array($data['items']) ? $data['items'] : [];
    }

    /**
     * Append-only журнал: last-wins по id, tombstone удаляет строку,
     * оборванный хвост игнорируется, битая завершённая строка — fail-closed.
     * @return array<int, array>
     */
    public static function logRead(string $name): array
    {
        $file = self::path($name . '.jsonl');
        $raw = self::rawGet($file);
        if ($raw === null) return [];

        $lastNl = strrpos($raw, "\n");
        if ($lastNl === false) return []; // ни одной завершённой строки

        $map = [];
        foreach (explode("\n", substr($raw, 0, $lastNl + 1)) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $row = json_decode($line, true);
            if (!is_array($row) || !isset($row['id'])) {
                self::preserveCorrupt($file, $raw);
                throw new \RuntimeException('Повреждена строка журнала (данные сохранены): ' . $file);
            }
            $id = (int)$row['id'];
            if (!empty($row['deleted'])) { unset($map[$id]); continue; }
            $map[$id] = $row;
        }
        return array_values($map);
    }

    // ---------- Запись (импортёр и задача log.compact) ----------

    /** Оборванный хвост журнала: последняя строка не дописана до конца. */
    private static function tailIsIntact(string $file): bool
    {
        $raw = self::rawGet($file);
        if ($raw === null || $raw === '') return true;
        if (str_ends_with($raw, "\n")) return true;

        $pos = strrpos($raw, "\n");
        $last = $pos === false ? $raw : substr($raw, $pos + 1);
        return trim($last) === '' || json_decode($last, true) !== null;
    }

    public static function logAppend(string $name, array $row): void
    {
        $rel  = $name . '.jsonl';
        $file = self::path($rel);

        Files::withLock($rel, static function () use ($file, $row): void {
            $json = self::encodeJson($row, $file, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if (!self::tailIsIntact($file)) {
                self::preserveCorrupt($file, (string)self::rawGet($file));
                throw new \RuntimeException('Оборвана последняя строка журнала (данные сохранены): ' . $file);
            }

            Files::ensureDir(dirname($file));
            $h = @fopen($file, 'ab');
            if ($h === false) throw new \RuntimeException('Не открыть журнал: ' . $file);
            try {
                $data = $json . "\n";
                $len = strlen($data);
                for ($off = 0; $off < $len;) {
                    $n = fwrite($h, substr($data, $off));
                    if ($n === false || $n === 0) {
                        throw new \RuntimeException('Ошибка записи (диск заполнен?): ' . $file);
                    }
                    $off += $n;
                }
                fflush($h);
                if (function_exists('fsync')) @fsync($h);
            } finally {
                fclose($h);
            }
            clearstatcache(true, $file);
        });
    }

    /** Мутация JSON-записи под замком; без изменений файл не перезаписывается. */
    public static function mutate(string $name, callable $mutator, bool $sync = true, bool $force = false): mixed
    {
        $rel  = $name . '.json';
        $file = self::path($rel);

        return Files::withLock($rel, static function () use ($file, $name, $mutator, $sync, $force): mixed {
            $raw  = self::rawGet($file);
            $data = $raw === null ? [] : self::decodeJson($raw, $file);

            $before = $data;
            $result = $mutator($data);
            if (!$force && $data === $before) return $result;

            Files::atomicWrite($file, self::encodeJson($data, $file, self::jsonFlags($name)), $sync);
            return $result;
        });
    }

    /** Запись сущности по id (legacy-фикстуры): {dir}/{id}.json, перезапись разрешена. */
    public static function recordPut(string $dir, int $id, array $data): void
    {
        self::mutate($dir . '/' . $id, static function (array &$stored) use ($data): void {
            $stored = $data;
        });
    }

    /** Создание записи с защитой от переиспользования id. */
    public static function recordCreate(string $dir, int $id, array $data): void
    {
        $name = $dir . '/' . $id;
        $rel  = $name . '.json';
        $file = self::path($rel);

        Files::withLock($rel, static function () use ($file, $name, $data): void {
            clearstatcache(true, $file);
            if (is_file($file)) {
                throw new \RuntimeException('Запись уже существует — перезапись запрещена: ' . $file);
            }
            Files::atomicWrite($file, self::encodeJson($data, $file, self::jsonFlags($name)));
        });
    }

    /** Компакция legacy-журнала: только живые строки, маркер задачи снимается. */
    public static function compactLog(string $name): void
    {
        if (trim($name) === '') return;
        $rel    = $name . '.jsonl';
        $file   = self::path($rel);
        $marker = 'queue/compact_' . sha1($name) . '.json';

        Files::withLock($rel, static function () use ($file, $name, $marker): void {
            clearstatcache(true, $file);
            if (is_file($file)) {
                $rows = self::logRead($name);
                $compact = '';
                foreach ($rows as $row) {
                    $compact .= self::encodeJson($row, $file, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                }
                Files::atomicWrite($file, $compact);
            }
            Files::deleteFile($marker);
        });
    }
}