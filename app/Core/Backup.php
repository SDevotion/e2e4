<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\Settings;

/**
 * Снапшот хранилища (tar.gz). Запуск из cron / вручную из админки.
 * v4: настройки состава/периода/копий из админки; операционные данные не бэкапятся.
 * v3.5: phar.readonly fallback — чистый PHP tar (USTAR) + gzopen.
 *
 * Этапы 0…5D: живой файл БД не копируется в обход — в копию добавляется
 * консистентный снапшот VACUUM INTO (запись 'database.sqlite'). Снапшот БД
 * неделим: включается, если включена ХОТЯ БЫ ОДНА категория, чьи данные живут
 * в БД (DB_CATEGORIES). После 5E-3c это ВСЕ категории: файловые ветки ловят
 * только legacy-.bak и бинарники вложений, метаданные/строки — в снапшоте БД.
 *
 * v4.1: имя архива уникально (суффикс); runNow() возвращает путь созданного
 * файла — вызывающий читает именно его, без угадывания «самого свежего».
 *
 * v4.2: гонка с уборкой (Blobs::sweep, StorageGC) больше не роняет весь архив:
 * файл, исчезнувший ДО записи tar-заголовка, пропускается с отметкой в журнал.
 * Исчезновение посреди чтения (заголовок уже записан) по-прежнему abort —
 * дописать недостающие байты нулями значило бы битый контент внутри валидного
 * tar. Phar-путь (buildFromIterator) остаётся строгим: пропуск внутри него
 * невозможен без сборки списка вручную; на shared-хостинге обычно работает
 * gz-путь (phar.readonly=1).
 */
final class Backup
{
    /** Категории, чьи данные уже (полностью или частично) переехали в SQLite. */
    private const DB_CATEGORIES = ['settings', 'users', 'content', 'service', 'revisions', 'attachments', 'reactions', 'trash', 'moderation', 'reports'];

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

    /** Ручной запуск: игнорирует enabled/период. Возвращает путь созданного файла. */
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
            $file = self::create($dir);
            self::prune($dir, (int)$s['keep']);
            return ['ok' => true, 'file' => $file];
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

    /** Создаёт снапшот и возвращает путь к готовому .tar.gz. */
    private static function create(string $dir): string
    {
        $stamp = date('Ymd_His') . '_' . bin2hex(random_bytes(3));
        $snap = self::dbSnapshot();
        try {
            $pharOk = class_exists(\PharData::class) && !filter_var(ini_get('phar.readonly'), FILTER_VALIDATE_BOOL);
            if ($pharOk) return self::createPhar($dir, $stamp, $snap);
            if (function_exists('gzopen')) return self::createTarGz($dir, $stamp, $snap);
            throw new \RuntimeException('нет ни phar (readonly), ни zlib — снапшоты отключены');
        } finally {
            if ($snap !== null) @unlink($snap);
        }
    }

