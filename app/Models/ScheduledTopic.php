<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;
use App\Core\Lock;
use App\Core\Paginator;

/**
 * Отложенные публикации в таблице scheduled (этап 3E): темы (kind=topic)
 * и ответы в теме (kind=post).
 *
 * Запись scheduled/{id}.json и строка индекса scheduled/index.jsonl слиты в
 * одну строку; счётчик id — AUTOINCREMENT вместо scheduled/meta.json. Списки
 * и планировщик читают таблицу по (status, publish_at), а не весь журнал.
 * Файлы scheduled/* больше не создаются и не читаются.
 *
 * Статусы: pending (ждёт срока), published (опубликована), failed (отменена).
 * Списки показывают только pending; история — в логе модерации.
 *
 * Публикацию в срок выполняют bin/worker.php и tick(); publishOne() идемпотентен
 * и защищён замком записи (параллельный вызов не создаёт дубль).
 * Права общие для тем и сообщений (scheduled.*), проверяются в контроллерах.
 *
 * Флаги темы (is_pinned/is_closed/is_news) хранятся в черновике и применяются
 * при публикации — «Новостная тема» переживает планирование и правку.
 *
 * Вложения закрепляются за записью сразу при create() (Attachment::reserve) —
 * между созданием и закреплением нет окна.
 *
 * v7 (фаза A2): два РАЗНЫХ механизма вместо двух advisory-локов.
 *  - Замок записи — flock через Lock (locks/sched_{id % ITEM_LOCK_SLOTS}.lock).
 *    Ядро освобождает его при падении процесса: TTL и «протухшее занято» не
 *    нужны. Коллизия слота даёт лишь ложное «уже обрабатывается» (запись
 *    останется pending и выйдет на следующем тике), но никогда — дубль.
 *  - Проход планировщика (tick) — НЕ мьютекс, а дроссель «не чаще раза в
 *    TICK_SECONDS» с ручным сбросом. Он обязан переживать процесс, поэтому
 *    живёт отметкой в meta, а не замком: атомарный UPSERT с условием по
 *    прежней отметке. flock здесь принципиально не подходит.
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

    /** Число слотов замков записей: фиксированный набор файлов в storage. */
    public const ITEM_LOCK_SLOTS = 64;

    private const TICK_SECONDS = 30;

    /** Отметка последнего прохода планировщика (meta) — дроссель, не замок. */
    private const TICK_MARKER = 'scheduled_tick_at';

    /** Колонки «строки индекса» — проекция для списков и планировщика. */
    private const INDEX_COLS = 'id, author_id, section_id, publish_at, status, kind, target_topic_id';

    /** @return array<string, mixed> */
    private static function hydrate(array $r): array
    {
        $poll = $r['poll'] === null ? null : json_decode((string)$r['poll'], true);
        $atts = json_decode((string)$r['attachments'], true);

        return [
            'id'              => (int)$r['id'],
            'kind'            => (string)$r['kind'],
            'target_topic_id' => (int)$r['target_topic_id'],
            'section_id'      => (int)$r['section_id'],
            'author_id'       => (int)$r['author_id'],
            'author_name'     => (string)$r['author_name'],
            'title'           => (string)$r['title'],
            'body'            => (string)$r['body'],
            'poll'            => is_array($poll) ? $poll : null,
            'attachments'     => is_array($atts) ? array_values(array_map('intval', $atts)) : [],
            'is_pinned'       => !empty($r['is_pinned']),
            'is_closed'       => !empty($r['is_closed']),
            'is_news'         => !empty($r['is_news']),
            'publish_at'      => (int)$r['publish_at'],
            'status'          => (string)$r['status'],
            'topic_id'        => (int)$r['topic_id'],
            'post_id'         => (int)$r['post_id'],
            'error'           => (string)$r['error'],
            'created_at'      => (int)$r['created_at'],
            'updated_at'      => (int)$r['updated_at'],
        ];
    }

    /** Проекция строки в формат прежней строки индекса (для фильтров/сортировки). */
    private static function indexRow(array $r): array
    {
        return [
            'id'              => (int)$r['id'],
            'author_id'       => (int)$r['author_id'],
            'section_id'      => (int)$r['section_id'],
            'publish_at'      => (int)$r['publish_at'],
            'status'          => (string)$r['status'],
            'kind'            => (string)$r['kind'],
            'target_topic_id' => (int)$r['target_topic_id'],
        ];
    }

    public static function find(int $id): ?array
    {
        if ($id <= 0) return null;
        $row = Db::row('SELECT * FROM scheduled WHERE id = ?', [$id]);
        return $row === null ? null : self::hydrate($row);
    }

    /**
     * Создание черновика. $data: kind (topic|post), section_id, target_topic_id (для post),
     * author_id, author_name, title, body, poll (?array), is_pinned, is_closed, is_news, publish_at.
     */
    public static function create(array $data): array
    {
        $now  = time();
        $poll = $data['poll'] ?? null;

        $item = [
            'kind'            => (string)($data['kind'] ?? 'topic'),
            'target_topic_id' => (int)($data['target_topic_id'] ?? 0),
            'section_id'      => (int)$data['section_id'],
            'author_id'       => (int)$data['author_id'],
            'author_name'     => (string)$data['author_name'],
            'title'           => (string)($data['title'] ?? ''),
            'body'            => (string)$data['body'],
            'poll'            => is_array($poll) ? $poll : null,
            'attachments'     => self::normalizeIds($data['attachments'] ?? []),
            'is_pinned'       => !empty($data['is_pinned']),
            'is_closed'       => !empty($data['is_closed']),
            'is_news'         => !empty($data['is_news']),
            'publish_at'      => (int)$data['publish_at'],
            'status'          => 'pending',
            'topic_id'        => 0,
            'post_id'         => 0,
            'error'           => '',
            'created_at'      => $now,
            'updated_at'      => $now,
        ];

        $id = Db::tx(static function () use ($item): int {
            Db::run(
                'INSERT INTO scheduled(kind, target_topic_id, section_id, author_id, author_name, title, body,
                 poll, attachments, is_pinned, is_closed, is_news, publish_at, status, topic_id, post_id, error,
                 created_at, updated_at)
                 VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $item['kind'], $item['target_topic_id'], $item['section_id'], $item['author_id'],
                    $item['author_name'], $item['title'], $item['body'],
                    $item['poll'] === null ? null : json_encode($item['poll'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    json_encode($item['attachments']),
                    $item['is_pinned'] ? 1 : 0, $item['is_closed'] ? 1 : 0, $item['is_news'] ? 1 : 0,
                    $item['publish_at'], $item['status'], 0, 0, '',
                    $item['created_at'], $item['updated_at'],
                ]
            );
            return (int)Db::pdo()->lastInsertId();
        });

        $item['id'] = $id;
        self::forgetTick();

        // Закрепляем файлы за записью сразу: между созданием и закреплением не
        // должно быть окна (единое правило атомарности вложений, как в
        // Post::delete / publishOne).
        Attachment::reserve($item['attachments'], (int)$item['author_id'], $id);

        return $item;
    }

    /** Правка черновика (только pending). Для ответа правятся только текст и время. */
    public static function replace(int $id, array $data): ?array
    {
        $item = Db::tx(static function () use ($id, $data): ?array {
            $row = Db::row('SELECT * FROM scheduled WHERE id = ?', [$id]);
            if ($row === null) return null;
            $item = self::hydrate($row);
            if ($item['status'] !== 'pending') return null;

            $item['body']        = (string)$data['body'];
            $item['publish_at']  = (int)$data['publish_at'];
            $item['attachments'] = self::normalizeIds($data['attachments'] ?? $item['attachments']);

            if (!self::isPost($item)) {
                $item['section_id'] = (int)$data['section_id'];
                $item['title']      = (string)$data['title'];
                $item['poll']       = is_array($data['poll'] ?? null) ? $data['poll'] : null;
                $item['is_pinned']  = !empty($data['is_pinned']);
                $item['is_closed']  = !empty($data['is_closed']);
                $item['is_news']    = !empty($data['is_news']);
            }
            $item['updated_at'] = time();

            Db::run(
                'UPDATE scheduled SET body = ?, publish_at = ?, attachments = ?, section_id = ?, title = ?,
                 poll = ?, is_pinned = ?, is_closed = ?, is_news = ?, updated_at = ?
                 WHERE id = ? AND status = ?',
                [
                    $item['body'], $item['publish_at'], json_encode($item['attachments']),
                    $item['section_id'], $item['title'],
                    $item['poll'] === null ? null : json_encode($item['poll'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $item['is_pinned'] ? 1 : 0, $item['is_closed'] ? 1 : 0, $item['is_news'] ? 1 : 0, $item['updated_at'],
                    $id, 'pending',
                ]
            );
            return $item;
        });

        if ($item === null) return null;
        self::forgetTick();
        return $item;
    }

    /** Удаление записи (любого статуса). Возвращает удалённую запись для лога. */
    public static function delete(int $id): ?array
    {
        $item = self::find($id);
        if ($item === null) return null;

        $removed = Db::run('DELETE FROM scheduled WHERE id = ?', [$id]);
        if ($removed === 0) return null;

        // Закреплённые файлы больше не будут опубликованы — удаляем их.
        Attachment::deleteForScheduled($id);

        return $item;
    }

    /** Каскад удаления аккаунта: убирает все записи автора. Идемпотентен. */
    public static function forgetForUser(int $userId): array
    {
        if ($userId <= 0) return [];
        $deleted = [];
        foreach (Db::rows('SELECT id FROM scheduled WHERE author_id = ? ORDER BY id', [$userId]) as $row) {
            $item = self::delete((int)$row['id']);
            if ($item !== null) $deleted[] = $item;
        }
        return $deleted;
    }

    public static function page(int $page, ?int $authorId = null, ?callable $filter = null, string $status = ''): array
    {
        $sql    = 'SELECT ' . self::INDEX_COLS . ' FROM scheduled';
        $where  = [];
        $params = [];
        if ($authorId !== null) { $where[] = 'author_id = ?'; $params[] = $authorId; }
        if ($status !== '')     { $where[] = 'status = ?';    $params[] = $status; }
        if ($where !== []) $sql .= ' WHERE ' . implode(' AND ', $where);

        // Прежний порядок: ожидающие сверху, затем по сроку, при равенстве — свежие id.
        $sql .= " ORDER BY (CASE WHEN status = 'pending' THEN 0 ELSE 1 END), publish_at ASC, id DESC";

        $rows = [];
        foreach (Db::rows($sql, $params) as $row) {
            $rows[] = self::indexRow($row);
        }

        if ($filter !== null) {
            $rows = array_values(array_filter($rows, $filter));
        }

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
        return (int)(Db::scalar(
            'SELECT COUNT(*) FROM scheduled WHERE section_id = ? AND status = ?',
            [$sectionId, 'pending']
        ) ?? 0);
    }

    /** @return array<int, array> строки индекса, чьё время наступило */
    public static function due(int $limit = 20): array
    {
        $limit = max(1, $limit);
        $rows = [];
        foreach (Db::rows(
            'SELECT ' . self::INDEX_COLS . " FROM scheduled
             WHERE status = 'pending' AND publish_at <= ?
             ORDER BY publish_at ASC, id ASC LIMIT {$limit}",
            [time()]
        ) as $row) {
            $rows[] = self::indexRow($row);
        }
        return $rows;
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
            $item = self::find($id);
            if ($item === null) {
                return ['ok' => false, 'failed' => false, 'error' => 'Запись не найдена.'];
            }
            if ($item['status'] !== 'pending') {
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
                self::displayTitle($item) . ' (автор ' . $item['author_name'] . ') опубликовано '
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
            'Отложенная публикация #' . $id . ' «' . self::displayTitle($item) . '» (автор ' . $item['author_name'] . ') отменена: ' . $error,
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

    /** @param mixed $ids @return array<int, int> */
    private static function normalizeIds(mixed $ids): array
    {
        return array_values(array_unique(array_map('intval', (array)$ids)));
    }

    /** Новая/изменённая запись должна выйти без ожидания дросселя планировщика. */
    private static function forgetTick(): void
    {
        Db::run('DELETE FROM meta WHERE key = ?', [self::TICK_MARKER]);
    }
}