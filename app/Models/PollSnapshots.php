<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;

/**
 * Снапшоты голосов опросов: архив перед сбросом (replace) и удалением (forget).
 * Вынесено из Poll — это архивная сторона модели, отдельно от определений,
 * голосования и панели (этап E.4, тот же приём, что Post → PostTrash и
 * Topic → TopicTrash).
 *
 * Инварианты сохранены дословно:
 *  - snapshot вызывается ВНУТРИ транзакции replace/forget, ДО сброса голосов:
 *    определение и карта голосов ещё живы и читаются через Poll::find/votes;
 *  - собственный Db::tx снапшота — savepoint при вложенности (как и прежде):
 *    сбой снапшота ловится try/catch и НЕ роняет правку/удаление;
 *  - пустые голоса не снапшотим; id монотонен (микросекунды, но больше уже
 *    сохранённых); retention — не более MAX_SNAPSHOTS на тему;
 *  - строки poll_snapshots вне корзины: GC их не вычищает, они попадают в
 *    бэкап снапшотом БД и переживают удаление опроса/темы.
 *
 * Вызывающие не меняются: Poll::MAX_SNAPSHOTS остался константой-ссылкой,
 * replace/forget зовут PollSnapshots::snapshot. Per-request снапшот
 * определений Poll::$defs не затрагивается.
 */
final class PollSnapshots
{
    /** Не более стольки снапшотов голосов на тему. */
    public const MAX_SNAPSHOTS = 20;

    /**
     * Снапшот голосов перед сбросом (replace) или удалением (forget):
     * строка poll_snapshots — вне корзины, не вычищается GC, попадает в бэкап.
     * Пустые голоса не снапшотим. Сбой снапшота не роняет операцию.
     */
    public static function snapshot(int $topicId, string $reason): void
    {
        $poll = Poll::find($topicId);
        if ($poll === null) return;
        $votes = Poll::votes($topicId);
        if ($votes === []) return;

        try {
            Db::tx(static function () use ($topicId, $reason, $poll, $votes): void {
                // Монотонный id: микросекунды, но больше уже сохранённых.
                $id  = (int)round(microtime(true) * 1e6);
                $max = (int)(Db::scalar('SELECT COALESCE(MAX(id), 0) FROM poll_snapshots WHERE topic_id = ?', [$topicId]) ?? 0);
                if ($max >= $id) $id = $max + 1;

                Db::run(
                    'INSERT INTO poll_snapshots(topic_id, id, reason, poll, votes, saved_at) VALUES(?, ?, ?, ?, ?, ?)',
                    [
                        $topicId, $id, $reason,
                        json_encode($poll, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        json_encode($votes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        time(),
                    ]
                );
                self::pruneSnapshots($topicId);
            });
        } catch (\Throwable $e) {
            error_log('[Poll] снапшот голосов не сохранён: ' . $e->getMessage());
        }
    }

    /** Не более MAX_SNAPSHOTS снапшотов на тему: id монотонен, старые — с наименьшим. */
    private static function pruneSnapshots(int $topicId): void
    {
        Db::run(
            'DELETE FROM poll_snapshots
              WHERE topic_id = ?
                AND id NOT IN (SELECT id FROM poll_snapshots WHERE topic_id = ?
                                ORDER BY id DESC LIMIT ' . self::MAX_SNAPSHOTS . ')',
            [$topicId, $topicId]
        );
    }
}