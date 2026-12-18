<?php
declare(strict_types=1);

namespace App\Core;

/**
 * CPU-профайлер под квоту хостинга. Строки пишутся в таблицу cpu_log.
 * Сэмплирование быстрых запросов (1 из N с весом N) сохранено; today()
 * агрегирует взвешенно. Медленные запросы помечаются флагом slow.
 *
 * v6 (perf): к стоимости запроса добавлена стоимость SQL (Db::stats()).
 * При APP_DEBUG отдаются заголовки X-Sql-Queries / X-Sql-Ms / X-Sql-Cached.
 * Медленный запрос дополнительно пишется в error_log со счётчиком SQL:
 * это отвечает на вопрос «медленно из-за числа запросов или из-за CPU».
 *
 * v6.1 (perf): SQL-метрики пишутся в cpu_log (sql_q/sql_ms, миграция 21) и
 * попадают в суточную сводку админки. Средние по SQL считаются только по
 * строкам, где метрика есть: записи до обновления имеют нули и не занижают
 * среднее. Ключ агрегации поднят (cpuagg:v2) — снапшот старого формата без
 * новых полей не отдаётся.
 */
final class Profiler
{
    public const ENABLED = true;
    public const DAILY_LIMIT_MINUTES = 120;
    public const SLOW_MS = 100;
    private const SAMPLE_RATE = 10;
    private const LOG_KEEP_DAYS = 14;

    private static ?array $start = null;
    private static float $wall = 0.0;
    private static bool $done = false;

    public static function start(): void
    {
        if (!self::ENABLED || !function_exists('getrusage')) return;
        self::$start = getrusage();
        self::$wall = microtime(true);
        register_shutdown_function([self::class, 'finish']);
    }

