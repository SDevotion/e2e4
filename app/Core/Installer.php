<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\Post;
use App\Models\Section;
use App\Models\Stats;
use App\Models\Topic;
use App\Models\User;

/**
 * Первичная установка + миграции.
 *
 * v3: «тяжёлый boot» (роли, синхронизация прав, backfill, stats) выполняется
 * только при отсутствии boot-маркера текущей версии. На обычном запросе —
 * несколько stat-проверок, без чтения JSON-коллекций. Maintenance (gcTmp,
 * Backup) вынесен в bin/cron.php.
 */
final class Installer
{
    /**
     * Версия схемы boot. При изменении прав/структуры — инкрементировать.
     * 4: право admin.content («Темы и сообщения») — syncRolePermissions()
     * дописывает его существующим ролям (admin — включено, остальным — нет).
     * 5: права опросов (poll.create / poll.edit / poll.delete).
     * 6: право poll.vote («Участие в голосованиях»).
     * 7: права отложенных публикаций (scheduled.create / scheduled.edit / scheduled.delete).
     * 8: право scheduled.publish («Досрочная публикация») отделено от scheduled.edit.
     * 9: права вложений (attachment.view / attachment.upload / attachment.delete).
     */
    private const BOOT_VERSION = 9;

    public static function run(): void
    {
        self::ensureStorageProtection();
        self::migrateStorage();
        self::installOnce();

        $boot = STORAGE_PATH . '/boot_' . self::BOOT_VERSION . '.lock';
        clearstatcache(true, $boot);
        if (is_file($boot) && filesize($boot) > 0) return;

        self::ensureRoles();
        self::syncRolePermissions();
        self::backfillUserCounters();
        self::backfillLastPostIds();

        if (!is_file(STORAGE_PATH . '/stats.json')) {
            Stats::rebuildAll();
        }

        FileDB::put('boot_' . self::BOOT_VERSION . '.lock', 'boot ' . date('c'), false);
    }

    public static function denyRules(): string
    {
        return "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
             . "<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n";
    }

    private static function ensureStorageProtection(): void
    {
        FileDB::ensureDir(STORAGE_PATH);
        if (!is_file(STORAGE_PATH . '/.htaccess')) {
            FileDB::put('.htaccess', self::denyRules());
        }
    }

    // ---------- Миграции (ровно один раз, под маркером) ----------

