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
 * (5D), файловые шарды не читаются; каталог удаляется один раз под маркером.
 * v5.4: мьютексы сущностей (topics/{id}.json.lock, scheduled/{id}.json.lock)
 * живут без файла данных и не вычищаются как сироты — замок живой, путь прежний.
 *
 * v6.3: проход gcHttpLocks() УДАЛЁН. Замки рендера переведены в пул на 256 слотов
 * (locks/http_{xx}.lock) — число файлов константно, уборка им не нужна. Заодно
 * исчезает гонка: между проверкой flock и unlink другой процесс мог открыть и
 * залочить тот же inode, а после удаления третий создавал новый inode по тому же
 * пути — и два процесса считали бы, что держат один замок. Пул, замки фоновых
 * задач (cron_queue, cron_maintenance, cron_dedup, worker, sched_N) и мьютексы
 * сущностей не удаляются.
 *
 * ВНИМАНИЕ к правкам этого docblock: не писать здесь glob вида «имя_*\путь» —
 * последовательность звёздочка-слэш закрывает блочный комментарий, и остаток
 * строки становится кодом (ParseError «Unmatched ')'»).
 *
 * Курсор обхода сайдкаров — строка в meta (Files::walkIncremental), файла
 * cron/gc_side_state больше нет.
 */
final class StorageGC
{
    private const SIDE_TTL = 7 * 86400;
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

        $cutoff = time() - self::SIDE_TTL;
        $suffixes = self::DATA_SUFFIXES;

        // Инкрементально (#1): обход с курсором и бюджетом, не полный скан за раз.
        Files::walkIncremental('cron/gc_side_state', static function (string $lockPath) use ($cutoff, $suffixes): void {
            $name = basename($lockPath);
            if (!str_ends_with($name, '.lock')) return;
            if ($name === 'installed.lock' || $name === 'migrated.lock') return;
            if (str_starts_with($name, 'boot_')) return;

            // Мьютексы сущностей живы и без файла данных (темы/отложенные — в БД):
            // вокруг файловых частей удаления берутся topics/{id}.json.lock и
            // scheduled/{id}.json.lock. Это не осиротевшие сайдкары — не трогаем,
            // как и пул locks/.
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
}