    public static function finish(): void
    {
        if (self::$done || self::$start === null) return;
        self::$done = true;

        if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();

        // Снимок SQL-стоимости ДО записи строки профайлера: его собственный INSERT
        // не должен попадать в метрику запроса.
        $sql = Db::stats();
        if (APP_DEBUG && !headers_sent()) {
            header('X-Sql-Queries: ' . $sql['queries']);
            header('X-Sql-Ms: ' . round($sql['sql_ms'], 2));
            header('X-Sql-Cached: ' . $sql['cached']);
        }

        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();

        try {
            $end = getrusage();
            $cpuMs = (self::delta(self::$start, $end, 'ru_utime') + self::delta(self::$start, $end, 'ru_stime')) * 1000;
            $wallMs = (microtime(true) - self::$wall) * 1000;

            $cache = Cache::counters();
            $http = HttpCache::counters();

            $slow  = $cpuMs >= self::SLOW_MS;
            $write = $slow || random_int(1, self::SAMPLE_RATE) === 1;
            if ($write) {
                Db::run(
                    'INSERT INTO cpu_log(day, t, method, path, cpu, wall, mem, ch, cm, hh, hm, nm, w, slow, sql_q, sql_ms)
                     VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        date('Y-m-d'), time(), Request::method(), Request::path(),
                        round($cpuMs, 2), round($wallMs, 2), (int)(memory_get_peak_usage(true) / 1024),
                        $cache['hits'], $cache['misses'], $http['hits'], $http['misses'], $http['not_modified'],
                        $slow ? 1 : self::SAMPLE_RATE, $slow ? 1 : 0,
                        (int)$sql['queries'], round((float)$sql['sql_ms'], 2),
                    ]
                );
            }

            if ($slow) {
                error_log(sprintf(
                    '[profiler] slow %s %s cpu=%.1fms wall=%.1fms sql=%d/%.1fms cache=%d/%d',
                    Request::method(), Request::path(), $cpuMs, $wallMs,
                    $sql['queries'], $sql['sql_ms'], $cache['hits'], $cache['misses']
                ));
            }
        } catch (\Throwable $e) {
            error_log('[profiler] ' . $e->getMessage());
        }
    }

    /** Суточная сводка: CPU + SQL + кэш + HTTP. Кэш агрегации — на минуту. */
    public static function today(): array
    {
        $day = date('Y-m-d');
        $key = Cache::prefix() . ':cpuagg:v2:' . $day . ':' . intdiv(time(), 60);
        $cached = Cache::get($key);
        if (is_array($cached)) return $cached;

        $requests = 0; $cpuMs = 0.0; $wallMs = 0.0; $maxCpu = 0.0;
        $ch = 0; $cm = 0; $hh = 0; $hm = 0; $nm = 0;
        $sqlQueries = 0; $sqlMs = 0.0; $sqlRequests = 0; $maxSqlQueries = 0;

        foreach (Db::rows('SELECT cpu, wall, ch, cm, hh, hm, nm, w, sql_q, sql_ms FROM cpu_log WHERE day = ?', [$day]) as $row) {
            $w = (int)$row['w']; if ($w < 1) $w = 1;
            $requests += $w;
            $c = (float)$row['cpu'];
            $cpuMs  += $c * $w;
            $wallMs += (float)$row['wall'] * $w;
            $maxCpu  = max($maxCpu, $c);
            $ch += (int)$row['ch'] * $w;
            $cm += (int)$row['cm'] * $w;
            $hh += (int)$row['hh'] * $w;
            $hm += (int)$row['hm'] * $w;
            $nm += (int)$row['nm'] * $w;

            // Строки до миграции 21 метрики не имеют — в среднее не берём.
            $q = (int)($row['sql_q'] ?? 0);
            if ($q > 0) {
                $sqlRequests += $w;
                $sqlQueries  += $q * $w;
                $sqlMs       += (float)($row['sql_ms'] ?? 0) * $w;
                $maxSqlQueries = max($maxSqlQueries, $q);
            }
        }

        $minutes = $cpuMs / 60000;
        $cacheTotal = $ch + $cm;
        $httpTotal = $hh + $hm;

        $result = [
            'requests'           => $requests,
            'cpu_minutes'        => $minutes,
            'limit_minutes'      => self::DAILY_LIMIT_MINUTES,
            'percent'            => self::DAILY_LIMIT_MINUTES > 0 ? min(100, $minutes / self::DAILY_LIMIT_MINUTES * 100) : 0.0,
            'avg_ms'             => $requests > 0 ? $cpuMs / $requests : 0.0,
            'max_ms'             => $maxCpu,
            'wait_ms'            => $requests > 0 ? max(0, $wallMs - $cpuMs) / $requests : 0.0,
            'driver'             => Cache::driver(),
            'sql_requests'       => $sqlRequests,
            'sql_avg_queries'    => $sqlRequests > 0 ? $sqlQueries / $sqlRequests : 0.0,
            'sql_max_queries'    => $maxSqlQueries,
            'sql_avg_ms'         => $sqlRequests > 0 ? $sqlMs / $sqlRequests : 0.0,
            'cache_hits'         => $ch,
            'cache_misses'       => $cm,
            'cache_hit_percent'  => $cacheTotal > 0 ? $ch / $cacheTotal * 100 : 0.0,
            'http_hits'          => $hh,
            'http_misses'        => $hm,
            'http_hit_percent'   => $httpTotal > 0 ? $hh / $httpTotal * 100 : 0.0,
            'not_modified'       => $nm,
        ];
        Cache::set($key, $result);
        return $result;
    }

    public static function gc(bool $force = false): void
    {
        if (!$force && random_int(1, 200) !== 1) return;
        Db::run('DELETE FROM cpu_log WHERE day < ?', [date('Y-m-d', time() - self::LOG_KEEP_DAYS * 86400)]);
    }

    private static function delta(array $a, array $b, string $key): float
    {
        return ($b[$key . '.tv_sec'] - $a[$key . '.tv_sec'])
            + ($b[$key . '.tv_usec'] - $a[$key . '.tv_usec']) / 1e6;
    }
}