    private static function migrateStorage(): void
    {
        $marker = STORAGE_PATH . '/migrated.lock';
        clearstatcache(true, $marker);
        if (is_file($marker) && filesize($marker) > 0) return;

        FileDB::ensureDir(STORAGE_PATH);
        $fh = @fopen($marker, 'c+');
        if ($fh === false) throw new \RuntimeException('Не открыть маркер миграций: ' . $marker);
        if (!@flock($fh, LOCK_EX)) { fclose($fh); throw new \RuntimeException('Не захватить маркер миграций'); }

        try {
            if ((string)stream_get_contents($fh) !== '') return;

            self::migrateUsers();
            self::migrateTopics();
            self::migratePosts();

            fwrite($fh, 'migrated ' . date('c'));
            fflush($fh);
            if (function_exists('fsync')) @fsync($fh);
        } finally {
            @flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private static function preserveLegacy(string $file): void
    {
        $bak = $file . '.' . date('Ymd_His') . '.bak';
        if (!@rename($file, $bak)) {
            error_log('[Installer] не удалось сохранить legacy-файл: ' . $file);
        }
    }

    private static function migrateUsers(): void
    {
        $legacy = STORAGE_PATH . '/users.json';
        if (!is_file($legacy)) return;

        $existing = FileDB::jsonRead('users/index');
        if (!empty($existing['ids'])) {
            self::preserveLegacy($legacy);
            error_log('[Installer] users.json найден рядом с живым users/index — миграция пропущена, файл сохранён как .bak');
            return;
        }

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
        self::preserveLegacy($legacy);
    }

    private static function migrateTopics(): void
    {
        $legacy = STORAGE_PATH . '/topics.json';
        if (!is_file($legacy)) return;

        $existingMeta = FileDB::jsonRead('topics/meta');
        if ((int)($existingMeta['next_id'] ?? 0) > 0) {
            self::preserveLegacy($legacy);
            error_log('[Installer] topics.json найден рядом с живым topics/meta — миграция пропущена, файл сохранён как .bak');
            return;
        }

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
        self::preserveLegacy($legacy);
    }

    private static function migratePosts(): void
    {
        foreach (glob(STORAGE_PATH . '/posts/topic_*.json') ?: [] as $file) {
            $name = basename($file, '.json');
            $id = (int)substr($name, 6);

            if (is_file(STORAGE_PATH . '/posts/' . $name . '.jsonl')) {
                self::preserveLegacy($file);
                error_log('[Installer] ' . $name . '.json найден рядом с живым журналом — миграция пропущена, файл сохранён как .bak');
                continue;
            }

            $nextId = 0;
            foreach (FileDB::all('posts/' . $name) as $post) {
                $nextId = max($nextId, (int)$post['id']);
                FileDB::logAppend('posts/' . $name, $post);
            }
            FileDB::mutate('posts/meta_' . $id, function (array &$data) use ($nextId): void {
                $data['next_id'] = $nextId;
            });
            self::preserveLegacy($file);
        }
    }

    // ---------- Первичная установка ----------

    private static function installOnce(): void
    {
        $lock = STORAGE_PATH . '/installed.lock';
        clearstatcache(true, $lock);
        if (is_file($lock) && filesize($lock) > 0) return;

        FileDB::ensureDir(STORAGE_PATH);
        $fh = @fopen($lock, 'c+');
        if ($fh === false) throw new \RuntimeException('Не открыть файл блокировки: ' . $lock);
        if (!@flock($fh, LOCK_EX)) { fclose($fh); throw new \RuntimeException('Не захватить installed.lock'); }

        try {
            if ((string)stream_get_contents($fh) !== '') return;
            self::seed();
            fwrite($fh, 'installed ' . date('c'));
            fflush($fh);
            if (function_exists('fsync')) @fsync($fh);
        } finally {
            @flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    // ---------- Одноразовые пересчёты ----------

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
            if (FileDB::recordGet('users', $userId) === null) continue;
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

    // ---------- Роли ----------

    private static function ensureRoles(): void
    {
        if (FileDB::all('roles') !== []) return;

        // Дефолтные права ролей намеренно минимальны: возможности сверх базовых
        // (опросы, вложения, отложенные публикации) выдаёт администратор в «Ролях».
        // Это единое правило для всех фич — poll.vote и attachment.* не входят в
        // стартовый набор, чтобы новая установка не включала их без явного решения
        // владельца. Существующим ролям новые права дописывает syncRolePermissions().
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
        $index = FileDB::jsonRead('users/index');
        if (!empty($index['ids'])) {
            error_log('[Installer] installed.lock пуст, но пользователи уже существуют — seed пропущен');
            return;
        }
        if (FileDB::all('categories') !== []) {
            error_log('[Installer] installed.lock пуст, но категории уже существуют — seed пропущен');
            return;
        }

        $dev = FileDB::insert('categories', [
            'title' => 'Разработка', 'description' => 'Языки, инструменты и практики', 'position' => 1,
        ]);
        $life = FileDB::insert('categories', [
            'title' => 'Сообщество', 'description' => 'Жизнь форума и общение', 'position' => 1,
        ]);

        FileDB::insert('sections', ['category_id' => $dev['id'], 'title' => 'PHP', 'description' => 'Вопросы по PHP и бэкенду', 'position' => 1]);
        FileDB::insert('sections', ['category_id' => $dev['id'], 'title' => 'JavaScript', 'description' => 'Фронтенд, Node.js и всё вокруг JS', 'position' => 2]);
        $news = FileDB::insert('sections', ['category_id' => $life['id'], 'title' => 'Новости форума', 'description' => 'Объявления администрации', 'position' => 1]);
        FileDB::insert('sections', ['category_id' => $life['id'], 'title' => 'Общение', 'description' => 'Свободные разговоры', 'position' => 2]);

        // Первичный пароль администратора — случайный и одноразовый. Публично
        // известный дефолт (admin/admin123) позволял захватить админку любого
        // свежего деплоя. Пароль выдаётся владельцу сервера файлом в storage/
        // (закрыт .htaccess) и обязан быть сменён при первом входе.
        $initialPassword = bin2hex(random_bytes(8));
        $admin = User::create('admin', 'admin@example.com', $initialPassword);
        User::setRole((int)$admin['id'], 'admin');
        FileDB::mutate('users/' . (int)$admin['id'], function (array &$data): void {
            $data['must_change_password'] = true;
        });
        FileDB::putNew('initial-admin.txt',
            "Первоначальные реквизиты администратора форума\n"
            . "=============================================\n"
            . "Логин:  admin\n"
            . "Пароль: " . $initialPassword . "\n\n"
            . "При первом входе форум потребует сменить пароль.\n"
            . "После смены этот файл удаляется автоматически; если он остался —\n"
            . "удалите его вручную. Никому не передавайте содержимое файла.\n"
        );
        error_log('[Installer] Создан администратор admin; первоначальный пароль записан в storage/initial-admin.txt (смените его при первом входе).');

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

Синтаксис: Markdown Guide.
MD;
        return str_replace('@@FENCE@@', str_repeat(chr(96), 3), $body);
    }
}