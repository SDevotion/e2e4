<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Уборка осиротевших файлов блокировок (*.lock-сайдкаров) по всему хранилищу.
 *
 * Сайдкар создаётся на каждый файл данных (например, users/1.json.lock,
 * ratelimit/<sha1>.json.lock). При удалении данных сайдкар НАМЕРЕННО не удаляется
 * в момент удаления — классический гоночный паттерн: файл блокировки не разлинковывается,
 * пока на него могут ждать другие процессы. Поэтому осиротевшие сайдкары убираются здесь:
 * вероятностно, только старше 7 дней, только если соответствующего файла данных
 * больше нет и блокировка свободно берётся (никто не держит и не ждёт).
 *
 * Решает накопление сайдкаров, в т.ч. в каталоге ratelimit/ (неограниченное число
 * IP×действие) — главный источник роста числа inode.
 *
 * Маркеры установки/миграций (installed.lock, migrated.lock) исключены явно.
 */
final class StorageGC
{
    private const SIDE_TTL = 7 * 86400;
    private const PROBABILITY = 500; // 1/500 запросов

    /** Сайдкары имеют смысл только для этих типов данных */
    private const DATA_SUFFIXES = ['.json', '.jsonl', '.md', '.html'];

    public static function run(): void
    {
        if (random_int(1, self::PROBABILITY) !== 1) return;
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

            // Явная защита маркеров установки и миграций
            if ($name === 'installed.lock' || $name === 'migrated.lock') continue;

            $lockPath = $item->getPathname();
            $dataPath = substr($lockPath, 0, -5); // убираем суффикс '.lock'

            // чистим только сайдкары файлов данных известных типов
            $isDataSidecar = false;
            foreach (self::DATA_SUFFIXES as $suffix) {
                if (str_ends_with($dataPath, $suffix)) { $isDataSidecar = true; break; }
            }
            if (!$isDataSidecar) continue;

            if ((int)@filemtime($lockPath) >= $cutoff) continue; // молодой — не трогаем
            clearstatcache(true, $dataPath);
            if (is_file($dataPath)) continue; // данные на месте — сайдкар живой

            // Удаляем только если блокировку никто не держит
            $fh = @fopen($lockPath, 'c+');
            if ($fh === false) continue;
            if (!@flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); continue; }
            @flock($fh, LOCK_UN);
            fclose($fh);
            @unlink($lockPath);
        }
    }
}