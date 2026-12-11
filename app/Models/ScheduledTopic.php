<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;
use App\Core\Paginator;

/**
 * Отложенные публикации тем.
 *
 * Хранилище:
 *  - scheduled/meta.json     — счётчик id;
 *  - scheduled/{id}.json     — запись: заголовок, текст, раздел, автор (id + снапшот имени),
 *                              опрос, флаги, время публикации, статус, ошибка;
 *  - scheduled/index.jsonl   — append-only индекс для списков и планировщика.
 *
 * Статусы: pending (ждёт срока), published (опубликована, есть topic_id),
 * failed (публикация отменена: удалён раздел/автор, блокировка, внутренняя ошибка).
 * Списки (/scheduled и панель модерации) показывают только pending;
 * опубликованные/отменённые записи остаются в хранилище и логе модерации.
 * Удаление записи — физическое (tombstone в индексе), касается только черновика.
 *
 * Публикацию в срок выполняют:
 *  - bin/worker.php (cron раз в минуту) — publishDue();
 *  - tick() в веб-запросах — дешёвая stat-проверка маркера, реальная работа
 *    не чаще раза в TICK_SECONDS и под неблокирующим flock (без cron форум
 *    тоже публикует вовремя, с точностью до запроса).
 * publishOne() идемпотентен: запись блокируется и проверяется статус,
 * поэтому параллельные планировщики не создают дублей.
 *
 * Проверки прав живут в контроллерах (scheduled.create / scheduled.edit /
 * scheduled.publish / scheduled.delete); модель при публикации проверяет
 * только живучесть раздела и автора (не удалён, не заблокирован).
 *
 * Каскад удаления аккаунта: forgetForUser() убирает записи автора (черновики
 * и историю) — вызывается из User::purge ДО каскада по темам, чтобы созревший
 * черновик не опубликовался посреди уборки.
 *
 * Порядок блокировок: scheduled/{id}.json → scheduled/index.jsonl → topics/… →
 * posts/… → users → stats (замок отложенной записи всегда внешний).
 */
final class ScheduledTopic
{
    public const STATUSES = [
        'pending'   => 'Ожидает',
        'published' => 'Опубликована',
        'failed'    => 'Не опубликована',
    ];

    /** Минимальный отрыв от текущего времени, сек (минимум «через минуту»). */
    public const MIN_LEAD = 60;

    /** Максимальный горизонт планирования, сек (год вперёд). */
    public const MAX_HORIZON = 365 * 86400;

