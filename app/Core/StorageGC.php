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
 */
final class StorageGC
{
    private const SIDE_TTL = 7 * 86400;
    private const PROBABILITY = 500;
    private const DATA_SUFFIXES = ['.json', '.jsonl', '.md', '.html'];

    public static function run(bool $force = false): void
    {
        if (!$force && random_int(1, self::PROBABILITY) !== 1) return;
        $cutoff = time() - self::SIDE_TTL;
        $suffixes = self::DATA_SUFFIXES;

        // Инкрементально (#1): обход с курсором и бюджетом, не полный скан за раз.
        FileDB::walkIncremental('cron/gc_side_state', static function (string $lockPath) use ($cutoff, $suffixes): void {
            $name = basename($lockPath);
            if (!str_ends_with($name, '.lock')) return;
            if ($name === 'installed.lock' || $name === 'migrated.lock') return;
            if (str_starts_with($name, 'boot_')) return;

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
            if (is_file($dataPath) && !FileDB::isPooledLock($dataPath)) return;

            $fh = @fopen($lockPath, 'c+');
            if ($fh === false) return;
            if (!@flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return; }
            @flock($fh, LOCK_UN);
            fclose($fh);
            @unlink($lockPath);
        });
    }
}