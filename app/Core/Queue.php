<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Очередь фоновых задач в таблице queue (этап 1 миграции).
 * Обработчики идемпотентны; при сбое задача повторяется до MAX_ATTEMPTS.
 * Уникальные id — AUTOINCREMENT; готовые к выполнению — индекс (status, id).
 * complete() удаляет строку; fail() инкрементит attempts и помечает failed.
 *
 * v6.2 (perf, F14): мёртвые задачи (failed, attempts >= MAX_ATTEMPTS) больше не
 * копятся вечно — gc() убирает их по сроку хранения DEAD_TTL от failed_at.
 * Окно хранения даёт администратору время разобрать инцидент в диспетчере.
 *
 * v7: backoff повторных попыток. pending() возвращает failed-задачу только
 * когда прошла задержка RETRY_DELAYS[attempts] от failed_at (1/5/15/60 мин).
 * Раньше упавшая SMTP-задача ретраилась каждый проход воркера: минутный cron
 * сжигал все 5 попыток за 5 минут недоступности сервера, и письмо умирало.
 * Схема не меняется — отметка «не раньше» живёт в существующем failed_at.
 * Потребители (bin/worker.php, Cron::runQueue) изменения не требуют; count()
 * и stats() по-прежнему показывают весь повторяемый backlog, включая ждущих.
 *
 * v7.1: backoff реально заработал. Порог «не раньше» сравнивается с bound-
 * параметром time(), а Db связывает параметры строками. Левая часть —
 * арифметическое ВЫРАЖЕНИЕ (COALESCE(failed_at,0) + CASE…) без affinity, правая
 * — строка без affinity: SQLite сравнивает такие операнды по порядку типов
 * (INTEGER < TEXT всегда), поэтому условие было истинно ВСЕГДА и упавшая
 * задача возвращалась сразу — backoff не действовал (ровно то, против чего
 * вводился v7). CAST(? AS INTEGER) делает сравнение числовым. Сравнения
 * «колонка vs параметр» (gc/count) этого не требуют: affinity колонки сам
 * приводит параметр к числу.
 */
final class Queue
{
    public const MAX_ATTEMPTS = 5;

    /** Срок хранения мёртвой задачи для разбора инцидента (7 дней). */
    private const DEAD_TTL = 604800;

    /** Задержка перед повторной попыткой (сек) по числу уже сделанных попыток. */
    private const RETRY_DELAYS = [1 => 60, 2 => 300, 3 => 900, 4 => 3600];

    public static function enqueue(string $type, array $payload): int
    {
        Db::run(
            'INSERT INTO queue(type, payload, status, attempts, created_at) VALUES(?, ?, ?, 0, ?)',
            [$type, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'pending', time()]
        );
        return (int)Db::pdo()->lastInsertId();
    }

    /**
     * ГОТОВЫЕ к выполнению задачи, старые сверху: pending — сразу,
     * failed (attempts < MAX) — после backoff от failed_at. Задачи, ждущие
     * задержки, не возвращаются (повторный проход воркера их не холостит).
     * @return array<int, array>
     */
    public static function pending(int $limit = 20): array
    {
        $limit = max(1, $limit);

        // CASE из констант (целые) — безопасно; failed_at NULL (legacy) = готова.
        $case = 'CASE attempts';
        foreach (self::RETRY_DELAYS as $attempt => $delay) {
            $case .= ' WHEN ' . $attempt . ' THEN ' . $delay;
        }
        $case .= ' ELSE 3600 END';

        // Порог времени — CAST(? AS INTEGER): левая часть (COALESCE + CASE)
        // не имеет affinity, а bound-параметр приходит строкой; без CAST
        // SQLite сравнивал бы число со строкой по порядку типов (всегда TRUE)
        // и backoff не действовал бы. См. шапку класса (v7.1).
        $rows = Db::rows(
            'SELECT * FROM queue
              WHERE status = ?
                 OR (status = ? AND attempts < ? AND COALESCE(failed_at, 0) + ' . $case . ' <= CAST(? AS INTEGER))
              ORDER BY id ASC LIMIT ' . $limit,
            ['pending', 'failed', self::MAX_ATTEMPTS, time()]
        );
        return array_map([self::class, 'hydrate'], $rows);
    }

    public static function complete(int $id): void
    {
        Db::run('DELETE FROM queue WHERE id = ?', [$id]);
    }

    public static function fail(array $task, string $error): void
    {
        Db::run(
            'UPDATE queue SET status = ?, attempts = attempts + 1, error = ?, failed_at = ? WHERE id = ?',
            ['failed', mb_substr($error, 0, 500), time(), (int)$task['id']]
        );
    }

    public static function count(): int
    {
        return (int)Db::scalar(
            'SELECT COUNT(*) FROM queue WHERE status = ? OR (status = ? AND attempts < ?)',
            ['pending', 'failed', self::MAX_ATTEMPTS]
        );
    }

    /**
     * Уборка мёртвых задач (F14): failed с исчерпанными попытками, старше
     * DEAD_TTL от failed_at. Живые (pending) и повторяемые (failed, attempts <
     * MAX_ATTEMPTS) не трогаются. $force=true — из cron; иначе вероятностно.
     * @return int число удалённых строк
     */
    public static function gc(bool $force = false): int
    {
        if (!$force && random_int(1, 100) !== 1) return 0;

        return Db::run(
            'DELETE FROM queue
              WHERE status = ? AND attempts >= ? AND failed_at IS NOT NULL AND failed_at < ?',
            ['failed', self::MAX_ATTEMPTS, time() - self::DEAD_TTL]
        );
    }

    /** Сводка очереди для дашборда. */
    public static function stats(): array
    {
        $stats = [
            'total'     => 0,
            'pending'   => 0,
            'retryable' => 0,
            'failed'    => 0,
            'dead'      => 0,
            'by_type'   => [],
        ];

        foreach (Db::rows('SELECT type, status, attempts FROM queue') as $row) {
            $stats['total']++;
            $type = (string)$row['type'];
            $status = (string)$row['status'];
            $attempts = (int)$row['attempts'];

            if (!isset($stats['by_type'][$type])) {
                $stats['by_type'][$type] = ['pending' => 0, 'retryable' => 0, 'dead' => 0];
            }

            if ($status === 'pending') {
                $stats['pending']++;
                $stats['by_type'][$type]['pending']++;
            } elseif ($status === 'failed' && $attempts < self::MAX_ATTEMPTS) {
                $stats['retryable']++;
                $stats['failed']++;
                $stats['by_type'][$type]['retryable']++;
            } elseif ($status === 'failed') {
                $stats['dead']++;
                $stats['failed']++;
                $stats['by_type'][$type]['dead']++;
            }
        }

        ksort($stats['by_type']);
        return $stats;
    }

    /** @return array<string, mixed> */
    private static function hydrate(array $r): array
    {
        $payload = json_decode((string)$r['payload'], true);
        return [
            'id'         => (int)$r['id'],
            'type'       => (string)$r['type'],
            'payload'    => is_array($payload) ? $payload : [],
            'status'     => (string)$r['status'],
            'attempts'   => (int)$r['attempts'],
            'created_at' => (int)$r['created_at'],
            'error'      => (string)($r['error'] ?? ''),
            'failed_at'  => (int)($r['failed_at'] ?? 0),
        ];
    }
}