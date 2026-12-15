<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;
use App\Core\Paginator;
use App\Core\Queue;
use App\Core\RateLimiter;

/**
 * Пользователи: запись на файл + индекс name/email→id.
 *
 * v3.1: delete() — O(1) в запросе: блокировка, постановка фонового каскада,
 * очистка индекса и записи. Тяжёлый каскад по контенту выполняет purge()
 * в bin/worker.php батчами (Post::deleteMany / Topic::delete).
 *
 * v3.9: инициатор едет в payload очереди; purge() пишет в лог модерации
 * каждую удалённую тему, пачку сообщений, снятые жалобы и итог каскада.
 *
 * Каскад также убирает отложенные публикации автора (ScheduledTopic::
 * forgetForUser) — ДО каскада по темам, чтобы созревший черновик не
 * опубликовался посреди уборки; каждая запись логируется как scheduled.delete.
 *
 * v6: каскад убирает и вложения — привязанные уходят вместе с темами/сообщениями
 * (Topic::delete / Post::deleteMany), закреплённые — с отложенными публикациями,
 * свободные черновики удаляются в финале purge(); счётчик attachment.upload
 * очищается вместе с прочими rate-limit счётчиками.
 */
final class User
{
    private const DIR = 'users';
    private const INDEX = 'users/index';

    /** Каскад удаления: лимит тем за вызов и бюджет времени (возобновляемые батчи). */
    private const PURGE_BATCH = 25;
    private const PURGE_BUDGET = 0.25;

    /** Шарды индекса name/email (#4): карты разнесены по бакетам, мета компактна. */
    private const SHARDS = 64;

    /** Список id пользователей — append-only журнал (O(1) на регистрацию/удаление). */
    private const IDS_LOG = 'users/ids';

    private static function index(): array
    {
        self::ensureSharded();
        $index = FileDB::jsonRead(self::INDEX);
        return [
            'next_id'     => (int)($index['next_id'] ?? 0),
            'role_counts' => $index['role_counts'] ?? [],
        ];
    }

    private static function bucket(string $key): int
    {
        return crc32($key) % self::SHARDS;
    }

    private static function nameShardFile(string $key): string
    {
        return self::DIR . '/name_' . self::bucket($key);
    }

    private static function emailShardFile(string $key): string
    {
        return self::DIR . '/email_' . self::bucket($key);
    }

    private static function nameShard(string $key): array
    {
        return FileDB::jsonRead(self::nameShardFile($key));
    }

    private static function emailShard(string $key): array
    {
        return FileDB::jsonRead(self::emailShardFile($key));
    }

    /** Занять ключ в шарде под его блокировкой; повторная занятость — исключение. */
    private static function shardPut(string $file, string $key, int $id): void
    {
        FileDB::mutate($file, function (array &$map) use ($key, $id): void {
            if (isset($map[$key])) {
                throw new \RuntimeException('Имя или e-mail уже заняты');
            }
            $map[$key] = $id;
        });
    }

    private static function shardForget(string $file, string $key, int $id): void
    {
        FileDB::mutate($file, function (array &$map) use ($key, $id): void {
            if ((int)($map[$key] ?? 0) === $id) unset($map[$key]);
        });
    }

