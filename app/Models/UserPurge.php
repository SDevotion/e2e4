<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;
use App\Core\Queue;
use App\Core\RateLimiter;
use App\Core\RememberMe;

/**
 * Фоновый каскад удаления аккаунта: уборка контента и личных данных батчами.
 * Вынесено из User — это worker-сторона модели, отдельно от чтений, профиля
 * и правок записи (этап E.6, тот же приём, что Post → PostTrash и
 * ScheduledTopic → ScheduledPublish).
 *
 * Инварианты порядка сохранены дословно:
 *  - отложенные публикации убираются ОДНАЖДЫ и ДО каскада по темам: созревший
 *    черновик не должен опубликоваться посреди уборки (флаг scheduled_done);
 *  - след пользователя собирается по индексам (свои темы + темы с его
 *    сообщениями), пересобирается на каждый батч и только сжимается;
 *  - за вызов не более PURGE_BATCH тем и не дольше PURGE_BUDGET секунд;
 *    прогресс (cursor + счётчики) уходит в payload следующей задачи, сводка
 *    user.purge пишется ТОЛЬКО в финале;
 *  - своя тема уходит через Topic::delete (сам ставит topic.purge и убирает
 *    вложения), чужая — точечно Post::deleteMany + Topic::refreshAfterDelete;
 *  - финал: личные файлы/токены/жалобы, свободные черновики вложений,
 *    троттлинги, счётчик роли и запись — через User::removeFromIndex.
 *
 * Вызывающие (Cron::runTask, bin/worker.php, тесты) не меняются:
 * User::purge() остался тонкой обёрткой. Счётчиками ролей владеет фасад User
 * (create/setRole пишут их в той же транзакции), поэтому финальная уборка
 * записи идёт через его публичный removeFromIndex.
 */
final class UserPurge
{
    /** Каскад удаления: лимит тем за вызов и бюджет времени (возобновляемые батчи). */
    private const PURGE_BATCH = 25;
    private const PURGE_BUDGET = 0.25;

