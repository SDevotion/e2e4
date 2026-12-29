<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;
use App\Core\Lock;

/**
 * Публикация отложенных записей: проход планировщика и выпуск одной записи.
 * Вынесено из ScheduledTopic — это «исполняющая» сторона модели, отдельно от
 * черновиков, списков и валидации времени (этап E.5, тот же приём, что
 * Post → PostTrash и Poll → PollSnapshots).
 *
 * Инварианты порядка сохранены дословно:
 *  - замок записи (flock через Lock, слот id % ITEM_LOCK_SLOTS) берётся ДО
 *    чтения записи и держится до конца выпуска; коллизия слота даёт лишь
 *    ложное «уже обрабатывается» (запись останется pending), но не дубль;
 *  - дроссель прохода — НЕ мьютекс: атомарный UPSERT отметки в meta с условием
 *    по прежней отметке, поэтому он переживает процесс; flock здесь не годится;
 *  - проверки цели/автора идут до создания контента, отмена (fail) убирает
 *    закреплённые вложения и пишет лог от Системы;
 *  - вложения привязываются к выпущенному сообщению ДО отметки published;
 *    статус пишется своей транзакцией, лог — после неё;
 *  - внутренняя ошибка выпуска ловится проходом: запись помечается failed,
 *    проход продолжается (publishDue не бросает наружу).
 *
 * Вызывающие (Cron::runQueue, bin/worker.php, контроллеры, тесты) не меняются:
 * ScheduledTopic::publishOne/publishDue/tick остались тонкими обёртками,
 * ITEM_LOCK_SLOTS — константой-ссылкой. Чтения записи/выборки идут через
 * фасад (find/due/isPost/displayTitle); forgetTick фасада ссылается на
 * TICK_MARKER этого класса — отметка дросселя одна на оба.
 */
final class ScheduledPublish
{
    /** Число слотов замков записей: фиксированный набор файлов в storage. */
    public const ITEM_LOCK_SLOTS = 64;

    private const TICK_SECONDS = 30;

    /** Отметка последнего прохода планировщика (meta) — дроссель, не замок. */
    public const TICK_MARKER = 'scheduled_tick_at';

    /** @return array{published: int, failed: int} */
    public static function publishDue(int $limit = 20): array
    {
        $done = ['published' => 0, 'failed' => 0];
        foreach (ScheduledTopic::due($limit) as $row) {
            $id = (int)$row['id'];
            try {
                $result = self::publishOne($id);
                if (!empty($result['ok'])) $done['published']++;
                elseif (!empty($result['failed'])) $done['failed']++;
            } catch (\Throwable $e) {
                error_log('[scheduled] публикация #' . $id . ': ' . $e->getMessage());
                try {
                    $item = ScheduledTopic::find($id);
                    if ($item !== null && $item['status'] === 'pending') {
                        self::withItemLock($id, static function () use ($id, $item): void {
                            self::fail($id, $item, 'внутренняя ошибка при публикации');
                        });
                    }
                } catch (\Throwable $e2) {
                    error_log('[scheduled] не удалось пометить #' . $id . ': ' . $e2->getMessage());
                }
                $done['failed']++;
            }
        }
        return $done;
    }

