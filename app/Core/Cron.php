<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\Attachment;
use App\Models\ModerationLog;
use App\Models\Reads;
use App\Models\ScheduledTopic;
use App\Models\Topic;
use App\Models\User;

/**
 * Планировщик фоновых задач для ПОЛНОЦЕННОГО cron (этап 1B).
 *
 * Псевдо-cron (запуск на веб-запросах) удалён: веб-запросы фоновой работы не
 * делают. Группы выполняет настоящий cron — bin/worker.php (очередь, каждую
 * минуту) и bin/cron.php (обслуживание, каждые 15 минут), либо ручной запуск
 * из админки (CronController::run → forceRun).
 *
 * Состояние групп — в таблице cron_jobs (last_run/runs/stats). Взаимоисключение —
 * advisory-локи в таблице locks (Db::lock): лок группы 'cron_{job}' и общий лок
 * очереди 'worker' (его же берёт bin/worker.php). Локи с TTL.
 *
 * stats() — только запускавшиеся группы (runs>0): строка-маркер last_run,
 * созданная для пропуска группы, в статистику не попадает (как прежний
 * отдельный cron/stats.json не содержал «пропущенных» групп).
 *
 * v6 (perf): в обслуживание добавлены уборки, которые раньше случайно
 * срабатывали внутри пользовательского запроса: кэш рендера (сироты + давние
 * строки), корзина тем по TTL, метки прочитанного удалённых тем. Плюс
 * Db::optimize() — статистика планировщика после уборок. Метки прочитанного
 * убираются не чаще раза в час: таблица reads растёт как «читатели × темы».
 * Форма результата группы не изменилась — шаблон диспетчера прежний.
 *
 * v6.2 (perf, F2): уборка протухших PHP-сессий. Штатный GC PHP на типовом
 * php.ini отключён (session.gc_probability=0, рассчитан на файловые сессии и
 * системный cron), поэтому с SQLite-handler таблица sessions иначе росла бы
 * без предела. Активные сессии не трогаются — условие строго по expires_at.
 *
 * v6.3 (perf, F14): операционная гигиена — мёртвые задачи очереди по сроку
 * хранения, протухшие advisory-локи и истёкшие токены активации/сброса. Всё это
 * восстановимо/неusable по истечении срока, поэтому удаление безопасно.
 *
 * Дедупликация вложений вынесена в отдельную группу 'dedup': backfill старых
 * файлов, уборка блобов-сирот и сверка реестра с диском — работа с диском, её
 * не стоит смешивать с уборкой корзин и бэкапом. Счётчики группы стандартные
 * (processed/purged/failed), поэтому диспетчер показывает её без правок шаблона.
 */
final class Cron
{
    private const TICK_SECONDS = 30;
    private const MAINTENANCE_SECONDS = 900;
    private const DEDUP_SECONDS = 900;
    private const QUEUE_BATCH = 20;
    private const MAX_BATCHES = 10;
    private const WORKER_LOCK_TTL = 600;

    /** Не чаще раза в час: уборка меток прочитанного по всему форуму. */
    private const READS_GC_SECONDS = 3600;
    private const READS_GC_MARKER = 'gc_reads_orphans_at';

    public const JOBS = [
        'queue'       => ['label' => 'Очередь и отложенные публикации', 'interval' => self::TICK_SECONDS],
        'maintenance' => ['label' => 'Обслуживание хранилища', 'interval' => self::MAINTENANCE_SECONDS],
        'dedup'       => ['label' => 'Дедупликация вложений', 'interval' => self::DEDUP_SECONDS],
    ];

    /** Выполнить все созревшие группы (CLI/тесты). Веб-запросы это не вызывают. */
    public static function tick(): void
    {
        try {
            foreach (self::JOBS as $job => $meta) {
                $last = (int)(Db::scalar('SELECT last_run FROM cron_jobs WHERE name = ?', [$job]) ?? 0);
                if (time() - $last < (int)$meta['interval']) continue;
                if (!Db::lock('cron_' . $job, self::lockTtl($job))) continue;
                self::runJob($job);
            }
        } catch (\Throwable $e) {
            error_log('[Cron] tick: ' . $e->getMessage());
        }
    }

