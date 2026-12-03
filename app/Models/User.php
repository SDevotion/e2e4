<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;
use App\Core\Paginator;
use App\Core\RateLimiter;

/**
 * Пользователи: запись на файл (O(1) чтение для Auth) + индекс name/email→id.
 */
final class User
{
    private const DIR = 'users';
    private const INDEX = 'users/index';

    private static function index(): array
    {
        $index = FileDB::jsonRead(self::INDEX);
        return [
            'next_id'     => (int)($index['next_id'] ?? 0),
            'ids'         => array_map('intval', $index['ids'] ?? []),
            'by_name'     => $index['by_name'] ?? [],
            'by_email'    => $index['by_email'] ?? [],
            'role_counts' => $index['role_counts'] ?? [],
        ];
    }

    public static function find(int $id): ?array
    {
        return FileDB::recordGet(self::DIR, $id);
    }

    public static function findByName(string $name): ?array
    {
        $id = self::index()['by_name'][mb_strtolower($name)] ?? null;
        return $id === null ? null : self::find((int)$id);
    }

    public static function findByEmail(string $email): ?array
    {
        $id = self::index()['by_email'][mb_strtolower($email)] ?? null;
        return $id === null ? null : self::find((int)$id);
    }

    public static function create(string $username, string $email, string $password, bool $isActivated = true): array
    {
        $id = FileDB::mutate(self::INDEX, function (array &$index) use ($username, $email): int {
            $id = (int)($index['next_id'] ?? 0) + 1;
            $index['next_id'] = $id;
            $index['ids'][] = $id;
            $index['by_name'][mb_strtolower($username)] = $id;
            $index['by_email'][mb_strtolower($email)] = $id;
            $index['role_counts']['user'] = (int)($index['role_counts']['user'] ?? 0) + 1;
            return $id;
        });

        $user = [
            'id'            => $id,
            'username'      => $username,
            'email'         => mb_strtolower($email),
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role'          => 'user',
            'is_blocked'    => false,
            'is_activated'  => $isActivated,
            'created_at'    => time(),
            'about'         => '',
            'location'      => '',
            'website'       => '',
            'topics_count'  => 0,
            'posts_count'   => 0,
            'password_changed_at' => 0,
        ];
        FileDB::recordPut(self::DIR, $id, $user);
        return $user;
    }

    /** Активирован ли аккаунт. Старые записи без поля is_activated считаем активированными */
    public static function isActivated(array $user): bool
    {
        return !array_key_exists('is_activated', $user) || !empty($user['is_activated']);
    }

    public static function setRole(int $id, string $role): ?array
    {
        $user = self::find($id);
        if (!$user) return null;
        $old = (string)($user['role'] ?? 'user');
        if ($old === $role) return $user;

        $updated = FileDB::mutate(self::DIR . '/' . $id, function (array &$data) use ($role): array {
            $data['role'] = $role;
            return $data;
        });

        FileDB::mutate(self::INDEX, function (array &$index) use ($old, $role): void {
            $index['role_counts'][$old] = max(0, (int)($index['role_counts'][$old] ?? 0) - 1);
            $index['role_counts'][$role] = (int)($index['role_counts'][$role] ?? 0) + 1;
        });
        return $updated;
    }

    public static function setBlocked(int $id, bool $blocked): ?array
    {
        if (!self::find($id)) return null;
        return FileDB::mutate(self::DIR . '/' . $id, function (array &$data) use ($blocked): array {
            $data['is_blocked'] = $blocked;
            return $data;
        });
    }

    /** Активация по e-mail (или вручную администратором) */
    public static function setActivated(int $id, bool $activated): ?array
    {
        if (!self::find($id)) return null;
        return FileDB::mutate(self::DIR . '/' . $id, function (array &$data) use ($activated): array {
            $data['is_activated'] = $activated;
            return $data;
        });
    }

    /** Данные профиля: город, сайт, «о себе». Имя и e-mail неизменяемы */
    public static function updateProfile(int $id, array $fields): ?array
    {
        if (!self::find($id)) return null;

        return FileDB::mutate(self::DIR . '/' . $id, function (array &$data) use ($fields): array {
            $data['location'] = (string)$fields['location'];
            $data['website']  = (string)$fields['website'];
            $data['about']    = (string)$fields['about'];
            return $data;
        });
    }

    /** Смена пароля. Метка password_changed_at гасит все сессии со старым паролем */
    public static function setPassword(int $id, string $password): ?array
    {
        if (!self::find($id)) return null;
        return FileDB::mutate(self::DIR . '/' . $id, function (array &$data) use ($password): array {
            $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            $data['password_changed_at'] = time();
            return $data;
        });
    }

