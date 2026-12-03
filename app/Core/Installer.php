<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\Post;
use App\Models\Section;
use App\Models\Stats;
use App\Models\Topic;
use App\Models\User;

/**
 * Первичная установка + миграции хранилища.
 * Старые файлы после конвертации сохраняются как *.bak.
 */
final class Installer
{
    public static function run(): void
    {
        self::ensureRoles();
        self::syncRolePermissions();
        self::migrateStorage();

        $lock = STORAGE_PATH . '/installed.lock';
        if (is_file($lock) && filesize($lock) > 0) {
            return;
        }

        FileDB::ensureDir(STORAGE_PATH);
        $fh = fopen($lock, 'c+');
        if ($fh === false) throw new \RuntimeException('Не удалось открыть файл блокировки: ' . $lock);

        flock($fh, LOCK_EX);
        if ((string)stream_get_contents($fh) === '') {
            self::seed();
            fwrite($fh, 'installed ' . date('c'));
        }
        flock($fh, LOCK_UN);
        fclose($fh);
    }

    // ---------- Миграции ----------

    private static function migrateStorage(): void
    {
        // users.json → users/{id}.json + users/index.json
        if (is_file(STORAGE_PATH . '/users.json')) {
            $index = ['next_id' => 0, 'ids' => [], 'by_name' => [], 'by_email' => [], 'role_counts' => []];
            foreach (FileDB::all('users') as $user) {
                $id = (int)$user['id'];
                $user['is_blocked'] = !empty($user['is_blocked']);
                FileDB::recordPut('users', $id, $user);
                $index['next_id'] = max($index['next_id'], $id);
                $index['ids'][] = $id;
                $index['by_name'][mb_strtolower($user['username'])] = $id;
                $index['by_email'][mb_strtolower($user['email'])] = $id;
                $role = (string)($user['role'] ?? 'user');
                $index['role_counts'][$role] = (int)($index['role_counts'][$role] ?? 0) + 1;
            }
            FileDB::mutate('users/index', function (array &$data) use ($index): void { $data = $index; });
            rename(STORAGE_PATH . '/users.json', STORAGE_PATH . '/users.json.bak');
        }

        // topics.json → topics/{id}.json + индексы разделов + счётчики просмотров
        if (is_file(STORAGE_PATH . '/topics.json')) {
            $nextId = 0;
            foreach (FileDB::all('topics') as $topic) {
                $id = (int)$topic['id'];
                $nextId = max($nextId, $id);
                $views = (int)($topic['views'] ?? 0);
                unset($topic['views']);
                FileDB::recordPut('topics', $id, $topic);
                FileDB::logAppend('topics/section_' . (int)$topic['section_id'], [
                    'id'           => $id,
                    'last_post_at' => (int)$topic['last_post_at'],
                    'is_pinned'    => !empty($topic['is_pinned']),
                    'posts_count'  => (int)$topic['posts_count'],
                ]);
                FileDB::mutate('views/topic_' . $id, function (array &$data) use ($views): void {
                    $data['views'] = $views;
                });
            }
            FileDB::mutate('topics/meta', function (array &$data) use ($nextId): void { $data['next_id'] = $nextId; });
            rename(STORAGE_PATH . '/topics.json', STORAGE_PATH . '/topics.json.bak');
        }

        // posts/topic_N.json → posts/topic_N.jsonl + posts/meta_N.json
        foreach (glob(STORAGE_PATH . '/posts/topic_*.json') ?: [] as $file) {
            $name = basename($file, '.json');
            $nextId = 0;
            foreach (FileDB::all('posts/' . $name) as $post) {
                $nextId = max($nextId, (int)$post['id']);
                FileDB::logAppend('posts/' . $name, $post);
            }
            FileDB::mutate('posts/meta_' . substr($name, 6), function (array &$data) use ($nextId): void {
                $data['next_id'] = $nextId;
            });
            rename($file, $file . '.bak');
        }

        self::backfillUserCounters();
        self::backfillLastPostIds();

        if (!is_file(STORAGE_PATH . '/stats.json')) {
            Stats::rebuildAll();
        }
    }

    /**
     * Разовый пересчёт счётчиков тем/сообщений у существующих пользователей.
     * Дальше счётчики ведутся инкрементально в Topic/Post.
     */
    private static function backfillUserCounters(): void
    {
        $index = FileDB::jsonRead('users/index');
        if (!empty($index['counters_ready'])) return;

        $topics = [];
        $posts = [];
        $nextId = (int)(FileDB::jsonRead('topics/meta')['next_id'] ?? 0);
        for ($id = 1; $id <= $nextId; $id++) {
            $topic = FileDB::recordGet('topics', $id);
            if (!$topic) continue;
            $authorId = (int)$topic['author_id'];
            $topics[$authorId] = ($topics[$authorId] ?? 0) + 1;
            foreach (FileDB::logRead('posts/topic_' . $id) as $row) {
                $postAuthor = (int)$row['author_id'];
                $posts[$postAuthor] = ($posts[$postAuthor] ?? 0) + 1;
            }
        }

        foreach (array_map('intval', $index['ids'] ?? []) as $userId) {
            $t = (int)($topics[$userId] ?? 0);
            $p = (int)($posts[$userId] ?? 0);
            FileDB::mutate('users/' . $userId, function (array &$data) use ($t, $p): void {
                $data['topics_count'] = $t;
                $data['posts_count'] = $p;
            });
        }

        FileDB::mutate('users/index', function (array &$data): void {
            $data['counters_ready'] = true;
        });
    }

