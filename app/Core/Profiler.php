<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Меряет ровно то, что считает хостер: user+system CPU процесса (getrusage).
 * Пишет суточные итоги и лог медленных запросов. Срабатывает и на exit/redirect.
 *
 * Версия 2: добавлена ротация логов (хранение 14 дней), чтобы каталог logs/
 * не рос бесконечно и не приводил к заполнению диска (ENOSPC → порча данных).
 */
final class Profiler
{
    public const ENABLED = true;
    public const DAILY_LIMIT_MINUTES = 120; // квота хостинга
    public const SLOW_MS = 100;             // порог медленного запроса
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

        try {
            $end = getrusage();
            $cpuMs = (self::delta(self::$start, $end, 'ru_utime') + self::delta(self::$start, $end, 'ru_stime')) * 1000;
            $wallMs = (microtime(true) - self::$wall) * 1000;
            $day = date('Y-m-d');

            FileDB::mutate('logs/cpu_' . $day, function (array &$data) use ($cpuMs, $wallMs): void {
                $data['requests'] = (int)($data['requests'] ?? 0) + 1;
                $data['cpu_ms'] = (float)($data['cpu_ms'] ?? 0) + $cpuMs;
                $data['wall_ms'] = (float)($data['wall_ms'] ?? 0) + $wallMs;
                $data['max_cpu_ms'] = max((float)($data['max_cpu_ms'] ?? 0), $cpuMs);
            });

            if ($cpuMs >= self::SLOW_MS) {
                $line = json_encode([
                    'time'      => date('c'),
                    'method'    => Request::method(),
                    'path'      => Request::path(),
                    'cpu_ms'    => round($cpuMs, 1),
                    'wall_ms'   => round($wallMs, 1),
                    'memory_kb' => (int)(memory_get_peak_usage(true) / 1024),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($line !== false) {
                    FileDB::append('logs/slow_' . $day . '.log', $line . "\n");
                }
            }

            self::gc();
        } catch (\Throwable $e) {
            error_log('[profiler] ' . $e->getMessage());
        }
    }

    /** Изредка убираем устаревшие суточные логи (ограничение роста диска). */
    private static function gc(): void
    {
        if (random_int(1, 200) !== 1) return;
        $dir = STORAGE_PATH . '/logs';
        if (!is_dir($dir)) return;
        $cutoff = time() - self::LOG_KEEP_DAYS * 86400;
        foreach ([glob($dir . '/cpu_*.json') ?: [], glob($dir . '/slow_*.log') ?: []] as $files) {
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

    public static function today(): array
    {
        $data = FileDB::jsonRead('logs/cpu_' . date('Y-m-d'));
        $cpuMs = (float)($data['cpu_ms'] ?? 0);
        $wallMs = (float)($data['wall_ms'] ?? 0);
        $requests = (int)($data['requests'] ?? 0);
        $minutes = $cpuMs / 60000;

        return [
            'requests'      => $requests,
            'cpu_minutes'   => $minutes,
            'limit_minutes' => self::DAILY_LIMIT_MINUTES,
            'percent'       => self::DAILY_LIMIT_MINUTES > 0 ? min(100, $minutes / self::DAILY_LIMIT_MINUTES * 100) : 0.0,
            'avg_ms'        => $requests > 0 ? $cpuMs / $requests : 0.0,
            'max_ms'        => (float)($data['max_cpu_ms'] ?? 0),
            'wait_ms'       => $requests > 0 ? max(0, $wallMs - $cpuMs) / $requests : 0.0,
            'driver'        => Cache::driver(),
        ];
    }
}