    /**
     * Полное удаление аккаунта со всем контентом:
     * - темы пользователя удаляются целиком (вместе с чужими ответами в них);
     * - его сообщения в чужих темах удаляются поштучно, темы пересчитываются;
     * - затем чистятся личные файлы (прочитанное, токены, лимиты, жалобы),
     *   запись пользователя и индексы name/email/role_counts.
     * Статистика разделов и счётчики других авторов поддерживаются
     * инкрементально внутри Topic::delete / Post::delete.
     */
    public static function delete(int $id): bool
    {
        $user = self::find($id);
        if (!$user) return false;

        // Контент удаляем до записи пользователя: при сбое посередине
        // не останется тем/сообщений без автора
        $nextTopicId = (int)(FileDB::jsonRead('topics/meta')['next_id'] ?? 0);
        for ($topicId = 1; $topicId <= $nextTopicId; $topicId++) {
            $topic = Topic::find($topicId);
            if (!$topic) continue;

            if ((int)$topic['author_id'] === $id) {
                Topic::delete($topicId);
                continue;
            }

            $touched = false;
            foreach (Post::rows($topicId) as $row) {
                if ((int)$row['author_id'] === $id) {
                    Post::delete($topicId, (int)$row['id']);
                    $touched = true;
                }
            }
            if ($touched) Topic::refreshAfterDelete($topicId);
        }

        // Личные файлы: метки прочитанного, токены восстановления/активации,
        // жалобы, счётчики лимитов, привязанные к id пользователя
        Reads::forgetForUser($id);
        PasswordReset::forgetForUser($id);
        EmailVerification::forgetForUser($id);
        Report::forgetForUser($id);
        foreach (['topic.create', 'post.create', 'post.edit', 'profile.update', 'profile.password', 'unread.markAll', 'mail.test'] as $action) {
            RateLimiter::clear($action, (string)$id);
        }

        // Индексы: id не переиспользуется (next_id не трогаем)
        FileDB::mutate(self::INDEX, function (array &$index) use ($user, $id): void {
            $index['ids'] = array_values(array_filter(
                array_map('intval', $index['ids'] ?? []),
                fn (int $existing): bool => $existing !== $id
            ));
            $nameKey = mb_strtolower((string)$user['username']);
            $emailKey = mb_strtolower((string)$user['email']);
            if ((int)($index['by_name'][$nameKey] ?? 0) === $id) unset($index['by_name'][$nameKey]);
            if ((int)($index['by_email'][$emailKey] ?? 0) === $id) unset($index['by_email'][$emailKey]);
            $role = (string)($user['role'] ?? 'user');
            $index['role_counts'][$role] = max(0, (int)($index['role_counts'][$role] ?? 0) - 1);
        });
        FileDB::recordDelete(self::DIR, $id);
        return true;
    }

    /** Инкрементальные счётчики профиля (вызывается из Topic/Post) */
    public static function adjustCounters(int $id, int $topicsDelta = 0, int $postsDelta = 0): void
    {
        if ($id <= 0 || ($topicsDelta === 0 && $postsDelta === 0)) return;
        if (!self::find($id)) return;

        FileDB::mutate(self::DIR . '/' . $id, function (array &$data) use ($topicsDelta, $postsDelta): void {
            $data['topics_count'] = max(0, (int)($data['topics_count'] ?? 0) + $topicsDelta);
            $data['posts_count']  = max(0, (int)($data['posts_count'] ?? 0) + $postsDelta);
        });
    }

    public static function ids(): array
    {
        return self::index()['ids'];
    }

    public static function count(): int
    {
        return count(self::ids());
    }

    public static function roleCounts(): array
    {
        return self::index()['role_counts'];
    }

    public static function findMany(array $ids): array
    {
        $users = [];
        foreach ($ids as $id) {
            $user = self::find((int)$id);
            if ($user) $users[] = $user;
        }
        return $users;
    }

    public static function page(int $page): array
    {
        $result = Paginator::paginate(self::ids(), $page);
        $result['items'] = self::findMany($result['items']);
        return $result;
    }

    public static function recent(int $limit = 5): array
    {
        return self::findMany(array_slice(array_reverse(self::ids()), 0, $limit));
    }

    /** Карта авторов только для нужных id (не читаем всех пользователей) */
    public static function mapFor(array $ids): array
    {
        $map = [];
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if ($id <= 0) continue;
            $user = self::find($id);
            if ($user) {
                $map[$id] = [
                    'username'   => $user['username'],
                    'role'       => $user['role'] ?? 'user',
                    'created_at' => (int)($user['created_at'] ?? 0),
                ];
            }
        }
        return $map;
    }
}