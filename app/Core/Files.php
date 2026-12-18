<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Файловые примитивы для бинарников (этап 5E-1).
 *
 * Данные форума живут в SQLite; файлами остаются только бинарники вложений
 * (attachments/files/{id}.{ext} + миниатюры) и их корзина (trash/post_{t}_{p}/).
 * Этот класс — узкий I/O-слой для них: атомарная запись tmp+rename с проверкой
 * результата ввода-вывода, валидация путей, O(1)-перемещение и рекурсивное
 * удаление каталога.
 *
 * Блокировки (этап 5E-3c): реестр захватов процесса живёт здесь — FileDB
 * удалён. Мьютекс реентерабельный: вложенный захват того же пути не блокирует
 * сам себя (важно для каскадов Topic::delete → Attachment::deleteForTopic).
 * Правило «пул или сайдкар» (isPooledLock) сохраняет прежние пути замков:
 * массовые leaf-бинарники берут замок из пула locks/, мьютексы сущностей
 * (topics/{id}.json, scheduled/{id}.json) — сайдкар рядом с путём.
 *
 * Журналов, JSON-снапшотов и кэша здесь нет — это таблицы БД (этапы 0…5D).
 *
 * Этап 5E-2: сюда же переехали обходы уборки файловой части (gcTmp,
 * walkIncremental, gcTrash) — Cron и StorageGC вызывают Files.
 * Этап 5E-3c: реестр замков переехал сюда из FileDB; FileDB удалён.
 */
final class Files
{
    private const LOCK_TIMEOUT_SEC = 5.0;

    /** @var array<string, array{fh: resource, depth: int}> */
    private static array $locks = [];

    /**
     * Абсолютный путь внутри хранилища. Пустой путь, NUL и «..» запрещены:
     * никакой возможности выйти за пределы STORAGE_PATH.
     */
    public static function path(string $relative): string
    {
        if ($relative === '' || str_contains($relative, "\0") || str_contains($relative, '..')) {
            throw new \InvalidArgumentException('Недопустимый путь хранилища: ' . $relative);
        }
        return STORAGE_PATH . '/' . ltrim($relative, '/');
    }