    /**
     * Разовый расчёт last_post_id у существующих тем — нужен системе
     * непрочитанного. Дальше поле поддерживается инкрементально в Topic.
     */
    private static function backfillLastPostIds(): void
    {
        $meta = FileDB::jsonRead('topics/meta');
        if (!empty($meta['last_post_id_ready'])) return;

        $nextId = (int)($meta['next_id'] ?? 0);
        for ($id = 1; $id <= $nextId; $id++) {
            $topic = FileDB::recordGet('topics', $id);
            if (!$topic) continue;

            $lastId = 0;
            foreach (FileDB::logRead('posts/topic_' . $id) as $row) {
                $lastId = max($lastId, (int)$row['id']);
            }
            if ((int)($topic['last_post_id'] ?? 0) === $lastId) continue;

            $topic = FileDB::mutate('topics/' . $id, function (array &$data) use ($lastId): array {
                $data['last_post_id'] = $lastId;
                return $data;
            });
            FileDB::logAppend('topics/section_' . (int)$topic['section_id'], [
                'id'           => $id,
                'last_post_at' => (int)$topic['last_post_at'],
                'is_pinned'    => !empty($topic['is_pinned']),
                'posts_count'  => (int)$topic['posts_count'],
                'last_post_id' => $lastId,
            ]);
        }

        FileDB::mutate('topics/meta', function (array &$data): void {
            $data['last_post_id_ready'] = true;
        });
    }

    private static function ensureRoles(): void
    {
        if (FileDB::all('roles') !== []) return;

        $base = Gate::emptyPermissions();

        FileDB::insert('roles', [
            'name' => 'user', 'label' => 'Пользователь', 'position' => 1, 'is_system' => true,
            'permissions' => array_merge($base, [
                'topic.create' => true, 'post.create' => true, 'post.edit' => 'own',
            ]),
        ]);

        FileDB::insert('roles', [
            'name' => 'moderator', 'label' => 'Модератор', 'position' => 2, 'is_system' => false,
            'permissions' => array_merge($base, [
                'topic.create' => true, 'post.create' => true,
                'post.edit' => 'all', 'post.delete' => 'all', 'topic.delete' => 'all',
                'topic.pin' => true, 'topic.close' => true, 'topic.move' => true,
            ]),
        ]);

        FileDB::insert('roles', [
            'name' => 'admin', 'label' => 'Администратор', 'position' => 3, 'is_system' => true,
            'permissions' => Gate::fullPermissions(),
        ]);
    }

    private static function syncRolePermissions(): void
    {
        $definitions = Gate::definitions();

        foreach (FileDB::all('roles') as $role) {
            $stored = $role['permissions'] ?? [];
            if (!is_array($stored)) $stored = [];

            $permissions = array_intersect_key($stored, $definitions);
            $changed = count($permissions) !== count($stored);
            $isAdmin = ($role['name'] ?? '') === 'admin';

            foreach ($definitions as $key => $def) {
                if (array_key_exists($key, $permissions)) continue;
                $permissions[$key] = $isAdmin
                    ? ($def['type'] === 'level' ? 'all' : true)
                    : ($def['type'] === 'level' ? 'none' : false);
                $changed = true;
            }

            if ($changed) {
                FileDB::update('roles', (int)$role['id'], ['permissions' => $permissions]);
            }
        }
    }

    // ---------- Демо-данные ----------

    private static function seed(): void
    {
        FileDB::put('.htaccess', "Require all denied\n");

        $dev = FileDB::insert('categories', [
            'title' => 'Разработка', 'description' => 'Языки, инструменты и практики', 'position' => 1,
        ]);
        $life = FileDB::insert('categories', [
            'title' => 'Сообщество', 'description' => 'Жизнь форума и общение', 'position' => 2,
        ]);

        FileDB::insert('sections', ['category_id' => $dev['id'], 'title' => 'PHP', 'description' => 'Вопросы по PHP и бэкенду', 'position' => 1]);
        FileDB::insert('sections', ['category_id' => $dev['id'], 'title' => 'JavaScript', 'description' => 'Фронтенд, Node.js и всё вокруг JS', 'position' => 2]);
        $news = FileDB::insert('sections', ['category_id' => $life['id'], 'title' => 'Новости форума', 'description' => 'Объявления администрации', 'position' => 1]);
        FileDB::insert('sections', ['category_id' => $life['id'], 'title' => 'Общение', 'description' => 'Свободные разговоры', 'position' => 2]);

        $admin = User::create('admin', 'admin@example.com', 'admin123');
        User::setRole((int)$admin['id'], 'admin');

        $topic = Topic::create((int)$news['id'], (int)$admin['id'], 'Добро пожаловать на форум!');
        $post = Post::create((int)$topic['id'], (int)$admin['id'], self::welcomeBody());
        Topic::onNewPost((int)$topic['id'], (int)$admin['id'], (int)$post['id']);
    }

    private static function welcomeBody(): string
    {
        $body = <<<'MD'
Это форум с **файловой базой данных**: никакой MySQL — только `.json`, `.jsonl` и `.md` файлы.

## Что уже умеет форум

- Регистрация и вход
- Создание тем и ответы
- **Markdown** в сообщениях
- Роли и права, настраиваемые в админке

## Пример кода

@@FENCE@@php
echo 'Привет, форум!';
@@FENCE@@

> Совет: в редакторе есть предпросмотр — кнопка с глазом на панели.

Синтаксис: [Markdown Guide](https://www.markdownguide.org/basic-syntax/).
MD;
        return str_replace('@@FENCE@@', str_repeat(chr(96), 3), $body);
    }
}