    public static function forceRun(string $job): array
    {
        if (!isset(self::JOBS[$job])) {
            return ['ok' => false, 'error' => 'Неизвестная группа задач.'];
        }
        if (!Db::lock('cron_' . $job, self::lockTtl($job))) {
            return ['ok' => false, 'error' => 'Группа уже выполняется — попробуйте через несколько секунд.'];
        }

        $error  = '';
        $result = self::runJob($job, $error, true);
        if ($error !== '') {
            return ['ok' => false, 'error' => $error, 'result' => $result];
        }
        return ['ok' => true, 'result' => $result];
    }

    /** Сводка групп для диспетчера (форма прежняя — шаблон не меняется). */
    public static function status(): array
    {
        // Читаем все строки (включая маркеры last_run без прогонов), чтобы
        // диспетчер показывал срок следующего прохода и для пропущенных групп.
        $rows = [];
        foreach (Db::rows('SELECT name, last_run, runs, stats FROM cron_jobs') as $r) {
            $s = [];
            $d = json_decode((string)$r['stats'], true);
            if (is_array($d)) $s = $d;
            $s['runs']     = (int)$r['runs'];
            $s['last_run'] = (int)$r['last_run'];
            $rows[(string)$r['name']] = $s;
        }

        $out = [];
        foreach (self::JOBS as $job => $meta) {
            $row  = $rows[$job] ?? [];
            $last = (int)($row['last_run'] ?? 0);
            $out[$job] = [
                'key'              => $job,
                'label'            => (string)$meta['label'],
                'interval'         => (int)$meta['interval'],
                'last_run'         => $last,
                'next_due'         => $last > 0 ? $last + (int)$meta['interval'] : 0,
                'runs'             => (int)($row['runs'] ?? 0),
                'processed'        => (int)($row['processed'] ?? 0),
                'failed'           => (int)($row['failed'] ?? 0),
                'published'        => (int)($row['published'] ?? 0),
                'scheduled_failed' => (int)($row['scheduled_failed'] ?? 0),
                'purged'           => (int)($row['purged'] ?? 0),
                'last_duration_ms' => (int)($row['last_duration_ms'] ?? 0),
                'last_error'       => (string)($row['last_error'] ?? ''),
                'busy'             => Db::locked('cron_' . $job),
            ];
        }
        return $out;
    }

    /** Накопленная статистика только по запускавшимся группам (пусто, если не было). */
    public static function stats(): array
    {
        $out = [];
        foreach (Db::rows('SELECT name, last_run, runs, stats FROM cron_jobs WHERE runs > 0') as $r) {
            $s = [];
            $d = json_decode((string)$r['stats'], true);
            if (is_array($d)) $s = $d;
            $s['runs']     = (int)$r['runs'];
            $s['last_run'] = (int)$r['last_run'];
            $out[(string)$r['name']] = $s;
        }
        return $out;
    }

    private static function lockTtl(string $job): int
    {
        if ($job === 'maintenance') return 1800;
        if ($job === 'dedup') return 600;
        return 300;
    }

    private static function budgetSeconds(): float
    {
        return 30.0; // CLI-воркер / тесты / ручной запуск из админки
    }

    // ---------- Исполнение ----------