    public static function ensureDir(string $dir): void
    {
        if (is_dir($dir)) return;
        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать каталог: ' . $dir);
        }
    }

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
     * Атомарная запись: tmp в том же каталоге → rename. Читатель никогда не
     * видит половину файла; мусор .tmp не остаётся даже при сбое. $sync=false —
     * без fsync (восстановимые данные).
     */
    public static function atomicWrite(string $file, string $contents, bool $sync = true): void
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
            if ($sync && function_exists('fsync')) @fsync($h);
        } catch (\Throwable $e) {
            @fclose($h);
            @unlink($tmp);
            throw $e;
        }

        if (!@fclose($h)) {
            @unlink($tmp);
            throw new \RuntimeException('Не удалось закрыть временный файл: ' . $file);
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('Не удалось заменить файл: ' . $file);
        }
    }

    /** Запись файла (перезапись разрешена). */
    public static function put(string $relative, string $contents, bool $sync = true): void
    {
        $file = self::path($relative);
        self::withLock($relative, static function () use ($file, $contents, $sync): void {
            self::atomicWrite($file, $contents, $sync);
        });
    }

    /** Запись только нового файла: существующий не перезаписывается (защита id). */
    public static function putNew(string $relative, string $contents): void
    {
        $file = self::path($relative);
        self::withLock($relative, static function () use ($file, $contents): void {
            clearstatcache(true, $file);
            if (is_file($file)) {
                throw new \RuntimeException('Файл уже существует — перезапись запрещена: ' . $file);
            }
            self::atomicWrite($file, $contents);
        });
    }

    /** Содержимое файла; null — если файла нет. Нечитаемый существующий — ошибка. */
    public static function get(string $relative): ?string
    {
        $file = self::path($relative);
        clearstatcache(true, $file);
        if (!is_file($file)) return null;

        $raw = @file_get_contents($file);
        if ($raw === false) {
            throw new \RuntimeException('Не удалось прочитать файл: ' . $file);
        }
        return $raw;
    }

    /** O(1)-перемещение файла или каталога (в корзину и обратно). */
    public static function rename(string $fromRelative, string $toRelative): bool
    {
        $from = self::path($fromRelative);
        $to   = self::path($toRelative);
        clearstatcache(true, $from);
        if (!file_exists($from)) return false;

        self::ensureDir(dirname($to));
        if (!@rename($from, $to)) {
            throw new \RuntimeException('Не удалось переместить: ' . $from . ' → ' . $to);
        }
        return true;
    }

    public static function deleteFile(string $relative): bool
    {
        $file = self::path($relative);
        return (bool)self::withLock($relative, static function () use ($file): bool {
            clearstatcache(true, $file);
            if (!is_file($file)) return false;
            if (!@unlink($file)) {
                throw new \RuntimeException('Не удалось удалить файл: ' . $file);
            }
            return true;
        });
    }

    /**
     * Рекурсивное удаление каталога. Недопустимый путь (например «..») или само
     * хранилище — не исключение, а false: уборка трактует это как «нечего удалять».
     */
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
                @unlink($p);
            } elseif ($item->isDir()) {
                if (!@rmdir($p)) throw new \RuntimeException('Не удалось удалить каталог: ' . $p);
            } else {
                if (!@unlink($p)) throw new \RuntimeException('Не удалось удалить файл: ' . $p);
            }
        }
        return @rmdir($real);
    }

    // ---------- Блокировки (реестр переехал из FileDB на этапе 5E-3c) ----------

    /**
     * Мьютекс вокруг файловой части операции. Реентерабельный: вложенный захват
     * того же пути не блокирует сам себя (важно для каскадов Topic::delete →
     * Attachment::deleteForTopic). Таймаут ожидания — 5 с.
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

    /**
     * Файл блокируется из пула (256), а не сайдкаром? Пул — для массовых leaf:
     * бинарники вложений (attachments/files/), .md/.html, а также legacy-пути
     * reads/views/ratelimit, users/{id}, posts/meta_{id}, журналы posts/ и
     * attachments/ — их блокировки всегда внутренние (захватываются под
     * блокировкой сущности либо автономно и не держатся при захвате других)
     * → коллизии пула не создают циклов ожидания. Внешние мьютексы сущностей
     * (topics/{id}.json, scheduled/{id}.json) остаются сайдкарами: они держатся
     * при захвате других блокировок, и порядок блокировок должен различать
     * сущности. Legacy-ветки правила сохранены для совместимости путей замков
     * при импорте старых установок и задаче log.compact.
     */
    public static function isPooledLock(string $file): bool
    {
        if (str_ends_with($file, '.md') || str_ends_with($file, '.html')
            || str_starts_with($file, STORAGE_PATH . '/cache/')) {
            return true;
        }
        $root = STORAGE_PATH . '/';
        if (!str_starts_with($file, $root)) return false;
        $rel = substr($file, strlen($root));
        if (str_starts_with($rel, 'reads/') || str_starts_with($rel, 'views/') || str_starts_with($rel, 'ratelimit/')) {
            return true;
        }
        if (preg_match('#^users/\d+\.json$#', $rel) === 1) return true;
        if (preg_match('#^posts/meta_\d+\.json$#', $rel) === 1) return true;
        if (preg_match('#^posts/topic_\d+\.jsonl$#', $rel) === 1) return true;
        if (preg_match('#^posts/bodies_\d+(_\d+)?\.jsonl$#', $rel) === 1) return true;
        if (preg_match('#^attachments/\d+\.json$#', $rel) === 1) return true;
        if (preg_match('#^attachments/(drafts_\d+|post_\d+_\d+|topic_\d+|scheduled_\d+)\.jsonl$#', $rel) === 1) return true;
        if (str_starts_with($rel, 'attachments/files/')) return true;
        return false;
    }

    private static function lockPathFor(string $file): string
    {
        if (self::isPooledLock($file)) {
            return STORAGE_PATH . '/locks/' . substr(sha1($file), 0, 2) . '.lock';
        }
        return $file . '.lock';
    }

    /** @return resource */
    private static function acquireLock(string $file)
    {
        $lockFile = self::lockPathFor($file);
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
            usleep(10000);
        }

        self::$locks[$lockFile] = ['fh' => $fh, 'depth' => 1];
        return $fh;
    }

    private static function releaseLock(string $file): void
    {
        $lockFile = self::lockPathFor($file);
        if (!isset(self::$locks[$lockFile])) return;
        if (--self::$locks[$lockFile]['depth'] > 0) return;

        $fh = self::$locks[$lockFile]['fh'];
        unset(self::$locks[$lockFile]);
        @flock($fh, LOCK_UN);
        @fclose($fh);
    }

    // ---------- Инкрементальная уборка файловой части ----------

    /**
     * Уборка мусорных .tmp после сбоев записи (старше суток). Вероятностный
     * триггер 1/500, из cron — $force=true. Обход инкрементальный, с курсором.
     */
    public static function gcTmp(bool $force = false): void
    {
        if (!$force && random_int(1, 500) !== 1) return;
        $cutoff = time() - 86400;
        self::walkIncremental('cron/gc_tmp_state', static function (string $path) use ($cutoff): void {
            if (str_ends_with($path, '.tmp') && (int)@filemtime($path) < $cutoff) {
                @unlink($path);
            }
        });
    }

    /**
     * Инкрементальный обход хранилища с курсором и бюджетом времени: за вызов
     * работаем не дольше $budgetSec, позиция (список оставшихся каталогов +
     * текущий каталог + смещение) хранится в state-файле и продолжается при
     * следующем вызове. Так периодическая уборка не делает полный рекурсивный
     * скан сотен тысяч файлов за один раз. Возвращает true по завершении обхода.
     */
    public static function walkIncremental(string $stateRel, callable $visit, float $budgetSec = 0.1): bool
    {
        $root = realpath(STORAGE_PATH);
        if ($root === false || !is_dir($root)) return true;

        $stateFile = self::path($stateRel);
        $state = null;
        $raw = self::rawGet($stateFile);
        if ($raw !== null) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) $state = $decoded;
        }
        if ($state === null) $state = ['pending' => [$root], 'dir' => null, 'off' => 0];

        $deadline = microtime(true) + $budgetSec;
        while (microtime(true) < $deadline) {
            if ($state['dir'] === null) {
                if (($state['pending'] ?? []) === []) {
                    if (is_file($stateFile)) @unlink($stateFile);
                    return true;
                }
                $state['dir'] = array_pop($state['pending']);
                $state['off'] = 0;
            }
            $entries = @scandir($state['dir']) ?: [];
            $n = count($entries);
            while ($state['off'] < $n) {
                $e = $entries[$state['off']];
                $state['off']++;
                if ($e === '.' || $e === '..') continue;
                $p = $state['dir'] . '/' . $e;
                if (is_link($p)) continue;
                if (is_dir($p)) {
                    $state['pending'][] = $p;
                } else {
                    $visit($p);
                }
                if (microtime(true) >= $deadline) break;
            }
            if ($state['off'] >= $n) {
                $state['dir'] = null;
                $state['off'] = 0;
            } else {
                break; // бюджет вышел посреди каталога — сохраняем позицию
            }
        }

        self::ensureDir(dirname($stateFile));
        self::atomicWrite($stateFile, json_encode([
            'pending' => array_values($state['pending'] ?? []),
            'dir'     => $state['dir'],
            'off'     => (int)$state['off'],
        ]), false);
        return false;
    }

    /**
     * Уборка каталогов корзины по mtime (7 суток) — окончательное удаление
     * бинарников вложений. Строки корзины в БД имеют свой TTL (Post/Topic),
     * это страховка для файловой части. $budgetSec ограничивает проход.
     */
    public static function gcTrash(bool $force = false, float $budgetSec = 0.0): void
    {
        if (!$force && random_int(1, 500) !== 1) return;
        $dir = STORAGE_PATH . '/trash';
        if (!is_dir($dir)) return;
        $cutoff = time() - 7 * 86400;
        $deadline = $budgetSec > 0 ? microtime(true) + $budgetSec : 0.0;
        foreach (glob($dir . '/*', GLOB_ONLYDIR) ?: [] as $sub) {
            if ($deadline > 0 && microtime(true) >= $deadline) break;
            if ((int)@filemtime($sub) < $cutoff) {
                $rel = substr($sub, strlen(STORAGE_PATH) + 1);
                try {
                    self::deleteDir($rel);
                } catch (\Throwable $e) {
                    error_log('[Files::gcTrash] ' . $e->getMessage());
                }
            }
        }
    }

    /** Сырое чтение по абсолютному пути: нет файла — null, нечитаемый — ошибка. */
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
}