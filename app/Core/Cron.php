<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\Attachment;
use App\Models\ModerationLog;
use App\Models\ScheduledTopic;
use App\Models\Topic;
use App\Models\User;

/**
 * Псевдо-cron — фоновые задачи на веб-запросах, без настройки cron на хостинге.
 *
 * Вызывается из App::run() на каждом запросе. Дешёвая stat-проверка TTL-маркера
 * (storage/cron/{job}.lock): 99% запросов проходят мимо за микросекунды. Когда
 * срок подошёл — неблокирующий flock + двойная проверка mtime: ровно один
 * процесс получает право работать, остальные не ждут.
 *
 * v5 (perf): бюджет времени прохода очереди (budgetSeconds). В синхронном
 * веб-режиме (mod_php/CGI, до диспетчеризации) — жёсткий лимит, чтобы случайный
 * запрос не зависал на серии задач; CLI-воркер и FPM после ответа работают щедро.
 *
 * v5.1: бюджет и для обслуживания (runMaintenance). На mod_php/CGI бэкап и
 * неограниченная уборка корзины НЕ выполняются на случайном запросе — только
 * CLI (bin/cron.php), FPM после ответа или явный forceRun из админки.
 *
 * Совместимость с настоящим cron: bin/worker.php и bin/cron.php остаются
 * рабочими. Очередь защищена общим storage/queue/worker.lock, задачи
 * идемпотентны, Backup имеет собственный суточный маркер.
 */
final class Cron
{
    private const TICK_SECONDS = 30;
    private const MAINTENANCE_SECONDS = 900;
    private const QUEUE_BATCH = 20;
    private const MAX_BATCHES = 10;
    private const STATS = 'cron/stats';

    public const JOBS = [
        'queue'       => ['label' => 'Очередь и отложенные публикации', 'interval' => self::TICK_SECONDS],
        'maintenance' => ['label' => 'Обслуживание хранилища', 'interval' => self::MAINTENANCE_SECONDS],
    ];

    /** @var array<string, resource> захваты, отложенные до конца ответа */
    private static array $deferred = [];

    public static function tick(): void
    {
        try {
            foreach (self::JOBS as $job => $meta) {
                $fh = self::acquire($job, (int)$meta['interval']);
                if ($fh === null) continue;

                if (self::canDefer()) {
                    self::$deferred[$job] = $fh;
                } else {
                    self::runJob($job, $fh);
                }
            }

            if (self::$deferred !== []) {
                register_shutdown_function([self::class, 'runDeferred']);
            }
        } catch (\Throwable $e) {
            error_log('[Cron] tick: ' . $e->getMessage());
            self::releaseDeferred();
        }
    }

    public static function runDeferred(): void
    {
        if (self::$deferred === []) return;
        $jobs = self::$deferred;
        self::$deferred = [];

        Session::close();
        ignore_user_abort(true);

        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }

        foreach ($jobs as $job => $fh) {
            self::runJob($job, $fh);
        }
    }

    /** Доступен ли режим «после отдачи ответа» (FPM). */
    public static function canDefer(): bool
    {
        return PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request');
    }

    /**
     * Бюджет времени прохода очереди. Псевдо-cron обязателен (shared-хостинг),
     * но не должен превращать случайный запрос в долгий. Бюджет ограничивает
     * ЧИСЛО задач за проход; одна длинная задача (SMTP/каскад) завершается
     * целиком — её декомпозиция на батчи — следующий шаг оптимизации.
     */
    private static function budgetSeconds(): float
    {
        if (PHP_SAPI === 'cli') return 30.0;   // bin/worker.php и тесты
        if (self::canDefer()) return 10.0;     // FPM: после отдачи ответа
        return 0.25;                            // mod_php/CGI: до диспетчеризации
    }

    public static function forceRun(string $job): array
    {
        if (!isset(self::JOBS[$job])) {
            return ['ok' => false, 'error' => 'Неизвестная группа задач.'];
        }

        $fh = self::acquire($job, (int)self::JOBS[$job]['interval'], true);
        if ($fh === null) {
            return ['ok' => false, 'error' => 'Группа уже выполняется — попробуйте через несколько секунд.'];
        }

        $error  = '';
        $result = self::runJob($job, $fh, $error, true);
        if ($error !== '') {
            return ['ok' => false, 'error' => $error, 'result' => $result];
        }
        return ['ok' => true, 'result' => $result];
    }

    public static function status(): array
    {
        $stats = FileDB::jsonRead(self::STATS);
        $out   = [];
        foreach (self::JOBS as $job => $meta) {
            $row    = is_array($stats[$job] ?? null) ? $stats[$job] : [];
            $marker = STORAGE_PATH . '/cron/' . $job . '.lock';
            clearstatcache(true, $marker);
            $touched = is_file($marker) ? (int)@filemtime($marker) : 0;

            $out[$job] = [
                'key'              => $job,
                'label'            => (string)$meta['label'],
                'interval'         => (int)$meta['interval'],
                'last_run'         => (int)($row['last_run'] ?? 0),
                'next_due'         => $touched > 0 ? $touched + (int)$meta['interval'] : 0,
                'runs'             => (int)($row['runs'] ?? 0),
                'processed'        => (int)($row['processed'] ?? 0),
                'failed'           => (int)($row['failed'] ?? 0),
                'published'        => (int)($row['published'] ?? 0),
                'scheduled_failed' => (int)($row['scheduled_failed'] ?? 0),
                'purged'           => (int)($row['purged'] ?? 0),
                'last_duration_ms' => (int)($row['last_duration_ms'] ?? 0),
                'last_error'       => (string)($row['last_error'] ?? ''),
                'busy'             => self::isBusy($job),
            ];
        }
        return $out;
    }

    // ---------- Захваты ----------

    /** @return resource|null */
    private static function acquire(string $job, int $interval, bool $force = false)
    {
        $marker = STORAGE_PATH . '/cron/' . $job . '.lock';

        if (!$force) {
            clearstatcache(true, $marker);
            if (is_file($marker) && time() - (int)@filemtime($marker) < $interval) return null;
        }

        FileDB::ensureDir(STORAGE_PATH . '/cron');
        $existed = is_file($marker);
        $fh = @fopen($marker, 'c+');
        if ($fh === false) return null;

        if (!@flock($fh, LOCK_EX | LOCK_NB)) {
            @fclose($fh);
            return null;
        }

        if (!$force && $existed) {
            clearstatcache(true, $marker);
            if (time() - (int)@filemtime($marker) < $interval) {
                @flock($fh, LOCK_UN);
                @fclose($fh);
                return null;
            }
        }

        @touch($marker);
        return $fh;
    }

    private static function isBusy(string $job): bool
    {
        $marker = STORAGE_PATH . '/cron/' . $job . '.lock';
        clearstatcache(true, $marker);
        if (!is_file($marker)) return false;

        $fh = @fopen($marker, 'c+');
        if ($fh === false) return false;
        $busy = !@flock($fh, LOCK_EX | LOCK_NB);
        if (!$busy) @flock($fh, LOCK_UN);
        @fclose($fh);
        return $busy;
    }

    private static function releaseDeferred(): void
    {
        foreach (self::$deferred as $fh) {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }
        self::$deferred = [];
    }

    // ---------- Исполнение ----------

    private static function runJob(string $job, $fh, ?string &$error = null, bool $force = false): array
    {
        $started = microtime(true);
        $result  = [];
        $err     = '';
        try {
            $result = $job === 'queue' ? self::runQueue() : self::runMaintenance($force);
        } catch (\Throwable $e) {
            $err = $e->getMessage();
            error_log('[Cron] ' . $job . ': ' . $err);
        } finally {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }

        try {
            self::record($job, $result, $started, $err);
        } catch (\Throwable $e) {
            error_log('[Cron] stats: ' . $e->getMessage());
        }

        $error = $err;
        return $result;
    }

    /** @return array{processed: int, failed: int, published: int, scheduled_failed: int} */
    private static function runQueue(): array
    {
        $result = ['processed' => 0, 'failed' => 0, 'published' => 0, 'scheduled_failed' => 0];

        $lockDir = STORAGE_PATH . '/queue';
        FileDB::ensureDir($lockDir);
        $lock = @fopen($lockDir . '/worker.lock', 'c+');
        if ($lock === false) return $result;
        if (!@flock($lock, LOCK_EX | LOCK_NB)) {
            @fclose($lock);
            return $result;
        }

        try {
            try {
                $pub = ScheduledTopic::publishDue(self::QUEUE_BATCH);
                $result['published']        = (int)$pub['published'];
                $result['scheduled_failed'] = (int)$pub['failed'];
            } catch (\Throwable $e) {
                error_log('[Cron] publishDue: ' . $e->getMessage());
            }

            $attempted = [];
            $deadline = microtime(true) + self::budgetSeconds();
            // Синхронный веб (mod_php/CGI, до ответа): не более одного письма за
            // проход, чтобы SMTP не блокировал пользовательский запрос серией.
            $syncWeb = PHP_SAPI !== 'cli' && !self::canDefer();
            $mailProcessed = 0;
            for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
                if (microtime(true) >= $deadline) break;
                // Задачу, уже обработанную в этом проходе, повторно не берём:
                // retryable-задача остаётся в очереди для следующего прохода.
                $tasks = [];
                foreach (Queue::pending(self::QUEUE_BATCH) as $t) {
                    if (!isset($attempted[(int)$t['id']])) $tasks[] = $t;
                }
                if ($tasks === []) break;

                foreach ($tasks as $task) {
                    if (microtime(true) >= $deadline) break 2;
                    $id      = (int)$task['id'];
                    $attempted[$id] = true;
                    $type    = (string)$task['type'];
                    $payload = is_array($task['payload'] ?? null) ? $task['payload'] : [];
                    if ($syncWeb && $type === 'mail.send' && $mailProcessed >= 1) {
                        continue; // оставляем pending для следующего прохода/воркера
                    }
                    try {
                        self::runTask($type, $payload);
                        Queue::complete($id);
                        $result['processed']++;
                        if ($type === 'mail.send') $mailProcessed++;
                    } catch (\Throwable $e) {
                        Queue::fail($task, $e->getMessage());
                        $result['failed']++;
                        error_log('[Cron] task #' . $id . ' (' . $type . '): ' . $e->getMessage());
                    }
                }
            }
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }

        return $result;
    }

    private static function runTask(string $type, array $payload): void
    {
        switch ($type) {
            case 'user.purge':
                User::purge($payload);
                break;
            case 'topic.purge':
                Topic::purgeTrash($payload);
                break;
            case 'log.compact':
                FileDB::compactLog((string)($payload['name'] ?? ''));
                break;
            case 'mail.send':
                $r = Mailer::sendNow(
                    Mailer::resolveSettings($payload),
                    (string)($payload['to'] ?? ''),
                    (string)($payload['subject'] ?? ''),
                    (string)($payload['body'] ?? '')
                );
                if (!$r['ok']) throw new \RuntimeException($r['error']);
                break;
            default:
                throw new \RuntimeException('Неизвестный тип задачи: ' . $type);
        }
    }

    /** @return array{purged: int} */
    private static function runMaintenance(bool $force = false): array
    {
        // Бюджет и право на бэкап зависят от режима. Случайный веб-запрос на
        // mod_php/CGI не должен тащить полный tar.gz хранилища и неограниченную
        // уборку корзины: бэкап — только из CLI (bin/cron.php), FPM после ответа
        // или явного forceRun из админки. На синхронном вебе — жёсткий бюджет.
        if ($force) {
            $budget = PHP_FLOAT_MAX;
            $allowBackup = true;
        } elseif (PHP_SAPI === 'cli') {
            $budget = 30.0;
            $allowBackup = true;
        } elseif (self::canDefer()) {
            $budget = 10.0;
            $allowBackup = true;
        } else {
            $budget = 0.25;
            $allowBackup = false;
        }
        $deadline = microtime(true) + $budget;

        StorageGC::run(true);
        FileDB::gcTmp(true);
        Attachment::gc(true);

        $trashDir = STORAGE_PATH . '/trash';
        $before   = is_dir($trashDir) ? (glob($trashDir . '/*', GLOB_ONLYDIR) ?: []) : [];
        $trashBudget = $deadline - microtime(true);
        FileDB::gcTrash(true, $trashBudget > 0 ? $trashBudget : 0.001);
        $after  = is_dir($trashDir) ? (glob($trashDir . '/*', GLOB_ONLYDIR) ?: []) : [];
        $purged = array_values(array_diff($before, $after));
        if ($purged !== []) {
            $names = array_map(static fn (string $path): string => basename($path), $purged);
            ModerationLog::add(
                'storage.gc',
                ModerationLog::SYSTEM_ID,
                '',
                'Плановая уборка: окончательно удалено каталогов корзины — ' . count($names)
                    . ' (' . implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ', …' : '') . ')',
                0,
                ['dirs' => $names]
            );
        }

        if (microtime(true) < $deadline) Cache::gc(true);
        if (microtime(true) < $deadline) Profiler::gc(true);
        if (microtime(true) < $deadline) RateLimiter::gc(true);
        if (microtime(true) < $deadline) ModerationLog::gc(true);
        if ($allowBackup && microtime(true) < $deadline) Backup::maybeRun(true);

        return ['purged' => count($purged)];
    }

    private static function record(string $job, array $result, float $started, string $error): void
    {
        FileDB::mutate(self::STATS, static function (array &$stats) use ($job, $result, $started, $error): void {
            $row = is_array($stats[$job] ?? null) ? $stats[$job] : [];
            $row['runs']             = (int)($row['runs'] ?? 0) + 1;
            $row['last_run']         = time();
            $row['last_duration_ms'] = (int)round((microtime(true) - $started) * 1000);
            $row['last_error']       = mb_substr($error, 0, 300);
            foreach (['processed', 'failed', 'published', 'scheduled_failed', 'purged'] as $key) {
                if (isset($result[$key])) {
                    $row[$key] = (int)($row[$key] ?? 0) + (int)$result[$key];
                }
            }
            $stats[$job] = $row;
        }, false);
    }
}