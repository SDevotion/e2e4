<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Ежедневный снапшот хранилища (tar.gz), хранение 7 копий. Запуск из cron.
 *
 * v3.5: проверка phar.readonly; если phar недоступен/readonly — зависимост-free
 * fallback: чистый PHP tar (USTAR) + gzopen (без phar и без exec). Исключаем
 * cache/ и trash/ (восстановимые/удалённые данные), *.tmp/*.lock.
 * Бэкап — best effort: при сбое error_log, форум продолжает работать.
 */
final class Backup
{
    private const KEEP = 7;
    private const PERIOD = 86400;

    public static function maybeRun(bool $force = false): void
    {
        if (!$force && random_int(1, 200) !== 1) return;

        $dir = BASE_PATH . '/backups';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return;
        self::protect($dir);

        if (self::lastTime($dir) > time() - self::PERIOD) return;

        $fh = @fopen($dir . '/.lock', 'c+');
        if ($fh === false) return;
        if (!@flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return; }

        try {
            if (self::lastTime($dir) > time() - self::PERIOD) return;
            self::create($dir);
            self::prune($dir);
        } catch (\Throwable $e) {
            error_log('[Backup] не удалось создать снапшот: ' . $e->getMessage());
        } finally {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }
    }

    public static function lastTime(string $dir): int
    {
        $newest = 0;
        foreach (glob($dir . '/storage_*.tar.gz') ?: [] as $f) {
            $newest = max($newest, (int)@filemtime($f));
        }
        return $newest;
    }

    private static function create(string $dir): void
    {
        $stamp = date('Ymd_His');
        $pharOk = class_exists(\PharData::class)
            && !filter_var(ini_get('phar.readonly'), FILTER_VALIDATE_BOOL);

        if ($pharOk) {
            self::createPhar($dir, $stamp);
            return;
        }
        if (function_exists('gzopen')) {
            self::createTarGz($dir, $stamp);
            return;
        }
        error_log('[Backup] нет ни phar (readonly), ни zlib — снапшоты отключены');
    }

    private static function createPhar(string $dir, string $stamp): void
    {
        $tar = $dir . '/storage_' . $stamp . '.tar';
        try {
            $phar = new \PharData($tar);
            $phar->buildFromIterator(self::files(), STORAGE_PATH);
            $phar->compress(\Phar::GZ);
            unset($phar);
            @unlink($tar);
        } catch (\Throwable $e) {
            @unlink($tar);
            @unlink($tar . '.gz');
            throw $e;
        }
    }

    /** Чистый PHP tar+gz (без phar/exec). */
    private static function createTarGz(string $dir, string $stamp): void
    {
        $dest = $dir . '/storage_' . $stamp . '.tar.gz';
        $gz = @gzopen($dest, 'wb9');
        if ($gz === false) throw new \RuntimeException('Не открыть ' . $dest);

        try {
            foreach (self::files() as $file) {
                $path = $file->getPathname();
                $rel = substr($path, strlen(STORAGE_PATH) + 1);
                $size = (int)$file->getSize();
                $mtime = (int)$file->getMTime();

                [$name, $prefix] = self::splitName($rel);
                $header = self::tarHeader($name, $prefix, $size, $mtime);
                if (gzwrite($gz, $header) === false) throw new \RuntimeException('gzwrite header: ' . $rel);

                $h = @fopen($path, 'rb');
                if ($h === false) throw new \RuntimeException('Не открыть ' . $path);
                $written = 0;
                while (!feof($h)) {
                    $chunk = fread($h, 65536);
                    if ($chunk === false) break;
                    if ($chunk === '') continue;
                    if (gzwrite($gz, $chunk) === false) throw new \RuntimeException('gzwrite data: ' . $rel);
                    $written += strlen($chunk);
                }
                fclose($h);
                if ($written !== $size) throw new \RuntimeException('Размер изменился при чтении: ' . $rel);

                $pad = (512 - ($size % 512)) % 512;
                if ($pad > 0 && gzwrite($gz, str_repeat("\0", $pad)) === false) {
                    throw new \RuntimeException('gzwrite pad: ' . $rel);
                }
            }
            // два нулевых блока — конец архива
            gzwrite($gz, str_repeat("\0", 1024));
        } catch (\Throwable $e) {
            gzclose($gz);
            @unlink($dest);
            throw $e;
        }
        gzclose($gz);
    }

    private static function tarHeader(string $name, string $prefix, int $size, int $mtime): string
    {
        $header = pack(
            'a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155',
            $name,
            sprintf('%07o', 0644),
            sprintf('%07o', 0),
            sprintf('%07o', 0),
            sprintf('%011o', $size),
            sprintf('%011o', $mtime),
            '        ', // checksum placeholder (8 пробелов)
            '0',
            '',
            'ustar',
            '00',
            '',
            '',
            sprintf('%07o', 0),
            sprintf('%07o', 0),
            $prefix
        );
        $header .= str_repeat("\0", 12); // до 512 байт

        $sum = 0;
        for ($i = 0; $i < 512; $i++) $sum += ord($header[$i]);
        return substr_replace($header, sprintf('%06o', $sum) . "\0 ", 148, 8);
    }

    /** @return array{0:string,1:string} name/prefix для USTAR */
    private static function splitName(string $rel): array
    {
        if (strlen($rel) <= 100) return [$rel, ''];
        $cut = strrpos(substr($rel, 0, 100), '/');
        if ($cut === false) return [substr($rel, 0, 100), ''];
        return [substr($rel, $cut + 1), substr($rel, 0, $cut)];
    }

    /** @return \Iterator<\SplFileInfo> */
    private static function files(): \Iterator
    {
        return new \CallbackFilterIterator(
            new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(STORAGE_PATH, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            ),
            static function (\SplFileInfo $current): bool {
                $path = $current->getPathname();
                if (str_contains($path, STORAGE_PATH . '/cache/')) return false;
                if (str_contains($path, STORAGE_PATH . '/trash/')) return false;
                if (str_ends_with($path, '.tmp') || str_ends_with($path, '.lock')) return false;
                return $current->isFile();
            }
        );
    }

    private static function prune(string $dir): void
    {
        $files = glob($dir . '/storage_*.tar.gz') ?: [];
        usort($files, static fn (string $a, string $b): int => (int)@filemtime($b) <=> (int)@filemtime($a));
        foreach (array_slice($files, self::KEEP) as $old) {
            @unlink($old);
        }
    }

    private static function protect(string $dir): void
    {
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', Installer::denyRules());
        }
    }
}