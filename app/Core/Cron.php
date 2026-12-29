<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Планировщик фоновых задач для ПОЛНОЦЕННОГО cron (этап 1B).
 *
 * Псевдо-cron (запуск на веб-запросах) удалён: веб-запросы фоновой работы не
 * делают. Группы выполняет настоящий cron — bin/worker.php (очередь, каждую
 * минуту) и bin/cron.php (обслуживание, каждые 15 минут), либо ручной запуск
 * из админки (CronController::run → forceRun).
 *
 * Состояние групп — в таблице cron_jobs (last_run/runs/stats).
 *
 * stats() — только запускавшиеся группы (runs>0): строка-маркер last_run,
 * созданная для пропуска группы, в статистику не попадает (как прежний
 * отдельный cron/stats.json не содержал «пропущенных групп»).
 *
 * Исполнение групп (этап E.8) вынесено в CronJobs: очередь задач, дедупликация
 * и обслуживание хранилища со своими бюджетами. Здесь остались реестр групп
 * и расписание (JOBS/tick/forceRun), замок группы и запись статистики
 * (runJob/record), сводки для диспетчера (status/stats). Рабочие методы
 * вызываются под замком группы — порядок захвата не изменился.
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
 * хранения и истёкшие токены активации/сброса. Всё это восстановимо/неusable
 * по истечении срока, поэтому удаление безопасно.
 *
 * v7 (фаза A1): взаимоисключение групп переведено с advisory-локов таблицы
 * locks на единый фасад Lock (flock). Замок группы 'cron_{job}' и общий замок
 * очереди 'worker' (его же берёт bin/worker.php) — файлы фиксированного набора
 * locks/*.lock. Выигрыш: ядро освобождает замок при падении процесса, поэтому
 * TTL, «протухшее занято» и подбор срока больше не нужны. Захват и освобождение
 * живут в одном методе (runJob), кросс-методной передачи дескриптора нет.
 * Поле busy в диспетчере — проба Lock::isHeld (LOCK_SH): видна для любого
 * процесса, без TTL.
 *
 * v7.1 (фаза B1): уборка протухших advisory-строк удалена — с фазы A2 их не
 * создаёт ни один продакшн-путь (группы и воркер на flock, проход планировщика
 * — отметка в meta, замок записи — flock). Таблица locks остаётся только за
 * контрактом Db и его тестами; её удаление — фаза B2.
 *
 * Дедупликация вложений вынесена в отдельную группу 'dedup': backfill старых
 * файлов, уборка блобов-сирот и сверка реестра с диском — работа с диском, её
 * не стоит смешивать с уборкой корзин и бэкапом. Счётчики группы стандартные
 * (processed/purged/failed), поэтому диспетчер показывает её без правок шаблона.
 *
 * Здесь же дочистаются файлы-сироты реакций (Reaction::gcFiles): личные
 * реакции удалённого аккаунта уходят FK-каскадом, а картинки на диске остаются.
 * Уборка — работа cron, а не веб-запроса: страницы раздела «Реакции» только
 * читают, побочного удаления файлов на GET больше нет.
 */
final class Cron
{
    private const TICK_SECONDS = 30;
    private const MAINTENANCE_SECONDS = 900;
    private const DEDUP_SECONDS = 900;
    public const JOBS = [
        'queue'       => ['label' => 'Очередь и отложенные публикации', 'interval' => self::TICK_SECONDS],
        'maintenance' => ['label' => 'Обслуживание хранилища', 'interval' => self::MAINTENANCE_SECONDS],
        'dedup'       => ['label' => 'Дедупликация вложений и реакции', 'interval' => self::DEDUP_SECONDS],
    ];

    /** Выполнить все созревшие группы (CLI/тесты). Веб-запросы это не вызывают. */
    public static function tick(): void
    {
        try {
            foreach (self::JOBS as $job => $meta) {
                $last = (int)(Db::scalar('SELECT last_run FROM cron_jobs WHERE name = ?', [$job]) ?? 0);
                if (time() - $last < (int)$meta['interval']) continue;
                // null — группа занята другим держателем: просто пропускаем.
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

        $error  = '';
        $result = self::runJob($job, $error, true);
        if ($result === null) {
            return ['ok' => false, 'error' => 'Группа уже выполняется — попробуйте через несколько секунд.'];
        }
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
                'busy'             => Lock::isHeld(Lock::jobFile('cron_' . $job)),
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

    /**
     * Прогон группы под её замком. null — замок занят (группа уже выполняется).
     * Замок берётся и освобождается здесь же: владелец и освобождающий — один
     * метод. Отказ по таймауту не ждёт (try-lock), как прежний Db::lock.
     */
    private static function runJob(string $job, ?string &$error = null, bool $force = false): ?array
    {
        $lockFile = Lock::jobFile('cron_' . $job);
        $release  = Lock::guard($lockFile, 0.0, Lock::POLL_US, 'cron:' . $job);
        if ($release === null) {
            // Различаем «занято» и «не удалось открыть файл»: второе — проблема
            // прав на storage/locks, а не работающий сосед. Молчать о ней нельзя.
            if (!Lock::isHeld($lockFile)) {
                error_log('[Cron] не удалось взять замок группы ' . $job . ' — проверьте права на storage/locks');
            }
            return null;
        }

        $started = microtime(true);
        $result  = [];
        $err     = '';
        try {
            $result = match ($job) {
                'queue' => CronJobs::runQueue(),
                'dedup' => CronJobs::runDedup(),
                default => CronJobs::runMaintenance($force),
            };
        } catch (\Throwable $e) {
            $err = $e->getMessage();
            error_log('[Cron] ' . $job . ': ' . $err);
        } finally {
            $release();
        }

        try {
            self::record($job, $result, $started, $err);
        } catch (\Throwable $e) {
            error_log('[Cron] stats: ' . $e->getMessage());
        }

        $error = $err;
        return $result;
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