    /**
     * Фоновый каскад (bin/worker.php). Идемпотентен и возобновляем: за вызов
     * обрабатывается не более PURGE_BATCH тем и не дольше PURGE_BUDGET секунд;
     * прогресс (cursor + счётчики) переносится в payload следующей задачи.
     */
    public static function purge(array $payload): void
    {
        $id = (int)($payload['id'] ?? 0);
        if ($id <= 0) return;

        $username = (string)($payload['username'] ?? '');
        $email    = (string)($payload['email'] ?? '');
        $role     = (string)($payload['role'] ?? 'user');
        $actorId  = (int)($payload['actor_id'] ?? 0);
        $actorName = (string)($payload['actor_name'] ?? '');

        $cursor            = (int)($payload['cursor'] ?? 0);
        $scheduledDone     = !empty($payload['scheduled_done']);
        $topicsDeleted     = (int)($payload['topics_deleted'] ?? 0);
        $postsDeleted      = (int)($payload['posts_deleted'] ?? 0);
        $reportsRemovedCnt = (int)($payload['reports_removed'] ?? 0);
        $scheduledDeleted  = (int)($payload['scheduled_deleted'] ?? 0);

        // Отложенные публикации автора — один раз, ДО каскада по темам:
        // созревший черновик не должен опубликоваться посреди уборки.
        if (!$scheduledDone) {
            foreach (ScheduledTopic::forgetForUser($id) as $item) {
                $scheduledDeleted++;
                ModerationLog::recordAs(
                    $payload,
                    'scheduled.delete',
                    'Отложенная публикация #' . (int)$item['id'] . ' «' . $item['title'] . '» (статус: '
                        . ScheduledTopic::statusLabel((string)$item['status'])
                        . ', планировалась на ' . format_date((int)$item['publish_at'])
                        . ') — каскад удаления аккаунта ' . $username,
                    0,
                    ['scheduled_id' => (int)$item['id'], 'user_id' => $id, 'cascade' => 'user.purge']
                );
            }
        }

        // Каскад только по затронутым темам (F4/F9): свои темы автора + темы с
        // его сообщениями. Оба множества — по индексам, не полным сканом.
        // Множество пересобирается на каждый батч и только сжимается (жертва
        // заблокирована, новый контент не появляется); курсор даёт прогресс.
        $affected = [];
        foreach (Db::rows('SELECT id FROM topics WHERE author_id = ?', [$id]) as $r) {
            $affected[(int)$r['id']] = true;
        }
        foreach (Db::rows('SELECT DISTINCT topic_id FROM posts WHERE author_id = ?', [$id]) as $r) {
            $affected[(int)$r['topic_id']] = true;
        }
        $ids = array_keys($affected);
        sort($ids);

        $processed = 0;
        $started = microtime(true);
        $remaining = false;

        foreach ($ids as $topicId) {
            if ($topicId <= $cursor) continue;
            if ($processed >= self::PURGE_BATCH || microtime(true) - $started > self::PURGE_BUDGET) {
                $remaining = true;
                break;
            }
            $topic = Topic::find($topicId);
            if (!$topic) { $cursor = $topicId; continue; }

            if ((int)$topic['author_id'] === $id) {
                $title = (string)$topic['title'];
                $count = (int)$topic['posts_count'];
                Topic::delete($topicId, $actorId, $actorName); // сам поставит topic.purge и уберёт вложения
                $topicsDeleted++;
                $postsDeleted += $count;
                ModerationLog::recordAs(
                    $payload,
                    'topic.delete',
                    'Тема «' . $title . '» (сообщений: ' . $count . ') — каскад удаления аккаунта ' . $username,
                    0,
                    ['topic_id' => $topicId, 'user_id' => $id, 'cascade' => 'user.purge']
                );
            } else {
                // Сообщения жертвы в чужой теме — точечно по индексу, а не
                // чтением метаданных всех сообщений темы (F9).
                $victim = [];
                foreach (Db::rows('SELECT id FROM posts WHERE topic_id = ? AND author_id = ? ORDER BY id', [$topicId, $id]) as $postRow) {
                    $victim[] = (int)$postRow['id'];
                }
                if ($victim !== []) {
                    $forgotten = [];
                    $removed = Post::deleteMany($topicId, $victim, $id, $forgotten);
                    Topic::refreshAfterDelete($topicId);
                    $postsDeleted += $removed;
                    if ($removed > 0) {
                        ModerationLog::recordAs(
                            $payload,
                            'post.delete',
                            'В теме «' . $topic['title'] . '» удалено сообщений: ' . $removed
                                . ' (автор: ' . $username . ') — каскад удаления аккаунта',
                            $topicId,
                            ['post_ids' => $victim, 'user_id' => $id, 'cascade' => 'user.purge']
                        );
                    }
                    if ($forgotten !== []) {
                        $reportsRemovedCnt += count($forgotten);
                        ModerationLog::recordAs(
                            $payload,
                            'report.purge',
                            'Снято жалоб: ' . count($forgotten) . ' (' . ModerationLog::idList($forgotten)
                                . ') — удалены сообщения автора ' . $username,
                            $topicId,
                            ['report_ids' => $forgotten, 'user_id' => $id]
                        );
                    }
                }
            }
            $cursor = $topicId;
            $processed++;
        }

        if ($remaining) {
            // Продолжение: новая задача с курсором и накопленными счётчиками.
            Queue::enqueue('user.purge', [
                'id' => $id, 'username' => $username, 'email' => $email, 'role' => $role,
                'actor_id' => $actorId, 'actor_name' => $actorName,
                'cursor' => $cursor, 'scheduled_done' => true,
                'topics_deleted' => $topicsDeleted, 'posts_deleted' => $postsDeleted,
                'reports_removed' => $reportsRemovedCnt, 'scheduled_deleted' => $scheduledDeleted,
            ]);
            return;
        }

        // Финал: личные файлы / жалобы / токены / счётчик роли / сводка.
        Reads::forgetForUser($id);
        Authors::forget($id);
        PasswordReset::forgetForUser($id);
        EmailVerification::forgetForUser($id);
        RememberMe::forgetForUser($id);

        // Свободные черновики вложений автора убираем сразу: привязанные файлы
        // уже ушли в каскаде тем/сообщений, закреплённые — в каскаде отложенных.
        foreach (Attachment::forUser($id) as $draft) {
            Attachment::remove((int)$draft['id']);
        }

        $ownReports = Report::forgetForUser($id);
        if ($ownReports !== []) {
            $reportsRemovedCnt += count($ownReports);
            ModerationLog::recordAs(
                $payload,
                'report.purge',
                'Снято жалоб: ' . count($ownReports) . ' (' . ModerationLog::idList($ownReports)
                    . ') — аккаунт ' . $username . ' удалён (автор жалоб или их адресат)',
                0,
                ['report_ids' => $ownReports, 'user_id' => $id]
            );
        }

        foreach (['topic.create', 'post.create', 'post.edit', 'attachment.upload', 'profile.update', 'profile.password', 'unread.markAll', 'mail.test'] as $action) {
            RateLimiter::clear($action, (string)$id);
        }

        User::removeFromIndex($id, $username, $email, $role);

        ModerationLog::recordAs(
            $payload,
            'user.purge',
            'Каскад удаления аккаунта ' . $username . ' завершён: тем — ' . $topicsDeleted
                . ', сообщений — ' . $postsDeleted . ', жалоб снято — ' . $reportsRemovedCnt
                . ', отложенных публикаций — ' . $scheduledDeleted,
            0,
            [
                'user_id'   => $id,
                'topics'    => $topicsDeleted,
                'posts'     => $postsDeleted,
                'reports'   => $reportsRemovedCnt,
                'scheduled' => $scheduledDeleted,
            ]
        );
    }
}