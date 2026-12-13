<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Лёгкая очередь фоновых задач на append-only журнале storage/queue.jsonl.
 * Обработчики идемпотентны; при сбое задача повторяется до MAX_ATTEMPTS.
 * v3.4: stats() для дашборда (pending/retryable/failed/dead, по типам).
 * v5 (perf): pending() кэшируется по версии журнала; очередь компактируется.
 */
final class Queue
{
    private const LOG = 'queue';
    private const META = 'queue/meta';
    public const MAX_ATTEMPTS = 5;

    public static function enqueue(string $type, array $payload): int
    {
        $id = FileDB::mutate(self::META, function (array &$meta): int {
            $meta['next_id'] = (int)($meta['next_id'] ?? 0) + 1;
            return (int)$meta['next_id'];
        }, false);

        FileDB::logAppend(self::LOG, [
            'id'         => $id,
            'type'       => $type,
            'payload'    => $payload,
            'status'     => 'pending',
            'attempts'   => 0,
            'created_at' => time(),
        ]);
        return $id;
    }

    /**
     * Готовые к выполнению задачи, старые сверху. Список кэшируется по версии
     * журнала (mtime:size:inode): enqueue/complete/fail меняют файл → пересчёт;
     * между записями повторные pending() (тик cron + воркер + дашборд) не парсят
     * журнал. Компакция держит журнал ~размером живых задач, а не всей истории.
     * @return array<int, array>
     */
    public static function pending(int $limit = 20): array
    {
        $file = STORAGE_PATH . '/' . self::LOG . '.jsonl';
        $version = Cache::fileVersion($file);
        $key = $version !== null ? Cache::prefix() . ':queue:pending:' . $version : null;

        $ready = $key !== null ? Cache::get($key) : null;
        if (!is_array($ready)) {
            $ready = [];
            foreach (FileDB::logRead(self::LOG) as $row) {
                $status = (string)($row['status'] ?? 'pending');
                $attempts = (int)($row['attempts'] ?? 0);
                if ($status === 'pending' || ($status === 'failed' && $attempts < self::MAX_ATTEMPTS)) {
                    $ready[] = $row;
                }
            }
            usort($ready, fn (array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']);
            if ($key !== null) Cache::set($key, $ready);
        }

        return array_slice($ready, 0, $limit);
    }

    public static function complete(int $id): void
    {
        FileDB::logAppend(self::LOG, ['id' => $id, 'deleted' => true]);
    }

    public static function fail(array $task, string $error): void
    {
        $task['status'] = 'failed';
        $task['attempts'] = (int)($task['attempts'] ?? 0) + 1;
        $task['error'] = mb_substr($error, 0, 500);
        $task['failed_at'] = time();
        FileDB::logAppend(self::LOG, $task);
    }

    public static function count(): int
    {
        return count(self::pending(PHP_INT_MAX));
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

        foreach (FileDB::logRead(self::LOG) as $row) {
            $stats['total']++;
            $type = (string)($row['type'] ?? '?');
            $status = (string)($row['status'] ?? 'pending');
            $attempts = (int)($row['attempts'] ?? 0);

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
}