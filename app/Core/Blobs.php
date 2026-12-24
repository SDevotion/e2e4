<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Контент-адресуемое хранилище бинарников вложений.
 *
 * Один физический файл на уникальное содержимое: путь выводится из SHA-256
 * (attachments/files/{xx}/{hash}.bin), строки attachments ссылаются на него
 * колонками hash / thumb_hash. Реестр attachment_blobs — каталог блобов
 * (размер + момент создания): по нему дешёвая сводка и уборка сирот.
 *
 * Почему внутри префикса attachments/files/: он уже покрыт пулом замков
 * (Files::isPooledLock), уборкой сайдкаров (StorageGC) и категорией бэкапа
 * 'attachments' — инфраструктуру менять не нужно.
 *
 * Ссылок считаем запросом по attachments, а не счётчиком в реестре: счётчик
 * дрейфует при сбоях, COUNT по индексу самовосстанавливается.
 *
 * Порядок блокировок: замок сущности → замок блоба → транзакция БД. Мьютекс
 * блоба — Files::withLock(Blobs::rel(hash)): все операции с одним содержимым
 * сериализуются одним замком, включая параллельную загрузку и удаление.
 */
final class Blobs
{
    private const DIR = 'attachments/files';

    /** Грейс-период сирот: файл записан, а строка ещё не вставлена. */
    private const ORPHAN_TTL = 3600;

    private const REG_CURSOR  = 'gc_att_blobs_cursor';
    private const SHARD_CURSOR = 'gc_att_blobs_shard';
    private const BATCH        = 25;

