<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Auth;
use App\Core\Db;
use App\Core\Paginator;

/**
 * Лог модерации: таблица moderation_log (этап 5B-2).
 * Каждая запись хранит снапшоты (имя модератора, описание объекта),
 * поэтому лог остаётся осмысленным после удаления тем/сообщений/пользователей.
 *
 * v3.9: покрываются ВСЕ действия модераторов/админов: правки чужого контента,
 * роли и права, блокировки, структура форума, настройки почты, а также
 * фоновые каскады удаления (актор передаётся через payload очереди).
 *
 * v3.10: журнал не растёт вечно — gc() снимает записи старше RETENTION_DAYS
 * и всё сверх MAX_ENTRIES (самые свежие остаются). Вызывается из Cron::runMaintenance.
 *
 * v3.11 (этап 5B): хранилище — SQLite вместо append-only журнала moderation.jsonl
 * и счётчика moderation/meta.json. Запись — один INSERT (id выдаёт AUTOINCREMENT),
 * уборка — DELETE вместо tombstone-строк и компакции, страница — запрос с LIMIT.
 * Контракт чтения прежний: rows() в порядке записи (id по возрастанию),
 * find()/last() — первое/последнее совпадение по действию.
 */
final class ModerationLog
{
    public const ACTIONS = [
        // Темы
        'topic.pin'       => 'Закрепление темы',
        'topic.unpin'     => 'Открепление темы',
        'topic.close'     => 'Закрытие темы',
        'topic.open'      => 'Открытие темы',
        'topic.news'      => 'Новостная тема',
        'topic.unnews'    => 'Снятие новостного статуса',
        'topic.move'      => 'Перенос темы',
        'topic.rename'    => 'Переименование темы',
        'topic.delete'    => 'Удаление темы',
        'topic.purge'     => 'Очистка удалённой темы',
        // Сообщения
        'post.edit'       => 'Правка сообщения',
        'post.delete'     => 'Удаление сообщения',
        'post.restore'    => 'Восстановление сообщения',
        'post.rollback'   => 'Откат сообщения',
        // Опросы
        'poll.create'     => 'Создание опроса',
        'poll.update'     => 'Изменение опроса',
        'poll.delete'     => 'Удаление опроса',
        // Отложенные публикации
        'scheduled.create'  => 'Создание отложенной публикации',
        'scheduled.update'  => 'Изменение отложенной публикации',
        'scheduled.delete'  => 'Удаление отложенной публикации',
        'scheduled.publish' => 'Публикация отложенной темы',
        'scheduled.fail'    => 'Отмена отложенной публикации',
        // Пользователи
        'user.role'       => 'Смена роли',
        'user.block'      => 'Блокировка пользователя',
        'user.unblock'    => 'Разблокировка пользователя',
        'user.activate'   => 'Активация аккаунта',
        'user.delete'     => 'Удаление пользователя',
        'user.anonymize'  => 'Анонимизация пользователя',
        'user.purge'      => 'Очистка данных пользователя',
        // Жалобы
        'report.create'   => 'Новая жалоба',
        'report.accept'   => 'Жалоба принята',
        'report.reject'   => 'Жалоба отклонена',
        'report.purge'    => 'Удаление жалоб',
        // Роли и права
        'role.create'     => 'Создание роли',
        'role.update'     => 'Изменение роли',
        'role.delete'     => 'Удаление роли',
        // Структура форума
        'category.create' => 'Создание категории',
        'category.update' => 'Изменение категории',
        'category.delete' => 'Удаление категории',
        'section.create'  => 'Создание раздела',
        'section.update'  => 'Изменение раздела',
        'section.delete'  => 'Удаление раздела',
        // Настройки и обслуживание
        'content.settings' => 'Настройки тем и сообщений',
        'mail.settings'   => 'Настройки почты',
        'mail.test'       => 'Тестовое письмо',
        'registration.settings' => 'Настройки регистрации',
        'post.settings'   => 'Настройки сообщений',
        'attachment.settings' => 'Настройки вложений',
        'attachment.delete'   => 'Удаление вложения',
        'reaction.settings'   => 'Настройки реакций',
        'reaction.create'     => 'Создание реакции',
        'reaction.update'     => 'Изменение реакции',
        'reaction.delete'     => 'Удаление реакции',
        'reaction.visibility' => 'Отображение реакции',
        'storage.gc'      => 'Уборка хранилища',
        'cron.run'        => 'Ручной запуск фоновых задач',
        'backup.settings' => 'Настройки резервного копирования',
        'backup.run'      => 'Резервная копия создана',
    ];

