<?php
declare(strict_types=1);

namespace App\Core;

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
 * Замок группы держится ДО КОНЦА работы (в отличие от короткой проверки):
 * параллельный tick или ручной запуск той же группы отклоняются сразу.
 *
 * Режимы выполнения:
 *  - FPM (есть fastcgi_finish_request): работа откладывается до shutdown —
 *    ответ уже отдан браузеру, сессия закрыта, обрыв клиента не мешает;
 *  - иначе (mod_php/CGI/CLI): синхронно до диспетчеризации, ограниченными
 *    батчами (MAX_BATCHES), чтобы запрос не завис на долгой серии каскадов.
 *
 * Совместимость с настоящим cron: bin/worker.php и bin/cron.php остаются
 * рабочими. Очередь защищена общим storage/queue/worker.lock, задачи
 * идемпотентны, Backup имеет собственный суточный маркер — двойной работы
 * не происходит, какой бы планировщик ни сработал первым.
 *
 * Статистика проходов — storage/cron/stats.json (для дашборда): счётчики,
 * длительность, последняя ошибка. Не имеет права ронять страницу.
 */
final class Cron
{
    /** Интервал группы «очередь», сек. */
    private const TICK_SECONDS = 30;

    /** Интервал группы «обслуживание», сек (15 минут). */
    private const MAINTENANCE_SECONDS = 900;

    /** Размер батча очереди — как в bin/worker.php. */
    private const QUEUE_BATCH = 20;

    /** Сколько батчей за один проход — ограничение времени одного запроса. */
    private const MAX_BATCHES = 10;

    private const STATS = 'cron/stats';

    /** Группы задач: подпись и интервал (используются и в UI админки). */
    public const JOBS = [
        'queue'       => ['label' => 'Очередь и отложенные публикации', 'interval' => self::TICK_SECONDS],
        'maintenance' => ['label' => 'Обслуживание хранилища', 'interval' => self::MAINTENANCE_SECONDS],
    ];

    /** @var array<string, resource> захваты, отложенные до конца ответа */
    private static array $deferred = [];

