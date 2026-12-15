<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;
use App\Core\Paginator;

/**
 * Отложенные публикации: темы (kind=topic) и ответы в теме (kind=post).
 *
 * Хранилище:
 *  - scheduled/meta.json     — счётчик id;
 *  - scheduled/{id}.json     — запись: kind, цель (раздел для темы / тема-цель для ответа),
 *                              заголовок, текст, автор (id + снапшот имени), опрос, флаги,
 *                              время публикации, статус, ошибка, результаты (topic_id/post_id);
 *  - scheduled/index.jsonl   — append-only индекс для списков и планировщика.
 *
 * Статусы: pending (ждёт срока), published (опубликована), failed (отменена).
 * Списки показывают только pending; история — в логе модерации.
 *
 * Публикацию в срок выполняют bin/worker.php и tick(); publishOne() идемпотентен.
 * Права общие для тем и сообщений (scheduled.*), проверяются в контроллерах.
 *
 * Вложения закрепляются за записью сразу при create() под её блокировкой
 * (Attachment::reserve) — между созданием и закреплением нет окна.
 */
final class ScheduledTopic
{
    public const STATUSES = [
        'pending'   => 'Ожидает',
        'published' => 'Опубликована',
        'failed'    => 'Не опубликована',
    ];

    public const MIN_LEAD = 60;
    public const MAX_HORIZON = 365 * 86400;
    private const TICK_SECONDS = 30;

    private const DIR   = 'scheduled';
    private const META  = 'scheduled/meta';
    private const INDEX = 'scheduled/index';

    private static function indexRow(array $item): array
    {
        return [
            'id'         => (int)$item['id'],
            'author_id'  => (int)$item['author_id'],
            'section_id' => (int)$item['section_id'],
            'publish_at' => (int)$item['publish_at'],
            'status'     => (string)$item['status'],
            'kind'       => (string)($item['kind'] ?? 'topic'),
            'target_topic_id' => (int)($item['target_topic_id'] ?? 0),
        ];
    }

    public static function find(int $id): ?array
    {
        return FileDB::recordGet(self::DIR, $id);
    }

    /**
     * Создание черновика. $data: kind (topic|post), section_id, target_topic_id (для post),
     * author_id, author_name, title, body, poll (?array), is_pinned, is_closed, publish_at.
     */
    public static function create(array $data): array
    {
        $id = FileDB::mutate(self::META, function (array &$meta): int {
            $meta['next_id'] = (int)($meta['next_id'] ?? 0) + 1;
            return (int)$meta['next_id'];
        });

        return FileDB::withLock(self::DIR . '/' . $id . '.json', function () use ($id, $data): array {
            $now  = time();
            $item = [
                'id'          => $id,
                'kind'        => (string)($data['kind'] ?? 'topic'),
                'target_topic_id' => (int)($data['target_topic_id'] ?? 0),
                'section_id'  => (int)$data['section_id'],
                'author_id'   => (int)$data['author_id'],
                'author_name' => (string)$data['author_name'],
                'title'       => (string)($data['title'] ?? ''),
                'body'        => (string)$data['body'],
                'poll'        => $data['poll'] ?? null,
                'attachments' => self::normalizeIds($data['attachments'] ?? []),
                'is_pinned'   => !empty($data['is_pinned']),
                'is_closed'   => !empty($data['is_closed']),
                'publish_at'  => (int)$data['publish_at'],
                'status'      => 'pending',
                'topic_id'    => 0,
                'post_id'     => 0,
                'error'       => '',
                'created_at'  => $now,
                'updated_at'  => $now,
            ];
            FileDB::recordCreate(self::DIR, $id, $item);
            FileDB::logAppend(self::INDEX, self::indexRow($item));
            self::forgetTick();
            // Закрепляем файлы за записью сразу, под её блокировкой: между
            // созданием и закреплением не должно быть окна (единое правило
            // атомарности вложений, как в Post::delete / publishOne).
            Attachment::reserve($item['attachments'], (int)$item['author_id'], $id);
            return $item;
        });
    }

    /** Правка черновика (только pending). Для ответа правятся только текст и время. */
    public static function replace(int $id, array $data): ?array
    {
        return FileDB::withLock(self::DIR . '/' . $id . '.json', function () use ($id, $data): ?array {
            $item = self::find($id);
            if ($item === null || ($item['status'] ?? '') !== 'pending') return null;

            $item['body']        = (string)$data['body'];
            $item['publish_at']  = (int)$data['publish_at'];
            $item['attachments'] = self::normalizeIds($data['attachments'] ?? ($item['attachments'] ?? []));
            if (!self::isPost($item)) {
                $item['section_id'] = (int)$data['section_id'];
                $item['title']      = (string)$data['title'];
                $item['poll']       = $data['poll'] ?? null;
                $item['is_pinned']  = !empty($data['is_pinned']);
                $item['is_closed']  = !empty($data['is_closed']);
            }
            $item['updated_at'] = time();

            FileDB::recordPut(self::DIR, $id, $item);
            FileDB::logAppend(self::INDEX, self::indexRow($item));
            self::forgetTick();
            return $item;
        });
    }

