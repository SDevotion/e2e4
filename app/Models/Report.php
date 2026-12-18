<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;
use App\Core\Paginator;

/**
 * Жалобы: таблица reports в SQLite (этап 5A).
 *
 * Append-only журнал storage/reports.jsonl и счётчик reports/meta.json больше
 * не нужны: id выдаёт AUTOINCREMENT, решение по жалобе — атомарный
 * UPDATE ... WHERE status = 'open' (двойное решение невозможно даже при
 * параллельных запросах), снятие жалоб вместе с контентом — DELETE одной
 * транзакцией вместо tombstone-строк и компакции журнала.
 *
 * forgetFor*() по-прежнему возвращают id снятых жалоб — чтобы удаление жалоб
 * вместе с контентом попадало в лог модерации, а не происходило молча.
 */
final class Report
{
    public const TYPES = ['topic' => 'Тема', 'post' => 'Сообщение', 'user' => 'Пользователь'];
    public const STATUSES = ['open' => 'Открыта', 'accepted' => 'Принята', 'rejected' => 'Отклонена'];
    public const MAX_REASON = 500;

    private const COLUMNS = 'id, type, target_id, topic_id, target_title, author_id, author_name,
        reason, created_at, status, resolved_by, resolved_name, resolved_at';

    public static function create(array $fields): array
    {
        $row = [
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

        Db::run(
            'INSERT INTO reports(type, target_id, topic_id, target_title, author_id, author_name,
                    reason, created_at, status, resolved_by, resolved_name, resolved_at)
             VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            array_values($row)
        );

        return ['id' => (int)Db::pdo()->lastInsertId()] + $row;
    }

    /** Все жалобы, свежие сверху. */
    public static function all(): array
    {
        return self::select();
    }

    public static function find(int $id): ?array
    {
        $row = Db::row('SELECT ' . self::COLUMNS . ' FROM reports WHERE id = ?', [$id]);
        return $row === null ? null : self::cast($row);
    }

    public static function page(int $page, string $status = 'open'): array
    {
        $rows = ($status !== 'all' && isset(self::STATUSES[$status]))
            ? self::select('status = ?', [$status])
            : self::select();

        return Paginator::paginate($rows, $page);
    }

    public static function counts(): array
    {
        $counts = ['open' => 0, 'accepted' => 0, 'rejected' => 0, 'all' => 0];
        foreach (Db::rows('SELECT status, COUNT(*) AS n FROM reports GROUP BY status') as $row) {
            $status = (string)$row['status'];
            $n = (int)$row['n'];
            if (isset($counts[$status])) $counts[$status] += $n;
            $counts['all'] += $n;
        }
        return $counts;
    }

    public static function hasOpen(int $authorId, string $type, int $targetId, int $topicId = 0): bool
    {
        return Db::scalar(
            'SELECT 1 FROM reports
              WHERE status = ? AND author_id = ? AND type = ? AND target_id = ? AND topic_id = ?
              LIMIT 1',
            ['open', $authorId, $type, $targetId, $topicId]
        ) !== null;
    }

    /** Решение по жалобе: только из статуса «открыта» и только один раз. */
    public static function resolve(int $id, string $status, int $moderatorId, string $moderatorName): ?array
    {
        if (!isset(self::STATUSES[$status]) || $status === 'open') return null;

        return Db::tx(static function () use ($id, $status, $moderatorId, $moderatorName): ?array {
            $changed = Db::run(
                'UPDATE reports SET status = ?, resolved_by = ?, resolved_name = ?, resolved_at = ?
                  WHERE id = ? AND status = ?',
                [$status, $moderatorId, $moderatorName, time(), $id, 'open']
            );
            if ($changed === 0) return null;

            $row = Db::row('SELECT ' . Report::COLUMNS . ' FROM reports WHERE id = ?', [$id]);
            return $row === null ? null : Report::cast($row);
        });
    }

    /**
     * Удаление жалоб на тему и на сообщения внутри неё (при удалении темы).
     * @return int[] id снятых жалоб
     */
    public static function forgetForTopic(int $topicId): array
    {
        return self::forgetWhere(
            '(type = ? AND target_id = ?) OR (type = ? AND topic_id = ?)',
            ['topic', $topicId, 'post', $topicId]
        );
    }

    /**
     * Удаление жалоб на конкретное сообщение.
     * @return int[] id снятых жалоб
     */
    public static function forgetForPost(int $topicId, int $postId): array
    {
        return self::forgetForPostBatch($topicId, [$postId]);
    }

    /**
     * Батч: удаление жалоб на набор сообщений темы — один запрос вместо скана журнала.
     * @return int[] id снятых жалоб
     */
    public static function forgetForPostBatch(int $topicId, array $postIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $postIds)));
        if ($ids === []) return [];

        $in = implode(', ', array_fill(0, count($ids), '?'));
        return self::forgetWhere(
            'type = ? AND topic_id = ? AND target_id IN (' . $in . ')',
            array_merge(['post', $topicId], $ids)
        );
    }

    /**
     * Удаление жалоб, поданных пользователем или на его профиль.
     * @return int[] id снятых жалоб
     */
    public static function forgetForUser(int $userId): array
    {
        return self::forgetWhere('author_id = ? OR (type = ? AND target_id = ?)', [$userId, 'user', $userId]);
    }

    /** Список id и DELETE в одной транзакции: лог модерации получает точный состав. */
    private static function forgetWhere(string $where, array $params): array
    {
        return Db::tx(static function () use ($where, $params): array {
            $ids = array_map(
                static fn (array $row): int => (int)$row['id'],
                Db::rows('SELECT id FROM reports WHERE ' . $where . ' ORDER BY id', $params)
            );
            if ($ids === []) return [];

            Db::run('DELETE FROM reports WHERE ' . $where, $params);
            return $ids;
        });
    }

    /** @return array<int, array<string, mixed>> */
    private static function select(string $where = '', array $params = []): array
    {
        $sql = 'SELECT ' . self::COLUMNS . ' FROM reports'
             . ($where !== '' ? ' WHERE ' . $where : '')
             . ' ORDER BY id DESC';

        return array_map(static fn (array $row): array => self::cast($row), Db::rows($sql, $params));
    }

    /** Приведение типов: контракт строки жалобы прежний (id и счётчики — int). */
    private static function cast(array $row): array
    {
        return [
            'id'            => (int)$row['id'],
            'type'          => (string)$row['type'],
            'target_id'     => (int)$row['target_id'],
            'topic_id'      => (int)$row['topic_id'],
            'target_title'  => (string)$row['target_title'],
            'author_id'     => (int)$row['author_id'],
            'author_name'   => (string)$row['author_name'],
            'reason'        => (string)$row['reason'],
            'created_at'    => (int)$row['created_at'],
            'status'        => (string)$row['status'],
            'resolved_by'   => (int)$row['resolved_by'],
            'resolved_name' => (string)$row['resolved_name'],
            'resolved_at'   => (int)$row['resolved_at'],
        ];
    }
}