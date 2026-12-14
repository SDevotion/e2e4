<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\Settings;

/**
 * Снапшот хранилища (tar.gz). Запуск из cron / вручную из админки.
 * v4: настройки в админке («Обслуживание → Резервное копирование»): включение,
 * период, число копий и состав данных. Состав фильтруется в files() по
 * Settings::backup()['include']; операционные данные не бэкапятся никогда.
 * v3.5: phar.readonly fallback — чистый PHP tar (USTAR) + gzopen. Best effort.
 */
final class Backup
{
    public static function maybeRun(bool $force = false): void
    {
        $s = Settings::backup();
        if (!$s['enabled']) return;
        if (!$force && random_int(1, 200) !== 1) return;
        $period = (int)$s['period_hours'] * 3600;
        $dir = BASE_PATH . '/backups';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return;
        self::protect($dir);
        if (self::lastTime($dir) > time() - $period) return;
        $fh = @fopen($dir . '/.lock', 'c+');
        if ($fh === false) return;
        if (!@flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return; }
        try {
            if (self::lastTime($dir) > time() - $period) return;
            self::create($dir);
            self::prune($dir, (int)$s['keep']);
        } catch (\Throwable $e) {
            error_log('[Backup] не удалось создать снапшот: ' . $e->getMessage());
        } finally {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }
    }

    /** Ручной запуск из админки: игнорирует enabled/период; состав и копии — из настроек. */
    public static function runNow(): array
    {
        $s = Settings::backup();
        $dir = BASE_PATH . '/backups';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => 'Не удалось создать каталог backups.'];
        }
        self::protect($dir);
        $fh = @fopen($dir . '/.lock', 'c+');
        if ($fh === false) return ['ok' => false, 'error' => 'Не открыть блокировку бэкапа.'];
        if (!@flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return ['ok' => false, 'error' => 'Бэкап уже выполняется — попробуйте позже.']; }
        try {
            self::create($dir);
            self::prune($dir, (int)$s['keep']);
            return ['ok' => true];
        } catch (\Throwable $e) {
            error_log('[Backup] runNow: ' . $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage()];
        } finally {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }
    }

    public static function lastTime(string $dir): int
    {
        $newest = 0;
        foreach (glob($dir . '/storage_*.tar.gz') ?: [] as $f) $newest = max($newest, (int)@filemtime($f));
        return $newest;
    }

    private static function create(string $dir): void
    {
        $stamp = date('Ymd_His');
        $pharOk = class_exists(\PharData::class) && !filter_var(ini_get('phar.readonly'), FILTER_VALIDATE_BOOL);
        if ($pharOk) { self::createPhar($dir, $stamp); return; }
        if (function_exists('gzopen')) { self::createTarGz($dir, $stamp); return; }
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
            @unlink($tar); @unlink($tar . '.gz');
            throw $e;
        }
    }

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
                if ($pad > 0 && gzwrite($gz, str_repeat("\0", $pad)) === false) throw new \RuntimeException('gzwrite pad: ' . $rel);
            }
            gzwrite($gz, str_repeat("\0", 1024));
        } catch (\Throwable $e) {
            gzclose($gz); @unlink($dest);
            throw $e;
        }
        gzclose($gz);
    }

    private static function tarHeader(string $name, string $prefix, int $size, int $mtime): string
    {
        $header = pack('a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155',
            $name, sprintf('%07o', 0644), sprintf('%07o', 0), sprintf('%07o', 0),
            sprintf('%011o', $size), sprintf('%011o', $mtime), '        ', '0', '', 'ustar', '00', '', '',
            sprintf('%07o', 0), sprintf('%07o', 0), $prefix);
        $header .= str_repeat("\0", 12);
        $sum = 0;
        for ($i = 0; $i < 512; $i++) $sum += ord($header[$i]);
        return substr_replace($header, sprintf('%06o', $sum) . "\0 ", 148, 8);
    }

    private static function splitName(string $rel): array
    {
        if (strlen($rel) <= 100) return [$rel, ''];
        $cut = strrpos(substr($rel, 0, 100), '/');
        if ($cut === false) return [substr($rel, 0, 100), ''];
        return [substr($rel, $cut + 1), substr($rel, 0, $cut)];
    }

    /** Категория данных файла (фильтр состава). null — операционные/неизвестные, не бэкапим. */
    private static function categoryOf(string $rel): ?string
    {
        if (str_starts_with($rel, 'cache/') || str_starts_with($rel, 'queue') || str_starts_with($rel, 'cron/')
            || str_starts_with($rel, 'ratelimit/') || str_starts_with($rel, 'locks/')) return null;
        if (str_ends_with($rel, '.tmp') || str_ends_with($rel, '.lock')) return null;
        if ($rel === 'installed.lock' || $rel === 'migrated.lock' || $rel === 'initial-admin.txt'
            || str_starts_with($rel, 'content_version') || str_starts_with($rel, 'boot_')) return null;
        if (str_starts_with($rel, 'topics/') || str_starts_with($rel, 'posts/') || str_starts_with($rel, 'polls/')) return 'content';
        if (str_starts_with($rel, 'attachments/')) return 'attachments';
        if (str_starts_with($rel, 'users/') || str_starts_with($rel, 'roles')) return 'users';
        if (str_starts_with($rel, 'settings/')) return 'settings';
        if (str_starts_with($rel, 'revisions/')) return 'revisions';
        if (str_starts_with($rel, 'trash/')) return 'trash';
        if (str_starts_with($rel, 'moderation')) return 'moderation';
        if (str_starts_with($rel, 'reports')) return 'reports';
        if (str_starts_with($rel, 'reads/') || str_starts_with($rel, 'views/') || str_starts_with($rel, 'stats')) return 'service';
        return null;
    }

    /** @return \Iterator<\SplFileInfo> */
    private static function files(): \Iterator
    {
        $include = Settings::backup()['include'];
        return new \CallbackFilterIterator(
            new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(STORAGE_PATH, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            ),
            static function (\SplFileInfo $current) use ($include): bool {
                if (!$current->isFile()) return false;
                $rel = substr($current->getPathname(), strlen(STORAGE_PATH) + 1);
                $cat = self::categoryOf($rel);
                return $cat !== null && !empty($include[$cat]);
            }
        );
    }

    private static function prune(string $dir, int $keep): void
    {
        $files = glob($dir . '/storage_*.tar.gz') ?: [];
        usort($files, static fn (string $a, string $b): int => (int)@filemtime($b) <=> (int)@filemtime($a));
        foreach (array_slice($files, max(1, $keep)) as $old) @unlink($old);
    }

    private static function protect(string $dir): void
    {
        if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', Installer::denyRules());
    }
}