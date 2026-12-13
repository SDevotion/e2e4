<?php
declare(strict_types=1);

namespace App\Core;

/**
 * CPU-профайлер под квоту хостинга.
 * v3: O(1) append строки в logs/cpu_{day}.jsonl без fsync; агрегация лениво.
 * v3.4: в строку добавляются счётчики Cache/HttpCache текущего запроса;
 * today() агрегирует cache hit-ratio, micro-cache hit/miss и 304.
 */
final class Profiler
{
    public const ENABLED = true;
    public const DAILY_LIMIT_MINUTES = 120;
    public const SLOW_MS = 100;
    /** Сэмплирование быстрых запросов (#10): 1 из N пишется в дневной лог с весом N. */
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
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();

        try {
            $end = getrusage();
            $cpuMs = (self::delta(self::$start, $end, 'ru_utime') + self::delta(self::$start, $end, 'ru_stime')) * 1000;
            $wallMs = (microtime(true) - self::$wall) * 1000;
            $day = date('Y-m-d');

            $cache = Cache::counters();
            $http = HttpCache::counters();

            // Сэмплирование (#10): медленные пишем всегда (w=1), быстрые —
            // 1/SAMPLE_RATE с весом SAMPLE_RATE. today() считает взвешенно →
            // агрегаты остаются несмещённой оценкой, а число записей в общий лог
            // (и flock-конкуренция на нём, и объём парсинга в today()) падает в RATE раз.
            $slow  = $cpuMs >= self::SLOW_MS;
            $write = $slow || random_int(1, self::SAMPLE_RATE) === 1;
            if ($write) {
                $line = json_encode([
                    't'   => time(),
                    'm'   => Request::method(),
                    'p'   => Request::path(),
                    'cpu' => round($cpuMs, 2),
                    'wal' => round($wallMs, 2),
                    'mem' => (int)(memory_get_peak_usage(true) / 1024),
                    'ch'  => $cache['hits'],
                    'cm'  => $cache['misses'],
                    'hh'  => $http['hits'],
                    'hm'  => $http['misses'],
                    'nm'  => $http['not_modified'],
                    'w'   => $slow ? 1 : self::SAMPLE_RATE,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                if ($line !== false) {
                    FileDB::append('logs/cpu_' . $day . '.jsonl', $line . "\n", false);
                    if ($slow) {
                        FileDB::append('logs/slow_' . $day . '.log', $line . "\n", false);
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('[profiler] ' . $e->getMessage());
        }
    }

    /** Суточная сводка: CPU + кэш + HTTP. Кэш агрегации — на минуту. */
    public static function today(): array
    {
        $day = date('Y-m-d');
        $key = Cache::prefix() . ':cpuagg:' . $day . ':' . intdiv(time(), 60);
        $cached = Cache::get($key);
        if (is_array($cached)) return $cached;

        $requests = 0; $cpuMs = 0.0; $wallMs = 0.0; $maxCpu = 0.0;
        $ch = 0; $cm = 0; $hh = 0; $hm = 0; $nm = 0;

        $legacy = FileDB::jsonRead('logs/cpu_' . $day);
        if ($legacy !== []) {
            $requests += (int)($legacy['requests'] ?? 0);
            $cpuMs    += (float)($legacy['cpu_ms'] ?? 0);
            $wallMs   += (float)($legacy['wall_ms'] ?? 0);
            $maxCpu    = max($maxCpu, (float)($legacy['max_cpu_ms'] ?? 0));
        }

        $raw = FileDB::get('logs/cpu_' . $day . '.jsonl');
        if ($raw !== null) {
            foreach (explode("\n", $raw) as $line) {
                $line = trim($line);
                if ($line === '') continue;
                $row = json_decode($line, true);
                if (!is_array($row)) continue;
                $w = (int)($row['w'] ?? 1); if ($w < 1) $w = 1; // legacy-строки без веса
                $requests += $w;
                $c = (float)($row['cpu'] ?? 0);
                $cpuMs  += $c * $w;
                $wallMs += (float)($row['wal'] ?? 0) * $w;
                $maxCpu  = max($maxCpu, $c);
                $ch += (int)($row['ch'] ?? 0) * $w;
                $cm += (int)($row['cm'] ?? 0) * $w;
                $hh += (int)($row['hh'] ?? 0) * $w;
                $hm += (int)($row['hm'] ?? 0) * $w;
                $nm += (int)($row['nm'] ?? 0) * $w;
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
        $dir = STORAGE_PATH . '/logs';
        if (!is_dir($dir)) return;
        $cutoff = time() - self::LOG_KEEP_DAYS * 86400;
        foreach ([glob($dir . '/cpu_*.jsonl') ?: [], glob($dir . '/cpu_*.json') ?: [], glob($dir . '/slow_*.log') ?: []] as $files) {
            foreach ($files as $file) {
                if ((int)@filemtime($file) < $cutoff) @unlink($file);
            }
        }
    }

    private static function delta(array $a, array $b, string $key): float
    {
        return ($b[$key . '.tv_sec'] - $a[$key . '.tv_sec'])
            + ($b[$key . '.tv_usec'] - $a[$key . '.tv_usec']) / 1e6;
    }
}