    /** Актор задач, у которых нет инициатора-человека */
    public const SYSTEM_ID   = 0;
    public const SYSTEM_NAME = 'Система';

    private const MAX_DETAILS = 2000;
    private const MAX_VALUE   = 80;

    /** Срок хранения записей лога (дней): старше — выметает фоновая уборка. */
    public const RETENTION_DAYS = 90;
    /** Жёсткий потолок числа записей: даже в пределах срока храним только свежие. */
    public const MAX_ENTRIES = 10000;

    private const COLUMNS = 'id, action, actor_id, actor_name, details, topic_id, context, created_at';

    /**
     * Низкоуровневая запись с явным актором (совместима со старыми вызовами).
     * $context — машинные подробности (id, «до/после»): в UI не показываются,
     * но остаются в журнале для разбора инцидентов.
     */
    public static function add(
        string $action,
        int $actorId,
        string $actorName,
        string $details,
        int $topicId = 0,
        array $context = []
    ): void {
        if (defined('APP_DEBUG') && APP_DEBUG && !isset(self::ACTIONS[$action])) {
            throw new \InvalidArgumentException('Действие не заведено в ModerationLog::ACTIONS: ' . $action);
        }

        Db::run(
            'INSERT INTO moderation_log(action, actor_id, actor_name, details, topic_id, context, created_at)
             VALUES(?, ?, ?, ?, ?, ?, ?)',
            [
                $action,
                $actorId,
                $actorName !== '' ? $actorName : self::SYSTEM_NAME,
                mb_substr($details, 0, self::MAX_DETAILS),
                $topicId,
                $context === [] ? null : json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                time(),
            ]
        );
    }

    /** Запись от имени текущего пользователя; в CLI — «Система». */
    public static function record(string $action, string $details, int $topicId = 0, array $context = []): void
    {
        [$id, $name] = self::actor();
        self::add($action, $id, $name, $details, $topicId, $context);
    }

    /**
     * Запись от имени инициатора фоновой задачи: actor_id/actor_name кладутся
     * в payload очереди в момент действия (в воркере сессии нет).
     */
    public static function recordAs(array $payload, string $action, string $details, int $topicId = 0, array $context = []): void
    {
        self::add(
            $action,
            (int)($payload['actor_id'] ?? self::SYSTEM_ID),
            (string)($payload['actor_name'] ?? ''),
            $details,
            $topicId,
            $context
        );
    }

    /** @return array{0:int,1:string} */
    public static function actor(): array
    {
        if (PHP_SAPI === 'cli') return [self::SYSTEM_ID, self::SYSTEM_NAME];
        $user = Auth::user();
        if ($user === null) return [self::SYSTEM_ID, self::SYSTEM_NAME];
        return [(int)$user['id'], (string)$user['username']];
    }

    /**
     * Человекочитаемый список изменений полей.
     * $labels — поле => подпись, $secret — поля, значения которых писать нельзя.
     * @return string[]
     */
    public static function diff(array $before, array $after, array $labels, array $secret = []): array
    {
        $out = [];
        foreach ($labels as $field => $label) {
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;
            if ($old === $new) continue;
            if (($old === null || $old === '') && ($new === null || $new === '')) continue;

            if (in_array($field, $secret, true)) {
                $out[] = $label . ': изменён';
                continue;
            }
            $out[] = $label . ': ' . self::readable($old) . ' → ' . self::readable($new);
        }
        return $out;
    }

    /** «#1, #2, … и ещё N» — чтобы список id не раздувал строку лога */
    public static function idList(array $ids, int $limit = 10): string
    {
        $shown = array_slice($ids, 0, $limit);
        $text  = implode(', ', array_map(static fn ($id): string => '#' . (int)$id, $shown));
        $rest  = count($ids) - count($shown);
        return $rest > 0 ? $text . ' и ещё ' . $rest : $text;
    }

    private static function readable(mixed $value): string
    {
        if (is_bool($value)) return $value ? 'да' : 'нет';
        if ($value === null || $value === '') return '—';
        if (is_array($value)) return (string)json_encode($value, JSON_UNESCAPED_UNICODE);
        $text = (string)$value;
        return '«' . (mb_strlen($text) > self::MAX_VALUE ? mb_substr($text, 0, self::MAX_VALUE) . '…' : $text) . '»';
    }