    /** Снапшот БД нужен, если включена хотя бы одна «базовая» категория. */
    private static function dbSnapshot(): ?string
    {
        $include = Settings::backup()['include'];
        $needed = false;
        foreach (self::DB_CATEGORIES as $cat) {
            if (!empty($include[$cat])) { $needed = true; break; }
        }
        if (!$needed) return null;
        if (!is_file(STORAGE_PATH . '/database.sqlite')) return null;

        $tmp = STORAGE_PATH . '/database.backup-' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            $pdo = Db::pdo();
            $pdo->exec('VACUUM INTO ' . $pdo->quote($tmp));
            return $tmp;
        } catch (\Throwable $e) {
            @unlink($tmp);
            error_log('[Backup] снапшот БД не создан: ' . $e->getMessage());
            return null;
        }
    }

    private static function createPhar(string $dir, string $stamp, ?string $snap): string
    {
        $tar = $dir . '/storage_' . $stamp . '.tar';
        try {
            $phar = new \PharData($tar);
            $phar->buildFromIterator(self::files(), STORAGE_PATH);
            if ($snap !== null) $phar->addFile($snap, 'database.sqlite');
            $phar->compress(\Phar::GZ);
            unset($phar);
            @unlink($tar);
            return $tar . '.gz';
        } catch (\Throwable $e) {
            @unlink($tar); @unlink($tar . '.gz');
            throw $e;
        }
    }

    private static function createTarGz(string $dir, string $stamp, ?string $snap): string
    {
        $dest = $dir . '/storage_' . $stamp . '.tar.gz';
        $gz = @gzopen($dest, 'wb9');
        if ($gz === false) throw new \RuntimeException('Не открыть ' . $dest);
        try {
            foreach (self::files() as $file) {
                $path = $file->getPathname();
                $rel = substr($path, strlen(STORAGE_PATH) + 1);
                self::appendFile($gz, $path, $rel);
            }
            if ($snap !== null) self::appendFile($gz, $snap, 'database.sqlite');
            gzwrite($gz, str_repeat("\0", 1024));
        } catch (\Throwable $e) {
            gzclose($gz); @unlink($dest);
            throw $e;
        }
        gzclose($gz);
        return $dest;
    }

    private static function appendFile($gz, string $path, string $rel): void
    {
        // Открываем ДО записи заголовка: исчезнувший файл (уборка успела между
        // обходом каталога и чтением) пропускается чисто — в архив не попадает
        // ни заголовок, ни данные. Размер/mtime берём из fstat открытого
        // дескриптора — без повторного stat по пути (лишняя гонка).
        $h = @fopen($path, 'rb');
        if ($h === false) {
            clearstatcache(true, $path);
            if (!is_file($path)) {
                error_log('[Backup] файл исчез до чтения (уборка?) — пропущен: ' . $rel);
                return;
            }
            throw new \RuntimeException('Не открыть ' . $path);
        }

        $st = fstat($h);
        $size = (int)($st['size'] ?? 0);
        $mtime = (int)($st['mtime'] ?? time());
        [$name, $prefix] = self::splitName($rel);
        $header = self::tarHeader($name, $prefix, $size, $mtime);
        if (gzwrite($gz, $header) === false) { fclose($h); throw new \RuntimeException('gzwrite header: ' . $rel); }
        $written = 0;
        while (!feof($h)) {
            $chunk = fread($h, 65536);
            if ($chunk === false) break;
            if ($chunk === '') continue;
            if (gzwrite($gz, $chunk) === false) { fclose($h); throw new \RuntimeException('gzwrite data: ' . $rel); }
            $written += strlen($chunk);
        }
        fclose($h);
        if ($written !== $size) throw new \RuntimeException('Размер изменился при чтении: ' . $rel);
        $pad = (512 - ($size % 512)) % 512;
        if ($pad > 0 && gzwrite($gz, str_repeat("\0", $pad)) === false) throw new \RuntimeException('gzwrite pad: ' . $rel);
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

    private static function categoryOf(string $rel): ?string
    {
        if (str_starts_with($rel, 'cache/') || str_starts_with($rel, 'queue') || str_starts_with($rel, 'cron/')
            || str_starts_with($rel, 'ratelimit/') || str_starts_with($rel, 'locks/')) return null;
        if (str_ends_with($rel, '.tmp') || str_ends_with($rel, '.lock')) return null;
        if ($rel === 'database.sqlite' || str_starts_with($rel, 'database.sqlite-')
            || str_starts_with($rel, 'database.backup-')) return null;
        if ($rel === 'installed.lock' || $rel === 'migrated.lock' || $rel === 'initial-admin.txt'
            || str_starts_with($rel, 'content_version') || str_starts_with($rel, 'boot_')) return null;
        if (str_starts_with($rel, 'topics/') || str_starts_with($rel, 'posts/') || str_starts_with($rel, 'polls/')
            || str_starts_with($rel, 'scheduled/')) return 'content';
        if (str_starts_with($rel, 'attachments/')) return 'attachments';
        // Иконки реакций — своя категория: раньше они молча ехали в «Вложениях»,
        // и отключение вложений оставляло таблицы reactions/post_reactions в
        // снапшоте БД без картинок. Теперь состав виден и управляется отдельно.
        if (str_starts_with($rel, 'reactions/')) return 'reactions';
        // users/, roles.json, categories.json, sections.json, reads/, views/,
        // stats.json, reports*, moderation* переехали в БД — маппинг оставлен для
        // legacy-остатков (.bak) старых установок; данные — в снапшоте БД.
        if (str_starts_with($rel, 'users/') || str_starts_with($rel, 'roles')) return 'users';
        if ($rel === 'categories.json' || $rel === 'sections.json') return 'content';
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