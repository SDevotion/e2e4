<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;
use App\Core\Paginator;

/**
 * Жалобы пользователей на темы, сообщения и пользователей.
 * Append-only журнал storage/reports.jsonl: статус меняется дозаписью
 * строки с тем же id. Снапшоты (название объекта, имя автора) хранятся
 * в самой жалобе, поэтому она остаётся читаемой после удаления объекта.
 */
final class Report
{
    public const TYPES = ['topic' => 'Тема', 'post' => 'Сообщение', 'user' => 'Пользователь'];
    public const STATUSES = ['open' => 'Открыта', 'accepted' => 'Принята', 'rejected' => 'Отклонена'];
    public const MAX_REASON = 500;

    private const LOG = 'reports';
    private const META = 'reports/meta';

    public static function create(array $fields): array
    {
        $id = FileDB::mutate(self::META, function (array &$meta): int {
            $meta['next_id'] = (int)($meta['next_id'] ?? 0) + 1;
            return (int)$meta['next_id'];
        });

        $report = [
            'id'            => $id,
            'type'          => (string)$fields['type'],
            'target_id'     => (int)$fields['target_id'],
            'topic_id'      => (int)($fields['topic_id'] ?? 0),
            'target_title'  => (string)($fields['target_title'] ?? ''),
            'author_id'     => (int)$fields['author_id'],
            'author_name'   => (string)$fields['author_name'],
            'reason'        => (string)$fields['reason'],
            'created_at'    => time(),
            'status'        => 'open',
            'resolved_by'   => 0,
            'resolved_name' => '',
            'resolved_at'   => 0,
        ];
        FileDB::logAppend(self::LOG, $report);
        return $report;
    }

    /** Все жалобы, свежие сверху */
    public static function all(): array
    {
        $rows = FileDB::logRead(self::LOG);
        usort($rows, fn (array $a, array $b): int => (int)$b['id'] <=> (int)$a['id']);
        return $rows;
    }

    public static function find(int $id): ?array
    {
        foreach (FileDB::logRead(self::LOG) as $row) {
            if ((int)$row['id'] === $id) return $row;
        }
        return null;
    }

    /** Страница жалоб с фильтром по статусу (all — без фильтра) */
    public static function page(int $page, string $status = 'open'): array
    {
        $rows = self::all();
        if ($status !== 'all' && isset(self::STATUSES[$status])) {
            $rows = array_values(array_filter($rows, fn (array $r): bool => (string)($r['status'] ?? 'open') === $status));
        }
        return Paginator::paginate($rows, $page);
    }

    /** Счётчики по статусам для вкладок панели */
    public static function counts(): array
    {
        $counts = ['open' => 0, 'accepted' => 0, 'rejected' => 0, 'all' => 0];
        foreach (FileDB::logRead(self::LOG) as $row) {
            $status = (string)($row['status'] ?? 'open');
            if (isset($counts[$status])) $counts[$status]++;
            $counts['all']++;
        }
        return $counts;
    }

    /** Есть ли уже открытая жалоба этого автора на тот же объект */
    public static function hasOpen(int $authorId, string $type, int $targetId, int $topicId = 0): bool
    {
        foreach (FileDB::logRead(self::LOG) as $row) {
            if ((string)($row['status'] ?? 'open') === 'open'
                && (int)$row['author_id'] === $authorId
                && (string)($row['type'] ?? '') === $type
                && (int)$row['target_id'] === $targetId
                && (int)($row['topic_id'] ?? 0) === $topicId) {
                return true;
            }
        }
        return false;
    }

    /** Принять/отклонить открытую жалобу. Возвращает обновлённую запись либо null */
    public static function resolve(int $id, string $status, int $moderatorId, string $moderatorName): ?array
    {
        if (!isset(self::STATUSES[$status]) || $status === 'open') return null;
        $report = self::find($id);
        if (!$report || (string)($report['status'] ?? 'open') !== 'open') return null;

        $report['status']        = $status;
        $report['resolved_by']   = $moderatorId;
        $report['resolved_name'] = $moderatorName;
        $report['resolved_at']   = time();
        FileDB::logAppend(self::LOG, $report);
        return $report;
    }

    /** Удаление жалоб на тему и на сообщения внутри неё (при удалении темы) */
    public static function forgetForTopic(int $topicId): void
    {
        foreach (FileDB::logRead(self::LOG) as $row) {
            $type = (string)($row['type'] ?? '');
            if (($type === 'topic' && (int)$row['target_id'] === $topicId)
                || ($type === 'post' && (int)($row['topic_id'] ?? 0) === $topicId)) {
                FileDB::logAppend(self::LOG, ['id' => (int)$row['id'], 'deleted' => true]);
            }
        }
    }

    /** Удаление жалоб на конкретное сообщение (при удалении сообщения) */
    public static function forgetForPost(int $topicId, int $postId): void
    {
        foreach (FileDB::logRead(self::LOG) as $row) {
            if ((string)($row['type'] ?? '') === 'post'
                && (int)$row['target_id'] === $postId
                && (int)($row['topic_id'] ?? 0) === $topicId) {
                FileDB::logAppend(self::LOG, ['id' => (int)$row['id'], 'deleted' => true]);
            }
        }
    }

    /** Удаление жалоб, поданных пользователем или на его профиль (при удалении аккаунта) */
    public static function forgetForUser(int $userId): void
    {
        foreach (FileDB::logRead(self::LOG) as $row) {
            if ((int)$row['author_id'] === $userId
                || ((string)($row['type'] ?? '') === 'user' && (int)$row['target_id'] === $userId)) {
                FileDB::logAppend(self::LOG, ['id' => (int)$row['id'], 'deleted' => true]);
            }
        }
    }
}