    public static function valid(string $hash): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', $hash) === 1;
    }

    /** Путь блоба (он же путь его мьютекса). */
    public static function rel(string $hash): string
    {
        return self::DIR . '/' . substr($hash, 0, 2) . '/' . $hash . '.bin';
    }

    /** Блоб жив: есть запись реестра и файл на диске. */
    public static function exists(string $hash): bool
    {
        if (!self::valid($hash)) return false;
        if (Db::scalar('SELECT 1 FROM attachment_blobs WHERE hash = ?', [$hash]) === null) return false;
        $file = Files::path(self::rel($hash));
        clearstatcache(true, $file);
        return is_file($file);
    }

    /** Сколько строк вложений ссылается на блоб (основной файл или миниатюра). */
    public static function refs(string $hash): int
    {
        if (!self::valid($hash)) return 0;
        return (int)(Db::scalar(
            'SELECT COUNT(*) FROM attachments WHERE hash = ? OR thumb_hash = ?',
            [$hash, $hash]
        ) ?? 0);
    }

    /**
     * Записать блоб или переиспользовать существующий: повторная загрузка того
     * же содержимого не трогает диск. Запись и регистрация — под замком блоба,
     * поэтому параллельное удаление последней ссылки не может убрать файл
     * между проверкой и вставкой строки.
     */
    public static function acquire(string $hash, string $data): void
    {
        if (!self::valid($hash)) throw new \InvalidArgumentException('Некорректный хэш блоба.');
        $rel = self::rel($hash);

        Files::withLock($rel, static function () use ($hash, $data, $rel): void {
            if (self::exists($hash)) return;
            Files::put($rel, $data);
            self::register($hash, strlen($data));
        });
    }

    private static function register(string $hash, int $size): void
    {
        Db::run(
            'INSERT INTO attachment_blobs(hash, size, created_at) VALUES(?, ?, ?)
             ON CONFLICT(hash) DO NOTHING',
            [$hash, $size, time()]
        );
    }

    /**
     * Отпустить блоб: если ссылок не осталось — снять запись реестра и удалить
     * файл. Занятый замок не роняет операцию: файл уберёт плановый sweep.
     */
    public static function release(string $hash): bool
    {
        if (!self::valid($hash)) return false;

        try {
            return (bool)Files::withLock(self::rel($hash), static function () use ($hash): bool {
                $gone = Db::tx(static function () use ($hash): bool {
                    if (self::refs($hash) > 0) return false;
                    Db::run('DELETE FROM attachment_blobs WHERE hash = ?', [$hash]);
                    return true;
                });
                if (!$gone) return false;
                Files::deleteFile(self::rel($hash));
                return true;
            });
        } catch (\Throwable $e) {
            error_log('[Blobs] release ' . $hash . ': ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Унести блоб в корзину сообщения: последней ссылки — перенос, иначе копия
     * (живые ссылки обязаны остаться рабочими). Решение и действие под одним
     * замком, чтобы последняя ссылка не исчезла между ними.
     */
    public static function toTrash(string $hash, string $targetRel): bool
    {
        if (!self::valid($hash)) return false;

        try {
            return (bool)Files::withLock(self::rel($hash), static function () use ($hash, $targetRel): bool {
                if (Db::scalar('SELECT 1 FROM attachment_blobs WHERE hash = ?', [$hash]) === null) return false;
                $last = Db::tx(static function () use ($hash): bool {
                    if (self::refs($hash) > 0) return false;
                    Db::run('DELETE FROM attachment_blobs WHERE hash = ?', [$hash]);
                    return true;
                });
                $rel = self::rel($hash);
                if ($last) return Files::rename($rel, $targetRel);
                return self::copyFile($rel, $targetRel);
            });
        } catch (\Throwable $e) {
            error_log('[Blobs] toTrash ' . $hash . ': ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Вернуть блоб из корзины. Если такое содержимое уже снова живое — копия в
     * корзине не нужна, ссылка пойдёт на существующий файл.
     */
    public static function attachFrom(string $hash, string $sourceRel): bool
    {
        if (!self::valid($hash)) return false;

        try {
            return (bool)Files::withLock(self::rel($hash), static function () use ($hash, $sourceRel): bool {
                if (self::exists($hash)) {
                    Files::deleteFile($sourceRel);
                    return true;
                }
                $rel = self::rel($hash);
                if (!Files::rename($sourceRel, $rel)) return false;
                $file = Files::path($rel);
                clearstatcache(true, $file);
                self::register($hash, (int)@filesize($file));
                return true;
            });
        } catch (\Throwable $e) {
            error_log('[Blobs] attachFrom ' . $hash . ': ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Уборка мусора (cron-группа 'dedup'), с бюджетом времени и курсорами:
     *  1) записи реестра без ссылок, старше грейс-периода — курсор по hash;
     *  2) файлы-сироты без записи реестра — курсор по шардам 00…ff.
     * Второй проход запускается только после полного прохода реестра.
     */
    public static function sweep(float $budgetSec = 0.1): int
    {
        $removed  = 0;
        $cutoff   = time() - self::ORPHAN_TTL;
        $deadline = microtime(true) + $budgetSec;

        $cursor = (string)(Db::metaGet(self::REG_CURSOR) ?? '');
        $done   = true;

        while (true) {
            $rows = Db::rows(
                'SELECT hash, created_at FROM attachment_blobs WHERE hash > ? ORDER BY hash LIMIT ' . self::BATCH,
                [$cursor]
            );
            if ($rows === []) break;

            foreach ($rows as $r) {
                $hash   = (string)$r['hash'];
                $cursor = $hash;
                if ((int)$r['created_at'] < $cutoff && self::refs($hash) === 0) {
                    if (self::release($hash)) $removed++;
                }
                if (microtime(true) >= $deadline) { $done = false; break 2; }
            }
        }

        if ($done) {
            Db::run('DELETE FROM meta WHERE key = ?', [self::REG_CURSOR]);
        } else {
            Db::metaSet(self::REG_CURSOR, $cursor);
            return $removed;
        }

        // Файлы без записи реестра: запись не создалась или строку сняли, а
        // файл удалить не удалось. Обход шардами — без сканирования всего storage.
        $shard = (int)(Db::metaGet(self::SHARD_CURSOR) ?? '0');
        for (; $shard < 256; $shard++) {
            $dir = STORAGE_PATH . '/' . self::DIR . '/' . sprintf('%02x', $shard);
            clearstatcache(true, $dir);
            if (is_dir($dir)) {
                foreach ((array)@scandir($dir) as $name) {
                    if (!str_ends_with((string)$name, '.bin')) continue;
                    $hash = substr((string)$name, 0, 64);
                    if (!self::valid($hash)) continue;
                    $file = $dir . '/' . $name;
                    clearstatcache(true, $file);
                    if ((int)@filemtime($file) >= $cutoff) continue;
                    if (Db::scalar('SELECT 1 FROM attachment_blobs WHERE hash = ?', [$hash]) !== null) continue;
                    if (@unlink($file)) $removed++;
                }
            }
            if (microtime(true) >= $deadline) {
                Db::metaSet(self::SHARD_CURSOR, (string)($shard + 1));
                return $removed;
            }
        }
        Db::run('DELETE FROM meta WHERE key = ?', [self::SHARD_CURSOR]);

        return $removed;
    }

    /**
     * Потоковая копия (tmp + rename) без чтения файла в память: копия общего
     * блоба в корзину не должна стоить 100 МБ ОЗУ.
     */
    private static function copyFile(string $fromRel, string $toRel): bool
    {
        $from = Files::path($fromRel);
        clearstatcache(true, $from);
        if (!is_file($from)) return false;

        $to = Files::path($toRel);
        Files::ensureDir(dirname($to));
        $tmp = $to . '.' . bin2hex(random_bytes(8)) . '.tmp';

        $in = @fopen($from, 'rb');
        if ($in === false) return false;
        $out = @fopen($tmp, 'xb');
        if ($out === false) { fclose($in); return false; }

        $ok = true;
        try {
            while (!feof($in)) {
                $chunk = fread($in, 262144);
                if ($chunk === false) { $ok = false; break; }
                if ($chunk === '') continue;
                $off = 0;
                $len = strlen($chunk);
                while ($off < $len) {
                    $n = fwrite($out, substr($chunk, $off));
                    if ($n === false || $n === 0) { $ok = false; break 2; }
                    $off += $n;
                }
            }
            if ($ok) $ok = fflush($out);
        } finally {
            fclose($in);
            fclose($out);
        }

        if (!$ok) { @unlink($tmp); return false; }
        if (!@rename($tmp, $to)) { @unlink($tmp); return false; }
        return true;
    }
}