    public static function label(string $action): string
    {
        return self::ACTIONS[$action] ?? $action;
    }

    /**
     * Все записи лога в порядке записи (id по возрастанию).
     * Публичный контракт чтения: места, которым нужен журнал (панель, каскады,
     * тесты), ходят сюда, а не в хранилище напрямую.
     * @return array<int, array<string, mixed>>
     */
    public static function rows(): array
    {
        return array_map(
            static fn (array $row): array => ModerationLog::cast($row),
            Db::rows('SELECT ' . self::COLUMNS . ' FROM moderation_log ORDER BY id')
        );
    }

    /** Действия в порядке записи — для проверок «что попало в лог». @return string[] */
    public static function actions(): array
    {
        return array_column(self::rows(), 'action');
    }

    /** Первая запись с таким действием (в порядке записи); null — нет. */
    public static function find(string $action): ?array
    {
        $row = Db::row(
            'SELECT ' . self::COLUMNS . ' FROM moderation_log WHERE action = ? ORDER BY id LIMIT 1',
            [$action]
        );
        return $row === null ? null : self::cast($row);
    }

    /** Последняя запись с таким действием — когда важно свежее событие. */
    public static function last(string $action): ?array
    {
        $row = Db::row(
            'SELECT ' . self::COLUMNS . ' FROM moderation_log WHERE action = ? ORDER BY id DESC LIMIT 1',
            [$action]
        );
        return $row === null ? null : self::cast($row);
    }

    /**
     * Уборка лога: записи старше RETENTION_DAYS и всё сверх MAX_ENTRIES
     * (самые свежие по id остаются) удаляются одним DELETE — журнал больше
     * не растёт и не требует компакции. Вызывается из Cron::runMaintenance($force=true);
     * без $force — вероятностный триггер. Возвращает число удалённых записей.
     */
    public static function gc(bool $force = false): int
    {
        if (!$force && random_int(1, 100) !== 1) return 0;
        if ((int)Db::scalar('SELECT COUNT(*) FROM moderation_log') === 0) return 0;

        $cutoff = time() - self::RETENTION_DAYS * 86400;
        $where  = 'created_at < ? OR id NOT IN (
                       SELECT id FROM moderation_log ORDER BY id DESC LIMIT ' . self::MAX_ENTRIES . ')';

        $removed = (int)Db::tx(static function () use ($where, $cutoff): int {
            $ids = array_map(
                static fn (array $row): int => (int)$row['id'],
                Db::rows('SELECT id FROM moderation_log WHERE ' . $where, [$cutoff])
            );
            if ($ids === []) return 0;

            Db::run('DELETE FROM moderation_log WHERE ' . $where, [$cutoff]);
            return count($ids);
        });

        if ($removed === 0) return 0;

        self::add(
            'storage.gc',
            self::SYSTEM_ID,
            '',
            'Лог модерации: удалено устаревших записей — ' . $removed
                . ' (хранится ' . self::RETENTION_DAYS . ' дней, не более ' . self::MAX_ENTRIES . ')',
            0,
            ['removed' => $removed]
        );
        return $removed;
    }

    /** Страница лога, свежие записи сверху */
    public static function page(int $page): array
    {
        $total = (int)Db::scalar('SELECT COUNT(*) FROM moderation_log');
        $pages = max(1, (int)ceil($total / Paginator::PER_PAGE));
        $page  = min(max(1, $page), $pages);

        $items = array_map(
            static fn (array $row): array => ModerationLog::cast($row),
            Db::rows(
                'SELECT ' . ModerationLog::COLUMNS . ' FROM moderation_log ORDER BY id DESC LIMIT ' . Paginator::PER_PAGE
                . ' OFFSET ' . (($page - 1) * Paginator::PER_PAGE)
            )
        );

        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** Приведение типов: контракт строки лога прежний (id/счётчики — int, context — массив). */
    private static function cast(array $row): array
    {
        $out = [
            'id'         => (int)$row['id'],
            'action'     => (string)$row['action'],
            'actor_id'   => (int)$row['actor_id'],
            'actor_name' => (string)$row['actor_name'],
            'details'    => (string)$row['details'],
            'topic_id'   => (int)$row['topic_id'],
            'created_at' => (int)$row['created_at'],
        ];

        $context = $row['context'] ?? null;
        if (is_string($context) && $context !== '') {
            $decoded = json_decode($context, true);
            if (is_array($decoded)) $out['context'] = $decoded;
        }

        return $out;
    }
}