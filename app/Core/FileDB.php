<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Единый I/O-шлюз. Версия 3.9.
 *
 * Принципы: атомарность tmp+rename, fail-closed, проверка I/O, реентерабельные
 * блокировки с таймаутом, защита от переиспользования id, валидация путей.
 *
 * v3:   $sync (fsync только критичные данные); per-request снапшоты; rename/gcTrash.
 * v3.2: инкрементальное чтение журналов; logSorted; компакция в воркере.
 * v3.4: компактный JSON горячих файлов; маркер компакции с TTL.
 * v3.6: пул блокировок для массовых leaf-файлов — вместо сайдкара на каждый
 *       файл (2 inode на файл). Пул ограничен 256 файлами и никогда не GC-ится.
 *       Leaf-блокировки всегда внутренние (захватываются под блокировкой сущности
 *       и освобождаются до следующего захвата) → циклов ожидания не добавляет.
 * v3.7: тела сообщений — в журналах posts/bodies_{topic}_{chunk}.jsonl (не .md);
 *       кэш рендера — cache/render_{topic}.ser; файловый кэш — шарды cache/b/*.
 *       Инвалидация публичного кэша: ContentVersion::bump() после записи контента
 *       (topics/, posts/ журналы, stats, categories, sections, roles). Просмотры,
 *       reads и кэш не бампают. Бамп вызывается ПОСЛЕ освобождения блокировки.
 * v3.8 (perf): logRead пишет base только при реальном изменении (холостой set
 *       перезаписывал весь кэш-шард на каждое чтение). invalidate() для файлового
 *       драйвера не делает адресные forget/forgetGroup: общие ключи версионированы,
 *       старые версии недостижимы, мусор убирают TTL/size-GC/cron (см. Cache v5).
 * v3.9: вложения — массовые leaf (записи attachments/{id}.json, журналы
 *       attachments/*.jsonl, бинарники attachments/files/*) переведены в пул
 *       блокировок; attachments/meta — компактный JSON (счётчик id).
 *
 * Порядок блокировок: topics/{id}.json → posts/… → attachments/… → views → reports → users → reads → stats → content_version.
 */
final class FileDB
{
    private const LOG_COMPACT_BYTES = 262144;
    private const LOCK_TIMEOUT_SEC = 5.0;
    private const TAIL_WINDOW = 8192;
    private const COMPACT_MARKER_TTL = 300;

    /** @var array<string, array{fh: resource, depth: int}> */
    private static array $locks = [];

    /** @var array<string, array> */
    private static array $jsonLocal = [];