    /**
     * Ленивая миграция (#4): старый индекс хранил by_name/by_email целиком в
     * users/index — каждая регистрация перезаписывала все карты. Разносим их
     * по шардам один раз, ids[] — в журнал; мета компактна (next_id/role_counts).
     */
    private static function ensureSharded(): void
    {
        $probe = FileDB::jsonRead(self::INDEX);
        if (!isset($probe['by_name']) && !isset($probe['by_email']) && !isset($probe['ids'])) return;

        FileDB::mutate(self::INDEX, function (array &$idx): void {
            // ids[] -> журнал (одной записью, без per-row fsync).
            $ids = $idx['ids'] ?? [];
            unset($idx['ids']);
            if ($ids !== []) {
                $content = '';
                foreach ($ids as $id) {
                    $content .= json_encode(['id' => (int)$id], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                }
                FileDB::put(self::IDS_LOG . '.jsonl', $content, false);
            }
            // карты name/email -> шарды.
            $names  = $idx['by_name'] ?? [];
            $emails = $idx['by_email'] ?? [];
            unset($idx['by_name'], $idx['by_email']);
            foreach ($names as $k => $id) {
                $f = self::DIR . '/name_' . (crc32((string)$k) % self::SHARDS);
                FileDB::mutate($f, function (array &$m) use ($k, $id): void { $m[(string)$k] = (int)$id; });
            }
            foreach ($emails as $k => $id) {
                $f = self::DIR . '/email_' . (crc32((string)$k) % self::SHARDS);
                FileDB::mutate($f, function (array &$m) use ($k, $id): void { $m[(string)$k] = (int)$id; });
            }
        });
    }

    public static function find(int $id): ?array
    {
        return FileDB::recordGet(self::DIR, $id);
    }

    public static function findByName(string $name): ?array
    {
        self::ensureSharded();
        $key = mb_strtolower($name);
        $id = self::nameShard($key)[$key] ?? null;
        return $id === null ? null : self::find((int)$id);
    }

    public static function findByEmail(string $email): ?array
    {
        self::ensureSharded();
        $key = mb_strtolower($email);
        $id = self::emailShard($key)[$key] ?? null;
        return $id === null ? null : self::find((int)$id);
    }

    public static function create(string $username, string $email, string $password, bool $isActivated = true): array
    {
        $nameKey = mb_strtolower($username);
        $emailKey = mb_strtolower($email);

        self::ensureSharded();

        // Быстрая проверка занятости; под блокировкой шарда перепроверим.
        if (isset(self::nameShard($nameKey)[$nameKey]) || isset(self::emailShard($emailKey)[$emailKey])) {
            throw new \RuntimeException('Имя или e-mail уже заняты');
        }

        // Резервируем id и счётчики в компактной мете (без карт name/email и без ids[]).
        $id = FileDB::mutate(self::INDEX, function (array &$index): int {
            $id = (int)($index['next_id'] ?? 0) + 1;
            $index['next_id'] = $id;
            $index['role_counts']['user'] = (int)($index['role_counts']['user'] ?? 0) + 1;
            return $id;
        });
        // id в список — O(1) append в журнал (не перезапись всего списка).
        FileDB::logAppend(self::IDS_LOG, ['id' => $id]);

        $user = [
            'id'            => $id,
            'username'      => $username,
            'email'         => $emailKey,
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

        try {
            // Уникальность — под блокировкой соответствующего шарда.
            self::shardPut(self::nameShardFile($nameKey), $nameKey, $id);
            self::shardPut(self::emailShardFile($emailKey), $emailKey, $id);
            FileDB::recordCreate(self::DIR, $id, $user);
        } catch (\Throwable $e) {
            self::shardForget(self::nameShardFile($nameKey), $nameKey, $id);
            self::shardForget(self::emailShardFile($emailKey), $emailKey, $id);
            FileDB::logAppend(self::IDS_LOG, ['id' => $id, 'deleted' => true]);
            FileDB::mutate(self::INDEX, function (array &$index): void {
                $index['role_counts']['user'] = max(0, (int)($index['role_counts']['user'] ?? 0) - 1);
            });
            throw $e;
        }

        return $user;
    }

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
        return FileDB::mutate(self::DIR . '/' . $id, function (array &$data) use ($blocked): void {
            $data['is_blocked'] = $blocked;
        });
    }

    public static function setActivated(int $id, bool $activated): ?array
    {
        if (!self::find($id)) return null;
        return FileDB::mutate(self::DIR . '/' . $id, function (array &$data) use ($activated): void {
            $data['is_activated'] = $activated;
        });
    }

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

    public static function setPassword(int $id, string $password): ?array
    {
        if (!self::find($id)) return null;

        $hadInitial = false;
        $updated = FileDB::mutate(self::DIR . '/' . $id, function (array &$data) use ($password, &$hadInitial): array {
            $hadInitial = !empty($data['must_change_password']);
            unset($data['must_change_password']);
            $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            $data['password_changed_at'] = time();
            return $data;
        });

        // Первичный пароль администратора сменён — файл с реквизитами больше
        // не нужен (пароль в нём уже недействителен). Удаляем только когда
        // сменил именно владелец флага, чтобы не стереть файл раньше времени.
        if ($hadInitial) FileDB::deleteFile('initial-admin.txt');

        return $updated;
    }

    /**
     * Анонимизация аккаунта (удаление по умолчанию): контент и счётчики
     * остаются, личные данные обезличиваются, аккаунт блокируется.
     * Имя/почта заменяются нейтральными уникальными заглушками, которые
     * невозможно зарегистрировать (имя с пробелами/#/длиной >20, почта без @),
     * поэтому коллизий в индексе не бывает. Идемпотентно.
     */
    public static function anonymize(int $id): bool
    {
        $user = self::find($id);
        if (!$user) return false;
        if (!empty($user['anonymized'])) return true;

        $oldNameKey  = mb_strtolower((string)$user['username']);
        $oldEmailKey = mb_strtolower((string)$user['email']);
        $newName  = 'Удалённый пользователь #' . $id;
        $newEmail = 'anonymized-' . $id;
        $nameKey  = mb_strtolower($newName);
        $emailKey = mb_strtolower($newEmail);

        self::shardForget(self::nameShardFile($oldNameKey), $oldNameKey, $id);
        self::shardForget(self::emailShardFile($oldEmailKey), $oldEmailKey, $id);
        self::shardPut(self::nameShardFile($nameKey), $nameKey, $id);
        self::shardPut(self::emailShardFile($emailKey), $emailKey, $id);

        FileDB::mutate(self::DIR . '/' . $id, function (array &$data) use ($newName, $newEmail): void {
            $data['username'] = $newName;
            $data['email'] = $newEmail;
            $data['about'] = '';
            $data['location'] = '';
            $data['website'] = '';
            $data['password_hash'] = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
            $data['password_changed_at'] = time();
            $data['is_blocked'] = true;
            $data['anonymized'] = true;
        });

        Reads::forgetForUser($id);
        PasswordReset::forgetForUser($id);
        EmailVerification::forgetForUser($id);
        Authors::forget($id);
        return true;
    }

    /**
     * Удаление аккаунта: O(1) в запросе.
     * Аккаунт блокируется и исчезает из индекса/записи сразу; каскад по контенту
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

        self::removeFromIndex($id, (string)$user['username'], (string)$user['email'], (string)($user['role'] ?? 'user'));
        FileDB::recordDelete(self::DIR, $id);
        return true;
    }

    /**
     * Фоновый каскад (bin/worker.php). Идемпотентен и возобновляем: за вызов
     * обрабатывается не более PURGE_BATCH тем и не дольше PURGE_BUDGET секунд;
     * прогресс (cursor + счётчики) переносится в payload следующей задачи.
     * Так одна задача не занимает весь проход псевдо-cron на большом форуме.
     */
    public static function purge(array $payload): void
    {
        $id = (int)($payload['id'] ?? 0);
        if ($id <= 0) return;
        $username = (string)($payload['username'] ?? '');
        $email    = (string)($payload['email'] ?? '');
        $role     = (string)($payload['role'] ?? 'user');
        $actorId   = (int)($payload['actor_id'] ?? 0);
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

        // Каскад по живым темам: курсор — id последней обработанной темы.
        $live = Topic::liveIndex();
        $ids = array_keys($live);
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
                $victim = [];
                foreach (Post::rows($topicId) as $postRow) {
                    if ((int)$postRow['author_id'] === $id) $victim[] = (int)$postRow['id'];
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

        // Финал: личные файлы / жалобы / токены / индекс / запись / сводка.
        Reads::forgetForUser($id);
        Authors::forget($id);
        PasswordReset::forgetForUser($id);
        EmailVerification::forgetForUser($id);

        // Свободные черновики вложений автора убираем сразу: привязанные файлы
        // уже ушли в каскаде тем/сообщений, закреплённые — в каскаде отложенных
        // публикаций выше. Иначе они оставались бы жить и раздаваться до TTL GC.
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

        self::removeFromIndex($id, $username, $email, $role);
        FileDB::recordDelete(self::DIR, $id);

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

    private static function removeFromIndex(int $id, string $username, string $email, string $role): void
    {
        $nameKey = mb_strtolower($username);
        $emailKey = mb_strtolower($email);
        FileDB::mutate(self::INDEX, function (array &$index) use ($role): void {
            $index['role_counts'][$role] = max(0, (int)($index['role_counts'][$role] ?? 0) - 1);
        });
        FileDB::logAppend(self::IDS_LOG, ['id' => $id, 'deleted' => true]);
        self::shardForget(self::nameShardFile($nameKey), $nameKey, $id);
        self::shardForget(self::emailShardFile($emailKey), $emailKey, $id);
    }

    public static function adjustCounters(int $id, int $topicsDelta = 0, int $postsDelta = 0): void
    {
        if ($id <= 0 || ($topicsDelta === 0 && $postsDelta === 0)) return;
        if (!self::find($id)) return;

        $topics = null;
        FileDB::mutate(self::DIR . '/' . $id, function (array &$data) use ($topicsDelta, $postsDelta, &$topics): void {
            $data['topics_count'] = max(0, (int)($data['topics_count'] ?? 0) + $topicsDelta);
            $data['posts_count']  = max(0, (int)($data['posts_count'] ?? 0) + $postsDelta);
            $topics = (int)$data['topics_count'];
        });

        // Агрегат «топ авторов» ведём абсолютным значением — идемпотентно.
        if ($topicsDelta !== 0 && $topics !== null) {
            Authors::sync($id, $topics);
        }
    }

    public static function ids(): array
    {
        self::ensureSharded();
        return array_map(static fn (array $r): int => (int)$r['id'], FileDB::logRead(self::IDS_LOG));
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
                    'created_at' => (int)$user['created_at'],
                ];
            }
        }
        return $map;
    }
}