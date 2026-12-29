<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;
use App\Core\Files;
use App\Core\Paginator;
use App\Core\Queue;
use App\Core\RateLimiter;
use App\Core\RememberMe;

/**
 * Пользователи в таблице users (этап 2A миграции).
 *
 * Уникальность имени/почты — UNIQUE-индексы по name_key/email_key
 * (mb_strtolower считается в PHP: SQLite lower() не знает Unicode).
 * 64 шарда индексов, журнал ids и мета users/index больше не нужны.
 *
 * Счётчики ролей (role_counts) сохранены с прежней семантикой: убавляются
 * в финале каскада purge, а не в delete() — храним их в meta.role_counts.
 *
 * delete() — O(1) в запросе: блокировка, постановка фонового каскада,
 * удаление записи. Тяжёлый каскад по контенту выполняет purge() в
 * bin/worker.php батчами (Post::deleteMany / Topic::delete); прогресс
 * (cursor + счётчики) переносится в payload следующей задачи.
 *
 * Каскад также убирает отложенные публикации автора (ScheduledTopic::
 * forgetForUser) — ДО каскада по темам, и вложения (привязанные уходят
 * с темами/сообщениями, закреплённые — с отложенными, свободные черновики
 * удаляются в финале purge).
 *
 * Каскад удаления (этап E.6) вынесен в UserPurge: уборка контента и личных
 * данных батчами с курсором. Фасад владеет записью пользователя и счётчиками
 * ролей; публичный API прежний — purge() остался обёрткой, а финальная
 * уборка записи идёт через публичный removeFromIndex().
 *
 * v6 (perf): списочные чтения пакетные. findMany()/mapFor() читают авторов
 * ОДНИМ IN-запросом (страница темы и лента правок вместо запроса на автора),
 * page() берёт страницу SQL-запросом вместо загрузки всех id, recent() —
 * ORDER BY id DESC LIMIT. find() остаётся точечным и всегда свежим: запись
 * пользователя меняют и в обход модели (импортёр, тесты), а Auth сверяет
 * password_changed_at/is_blocked — кэш между вызовами здесь небезопасен.
 *
 * v6.3 (perf, F4/F9): каскад purge идёт только по затронутым темам — свои темы
 * автора плюс темы с его сообщениями. Оба множества берутся по индексам
 * (idx_topics_author / idx_posts_author), а не полным сканом liveIndex и не
 * чтением метаданных ВСЕХ сообщений каждой темы. На большой базе это разница
 * между O(всего контента) и O(следа пользователя). Курсор, батчи, счётчики,
 * логи и возобновляемость не изменились.
 */
final class User
{
    private const ROLE_COUNTS_KEY = 'role_counts';

    // ---------- Чтение ----------

    public static function find(int $id): ?array
    {
        if ($id <= 0) return null;
        $row = Db::row('SELECT * FROM users WHERE id = ?', [$id]);
        return $row === null ? null : self::hydrate($row);
    }

    public static function findByName(string $name): ?array
    {
        $row = Db::row('SELECT * FROM users WHERE name_key = ?', [mb_strtolower($name)]);
        return $row === null ? null : self::hydrate($row);
    }

    public static function findByEmail(string $email): ?array
    {
        $row = Db::row('SELECT * FROM users WHERE email_key = ?', [mb_strtolower($email)]);
        return $row === null ? null : self::hydrate($row);
    }

    public static function isActivated(array $user): bool
    {
        return !array_key_exists('is_activated', $user) || !empty($user['is_activated']);
    }

    /** @return array<int, int> */
    public static function ids(): array
    {
        return array_map(
            static fn (array $r): int => (int)$r['id'],
            Db::rows('SELECT id FROM users ORDER BY id ASC')
        );
    }

    public static function count(): int
    {
        return (int)Db::scalar('SELECT COUNT(*) FROM users');
    }

    /** @return array<string, int> */
    public static function roleCounts(): array
    {
        return self::readRoleCounts();
    }