    /** @var array<string, array> */
    private static array $logLocal = [];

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
        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать каталог: ' . $dir);
        }
    }

    // ---------- Блокировки ----------

    /**
     * Файл блокируется из пула (256), а не сайдкаром? Пул — для массовых leaf:
     * .md/.html, весь cache/, а также leaf-данные reads/views/ratelimit, записи
     * users/{id}, posts/meta_{id} и вложения (attachments/). Их блокировки всегда внутренние (захватываются
     * под блокировкой сущности либо автономно и не держатся при захвате других
     * блокировок) → коллизии пула не создают циклов ожидания. Внешние блокировки
     * (topics/{id}, users/index, шарды name/email, журналы posts/, queue, коллекции)
     * остаются сайдкарами: они держатся при захвате других блокировок, и порядок
     * блокировок должен различать сущности.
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
        // Журналы тем и тел: блокировки всегда внутренние (под блокировкой темы
        // либо из воркера compactLog под сырым worker.lock). Вложенные захваты
        // под ними — только сайдкары очереди (scheduleCompact) и пул кэша (leaf),
        // которые сами не ждут журналы posts/ → циклов ожидания не образуют.
        if (preg_match('#^posts/topic_\d+\.jsonl$#', $rel) === 1) return true;
        if (preg_match('#^posts/bodies_\d+(_\d+)?\.jsonl$#', $rel) === 1) return true;
        // Вложения — массовые leaf, как users/{id} и posts/meta_{id}: записи
        // attachments/{id}.json, журналы attachments/*.jsonl и бинарники
        // attachments/files/*. Блокировки записей/бинарников — лист (освобождаются
        // до следующего захвата); журналы допускают вложенные захваты только
        // сайдкаров очереди (scheduleCompact) и пула кэша — как posts/ журналы.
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

    // ---------- Инвалидация публичного кэша ----------

    private static function affectsPublicJson(string $name): bool
    {
        if (str_starts_with($name, 'topics/') || str_starts_with($name, 'posts/')) return true;
        return in_array($name, ['stats', 'categories', 'sections', 'roles'], true);
    }

    /**
     * Сырые leaf-записи публичную версию не меняют: весь публичный контент теперь
     * в журналах/записях и бампается через affectsPublicJson() при logAppend/
     * mutate/record*. Сырьё — это cache/ (шарды, кэш рендера), trash/ (тела в
     * корзине), revisions/ (история) и service — ни то, ни другое не контент.
     */
    private static function affectsPublicRaw(string $relative): bool
    {
        return false;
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

    private static function preserveCorrupt(string $file, string $raw): void
    {
        $copy = $file . '.corrupt';
        if (!is_file($copy)) {
            @file_put_contents($copy, $raw);
        }
        error_log('[FileDB] повреждён файл, операция остановлена: ' . $file);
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
        if (!self::isHotJson($name)) $flags |= JSON_PRETTY_PRINT;
        return $flags;
    }

    private static function isHotJson(string $name): bool
    {
        foreach (['reads/', 'views/', 'ratelimit/', 'queue/', 'logs/'] as $prefix) {
            if (str_starts_with($name, $prefix)) return true;
        }
        if ($name === 'content_version') return true;
        if (in_array($name, ['users/index', 'topics/meta', 'reports/meta', 'moderation/meta', 'attachments/meta'], true)) return true;
        return str_starts_with($name, 'posts/meta_');
    }

    private static function invalidate(string $file, string $prefix, ?string $oldKey = null): void
    {
        if ($oldKey !== null) Cache::forget($oldKey);
        $key = Cache::fileKey($file, $prefix);
        if ($key !== null) Cache::forget($key);
        Cache::purgeLocal($prefix);

        // Адресная инвалидация групп производных кэшей (#8): мусор версионных
        // ключей убираем сразу при записи владельца, а не копим до часового GC.
        // forget($newKey) — не только GC, но и корректность: он закрывает гонку
        // чтения во время записи. Коллизии версионных ключей дополнительно
        // устранены отпечатком содержимого в Cache::fileVersion().
        $root = STORAGE_PATH . '/';
        if (str_starts_with($file, $root)) {
            $rel = substr($file, strlen($root));
            if (str_ends_with($rel, '.jsonl')) {
                $name = substr($rel, 0, -6);
                Cache::forgetGroup('log:' . $name);          // base/sorted/slice журнала
                if (str_starts_with($name, 'topics/section_')) {
                    Cache::forgetGroup('agg');               // liveIndex + лента
                }
            } elseif ($rel === 'stats/authors.json') {
                Cache::forgetGroup('authors');               // топ авторов
            }
        }
    }

    private static function forgetLocalJson(string $name): void
    {
        unset(self::$jsonLocal[$name]);
    }

    private static function forgetLocalLog(string $name): void
    {
        unset(self::$logLocal[$name]);
    }

    private static function forgetLocalByPath(string $file): void
    {
        $root = STORAGE_PATH . '/';
        if (!str_starts_with($file, $root)) return;
        $rel = substr($file, strlen($root));
        if (str_ends_with($rel, '.json')) {
            unset(self::$jsonLocal[substr($rel, 0, -5)]);
        } elseif (str_ends_with($rel, '.jsonl')) {
            unset(self::$logLocal[substr($rel, 0, -6)]);
        }
    }

    // ---------- Произвольные файлы ----------

    public static function put(string $relative, string $contents, bool $sync = true): void
    {
        $file = self::path($relative);
        self::acquireLock($file);
        try {
            self::atomicWrite($file, $contents, $sync);
        } finally {
            self::releaseLock($file);
            self::forgetLocalByPath($file);
            if (self::affectsPublicRaw($relative)) ContentVersion::bump();
        }
    }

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
            self::forgetLocalByPath($file);
            if (self::affectsPublicRaw($relative)) ContentVersion::bump();
        }
    }

    public static function get(string $relative): ?string
    {
        return self::getRaw(self::path($relative));
    }

    public static function append(string $relative, string $line, bool $sync = true): void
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
                if ($sync && function_exists('fsync')) @fsync($h);
            } finally {
                fclose($h);
            }
        } finally {
            self::releaseLock($file);
            self::forgetLocalByPath($file);
        }
    }

    public static function rename(string $fromRelative, string $toRelative): bool
    {
        $from = self::path($fromRelative);
        $to = self::path($toRelative);
        clearstatcache(true, $from);
        if (!file_exists($from)) return false;
        self::ensureDir(dirname($to));
        if (!@rename($from, $to)) {
            throw new \RuntimeException('Не удалось переместить: ' . $from . ' → ' . $to);
        }
        self::forgetLocalByPath($from);
        self::forgetLocalByPath($to);
        return true;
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
            self::forgetLocalByPath($file);
            if (self::affectsPublicRaw($relative)) ContentVersion::bump();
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
                @unlink($p);
            } elseif ($item->isDir()) {
                if (!@rmdir($p)) throw new \RuntimeException('Не удалось удалить каталог: ' . $p);
            } else {
                if (!@unlink($p)) throw new \RuntimeException('Не удалось удалить файл: ' . $p);
            }
        }
        return @rmdir($real);
    }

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
     * Инкрементальный обход хранилища с курсором и бюджетом времени (#1):
     * за вызов работаем не дольше $budgetSec, позиция (список оставшихся
     * каталогов + текущий каталог + смещение) хранится в state-файле и
     * продолжается при следующем вызове. Так периодическая уборка не делает
     * полный рекурсивный скан сотен тысяч файлов за один раз.
     * $visit вызывается для каждого файла. Возвращает true по завершении обхода.
     */
    public static function walkIncremental(string $stateRel, callable $visit, float $budgetSec = 0.1): bool
    {
        $root = realpath(STORAGE_PATH);
        if ($root === false || !is_dir($root)) return true;

        $stateFile = self::path($stateRel);
        $state = null;
        $raw = self::getRaw($stateFile);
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
     * Инкрементальная уборка файлов каталога по маске(ам) с курсором и бюджетом
     * времени (#1): за вызов stat/unlink не дольше $budgetSec, позиция (имя
     * последнего обработанного файла) хранится в state-файле и продолжается
     * при следующем вызове. listing (glob) дешёвый; дорогая per-file работа
     * ограничена бюджетом. Возвращает true по завершении прохода.
     *
     * @param string|array $patterns
     */
    public static function gcFlatIncremental(string $dirRel, $patterns, int $cutoff, string $stateRel, float $budgetSec = 0.1): bool
    {
        $dir = STORAGE_PATH . '/' . $dirRel;
        if (!is_dir($dir)) return true;

        $stateFile = self::path($stateRel);
        $cursor = null;
        $raw = self::getRaw($stateFile);
        if ($raw !== null) {
            $decoded = json_decode($raw, true);
            $cursor = is_array($decoded) ? ($decoded['cursor'] ?? null) : null;
        }

        $set = [];
        foreach ((array)$patterns as $p) {
            foreach (glob($dir . '/' . $p) ?: [] as $f) $set[$f] = true;
        }
        $files = array_keys($set);
        sort($files);

        $deadline = microtime(true) + $budgetSec;
        $last = null;
        $done = true;
        foreach ($files as $file) {
            if ($cursor !== null && $file <= $cursor) continue;
            $last = $file;
            if ((int)@filemtime($file) < $cutoff) {
                @unlink($file);
                if (str_ends_with($file, '.php') && function_exists('opcache_invalidate')) {
                    @opcache_invalidate($file, true);
                }
            }
            if (microtime(true) >= $deadline) { $done = false; break; }
        }

        if ($done) {
            if (is_file($stateFile)) @unlink($stateFile);
            return true;
        }
        self::ensureDir(dirname($stateFile));
        self::atomicWrite($stateFile, json_encode(['cursor' => $last]), false);
        return false;
    }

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
                    error_log('[FileDB::gcTrash] ' . $e->getMessage());
                }
            }
        }
    }

    // ---------- Произвольный JSON ----------

    public static function jsonRead(string $name): array
    {
        if (array_key_exists($name, self::$jsonLocal)) {
            return self::$jsonLocal[$name];
        }

        $file = self::path($name . '.json');
        $prefix = Cache::prefix() . ':json:' . $name;
        $key = Cache::fileKey($file, $prefix);
        if ($key !== null) {
            $cached = Cache::get($key);
            if (is_array($cached)) return self::$jsonLocal[$name] = $cached;
        }

        $raw = self::getRaw($file);
        $data = $raw === null ? [] : self::decodeJson($raw, $file);

        if ($key !== null && Cache::fileKey($file, $prefix) === $key) {
            Cache::set($key, $data);
        }
        return self::$jsonLocal[$name] = $data;
    }

    public static function mutate(string $name, callable $mutator, bool $sync = true, bool $force = false): mixed
    {
        $file = self::path($name . '.json');
        $prefix = Cache::prefix() . ':json:' . $name;
        $oldKey = Cache::fileKey($file, $prefix);

        self::acquireLock($file);
        $wrote = false;
        try {
            $raw = self::getRaw($file);
            $data = $raw === null ? [] : self::decodeJson($raw, $file);

            // Снимок до мутации (COW: копия бесплатна, пока мутор не пишет).
            $before = $data;
            $result = $mutator($data);

            // Нет изменений — не перезаписываем файл, не инвалидируем кэш и не
            // бампаем ContentVersion: убирает холостые записи и лишнюю
            // инвалидацию гостевого кэша (пересчёт статистики без дельт и т.п.).
            if (!$force && $data === $before) {
                return $result;
            }

            $json = self::encodeJson($data, $file, self::jsonFlags($name));
            self::atomicWrite($file, $json, $sync);
            $wrote = true;
            return $result;
        } finally {
            self::releaseLock($file);
            if ($wrote) {
                self::invalidate($file, $prefix, $oldKey);
                self::forgetLocalJson($name);
                if (self::affectsPublicJson($name)) ContentVersion::bump();
            }
        }
    }

    public static function jsonDelete(string $name): bool
    {
        $file = self::path($name . '.json');
        $prefix = Cache::prefix() . ':json:' . $name;
        $oldKey = Cache::fileKey($file, $prefix);
        $ok = self::deleteFile($name . '.json');
        self::invalidate($file, $prefix, $oldKey);
        self::forgetLocalJson($name);
        if ($ok && self::affectsPublicJson($name)) ContentVersion::bump();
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

    public static function recordCreate(string $dir, int $id, array $data): void
    {
        $name = $dir . '/' . $id;
        $file = self::path($name . '.json');
        $prefix = Cache::prefix() . ':json:' . $name;
        $oldKey = Cache::fileKey($file, $prefix);

        self::acquireLock($file);
        try {
            clearstatcache(true, $file);
            if (is_file($file)) {
                throw new \RuntimeException('Запись уже существует — перезапись запрещена: ' . $file);
            }
            $json = self::encodeJson($data, $file, self::jsonFlags($name));
            self::atomicWrite($file, $json);
        } finally {
            self::releaseLock($file);
            self::invalidate($file, $prefix, $oldKey);
            self::forgetLocalJson($name);
            if (self::affectsPublicJson($name)) ContentVersion::bump();
        }
    }

    public static function recordDelete(string $dir, int $id): bool
    {
        return self::jsonDelete($dir . '/' . $id);
    }

    // ---------- Append-only журналы ----------

    /** @return array<int, array> карта id => строка */
    private static function parseLogMap(string $raw, string $file): array
    {
        $rows = [];
        foreach (explode("\n", $raw) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $row = json_decode($line, true);
            if (!is_array($row) || !isset($row['id'])) {
                self::preserveCorrupt($file, $raw);
                throw new \RuntimeException('Повреждена строка журнала (данные сохранены): ' . $file);
            }
            $id = (int)$row['id'];
            if (!empty($row['deleted'])) { unset($rows[$id]); continue; }
            $rows[$id] = $row;
        }
        return $rows;
    }

    private static function parseLog(string $raw, string $file): array
    {
        return array_values(self::parseLogMap($raw, $file));
    }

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

        if (str_ends_with($tail, "\n")) return true;

        $pos = strrpos($tail, "\n");
        if ($pos === false && $size > $chunk) {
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

            clearstatcache(true, $file);
            if ((int)@filesize($file) > self::LOG_COMPACT_BYTES) {
                self::scheduleCompact($name);
            }
        } finally {
            self::releaseLock($file);
            self::invalidate($file, $prefix, $oldKey);
            self::forgetLocalLog($name);
            if (self::affectsPublicJson($name)) ContentVersion::bump();
        }
    }

    private static function scheduleCompact(string $name): void
    {
        // Очередь тоже компактируется: выполненные задачи — tombstone-строки,
        // compactLog оставляет только живые (pending/retryable). Иначе журнал
        // растёт навсегда и pending() перечитывает всю историю каждые 30 с.
        $marker = 'queue/compact_' . sha1($name) . '.json';
        $markerFile = self::path($marker);
        clearstatcache(true, $markerFile);

        if (is_file($markerFile) && (int)@filemtime($markerFile) >= time() - self::COMPACT_MARKER_TTL) {
            return;
        }
        if (is_file($markerFile)) {
            @unlink($markerFile);
        }

        try {
            self::putNew($marker, '{"queued_at":' . time() . '}');
        } catch (\RuntimeException $e) {
            return;
        }

        Queue::enqueue('log.compact', ['name' => $name]);
    }

    public static function logRead(string $name): array
    {
        if (array_key_exists($name, self::$logLocal)) {
            return self::$logLocal[$name];
        }

        $file = self::path($name . '.jsonl');
        $h = @fopen($file, 'rb');
        if ($h === false) {
            clearstatcache(true, $file);
            if (!is_file($file)) return self::$logLocal[$name] = [];
            throw new \RuntimeException('Не удалось прочитать журнал: ' . $file);
        }

        try {
            $st = fstat($h);
            $inode = (int)$st['ino'];
            $size = (int)$st['size'];

            $baseKey = Cache::prefix() . ':logbase:' . $name . ':' . $inode;
            $base = Cache::get($baseKey);

            $map = [];
            $offset = 0;
            $fromBase = false;
            if (is_array($base)) {
                $bs = (int)($base['size'] ?? 0);
                $br = $base['rows'] ?? [];
                if ($bs === 0 && $size === 0 && is_array($br)) {
                    $fromBase = true; // пустой журнал уже закэширован
                } elseif ($bs > 0 && $bs <= $size && is_array($br)) {
                    fseek($h, $bs - 1);
                    if (fread($h, 1) === "\n") {
                        $map = $br;
                        $offset = $bs;
                        $fromBase = true;
                    }
                }
            }

            $parsedNew = false;
            if ($offset < $size) {
                fseek($h, $offset);
                $tail = (string)fread($h, $size - $offset);
                $lastNl = strrpos($tail, "\n");
                if ($lastNl !== false) {
                    $complete = substr($tail, 0, $lastNl + 1);
                    $offset += $lastNl + 1;
                    foreach (explode("\n", $complete) as $line) {
                        $line = trim($line);
                        if ($line === '') continue;
                        $row = json_decode($line, true);
                        if (!is_array($row) || !isset($row['id'])) {
                            self::preserveCorrupt($file, $tail);
                            throw new \RuntimeException('Повреждена строка журнала (данные сохранены): ' . $file);
                        }
                        $id = (int)$row['id'];
                        if (!empty($row['deleted'])) { unset($map[$id]); continue; }
                        $map[$id] = $row;
                    }
                    $parsedNew = true;
                }
            }

            // Base пишем только когда он реально изменился. Раньше холостой
            // Cache::set на КАЖДОЕ чтение журнала перезаписывал весь кэш-шард
            // (сотни КБ чужих данных под flock) — главная write-amplification:
            // просмотр темы/ленты тянул за собой десятки перезаписей шардов.
            if (!$fromBase || $parsedNew) {
                Cache::set($baseKey, ['size' => $offset, 'rows' => $map]);
            }
            return self::$logLocal[$name] = array_values($map);
        } finally {
            fclose($h);
        }
    }

    public static function logSorted(string $name, ?callable $comparator, string $sortTag): array
    {
        $file = self::path($name . '.jsonl');
        $version = Cache::fileVersion($file);
        if ($version === null) return [];

        $key = Cache::prefix() . ':logsorted:' . $name . ':' . $sortTag . ':' . $version;
        $cached = Cache::get($key);
        if (is_array($cached)) return $cached;

        $rows = self::logRead($name);
        if ($comparator !== null) usort($rows, $comparator);
        Cache::set($key, $rows);
        return $rows;
    }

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

        $rows = self::logSorted($name, $comparator, $sortTag);
        $result = Paginator::paginate($rows, $page);
        Cache::set($key, $result);
        return $result;
    }

    public static function compactLog(string $name): void
    {
        if (trim($name) === '') return;
        $file = self::path($name . '.jsonl');
        $marker = 'queue/compact_' . sha1($name) . '.json';

        self::acquireLock($file);
        try {
            clearstatcache(true, $file);
            if (is_file($file)) {
                $rows = self::parseLog((string)self::getRaw($file), $file);
                $compact = '';
                foreach ($rows as $row) {
                    $compact .= self::encodeJson($row, $file, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                }
                self::atomicWrite($file, $compact);
            }
        } finally {
            self::releaseLock($file);
            self::invalidate($file, Cache::prefix() . ':log:' . $name, null);
            self::forgetLocalLog($name);
            self::deleteFile($marker);
        }
    }

    public static function logDelete(string $name): bool
    {
        $file = self::path($name . '.jsonl');
        $prefix = Cache::prefix() . ':log:' . $name;
        $oldKey = Cache::fileKey($file, $prefix);
        $ok = self::deleteFile($name . '.jsonl');
        self::invalidate($file, $prefix, $oldKey);
        self::forgetLocalLog($name);
        if ($ok && self::affectsPublicJson($name)) ContentVersion::bump();
        return $ok;
    }
}