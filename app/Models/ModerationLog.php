<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;
use App\Core\Paginator;

/**
 * Лог модерации: append-only журнал storage/moderation.jsonl.
 * Каждая запись хранит снапшоты (имя модератора, описание объекта),
 * поэтому лог остаётся осмысленным после удаления тем/сообщений/пользователей.
 */
final class ModerationLog
{
    public const ACTIONS = [
        'topic.pin'     => 'Закрепление темы',
        'topic.unpin'   => 'Открепление темы',
        'topic.close'   => 'Закрытие темы',
        'topic.open'    => 'Открытие темы',
        'topic.move'    => 'Перенос темы',
        'topic.delete'  => 'Удаление темы',
        'post.delete'   => 'Удаление сообщения',
        'report.create' => 'Новая жалоба',
        'report.accept' => 'Жалоба принята',
        'report.reject' => 'Жалоба отклонена',
        'user.delete'   => 'Удаление пользователя',
    ];

    private const LOG = 'moderation';
    private const META = 'moderation/meta';

    public static function add(string $action, int $actorId, string $actorName, string $details, int $topicId = 0): void
    {
        $id = FileDB::mutate(self::META, function (array &$meta): int {
            $meta['next_id'] = (int)($meta['next_id'] ?? 0) + 1;
            return (int)$meta['next_id'];
        });

        FileDB::logAppend(self::LOG, [
            'id'         => $id,
            'action'     => $action,
            'actor_id'   => $actorId,
            'actor_name' => $actorName,
            'details'    => $details,
            'topic_id'   => $topicId,
            'created_at' => time(),
        ]);
    }

    public static function label(string $action): string
    {
        return self::ACTIONS[$action] ?? $action;
    }

    /** Страница лога, свежие записи сверху */
    public static function page(int $page): array
    {
        return FileDB::logSlice(
            self::LOG,
            $page,
            Paginator::PER_PAGE,
            fn (array $a, array $b): int => (int)$b['id'] <=> (int)$a['id'],
            'mod'
        );
    }
}