    /** Не чаще одного прохода планировщика на весь форум, сек. */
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
        ];
    }

    public static function find(int $id): ?array
    {
        return FileDB::recordGet(self::DIR, $id);
    }

    /**
     * Создание черновика. $data: section_id, author_id, author_name, title,
     * body, poll (?array), is_pinned, is_closed, publish_at.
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
                'section_id'  => (int)$data['section_id'],
                'author_id'   => (int)$data['author_id'],
                'author_name' => (string)$data['author_name'],
                'title'       => (string)$data['title'],
                'body'        => (string)$data['body'],
                'poll'        => $data['poll'] ?? null,
                'is_pinned'   => !empty($data['is_pinned']),
                'is_closed'   => !empty($data['is_closed']),
                'publish_at'  => (int)$data['publish_at'],
                'status'      => 'pending',
                'topic_id'    => 0,
                'error'       => '',
                'created_at'  => $now,
                'updated_at'  => $now,
            ];
            FileDB::recordCreate(self::DIR, $id, $item);
            FileDB::logAppend(self::INDEX, self::indexRow($item));
            self::forgetTick();
            return $item;
        });
    }

    /** Правка черновика (только pending). Возвращает новую запись или null. */
    public static function replace(int $id, array $data): ?array
    {
        return FileDB::withLock(self::DIR . '/' . $id . '.json', function () use ($id, $data): ?array {
            $item = self::find($id);
            if ($item === null || ($item['status'] ?? '') !== 'pending') return null;

            $item['section_id'] = (int)$data['section_id'];
            $item['title']      = (string)$data['title'];
            $item['body']       = (string)$data['body'];
            $item['poll']       = $data['poll'] ?? null;
            $item['is_pinned']  = !empty($data['is_pinned']);
            $item['is_closed']  = !empty($data['is_closed']);
            $item['publish_at'] = (int)$data['publish_at'];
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
            return $item;
        });
    }

    /**
     * Каскад удаления аккаунта (User::purge): убирает все записи автора —
     * черновики и историю. Возвращает удалённые записи для лога модерации.
     * Идемпотентен: повторный вызов не находит записей.
     */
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

    /**
     * Страница списка: сначала ожидающие (ближайшие сверху), затем история.
     * $authorId — только записи автора; $filter — доп. фильтр по строке индекса
     * (например, «могу управлять» для панели модерации); $status — только
     * записи в этом статусе ('' — все; списки UI передают 'pending').
     */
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

    /** @return array<int, array> строки индекса, чьё время наступило (ближайшие сверху) */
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

    /**
     * Публикация всех созревших записей. Ошибка одной записи не останавливает
     * остальные: сбой помечает запись failed (защита от бесконечных повторов
     * и дублей темы при частичном сбое).
     * @return array{published: int, failed: int}
     */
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
     * Публикация одной записи. Идемпотентно (замок записи + проверка статуса).
     * $force — досрочная публикация («Опубликовать сейчас»); $actorId/$actorName —
     * инициатор для лога (0/'' — «Система», т.е. публикация по расписанию).
     *
     * @return array{ok: bool, topic_id?: int, error?: string, failed?: bool}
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

            if (Section::find((int)$item['section_id']) === null) {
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

            $item['status']     = 'published';
            $item['topic_id']   = (int)$topic['id'];
            $item['error']      = '';
            $item['updated_at'] = time();
            FileDB::recordPut(self::DIR, $id, $item);
            FileDB::logAppend(self::INDEX, self::indexRow($item));

            ModerationLog::add(
                'scheduled.publish',
                $actorId,
                $actorName,
                'Тема «' . $item['title'] . '» (автор ' . $item['author_name'] . ') опубликована '
                    . ($force ? 'досрочно' : 'по расписанию') . ' — запись #' . $id,
                (int)$topic['id'],
                ['scheduled_id' => $id, 'topic_id' => (int)$topic['id'], 'publish_at' => (int)$item['publish_at']]
            );

            return ['ok' => true, 'topic_id' => (int)$topic['id']];
        });
    }

    /**
     * Лёгкий планировщик для веб-запросов: одна stat-проверка на запрос,
     * проход — не чаще раза в TICK_SECONDS, под неблокирующим замком.
     * Не имеет права ронять страницу.
     */
    public static function tick(): void
    {
        try {
            $file = STORAGE_PATH . '/scheduled/tick.lock';
            clearstatcache(true, $file);
            if (is_file($file) && time() - (int)@filemtime($file) < self::TICK_SECONDS) return;

            FileDB::ensureDir(dirname($file));
            // fopen 'c+' создаёт маркер, если его ещё нет: свежий mtime от нашего
            // же fopen не должен считаться «соседним процессом» в проверке ниже.
            $existed = is_file($file);
            $fh = @fopen($file, 'c+');
            if ($fh === false) return;
            try {
                if (!@flock($fh, LOCK_EX | LOCK_NB)) return; // другой процесс уже публикует
                if ($existed) {
                    clearstatcache(true, $file);
                    if (time() - (int)@filemtime($file) < self::TICK_SECONDS) return;
                }
                @touch($file); // отмечаемся до работы: параллельные запросы не ждут
                self::publishDue();
            } finally {
                @flock($fh, LOCK_UN);
                fclose($fh);
            }
        } catch (\Throwable $e) {
            error_log('[scheduled] tick: ' . $e->getMessage());
        }
    }

    /** Разбор значения datetime-local (в часовом поясе форума); null — некорректно. */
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

    /** Значение для input datetime-local. */
    public static function inputTime(int $ts): string
    {
        return date('Y-m-d\TH:i', $ts);
    }

    /** Ошибка выбранного времени или null, если время допустимо. */
    public static function timeError(?int $ts): ?string
    {
        if ($ts === null) return 'Укажите корректные дату и время публикации.';
        if ($ts < time() + self::MIN_LEAD) return 'Время публикации должно быть в будущем — минимум через минуту.';
        if ($ts > time() + self::MAX_HORIZON) return 'Планировать публикацию можно не дальше чем на год вперёд.';
        return null;
    }

    /**
     * Доступные текущему пользователю действия над записью (для шаблонов).
     * Досрочная публикация — отдельное право scheduled.publish, не зависит
     * от права редактирования.
     */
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

    public static function statusLabel(string $status): string
    {
        return self::STATUSES[$status] ?? $status;
    }

    /** Пометка failed + запись в лог модерации (вызывается под замком записи). */
    private static function fail(int $id, array $item, string $error): void
    {
        $item['status']     = 'failed';
        $item['error']      = $error;
        $item['updated_at'] = time();
        FileDB::recordPut(self::DIR, $id, $item);
        FileDB::logAppend(self::INDEX, self::indexRow($item));

        ModerationLog::add(
            'scheduled.fail',
            ModerationLog::SYSTEM_ID,
            '',
            'Отложенная публикация #' . $id . ' «' . $item['title'] . '» (автор ' . $item['author_name'] . ') отменена: ' . $error,
            0,
            ['scheduled_id' => $id, 'publish_at' => (int)$item['publish_at']]
        );
    }

    /** Сброс маркера tick: ближайший веб-запрос сразу перепроверит расписание. */
    private static function forgetTick(): void
    {
        $file = STORAGE_PATH . '/scheduled/tick.lock';
        clearstatcache(true, $file);
        if (is_file($file)) @touch($file, time() - self::TICK_SECONDS - 1);
    }
}