    /**
     * Записи пользователей одним IN-запросом. Порядок — как во входном списке
     * id, отсутствующие пропускаются (как в прежнем цикле find()).
     * @return array<int, array>
     */
    public static function findMany(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
        if ($ids === []) return [];

        $in   = implode(',', array_fill(0, count($ids), '?'));
        $byId = [];
        foreach (Db::rows('SELECT * FROM users WHERE id IN (' . $in . ')', $ids) as $r) {
            $user = self::hydrate($r);
            $byId[(int)$user['id']] = $user;
        }

        $out = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) $out[] = $byId[$id];
        }
        return $out;
    }

    /** Страница списка пользователей: SQL LIMIT/OFFSET вместо карты всех id. */
    public static function page(int $page): array
    {
        $total  = self::count();
        $pages  = max(1, (int)ceil($total / Paginator::PER_PAGE));
        $page   = min(max(1, $page), $pages);
        $limit  = Paginator::PER_PAGE;
        $offset = ($page - 1) * Paginator::PER_PAGE;

        $items = [];
        foreach (Db::rows(
            'SELECT * FROM users ORDER BY id ASC LIMIT ' . $limit . ' OFFSET ' . $offset
        ) as $r) {
            $items[] = self::hydrate($r);
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** @return array<int, array> */
    public static function recent(int $limit = 5): array
    {
        $limit = max(0, $limit);
        if ($limit === 0) return [];

        $out = [];
        foreach (Db::rows('SELECT * FROM users ORDER BY id DESC LIMIT ' . $limit) as $r) {
            $out[] = self::hydrate($r);
        }
        return $out;
    }

    /** @return array<int, array{username: string, role: string, created_at: int}> */
    public static function mapFor(array $ids): array
    {
        $map = [];
        foreach (self::findMany($ids) as $user) {
            $id = (int)$user['id'];
            $map[$id] = [
                'username'   => $user['username'],
                'role'       => $user['role'] ?? 'user',
                'created_at' => (int)$user['created_at'],
            ];
        }
        return $map;
    }

    // ---------- Запись ----------

    public static function create(string $username, string $email, string $password, bool $isActivated = true): array
    {
        $nameKey  = mb_strtolower($username);
        $emailKey = mb_strtolower($email);
        $hash     = password_hash($password, PASSWORD_DEFAULT);
        $now      = time();

        try {
            $id = Db::tx(static function () use ($username, $nameKey, $email, $emailKey, $hash, $isActivated, $now): int {
                // email — оригинальный регистр (local-part теоретически case-sensitive,
                // письма должны уходить на адрес как введён); email_key — lower для
                // UNIQUE-индекса и регистронезависимого поиска.
                Db::run(
                    'INSERT INTO users(username, name_key, email, email_key, password_hash, role,
                        is_blocked, is_activated, created_at, about, location, website,
                        topics_count, posts_count, password_changed_at, must_change_password, anonymized)
                     VALUES(?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, 0, 0, 0, 0, 0)',
                    [$username, $nameKey, $email, $emailKey, $hash, 'user', $isActivated ? 1 : 0, $now, '', '', '']
                );
                $newId = (int)Db::pdo()->lastInsertId();
                self::bumpRoleCount('user', 1);
                return $newId;
            });
        } catch (\Throwable $e) {
            if (stripos($e->getMessage(), 'UNIQUE') !== false) {
                throw new \RuntimeException('Имя или e-mail уже заняты');
            }
            throw $e;
        }

        return [
            'id'            => $id,
            'username'      => $username,
            'email'         => $email,
            'password_hash' => $hash,
            'role'          => 'user',
            'is_blocked'    => false,
            'is_activated'  => $isActivated,
            'created_at'    => $now,
            'about'         => '',
            'location'      => '',
            'website'       => '',
            'topics_count'  => 0,
            'posts_count'   => 0,
            'password_changed_at' => 0,
        ];
    }

    public static function setRole(int $id, string $role): ?array
    {
        return Db::tx(static function () use ($id, $role): ?array {
            $user = self::find($id);
            if (!$user) return null;
            $old = (string)($user['role'] ?? 'user');
            if ($old === $role) return $user;

            Db::run('UPDATE users SET role = ? WHERE id = ?', [$role, $id]);
            self::bumpRoleCount($old, -1);
            self::bumpRoleCount($role, 1);
            return self::find($id);
        });
    }

    public static function setBlocked(int $id, bool $blocked): ?array
    {
        return Db::tx(static function () use ($id, $blocked): ?array {
            if (!self::find($id)) return null;
            Db::run('UPDATE users SET is_blocked = ? WHERE id = ?', [$blocked ? 1 : 0, $id]);
            return self::find($id);
        });
    }

    public static function setActivated(int $id, bool $activated): ?array
    {
        return Db::tx(static function () use ($id, $activated): ?array {
            if (!self::find($id)) return null;
            Db::run('UPDATE users SET is_activated = ? WHERE id = ?', [$activated ? 1 : 0, $id]);
            return self::find($id);
        });
    }

    /** Флаг обязательной смены первичного пароля (установщик/тесты). */
    public static function setMustChangePassword(int $id, bool $value = true): void
    {
        Db::run('UPDATE users SET must_change_password = ? WHERE id = ?', [$id, $value ? 1 : 0]);
    }

    public static function updateProfile(int $id, array $fields): ?array
    {
        return Db::tx(static function () use ($id, $fields): ?array {
            if (!self::find($id)) return null;
            Db::run(
                'UPDATE users SET location = ?, website = ?, about = ? WHERE id = ?',
                [(string)$fields['location'], (string)$fields['website'], (string)$fields['about'], $id]
            );
            return self::find($id);
        });
    }

    public static function setPassword(int $id, string $password): ?array
    {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $now  = time();

        [$updated, $hadInitial] = Db::tx(static function () use ($id, $hash, $now): array {
            $user = self::find($id);
            if (!$user) return [null, false];
            $hadInitial = !empty($user['must_change_password']);
            Db::run(
                'UPDATE users SET password_hash = ?, password_changed_at = ?, must_change_password = 0 WHERE id = ?',
                [$hash, $now, $id]
            );
            // Смена пароля гасит и remember-токены всех устройств.
            RememberMe::forgetForUser($id);
            return [self::find($id), $hadInitial];
        });

        // Первичный пароль администратора сменён — legacy-файл с реквизитами
        // (оставшийся от старых версий) больше не нужен. Удаляем только когда
        // сменил именно владелец флага.
        if ($hadInitial) Files::deleteFile('initial-admin.txt');

        return $updated;
    }

    /**
     * Анонимизация аккаунта (удаление по умолчанию): контент и счётчики
     * остаются, личные данные обезличиваются, аккаунт блокируется.
     * Имя/почта заменяются нейтральными уникальными заглушками, которые
     * невозможно зарегистрировать. Идемпотентно.
     */
    public static function anonymize(int $id): bool
    {
        $user = self::find($id);
        if (!$user) return false;
        if (!empty($user['anonymized'])) return true;

        $newName  = 'Удалённый пользователь #' . $id;
        $newEmail = 'anonymized-' . $id;
        $hash     = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
        $now      = time();

        Db::tx(static function () use ($id, $newName, $newEmail, $hash, $now): void {
            Db::run(
                'UPDATE users SET username = ?, name_key = ?, email = ?, email_key = ?,
                    about = ?, location = ?, website = ?, password_hash = ?, password_changed_at = ?,
                    is_blocked = 1, anonymized = 1
                 WHERE id = ?',
                [$newName, mb_strtolower($newName), $newEmail, mb_strtolower($newEmail),
                 '', '', '', $hash, $now, $id]
            );
        });

        Reads::forgetForUser($id);
        PasswordReset::forgetForUser($id);
        EmailVerification::forgetForUser($id);
        RememberMe::forgetForUser($id);
        Authors::forget($id);
        return true;
    }

    /**
     * Удаление аккаунта: O(1) в запросе.
     * Аккаунт блокируется и исчезает из таблицы сразу; каскад по контенту
     * и личные файлы (жалобы/токены) доубираются фоновой задачей user.purge.
     * Актор необязателен: если не передан, берётся из сессии (в CLI — «Система»).
     */
    public static function delete(int $id, int $actorId = 0, string $actorName = ''): bool
    {
        $user = self::find($id);
        if (!$user) return false;

        if ($actorId === 0 && $actorName === '') {
            [$actorId, $actorName] = ModerationLog::actor();
        }

        self::setBlocked($id, true);
        Authors::forget($id);

        Queue::enqueue('user.purge', [
            'id'         => $id,
            'username'   => (string)$user['username'],
            'email'      => (string)$user['email'],
            'role'       => (string)($user['role'] ?? 'user'),
            'actor_id'   => $actorId,
            'actor_name' => $actorName,
        ]);

        // Быстрая личная уборка (O(1))
        Reads::forgetForUser($id);
        foreach (['topic.create', 'post.create', 'post.edit', 'attachment.upload', 'profile.update', 'profile.password', 'unread.markAll', 'mail.test'] as $action) {
            RateLimiter::clear($action, (string)$id);
        }

        Db::run('DELETE FROM users WHERE id = ?', [$id]);
        return true;
    }

    /**
     * Фоновый каскад удаления аккаунта (bin/worker.php) — см. UserPurge::purge().
     * Идемпотентен и возобновляем: прогресс уходит в payload следующей задачи.
     */
    public static function purge(array $payload): void
    {
        UserPurge::purge($payload);
    }

    public static function adjustCounters(int $id, int $topicsDelta = 0, int $postsDelta = 0): void
    {
        if ($id <= 0 || ($topicsDelta === 0 && $postsDelta === 0)) return;

        $topics = Db::tx(static function () use ($id, $topicsDelta, $postsDelta): ?int {
            if (!self::find($id)) return null;
            Db::run(
                'UPDATE users SET topics_count = MAX(0, topics_count + ?), posts_count = MAX(0, posts_count + ?) WHERE id = ?',
                [$topicsDelta, $postsDelta, $id]
            );
            return (int)Db::scalar('SELECT topics_count FROM users WHERE id = ?', [$id]);
        });

        // Агрегат «топ авторов» ведём абсолютным значением — идемпотентно.
        if ($topicsDelta !== 0 && $topics !== null) {
            Authors::sync($id, $topics);
        }
    }

    // ---------- Внутреннее ----------

    /** Финальная уборка записи и счётчика роли (идемпотентно). */
    public static function removeFromIndex(int $id, string $username, string $email, string $role): void
    {
        Db::tx(static function () use ($id, $role): void {
            self::bumpRoleCount($role, -1);
            Db::run('DELETE FROM users WHERE id = ?', [$id]);
        });
    }

    /** @return array<string, int> */
    private static function readRoleCounts(): array
    {
        $raw = Db::metaGet(self::ROLE_COUNTS_KEY);
        if ($raw === null || $raw === '') return [];
        $d = json_decode($raw, true);
        if (!is_array($d)) return [];
        $out = [];
        foreach ($d as $k => $v) $out[(string)$k] = (int)$v;
        return $out;
    }

    /** Вызывается внутри транзакции вместе с изменением пользователя. */
    private static function bumpRoleCount(string $role, int $delta): void
    {
        if ($role === '') return;
        $counts = self::readRoleCounts();
        $counts[$role] = max(0, (int)($counts[$role] ?? 0) + $delta);
        Db::metaSet(self::ROLE_COUNTS_KEY, json_encode($counts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string, mixed> */
    private static function hydrate(array $r): array
    {
        $user = [
            'id'            => (int)$r['id'],
            'username'      => (string)$r['username'],
            'email'         => (string)$r['email'],
            'password_hash' => (string)$r['password_hash'],
            'role'          => (string)$r['role'],
            'is_blocked'    => (bool)$r['is_blocked'],
            'is_activated'  => (bool)$r['is_activated'],
            'created_at'    => (int)$r['created_at'],
            'about'         => (string)$r['about'],
            'location'      => (string)$r['location'],
            'website'       => (string)$r['website'],
            'topics_count'  => (int)$r['topics_count'],
            'posts_count'   => (int)$r['posts_count'],
            'password_changed_at' => (int)$r['password_changed_at'],
        ];
        // Необязательные флаги присутствуют только когда выставлены —
        // как в прежней записи (isset()/empty() в коде и тестах).
        if (!empty($r['must_change_password'])) $user['must_change_password'] = true;
        if (!empty($r['anonymized']))           $user['anonymized'] = true;
        return $user;
    }
}