    /**
     * Публикация одной записи. Идемпотентно. Для ответа — добавляет сообщение
     * в тему-цель; для темы — создаёт тему (+ опрос/флаги).
     * @return array{ok: bool, topic_id?: int, post_id?: int, kind?: string, error?: string, failed?: bool}
     */
    public static function publishOne(int $id, bool $force = false, int $actorId = 0, string $actorName = ''): array
    {
        $result = self::withItemLock($id, static function () use ($id, $force, $actorId, $actorName): array {
            $item = ScheduledTopic::find($id);
            if ($item === null) {
                return ['ok' => false, 'failed' => false, 'error' => 'Запись не найдена.'];
            }
            if ($item['status'] !== 'pending') {
                return ['ok' => false, 'failed' => false, 'error' => 'Публикация уже обработана.'];
            }
            if (!$force && (int)$item['publish_at'] > time()) {
                return ['ok' => false, 'failed' => false, 'error' => 'Время публикации ещё не наступило.'];
            }

            $isPost = ScheduledTopic::isPost($item);
            if ($isPost) {
                $target = Topic::find((int)$item['target_topic_id']);
                if ($target === null) {
                    self::fail($id, $item, 'тема удалена');
                    return ['ok' => false, 'failed' => true, 'error' => 'Тема удалена — публикация отменена.'];
                }
                if (!empty($target['is_closed'])) {
                    self::fail($id, $item, 'тема закрыта');
                    return ['ok' => false, 'failed' => true, 'error' => 'Тема закрыта — публикация отменена.'];
                }
            } elseif (Section::find((int)$item['section_id']) === null) {
                self::fail($id, $item, 'раздел удалён');
                return ['ok' => false, 'failed' => true, 'error' => 'Раздел удалён — публикация отменена.'];
            }

            $author = User::find((int)$item['author_id']);
            if ($author === null) {
                self::fail($id, $item, 'автор удалён');
                return ['ok' => false, 'failed' => true, 'error' => 'Автор удалён — публикация отменена.'];
            }
            if (!empty($author['is_blocked'])) {
                self::fail($id, $item, 'автор заблокирован');
                return ['ok' => false, 'failed' => true, 'error' => 'Автор заблокирован — публикация отменена.'];
            }

            if ($isPost) {
                $post    = Post::create((int)$item['target_topic_id'], (int)$item['author_id'], (string)$item['body']);
                Topic::onNewPost((int)$item['target_topic_id'], (int)$item['author_id'], (int)$post['id']);
                $topicId = (int)$item['target_topic_id'];
                $postId  = (int)$post['id'];
            } else {
                $topic = Topic::create((int)$item['section_id'], (int)$item['author_id'], (string)$item['title']);
                $post  = Post::create((int)$topic['id'], (int)$item['author_id'], (string)$item['body']);
                Topic::onNewPost((int)$topic['id'], (int)$item['author_id'], (int)$post['id']);

                if (is_array($item['poll'] ?? null)) {
                    $poll = Poll::create((int)$topic['id'], (int)$item['author_id'], $item['poll']);
                    ModerationLog::add(
                        'poll.create',
                        $actorId,
                        $actorName,
                        'Опрос «' . $poll['question'] . '» в теме «' . $item['title'] . '»: ' . Poll::describe($poll),
                        (int)$topic['id'],
                        ['scheduled_id' => $id]
                    );
                }
                if (!empty($item['is_pinned'])) Topic::toggleFlag((int)$topic['id'], 'is_pinned');
                if (!empty($item['is_closed'])) Topic::toggleFlag((int)$topic['id'], 'is_closed');
                if (!empty($item['is_news'])) Topic::toggleFlag((int)$topic['id'], 'is_news');

                $topicId = (int)$topic['id'];
                $postId  = (int)$post['id'];
            }

            // Файлы, закреплённые за этой отложенной публикацией, привязываются
            // к выпущенному сообщению (список проверен при закреплении).
            Attachment::bind((array)$item['attachments'], (int)$item['author_id'], $topicId, $postId, $id);

            $now = time();
            Db::tx(static function () use ($id, $topicId, $postId, $now): void {
                Db::run(
                    'UPDATE scheduled SET status = ?, topic_id = ?, post_id = ?, error = ?, updated_at = ? WHERE id = ?',
                    ['published', $topicId, $postId, '', $now, $id]
                );
            });

            $item['status']     = 'published';
            $item['topic_id']   = $topicId;
            $item['post_id']    = $postId;
            $item['error']      = '';
            $item['updated_at'] = $now;

            ModerationLog::add(
                'scheduled.publish',
                $actorId,
                $actorName,
                ScheduledTopic::displayTitle($item) . ' (автор ' . $item['author_name'] . ') опубликовано '
                    . ($force ? 'досрочно' : 'по расписанию') . ' — запись #' . $id,
                $topicId,
                ['scheduled_id' => $id, 'topic_id' => $topicId, 'post_id' => $postId, 'publish_at' => (int)$item['publish_at']]
            );

            return ['ok' => true, 'topic_id' => $topicId, 'post_id' => $postId, 'kind' => $isPost ? 'post' : 'topic'];
        });

        if ($result === null) {
            return ['ok' => false, 'failed' => false, 'error' => 'Публикация уже обрабатывается — попробуйте позже.'];
        }
        return $result;
    }

    public static function tick(): void
    {
        try {
            // Дроссель, а не мьютекс: не чаще раза в TICK_SECONDS. Отметка
            // обязана переживать процесс, поэтому живёт в meta, а не в замке.
            if (!self::claimTick()) return;
            self::publishDue();
        } catch (\Throwable $e) {
            error_log('[scheduled] tick: ' . $e->getMessage());
        }
    }

    private static function fail(int $id, array $item, string $error): void
    {
        $now = time();
        Db::tx(static function () use ($id, $error, $now): void {
            Db::run('UPDATE scheduled SET status = ?, error = ?, updated_at = ? WHERE id = ?', ['failed', $error, $now, $id]);
        });

        $item['status']     = 'failed';
        $item['error']      = $error;
        $item['updated_at'] = $now;

        // Публикация отменена — закреплённые файлы не будут опубликованы.
        Attachment::deleteForScheduled($id);

        ModerationLog::add(
            'scheduled.fail',
            ModerationLog::SYSTEM_ID,
            '',
            'Отложенная публикация #' . $id . ' «' . ScheduledTopic::displayTitle($item) . '» (автор ' . $item['author_name'] . ') отменена: ' . $error,
            0,
            ['scheduled_id' => $id, 'publish_at' => (int)$item['publish_at']]
        );
    }

    /**
     * Атомарная заявка на проход планировщика: не чаще раза в TICK_SECONDS.
     * Один UPSERT с условием по прежней отметке — SQLite сериализует запись,
     * поэтому два параллельных процесса не пройдут оба. Условие эквивалентно
     * прежнему advisory-локу: пропускаем, если last <= now - TICK_SECONDS.
     */
    private static function claimTick(): bool
    {
        $now = time();
        return Db::run(
            'INSERT INTO meta(key, value) VALUES(?, ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value
             WHERE CAST(meta.value AS INTEGER) <= ?',
            [self::TICK_MARKER, (string)$now, $now - self::TICK_SECONDS]
        ) > 0;
    }

    /**
     * Замок записи: параллельная публикация одной записи не создаёт дубль.
     * flock через единый фасад — ядро снимает его при падении процесса, TTL
     * не нужен. Слот фиксированного набора: коллизия даёт лишь ложное «занято»
     * (запись останется pending), но не дубль.
     * null — замок занят другим держателем.
     */
    private static function withItemLock(int $id, callable $fn): mixed
    {
        $name    = 'sched_' . ($id % self::ITEM_LOCK_SLOTS);
        $release = Lock::guard(Lock::jobFile($name), 0.0, Lock::POLL_US, 'scheduled:' . $id);
        if ($release === null) return null;
        try {
            return $fn();
        } finally {
            $release();
        }
    }
}