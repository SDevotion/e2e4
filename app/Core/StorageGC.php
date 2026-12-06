<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Уборка осиротевших lock-сайдкаров.
 * v3: запускается из cron ($force=true); вероятностный триггер из запросов убран.
 */
final class StorageGC
{
    private const SIDE_TTL = 7 * 86400;
    private const PROBABILITY = 500;
    private const DATA_SUFFIXES = ['.json', '.jsonl', '.md', '.html'];

    public static function run(bool $force = false): void
    {
        if (!$force && random_int(1, self::PROBABILITY) !== 1) return;
        $root = realpath(STORAGE_PATH);
        if ($root === false || !is_dir($root)) return;

        $cutoff = time() - self::SIDE_TTL;
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            if (!$item->isFile() || $item->isLink()) continue;
            $name = $item->getFilename();
            if (!str_ends_with($name, '.lock')) continue;
            if ($name === 'installed.lock' || $name === 'migrated.lock') continue;
            if (str_starts_with($name, 'boot_')) continue;

            $lockPath = $item->getPathname();
            $dataPath = substr($lockPath, 0, -5);

            $isDataSidecar = false;
            foreach (self::DATA_SUFFIXES as $suffix) {
                if (str_ends_with($dataPath, $suffix)) { $isDataSidecar = true; break; }
            }
            if (!$isDataSidecar) continue;

            if ((int)@filemtime($lockPath) >= $cutoff) continue;
            clearstatcache(true, $dataPath);
            if (is_file($dataPath)) continue;

            $fh = @fopen($lockPath, 'c+');
            if ($fh === false) continue;
            if (!@flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); continue; }
            @flock($fh, LOCK_UN);
            fclose($fh);
            @unlink($lockPath);
        }
    }
}