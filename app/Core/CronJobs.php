<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\Attachment;
use App\Models\ModerationLog;
use App\Models\Post;
use App\Models\Reaction;
use App\Models\Reads;
use App\Models\ScheduledTopic;
use App\Models\Topic;
use App\Models\User;

/**
 * Исполнение фоновых групп: очередь задач, дедупликация и обслуживание
 * хранилища. Вынесено из Cron — это рабочая сторона планировщика, отдельно от
 * реестра групп, расписания, замков и статистики (этап E.8, тот же приём, что
 * Topic → TopicList и User → UserPurge).
 *
 * Инварианты порядка сохранены дословно:
 *  - методы вызываются Cron::runJob ПОД замком группы (cron_{job}), поэтому
 *    замок воркера берётся строго под ним: ранги группа 3 → воркер 5 → запись
 *    7 → сущность 10 не меняются; сам этот класс замок группы не берёт;
 *  - runQueue берёт общий замок worker (его же держит bin/worker.php) и
 *    отпускает его в finally; занятый воркер — нулевые счётчики, а не ошибка;
 *  - бюджет очереди — budgetSeconds(), число проходов — MAX_BATCHES, одна
 *    задача за проход пробуется один раз (attempted), сбой задачи не роняет
 *    группу: Queue::fail + счётчик failed;
 *  - обслуживание: force — без бюджета (PHP_FLOAT_MAX), плановый проход — 30 с;
 *    каждая уборка в своём try/catch, сбой одной не отменяет остальные;
 *    Db::optimize() — после уборок;
 *  - метки прочитанного убираются не чаще раза в час (отметка в meta).
 *
 * Формы результатов групп прежние (processed/failed/published/scheduled_failed/
 * purged) — их читает Cron::record и шаблон диспетчера. Расписание, JOBS,
 * замки групп и накопление статистики остались на фасаде Cron.
 */
final class CronJobs
{
    private const QUEUE_BATCH = 20;
    private const MAX_BATCHES = 10;

    /** Не чаще раза в час: уборка меток прочитанного по всему форуму. */
    private const READS_GC_SECONDS = 3600;
    private const READS_GC_MARKER = 'gc_reads_orphans_at';

    private static function budgetSeconds(): float
    {
        return 30.0; // CLI-воркер / тесты / ручной запуск из админки
    }

    // ---------- Исполнение ----------

    /** @return array{processed: int, failed: int, published: int, scheduled_failed: int} */
    public static function runQueue(): array
    {
        $result = ['processed' => 0, 'failed' => 0, 'published' => 0, 'scheduled_failed' => 0];

        // Общий замок очереди с bin/worker.php — двойная обработка исключена.
        $release = Lock::guard(Lock::jobFile('worker'), 0.0, Lock::POLL_US, 'worker');
        if ($release === null) return $result;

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
            $release();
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
     * Файлы-сироты реакций убираются здесь же (Reaction::gcFiles): каталог
     * мал, скан дешёвый, проверка только по живости id. Сбой уборки реакций
     * не отменяет уборку вложений — каждая в своём try/catch.
     *
     * @return array{processed: int, purged: int, failed: int}
     */
    public static function runDedup(): array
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

        try {
            $result['purged'] += Reaction::gcFiles();
        } catch (\Throwable $e) {
            $result['failed']++;
            error_log('[Cron] reaction files gc: ' . $e->getMessage());
        }

        return $result;
    }

    /** @return array{purged: int} */
    public static function runMaintenance(bool $force = false): array
    {
        // Ручной запуск (force) — без бюджета; плановый CLI-проход — 30 с.
        $budget      = $force ? PHP_FLOAT_MAX : 30.0;
        $allowBackup = true;
        $deadline    = microtime(true) + $budget;

        StorageGC::run(true);
        Files::gcTmp(true);
        Attachment::gc(true);

        // Legacy-каталоги корзины (trash/*) — дочистка файлового хвоста старых
        // версий; на чистой установке их нет. Новая корзина сообщений — в БД.
        $trashDir = STORAGE_PATH . '/trash';
        $before   = is_dir($trashDir) ? (glob($trashDir . '/*', GLOB_ONLYDIR) ?: []) : [];
        $trashBudget = $deadline - microtime(true);
        Files::gcTrash(true, $trashBudget > 0 ? $trashBudget : 0.001);
        $after  = is_dir($trashDir) ? (glob($trashDir . '/*', GLOB_ONLYDIR) ?: []) : [];
        $purgedDirs = array_values(array_diff($before, $after));

        if ($purgedDirs !== []) {
            $names = array_map(static fn (string $path): string => basename($path), $purgedDirs);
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

        // Корзина сообщений в БД: TTL-уборка строк trash_posts вместе с
        // помеченными вложениями (Blobs::release освобождает файлы без ссылок).
        $purgedRows = 0;
        if (microtime(true) < $deadline) {
            try {
                $purgedRows = Post::gcTrash(max(0.001, $deadline - microtime(true)));
            } catch (\Throwable $e) {
                error_log('[Cron] trash_posts gc: ' . $e->getMessage());
            }
        }
        if ($purgedRows > 0) {
            ModerationLog::add(
                'storage.gc',
                ModerationLog::SYSTEM_ID,
                '',
                'Плановая уборка: окончательно удалено сообщений из корзины — ' . $purgedRows,
                0,
                ['posts' => $purgedRows]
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

        return ['purged' => count($purgedDirs) + $purgedRows];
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
     *  - истёкшие токены активации/сброса: по expires_at они уже неusable.
     *
     * Уборки advisory-строк здесь больше нет (фаза B1): замки групп, воркера и
     * записей планировщика — flock, ядро снимает их само; проход планировщика —
     * отметка в meta. Чистить в таблице locks нечего.
     */
    private static function gcOperational(): void
    {
        try {
            Queue::gc(true);
        } catch (\Throwable $e) {
            error_log('[Cron] queue gc: ' . $e->getMessage());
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

}