    private static function runJob(string $job, ?string &$error = null, bool $force = false): array
    {
        $started = microtime(true);
        $result  = [];
        $err     = '';
        try {
            $result = match ($job) {
                'queue' => self::runQueue(),
                'dedup' => self::runDedup(),
                default => self::runMaintenance($force),
            };
        } catch (\Throwable $e) {
            $err = $e->getMessage();
            error_log('[Cron] ' . $job . ': ' . $err);
        } finally {
            Db::unlock('cron_' . $job);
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

        // Общий лок очереди с bin/worker.php — двойная обработка исключена.
        if (!Db::lock('worker', self::WORKER_LOCK_TTL)) return $result;

        try {
            try {
                $pub = ScheduledTopic::publishDue(self::QUEUE_BATCH);
                $result['published']        = (int)$pub['published'];
                $result['scheduled_failed'] = (int)$pub['failed'];
            } catch (\Throwable $e) {
                error_log('[Cron] publishDue: ' . $e->getMessage());
            }

            $attempted = [];
            $deadline  = microtime(true) + self::budgetSeconds();
            for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
                if (microtime(true) >= $deadline) break;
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
                    try {
                        self::runTask($type, $payload);
                        Queue::complete($id);
                        $result['processed']++;
                    } catch (\Throwable $e) {
                        Queue::fail($task, $e->getMessage());
                        $result['failed']++;
                        error_log('[Cron] task #' . $id . ' (' . $type . '): ' . $e->getMessage());
                    }
                }
            }
        } finally {
            Db::unlock('worker');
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
                Legacy::compactLog((string)($payload['name'] ?? ''));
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

    /**
     * Дедупликация вложений: backfill старых файлов, уборка блобов-сирот и
     * сверка реестра с диском. Работа идёт своим курсором и с бюджетом внутри
     * Attachment::dedupGc(), поэтому группа не блокирует планировщик надолго.
     * Расхождение реестра с диском — не «уборка», а сигнал: пишем в лог
     * модерации, чтобы администратор увидел потерю файлов.
     *
     * @return array{processed: int, purged: int, failed: int}
     */
    private static function runDedup(): array
    {
        $result = ['processed' => 0, 'purged' => 0, 'failed' => 0];

        try {
            $result['purged'] = Attachment::dedupGc(true);
        } catch (\Throwable $e) {
            $result['failed']++;
            error_log('[Cron] dedup gc: ' . $e->getMessage());
        }

        try {
            $stats = Attachment::dedupStats();
            $audit = is_array($stats['audit'] ?? null) ? $stats['audit'] : [];
            $result['processed'] = (int)($audit['checked'] ?? 0);
            $missing = (int)($audit['missing'] ?? 0);
            if ($missing > 0 && !empty($audit['done'])) {
                ModerationLog::add(
                    'storage.dedup',
                    ModerationLog::SYSTEM_ID,
                    '',
                    'Дедупликация вложений: ' . $missing . ' записей хранилища ссылаются на отсутствующие файлы — проверьте storage и резервные копии',
                    0,
                    ['missing' => $missing, 'checked' => (int)($audit['checked'] ?? 0)]
                );
            }
        } catch (\Throwable $e) {
            $result['failed']++;
            error_log('[Cron] dedup stats: ' . $e->getMessage());
        }

        return $result;
    }

    /** @return array{purged: int} */
    private static function runMaintenance(bool $force = false): array
    {
        // Ручной запуск (force) — без бюджета; плановый CLI-проход — 30 с.
        $budget      = $force ? PHP_FLOAT_MAX : 30.0;
        $allowBackup = true;
        $deadline    = microtime(true) + $budget;

        StorageGC::run(true);
        Files::gcTmp(true);
        Attachment::gc(true);

        $trashDir = STORAGE_PATH . '/trash';
        $before   = is_dir($trashDir) ? (glob($trashDir . '/*', GLOB_ONLYDIR) ?: []) : [];
        $trashBudget = $deadline - microtime(true);
        Files::gcTrash(true, $trashBudget > 0 ? $trashBudget : 0.001);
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
        if (microtime(true) < $deadline) self::gcSessions();
        if (microtime(true) < $deadline) self::gcOperational();

        // Уборки, которые раньше случайно попадали в пользовательский запрос.
        if (microtime(true) < $deadline) self::gcDerived();

        if ($allowBackup && microtime(true) < $deadline) Backup::maybeRun(true);

        // Статистика планировщика — после уборок, чтобы планы строились по
        // актуальному составу таблиц.
        if (microtime(true) < $deadline) {
            try {
                Db::optimize();
            } catch (\Throwable $e) {
                error_log('[Cron] optimize: ' . $e->getMessage());
            }
        }

        return ['purged' => count($purged)];
    }

    /**
     * Протухшие PHP-сессии (F2). Штатный GC PHP на типовом php.ini отключён,
     * поэтому чистим сами. Условие строго по expires_at — активные сессии целы.
     */
    private static function gcSessions(): void
    {
        try {
            (new SessionStore())->gc(0);
        } catch (\Throwable $e) {
            error_log('[Cron] sessions gc: ' . $e->getMessage());
        }
    }

    /**
     * Операционная гигиена (F14). Каждая уборка независима и безопасна:
     *  - мёртвые задачи очереди старше срока хранения (Queue::gc);
     *  - протухшие advisory-локи: истёкший лок и так перехватываем (Db::lock),
     *    удаление строки ничего не меняет в семантике, только чистит таблицу;
     *  - истёкшие токены активации/сброса: по expires_at они уже неusable.
     */
    private static function gcOperational(): void
    {
        try {
            Queue::gc(true);
        } catch (\Throwable $e) {
            error_log('[Cron] queue gc: ' . $e->getMessage());
        }

        try {
            Db::run('DELETE FROM locks WHERE expires_at < ?', [time()]);
        } catch (\Throwable $e) {
            error_log('[Cron] locks gc: ' . $e->getMessage());
        }

        try {
            Db::run('DELETE FROM auth_tokens WHERE expires_at < ?', [time()]);
        } catch (\Throwable $e) {
            error_log('[Cron] auth_tokens gc: ' . $e->getMessage());
        }
    }

    /**
     * Производные и «осиротевшие» данные. Каждая уборка независима: сбой одной
     * не должен отменять остальные и ронять группу обслуживания.
     */
    private static function gcDerived(): void
    {
        try {
            RenderCache::gc();
        } catch (\Throwable $e) {
            error_log('[Cron] render_cache gc: ' . $e->getMessage());
        }

        try {
            Topic::gcTrash();
        } catch (\Throwable $e) {
            error_log('[Cron] trash_topics gc: ' . $e->getMessage());
        }

        // reads растёт как «читатели × темы» — не чаще раза в час.
        try {
            $last = (int)(Db::metaGet(self::READS_GC_MARKER) ?? '0');
            if (time() - $last >= self::READS_GC_SECONDS) {
                Reads::gcOrphans();
                Db::metaSet(self::READS_GC_MARKER, (string)time());
            }
        } catch (\Throwable $e) {
            error_log('[Cron] reads gc: ' . $e->getMessage());
        }
    }

    private static function record(string $job, array $result, float $started, string $error): void
    {
        Db::tx(static function () use ($job, $result, $started, $error): void {
            $row  = Db::row('SELECT runs, stats FROM cron_jobs WHERE name = ?', [$job]);
            $runs = (int)($row['runs'] ?? 0) + 1;
            $stats = [];
            if ($row !== null) {
                $d = json_decode((string)$row['stats'], true);
                if (is_array($d)) $stats = $d;
            }
            $stats['last_duration_ms'] = (int)round((microtime(true) - $started) * 1000);
            $stats['last_error']       = mb_substr($error, 0, 300);
            foreach (['processed', 'failed', 'published', 'scheduled_failed', 'purged'] as $key) {
                if (isset($result[$key])) {
                    $stats[$key] = (int)($stats[$key] ?? 0) + (int)$result[$key];
                }
            }
            Db::run(
                'INSERT INTO cron_jobs(name, last_run, runs, stats) VALUES(?, ?, ?, ?)
                 ON CONFLICT(name) DO UPDATE SET last_run = excluded.last_run, runs = excluded.runs, stats = excluded.stats',
                [$job, time(), $runs, json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
            );
        });
    }
}