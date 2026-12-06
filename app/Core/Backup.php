<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Ежедневный снапшот хранилища (tar.gz), хранение последних 7 копий.
 * Запускается вероятностно из Installer::run(), не чаще раза в сутки,
 * под неблокирующей блокировкой (конкурентные запросы просто пропускают).
 *
 * Каталоги cache/ и временные/lock-файлы в снапшот не попадают.
 * Бэкап — best effort: при сбое пишется error_log, форум продолжает работать.
 *
 * Требуется расширение phar (PharData). На хостингах без phar снапшоты
 * не создаются — о чём сообщает error_log; это не влияет на работу форума.
 *
 * ВАЖНО: каталог backups/ закрыт .htaccess (Apache) и правилом корневого
 * .htaccess. На nginx необходима ручная настройка запрета отдачи backups/.
 */
final class Backup
{
    private const KEEP = 7;
    private const PERIOD = 86400; // не чаще раза в сутки

    public static function maybeRun(): void
    {
        if (random_int(1, 200) !== 1) return;
        if (!class_exists(\PharData::class)) {
            error_log('[Backup] расширение phar недоступно — снапшоты отключены');
            return;
        }

        $dir = BASE_PATH . '/backups';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return;
        self::protect($dir);

        if (self::lastTime($dir) > time() - self::PERIOD) return;

        $fh = @fopen($dir . '/.lock', 'c+');
        if ($fh === false) return;
        if (!@flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return; }

        try {
            if (self::lastTime($dir) > time() - self::PERIOD) return; // повторная проверка под блокировкой
            self::create($dir);
            self::prune($dir);
        } catch (\Throwable $e) {
            error_log('[Backup] не удалось создать снапшот: ' . $e->getMessage());
        } finally {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }
    }

    private static function lastTime(string $dir): int
    {
        $newest = 0;
        foreach (glob($dir . '/storage_*.tar.gz') ?: [] as $f) {
            $newest = max($newest, (int)@filemtime($f));
        }
        return $newest;
    }

    private static function create(string $dir): void
    {
        $tar = $dir . '/storage_' . date('Ymd_His') . '.tar';
        try {
            $phar = new \PharData($tar);

            $iterator = new \CallbackFilterIterator(
                new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator(STORAGE_PATH, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::SELF_FIRST
                ),
                static function (\SplFileInfo $current): bool {
                    $path = $current->getPathname();
                    if (str_contains($path, STORAGE_PATH . '/cache/')) return false;
                    if (str_ends_with($path, '.tmp') || str_ends_with($path, '.lock')) return false;
                    return $current->isFile();
                }
            );

            $phar->buildFromIterator($iterator, STORAGE_PATH);
            $phar->compress(\Phar::GZ);
            unset($phar);
            @unlink($tar); // оставляем только .tar.gz
        } catch (\Throwable $e) {
            @unlink($tar);
            @unlink($tar . '.gz');
            throw $e;
        }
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