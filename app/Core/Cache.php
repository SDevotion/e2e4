<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Кэш с автовыбором драйвера: apcu → sqlite (таблица cache).
 * Поверх — per-request кэш. Ключи версионируются ревизиями БД (Db::version),
 * для legacy-файлов — отпечатком файла (fileVersion).
 *
 * v3.4: per-request счётчики hit/miss для наблюдаемости (агрегируются Profiler).
 *
 * v6 (этап 5D): файловое хранилище кэша удалено. Ни шардов cache/b/*, ни
 * blob-файлов cache/lb, ls, http, agg больше нет: одна строка на ключ в таблице
 * cache (key, grp, value, expires_at). Запись — UPSERT одной строки, стоит
 * O(размер значения) и не перезаписывает чужие данные; flock не нужен —
 * атомарность даёт SQLite. Версионный мусор не растёт без предела: TTL 600 с,
 * gc() снимает протухшее и держит потолок MAX_ROWS, forgetGroup() удаляет группу
 * одним DELETE по индексу grp. APCu не меняется (TTL+LRU сами).
 *
 * v6.1 (perf): дедупликация записи сначала сравнивает ДЛИНУ блоба и только
 * затем сам блоб — при изменившемся значении SQLite не сравнивает сотни КБ.
 *
 * v6.2 (perf): вероятностная уборка выполняется после отдачи ответа
 * (shutdown-хук), а не внутри запроса. Принудительная уборка ($force=true,
 * вызов из cron) остаётся синхронной — задача должна отработать в своём бюджете.
 *
 * v6.3 (perf, F12): дедуп сравнивает длину и sha1 значения (колонка value_hash),
 * а не сам блоб — SQLite не читает и не сравнивает сотни КБ на каждом set, и
 * блоб больше не передаётся вторым параметром. Длина отсекает большинство
 * изменений даром, хэш подтверждает совпадение без полного сравнения.
 * v6.3 (perf, F15): set() принимает только массивы; скаляр — полный no-op
 * (раньше он оседал в per-request мемо, создавая фантомное «попадание»).
 *
 * v6.12 (perf): set() принимает необязательный TTL. Гостевой micro-cache
 * живёт 60 с, а строка лежала в таблице 600 с — мёртвый HTML копился вдесятеро
 * дольше, чем был нужен. Владелец кэша задаёт свой срок, и мусор уходит вовремя.
 */
final class Cache
{
    /** Срок жизни записи кэша, секунд (как TTL APCu). */
    private const ENTRY_TTL = 600;
    /** Потолок строк кэша: сверх него gc() снимает самые ранние по сроку. */
    private const MAX_ROWS = 20000;

    private static array $local = [];
    private static ?string $driver = null;
    private static ?string $prefix = null;

    private static int $hits = 0;
    private static int $misses = 0;

    /** @var bool уборка уже поставлена в очередь на конец процесса */
    private static bool $gcQueued = false;

    public static function driver(): string
    {
        if (self::$driver !== null) return self::$driver;

        if (function_exists('apcu_fetch')
            && filter_var(ini_get('apc.enabled'), FILTER_VALIDATE_BOOL)
            && (PHP_SAPI !== 'cli' || filter_var(ini_get('apc.enable_cli'), FILTER_VALIDATE_BOOL))) {
            return self::$driver = 'apcu';
        }

        return self::$driver = 'sqlite';
    }

    public static function prefix(): string
    {
        return self::$prefix ??= 'forum:' . md5(STORAGE_PATH);
    }

    public static function fileVersion(string $file): ?string
    {
        clearstatcache(true, $file);
        $mtime = @filemtime($file);
        if ($mtime === false) return null;
        $size = (int)@filesize($file);
        $inode = (int)@fileinode($file);
        // Отпечаток начала файла — защита от коллизии ключа: mtime точен до
        // секунды, inode переиспользуется ФС, размер при правке числа не меняется
        // ({"1":113} -> {"1":200}). Без отпечатка разные состояния файла получали
        // ОДИН ключ, и jsonRead отдавал устаревшее значение (гонка конкурентных
        // меток прочитанного). crc32(head) различает такие правки; для журналов
        // append меняет размер, поэтому коллизия не возникает.
        $head = '';
        $h = @fopen($file, 'rb');
        if ($h !== false) {
            $head = (string)fread($h, 256);
            fclose($h);
        }
        return $mtime . ':' . $size . ':' . $inode . ':' . crc32($head);
    }