    /** Удаление записи (любого статуса). Возвращает удалённую запись для лога. */
    public static function delete(int $id): ?array
    {
        return FileDB::withLock(self::DIR . '/' . $id . '.json', function () use ($id): ?array {
            $item = self::find($id);
            if ($item === null) return null;

            FileDB::logAppend(self::INDEX, ['id' => $id, 'deleted' => true]);
            FileDB::recordDelete(self::DIR, $id);
            // Закреплённые файлы больше не будут опубликованы — удаляем их.
            Attachment::deleteForScheduled($id);
            return $item;
        });
    }

    /** Каскад удаления аккаунта: убирает все записи автора. Идемпотентен. */
    public static function forgetForUser(int $userId): array
    {
        if ($userId <= 0) return [];

        $ids = [];
        foreach (FileDB::logRead(self::INDEX) as $row) {
            if ((int)$row['author_id'] === $userId) $ids[] = (int)$row['id'];
        }

        $deleted = [];
        foreach ($ids as $id) {
            $item = self::delete($id);
            if ($item !== null) $deleted[] = $item;
        }
        return $deleted;
    }

    public static function page(int $page, ?int $authorId = null, ?callable $filter = null, string $status = ''): array
    {
        $rows = FileDB::logRead(self::INDEX);
        if ($authorId !== null) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => (int)$r['author_id'] === $authorId));
        }
        if ($status !== '') {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => ($r['status'] ?? '') === $status));
        }
        if ($filter !== null) {
            $rows = array_values(array_filter($rows, $filter));
        }

        $weight = static fn (array $r): int => ($r['status'] ?? '') === 'pending' ? 0 : 1;
        usort($rows, static fn (array $a, array $b): int =>
            ($weight($a) <=> $weight($b))
            ?: ((int)$a['publish_at'] <=> (int)$b['publish_at'])
            ?: ((int)$b['id'] <=> (int)$a['id'])
        );

        $result = Paginator::paginate($rows, $page);
        $items = [];
        foreach ($result['items'] as $row) {
            $item = self::find((int)$row['id']);
            if ($item !== null) $items[] = $item;
        }
        $result['items'] = $items;
        return $result;
    }

    /** Ожидающие публикации в разделе (для запрета удаления раздела). */
    public static function countPendingBySection(int $sectionId): int
    {
        $n = 0;
        foreach (FileDB::logRead(self::INDEX) as $row) {
            if ((int)($row['section_id'] ?? 0) === $sectionId && ($row['status'] ?? '') === 'pending') $n++;
        }
        return $n;
    }

    /** @return array<int, array> строки индекса, чьё время наступило */
    public static function due(int $limit = 20): array
    {
        $now  = time();
        $rows = [];
        foreach (FileDB::logRead(self::INDEX) as $row) {
            if (($row['status'] ?? '') === 'pending' && (int)$row['publish_at'] <= $now) $rows[] = $row;
        }
        usort($rows, static fn (array $a, array $b): int =>
            ((int)$a['publish_at'] <=> (int)$b['publish_at']) ?: ((int)$a['id'] <=> (int)$b['id'])
        );
        return array_slice($rows, 0, $limit);
    }

    /** @return array{published: int, failed: int} */
    public static function publishDue(int $limit = 20): array
    {
        $done = ['published' => 0, 'failed' => 0];
        foreach (self::due($limit) as $row) {
            $id = (int)$row['id'];
            try {
                $result = self::publishOne($id);
                if (!empty($result['ok'])) $done['published']++;
                elseif (!empty($result['failed'])) $done['failed']++;
            } catch (\Throwable $e) {
                error_log('[scheduled] публикация #' . $id . ': ' . $e->getMessage());
                try {
                    $item = self::find($id);
                    if ($item !== null && ($item['status'] ?? '') === 'pending') {
                        FileDB::withLock(self::DIR . '/' . $id . '.json', static function () use ($id, $item): void {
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
        return FileDB::withLock(self::DIR . '/' . $id . '.json', function () use ($id, $force, $actorId, $actorName): array {
            $item = self::find($id);
            if ($item === null) {
                return ['ok' => false, 'failed' => false, 'error' => 'Запись не найдена.'];
            }
            if (($item['status'] ?? '') !== 'pending') {
                return ['ok' => false, 'failed' => false, 'error' => 'Публикация уже обработана.'];
            }
            if (!$force && (int)$item['publish_at'] > time()) {
                return ['ok' => false, 'failed' => false, 'error' => 'Время публикации ещё не наступило.'];
            }

            $isPost = self::isPost($item);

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

                $topicId = (int)$topic['id'];
                $postId  = (int)$post['id'];
            }

            // Файлы, закреплённые за этой отложенной публикацией, привязываются
            // к выпущенному сообщению (список проверен при закреплении).
            Attachment::bind((array)($item['attachments'] ?? []), (int)$item['author_id'], $topicId, $postId, $id);

            $item['status']     = 'published';
            $item['topic_id']   = $topicId;
            $item['post_id']    = $postId;
            $item['error']      = '';
            $item['updated_at'] = time();
            FileDB::recordPut(self::DIR, $id, $item);
            FileDB::logAppend(self::INDEX, self::indexRow($item));

            ModerationLog::add(
                'scheduled.publish',
                $actorId,
                $actorName,
                self::displayTitle($item) . ' (автор ' . $item['author_name'] . ') опубликовано '
                    . ($force ? 'досрочно' : 'по расписанию') . ' — запись #' . $id,
                $topicId,
                ['scheduled_id' => $id, 'topic_id' => $topicId, 'post_id' => $postId, 'publish_at' => (int)$item['publish_at']]
            );

            return ['ok' => true, 'topic_id' => $topicId, 'post_id' => $postId, 'kind' => $isPost ? 'post' : 'topic'];
        });
    }

    public static function tick(): void
    {
        try {
            $file = STORAGE_PATH . '/scheduled/tick.lock';
            clearstatcache(true, $file);
            if (is_file($file) && time() - (int)@filemtime($file) < self::TICK_SECONDS) return;

            FileDB::ensureDir(dirname($file));
            $existed = is_file($file);
            $fh = @fopen($file, 'c+');
            if ($fh === false) return;
            try {
                if (!@flock($fh, LOCK_EX | LOCK_NB)) return;
                if ($existed) {
                    clearstatcache(true, $file);
                    if (time() - (int)@filemtime($file) < self::TICK_SECONDS) return;
                }
                @touch($file);
                self::publishDue();
            } finally {
                @flock($fh, LOCK_UN);
                fclose($fh);
            }
        } catch (\Throwable $e) {
            error_log('[scheduled] tick: ' . $e->getMessage());
        }
    }

    public static function parseTime(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') return null;
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/', $value) !== 1) return null;

        $format = strlen($value) === 16 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
        $dt = \DateTimeImmutable::createFromFormat($format, $value);
        if ($dt === false) return null;

        $errors = \DateTimeImmutable::getLastErrors();
        if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) return null;

        return $dt->getTimestamp();
    }

    public static function inputTime(int $ts): string
    {
        return date('Y-m-d\TH:i', $ts);
    }

    public static function timeError(?int $ts): ?string
    {
        if ($ts === null) return 'Укажите корректные дату и время публикации.';
        if ($ts < time() + self::MIN_LEAD) return 'Время публикации должно быть в будущем — минимум через минуту.';
        if ($ts > time() + self::MAX_HORIZON) return 'Планировать публикацию можно не дальше чем на год вперёд.';
        return null;
    }

    public static function actions(array $item): array
    {
        $ownerId = (int)($item['author_id'] ?? 0);
        $pending = ($item['status'] ?? '') === 'pending';
        return [
            'edit'    => $pending && can_for('scheduled.edit', $ownerId),
            'publish' => $pending && can_for('scheduled.publish', $ownerId),
            'delete'  => can_for('scheduled.delete', $ownerId),
        ];
    }

    /** Запись — отложенный ответ в теме (а не новая тема). */
    public static function isPost(array $item): bool
    {
        return ($item['kind'] ?? 'topic') === 'post';
    }

    /** Человекочитаемая подпись записи для списков и лога. */
    public static function displayTitle(array $item): string
    {
        if (!self::isPost($item)) return (string)$item['title'];
        $topic = Topic::find((int)($item['target_topic_id'] ?? 0));
        return 'Сообщение в теме «' . (string)($topic['title'] ?? ('#' . (int)$item['target_topic_id'])) . '»';
    }

    public static function statusLabel(string $status): string
    {
        return self::STATUSES[$status] ?? $status;
    }

    private static function fail(int $id, array $item, string $error): void
    {
        $item['status']     = 'failed';
        $item['error']      = $error;
        $item['updated_at'] = time();
        FileDB::recordPut(self::DIR, $id, $item);
        FileDB::logAppend(self::INDEX, self::indexRow($item));

        // Публикация отменена — закреплённые файлы не будут опубликованы.
        Attachment::deleteForScheduled($id);

        ModerationLog::add(
            'scheduled.fail',
            ModerationLog::SYSTEM_ID,
            '',
            'Отложенная публикация #' . $id . ' «' . self::displayTitle($item) . '» (автор ' . $item['author_name'] . ') отменена: ' . $error,
            0,
            ['scheduled_id' => $id, 'publish_at' => (int)$item['publish_at']]
        );
    }

    /** @param mixed $ids @return array<int, int> */
    private static function normalizeIds(mixed $ids): array
    {
        return array_values(array_unique(array_map('intval', (array)$ids)));
    }

    private static function forgetTick(): void
    {
        $file = STORAGE_PATH . '/scheduled/tick.lock';
        clearstatcache(true, $file);
        if (is_file($file)) @touch($file, time() - self::TICK_SECONDS - 1);
    }
}