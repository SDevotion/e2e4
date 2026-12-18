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
 */
final class Queue
{
    public const MAX_ATTEMPTS = 5;

    /** Срок хранения мёртвой задачи для разбора инцидента (7 дней). */
    private const DEAD_TTL = 604800;

    public static function enqueue(string $type, array $payload): int
    {
        Db::run(
            'INSERT INTO queue(type, payload, status, attempts, created_at) VALUES(?, ?, ?, 0, ?)',
            [$type, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'pending', time()]
        );
        return (int)Db::pdo()->lastInsertId();
    }

    /**
     * Готовые к выполнению задачи, старые сверху.
     * @return array<int, array>
     */
    public static function pending(int $limit = 20): array
    {
        $limit = max(1, $limit);
        $rows = Db::rows(
            'SELECT * FROM queue WHERE status = ? OR (status = ? AND attempts < ?) ORDER BY id ASC LIMIT ' . $limit,
            ['pending', 'failed', self::MAX_ATTEMPTS]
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