    public static function fileKey(string $file, string $prefix): ?string
    {
        $version = self::fileVersion($file);
        return $version === null ? null : $prefix . ':' . $version;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, self::$local)) {
            self::$hits++;
            return self::$local[$key];
        }

        $value = self::driver() === 'apcu' ? self::apcuGet($key) : self::rowValue($key);

        if ($value === null) {
            self::$misses++;
            return $default;
        }
        self::$hits++;
        return self::$local[$key] = $value;
    }

    /**
     * Запись значения. $ttl — свой срок жизни в секундах (null — общий
     * ENTRY_TTL). Нужен владельцам с коротким сроком (micro-cache страниц):
     * иначе их мёртвые значения лежат в таблице втрое-вдесятеро дольше,
     * чем считаются живыми, и раздувают БД/бэкапы.
     */
    public static function set(string $key, mixed $value, ?int $ttl = null): void
    {
        // Кэшируются только массивы (F15): скаляр не создаёт фантом в local-мемо.
        if (!is_array($value)) return;

        $ttl = ($ttl !== null && $ttl > 0) ? $ttl : self::ENTRY_TTL;

        self::$local[$key] = $value;

        if (self::driver() === 'apcu') { apcu_store($key, $value, $ttl); return; }

        $blob = serialize($value);
        $hash = sha1($blob);
        $now  = time();

        // Дедупликация: идентичное живое значение уже хранится — не перезаписываем.
        // Длина отсекает изменения даром, хэш подтверждает совпадение без чтения
        // и сравнения самого блоба (F12). Блоб вторым параметром не передаётся.
        if (Db::scalar(
            'SELECT 1 FROM cache WHERE key = ? AND expires_at > ? AND length(value) = ? AND value_hash = ?',
            [$key, $now, strlen($blob), $hash]
        ) !== null) {
            return;
        }

        Db::run(
            'INSERT INTO cache(key, grp, value, value_hash, expires_at) VALUES(?, ?, ?, ?, ?)
             ON CONFLICT(key) DO UPDATE SET grp = excluded.grp, value = excluded.value,
                value_hash = excluded.value_hash, expires_at = excluded.expires_at',
            [$key, self::groupForKey($key), $blob, $hash, $now + $ttl]
        );
    }

    public static function forget(string $key): void
    {
        unset(self::$local[$key]);

        if (self::driver() === 'apcu') { apcu_delete($key); return; }

        Db::run('DELETE FROM cache WHERE key = ?', [$key]);
    }

    public static function purgeLocal(string $prefix): void
    {
        foreach (self::$local as $k => $_) {
            if (str_starts_with((string)$k, $prefix)) unset(self::$local[$k]);
        }
    }

    /** Счётчики текущего запроса (для Profiler/дашборда). */
    public static function counters(): array
    {
        $total = self::$hits + self::$misses;
        return [
            'hits'    => self::$hits,
            'misses'  => self::$misses,
            'total'   => $total,
            'percent' => $total > 0 ? self::$hits / $total * 100 : 0.0,
        ];
    }

    /**
     * Уборка протухшего кэша. $force=true — из cron: выполняется сразу.
     * Без $force уборка вероятностная и откладывается на конец процесса,
     * чтобы не добавлять латентность пользовательскому ответу.
     */
    public static function gc(bool $force = false): void
    {
        if (self::driver() === 'apcu') return; // TTL+LRU сами

        if ($force) { self::runGc(); return; }
        if (random_int(1, 100) !== 1) return;

        self::queueGc();
    }

    /** Уборка после отдачи ответа; не воскрешает удалённое хранилище. */
    private static function queueGc(): void
    {
        if (self::$gcQueued) return;
        self::$gcQueued = true;

        register_shutdown_function(static function (): void {
            self::$gcQueued = false;
            if (!is_file(Db::path())) return;
            try {
                self::runGc();
            } catch (\Throwable $e) {
                error_log('[Cache] gc: ' . $e->getMessage());
            }
        });
    }

    private static function runGc(): void
    {
        Db::run('DELETE FROM cache WHERE expires_at <= ?', [time()]);

        // Потолок строк: версионный мусор живёт до TTL, но не раздувает таблицу
        // без предела — снимаем самые ранние по сроку.
        $over = (int)Db::scalar('SELECT COUNT(*) FROM cache') - self::MAX_ROWS;
        if ($over > 0) {
            Db::run(
                'DELETE FROM cache WHERE key IN (SELECT key FROM cache ORDER BY expires_at ASC LIMIT ' . $over . ')'
            );
        }
    }

    // ---------- Драйверы ----------

    private static function apcuGet(string $key): ?array
    {
        $ok = false;
        $value = apcu_fetch($key, $ok);
        return $ok && is_array($value) ? $value : null;
    }

    /** Живое значение ключа из таблицы; протухшее и повреждённое — промах. */
    private static function rowValue(string $key): ?array
    {
        $raw = Db::scalar('SELECT value FROM cache WHERE key = ? AND expires_at > ?', [$key, time()]);
        if (!is_string($raw) || $raw === '') return null;

        $value = @unserialize($raw, ['allowed_classes' => false]);
        return is_array($value) ? $value : null;
    }

    /**
     * Группа производного кэша по структуре ключа (#8): версионные ключи
     * журналов/агрегатов помечаются группой, чтобы при записи владельца
     * удалять весь мусор группы сразу (forgetGroup), а не копить до GC.
     */
    private static function groupForKey(string $key): string
    {
        $p = self::prefix() . ':';
        if (!str_starts_with($key, $p)) return '';
        $rest = substr($key, strlen($p));

        if (str_starts_with($rest, 'logbase:')
            || str_starts_with($rest, 'logsorted:')
            || str_starts_with($rest, 'slice:')) {
            $parts = explode(':', $rest, 3);
            return isset($parts[1]) && $parts[1] !== '' ? 'log:' . $parts[1] : '';
        }
        if (str_starts_with($rest, 'http:'))         return 'http';
        if (str_starts_with($rest, 'queue:pending:')) return 'log:queue';
        if (str_starts_with($rest, 'authors:top:'))   return 'authors';
        if (str_starts_with($rest, 'live:') || str_starts_with($rest, 'feed:')) return 'agg';
        return '';
    }

    /** Удалить все записи группы одним DELETE; per-request мемо группы тоже сбрасывается. */
    public static function forgetGroup(string $group): void
    {
        foreach (self::$local as $k => $_) {
            if (self::groupForKey((string)$k) === $group) unset(self::$local[$k]);
        }
        if (self::driver() === 'apcu') return;

        Db::run('DELETE FROM cache WHERE grp = ?', [$group]);
    }
}