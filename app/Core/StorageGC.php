<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Уборка осиротевших lock-сайдкаров.
 * v3: запускается из cron ($force=true); вероятностный триггер из запросов убран.
 * v5.1: убирает и устаревшие сайдкары файлов, переведённых в пул блокировок
 * (reads/views/ratelimit, users/{id}, posts/meta_{id}) — после обновления кода.
 * v5.2: вложения (attachments/ записи, журналы и бинарники files/) переведены
 * в пул; сайдкары бинарников не имеют «данного» суффикса и обрабатываются отдельно.
 * v5.3 (этап 5E-3c): разовая вычистка legacy-кэша — кэш переехал в таблицу cache
 * (5D), файловые шарды cache/* не читаются; каталог удаляется один раз под маркером.
 * v5.4: мьютексы сущностей (topics/{id}.json.lock, scheduled/{id}.json.lock)
 * живут без файла данных и не вычищаются как сироты — замок живой, путь прежний.
 * v6.2 (perf, F3): замки рендера micro-cache (locks/http_*.lock) версионно-
 * независимы и убираются отдельным детерминированным проходом gcHttpLocks():
 * glob по каталогу locks/ (не зависит от курсора/бюджета инкрементального обхода),
 * собственный короткий TTL (замок рендера живёт секунды), сброс stat-кэша перед
 * чтением mtime и flock-гард от удаления удерживаемого замка. Пул locks/ и
 * мьютексы сущностей этим проходом не трогаются.
 */
final class StorageGC
{
    private const SIDE_TTL = 7 * 86400;
    /** Замок рендера живёт секунды (guard ждёт до 2 с); час без касания — брошенный. */
    private const HTTP_LOCK_TTL = 3600;
    private const PROBABILITY = 500;
    private const DATA_SUFFIXES = ['.json', '.jsonl', '.md', '.html'];

    public static function run(bool $force = false): void
    {
        if (!$force && random_int(1, self::PROBABILITY) !== 1) return;

        // Разовая вычистка legacy-кэша (этап 5E-3c): кэш переехал в таблицу cache
        // (5D), файловые шарды больше не читаются и в бэкап не попадают. Данные
        // восстановимые — удаляем каталог один раз под маркером, дальше уборка
        // идёт обычным путём. Маркер ставим даже при ошибке удаления: кэш не
        // критичен, повторные попытки каждые 15 минут не нужны.
        if (Db::metaGet('legacy_cache_cleaned') === null) {
            try {
                Files::deleteDir('cache');
            } catch (\Throwable $e) {
                error_log('[StorageGC] legacy cache: ' . $e->getMessage());
            }
            Db::metaSet('legacy_cache_cleaned', (string)time());
        }

        // Замки рендера micro-cache — отдельным детерминированным проходом.
        self::gcHttpLocks();

        $cutoff = time() - self::SIDE_TTL;
        $suffixes = self::DATA_SUFFIXES;

        // Инкрементально (#1): обход с курсором и бюджетом, не полный скан за раз.
        Files::walkIncremental('cron/gc_side_state', static function (string $lockPath) use ($cutoff, $suffixes): void {
            $name = basename($lockPath);
            if (!str_ends_with($name, '.lock')) return;
            if ($name === 'installed.lock' || $name === 'migrated.lock') return;
            if (str_starts_with($name, 'boot_')) return;

            // Мьютексы сущностей живы и без файла данных (темы/отложенные — в БД):
            // контроллеры берут topics/{id}.json.lock и scheduled/{id}.json.lock
            // вокруг файловых частей операций. Это не осиротевшие сайдкары —
            // не трогаем, как и пул locks/.
            if (preg_match('#/(topics|scheduled)/\d+\.json\.lock$#', $lockPath) === 1) return;

            $dataPath = substr($lockPath, 0, -5);
            $isDataSidecar = false;
            foreach ($suffixes as $suffix) {
                if (str_ends_with($dataPath, $suffix)) { $isDataSidecar = true; break; }
            }
            // Сайдкары бинарников вложений (attachments/files/{id}.ext) не несут
            // «данного» суффикса (.json/.jsonl/.md/.html), но тоже подлежат уборке.
            if (!$isDataSidecar && str_starts_with($dataPath, STORAGE_PATH . '/attachments/files/')) {
                $isDataSidecar = true;
            }
            if (!$isDataSidecar) return;

            if ((int)@filemtime($lockPath) >= $cutoff) return;
            clearstatcache(true, $dataPath);
            // Живой сайдкар непooled-файла ещё используется — оставляем.
            // Осиротевший (данные удалены) или устаревший (файл переведён в пул
            // блокировок) сайдкар — убираем. TTL 7 суток + flock-гард дают grace
            // на случай долгоживущих процессов старой версии при обновлении.
            if (is_file($dataPath) && !Files::isPooledLock($dataPath)) return;

            $fh = @fopen($lockPath, 'c+');
            if ($fh === false) return;
            if (!@flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return; }
            @flock($fh, LOCK_UN);
            fclose($fh);
            @unlink($lockPath);
        });
    }

    /**
     * Протухшие замки рендера micro-cache (locks/http_*.lock).
     *
     * Детерминированный проход glob по каталогу locks/ — в отличие от
     * инкрементального обхода сайдкаров он всегда завершается за один вызов и не
     * зависит от курсора/бюджета. Каталог http-локов ограничен (имя не зависит
     * от версии контента, F3), поэтому glob дешёвый.
     *
     * Перед чтением mtime сбрасывается stat-кэш: иначе после touch() в том же
     * процессе PHP мог бы отдать закэшированное «свежее» время, и протухший замок
     * не удалился бы. flock-гард не даёт убрать замок, который прямо сейчас
     * удерживает рендерящий процесс. Пул (locks/{xx}.lock) и свежие замки целы.
     */
    private static function gcHttpLocks(): void
    {
        $dir = STORAGE_PATH . '/locks';
        if (!is_dir($dir)) return;

        $cutoff = time() - self::HTTP_LOCK_TTL;
        foreach (glob($dir . '/http_*.lock') ?: [] as $lockPath) {
            clearstatcache(true, $lockPath);
            if ((int)@filemtime($lockPath) >= $cutoff) continue;

            $fh = @fopen($lockPath, 'c+');
            if ($fh === false) continue;
            if (!@flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); continue; }
            @flock($fh, LOCK_UN);
            fclose($fh);
            @unlink($lockPath);
        }
    }
}