    /**
     * Главная точка входа (App::run): проверяет срок по каждой группе.
     * Подошедшие группы выполняются сразу или после отдачи ответа (FPM).
     */
    public static function tick(): void
    {
        try {
            foreach (self::JOBS as $job => $meta) {
                $fh = self::acquire($job, (int)$meta['interval']);
                if ($fh === null) continue;

                if (self::canDefer()) {
                    self::$deferred[$job] = $fh; // замок держим до конца работы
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

    /**
     * Shutdown-исполнитель отложенных групп: ответ уже сформирован,
     * закрываем сессию (не блокируем параллельные запросы пользователя),
     * отключаем обрыв по разрыву соединения и отдаём ответ клиенту (FPM).
     */
    public static function runDeferred(): void
    {
        if (self::$deferred === []) return;
        $jobs = self::$deferred;
        self::$deferred = [];

        Session::close();
        ignore_user_abort(true);

        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request(); // сбрасывает буферы и завершает ответ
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
     * Принудительный прогон группы (кнопка в админке): TTL игнорируется,
     * но замок тот же — параллельный проход не запустится.
     * @return array{ok: bool, error?: string, result?: array}
     */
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
        $result = self::runJob($job, $fh, $error);
        if ($error !== '') {
            return ['ok' => false, 'error' => $error, 'result' => $result];
        }
        return ['ok' => true, 'result' => $result];
    }

    /**
     * Сводка для дашборда: интервал, последний проход, ближайший срок,
     * счётчики, длительность, последняя ошибка, «выполняется сейчас».
     */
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

    /**
     * Захват группы: TTL-маркер + неблокирующий flock на всё время работы.
     * Возвращает открытый handle (держатель обязан передать его в runJob)
     * или null — срок не подошёл / группа уже выполняется.
     * @return resource|null
     */
    private static function acquire(string $job, int $interval, bool $force = false)
    {
        $marker = STORAGE_PATH . '/cron/' . $job . '.lock';

        if (!$force) {
            clearstatcache(true, $marker);
            if (is_file($marker) && time() - (int)@filemtime($marker) < $interval) return null;
        }

        FileDB::ensureDir(STORAGE_PATH . '/cron');
        // fopen 'c+' создаёт маркер, если его ещё нет: свежий mtime от нашего же
        // fopen не должен считаться «соседним процессом» в двойной проверке ниже.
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
                return null; // соседний процесс успел отработать
            }
        }

        @touch($marker); // срок отсчитывается от начала прохода
        return $fh;
    }

    /** Проба замка для виджета: занят — группа выполняется прямо сейчас. */
    private static function isBusy(string $job): bool
    {
        $marker = STORAGE_PATH . '/cron/' . $job . '.lock';
        clearstatcache(true, $marker);
        if (!is_file($marker)) return false; // не создаём маркер пробой — сдвинет первый проход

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

    /**
     * Выполняет группу, пишет статистику и освобождает захват.
     * $error — сообщение сбоя группы (для forceRun), '' при успехе.
     */
    private static function runJob(string $job, $fh, ?string &$error = null): array
    {
        $started = microtime(true);
        $result  = [];
        $err     = '';
        try {
            $result = $job === 'queue' ? self::runQueue() : self::runMaintenance();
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

    /**
     * Очередь: отложенные публикации + задачи queue.jsonl (типы как в
     * bin/worker.php). Общий worker.lock исключает пересечение с воркером.
     * @return array{processed: int, failed: int, published: int, scheduled_failed: int}
     */
    private static function runQueue(): array
    {
        $result = ['processed' => 0, 'failed' => 0, 'published' => 0, 'scheduled_failed' => 0];

        $lockDir = STORAGE_PATH . '/queue';
        FileDB::ensureDir($lockDir);
        $lock = @fopen($lockDir . '/worker.lock', 'c+');
        if ($lock === false) return $result;
        if (!@flock($lock, LOCK_EX | LOCK_NB)) {
            @fclose($lock);
            return $result; // bin/worker.php уже трудится
        }

        try {
            // Отложенные публикации — до очереди (как в bin/worker.php).
            try {
                $pub = ScheduledTopic::publishDue(self::QUEUE_BATCH);
                $result['published']        = (int)$pub['published'];
                $result['scheduled_failed'] = (int)$pub['failed'];
            } catch (\Throwable $e) {
                error_log('[Cron] publishDue: ' . $e->getMessage());
            }

            $attempted = [];
            for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
                // Задачу, уже обработанную в этом проходе, повторно не берём:
                // retryable-задача остаётся в очереди для следующего прохода.
                $tasks = [];
                foreach (Queue::pending(self::QUEUE_BATCH) as $t) {
                    if (!isset($attempted[(int)$t['id']])) $tasks[] = $t;
                }
                if ($tasks === []) break;

                foreach ($tasks as $task) {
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
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }

        return $result;
    }

    /** Обработчики задач — те же, что в bin/worker.php. */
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

    /**
     * Обслуживание: то же, что bin/cron.php (без Installer — он уже выполнен
     * в App::run до tick). Актор уборки — «Система»: проход мог быть запущен
     * запросом любого пользователя, приписывать ему уборку нельзя.
     * @return array{purged: int}
     */
    private static function runMaintenance(): array
    {
        StorageGC::run(true);      // осиротевшие lock-сайдкары
        FileDB::gcTmp(true);       // осиротевшие *.tmp

        $trashDir = STORAGE_PATH . '/trash';
        $before   = is_dir($trashDir) ? (glob($trashDir . '/*', GLOB_ONLYDIR) ?: []) : [];
        FileDB::gcTrash(true);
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

        Cache::gc(true);           // протухший кэш (+ opcache_invalidate)
        Profiler::gc(true);        // старые cpu/slow логи
        RateLimiter::gc(true);     // старые счётчики лимитов
        Backup::maybeRun(true);    // ежедневный снапшот (внутри сам проверяет сутки)

        return ['purged' => count($purged)];
    }

    /** Накопительная статистика проходов (storage/cron/stats.json). */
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
