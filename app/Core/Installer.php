<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\Category;
use App\Models\Post;
use App\Models\Role;
use App\Models\Section;
use App\Models\Stats;
use App\Models\Topic;
use App\Models\User;

/**
 * Первичная установка (чистая установка).
 *
 * Проект нацелен на чистые установки: переноса старых файловых данных нет,
 * поэтому импортёров legacy здесь больше нет (класс App\Core\Legacy удалён).
 *
 * Что делает установщик:
 *  - защита каталога storage (.htaccess deny) и создание каталога;
 *  - схема БД создаётся/мигрируется самим Db (PRAGMA user_version);
 *  - маркер installed: разовый seed (категории/разделы, администратор со
 *    случайным одноразовым паролем, приветственная тема);
 *  - маркер boot_version: роли и синхронизация прав, одноразовые пересчёты
 *    счётчиков и агрегатов (страховка целостности, на чистой установке no-op).
 *
 * Маркеры установки/миграций/boot — в таблице meta.
 */
final class Installer
{
    /**
     * Версия схемы boot. При изменении прав/структуры — инкрементировать.
     * 9: права вложений (attachment.view / attachment.upload / attachment.delete).
     * 10: темы в SQLite (этап 3C-1) — пересчёт счётчиков и last_post_id по таблице.
     * 11: сообщения в SQLite (этап 3C-2) — счётчики и last_post_id считаются запросом.
     * 12: ревизии в SQLite (этап 3C-3) — история правок перенесена в post_revisions.
     * 13: опросы в SQLite (этап 3D) — определения, голоса и снапшоты перенесены.
     * 14: отложенные публикации в SQLite (этап 3E) — записи и индекс перенесены.
     * 15: вложения в SQLite (этап 4A) — метаданные в таблице, бинарники
     * контент-адресуемые (attachments/files/{xx}/{hash}.bin).
     * 16: корзина в SQLite (этап 4B) — записи и тела удалённых тем перенесены.
     * 17: жалобы в SQLite (этап 5A) — журнал жалоб перенесён в таблицу reports.
     * 18: агрегаты в SQLite (этап 5C) — счётчики разделов, лента и топ авторов.
     * 19: лог модерации в SQLite (этап 5B-2) — журнал перенесён в moderation_log.
     * 20: право topic.news («Новостная тема») — syncRolePermissions дописывает
     * его в наборы прав всех ролей (admin — включено, остальные — выключено).
     * 21: права реакций (reaction.use / reaction.personal) — syncRolePermissions
     * дописывает их в наборы прав всех ролей (admin — включено, остальные —
     * выключено). До bump'а Gate отдавал те же значения fallback'ом, но ключи
     * не были записаны в роли; теперь они персистентны и видны в редакторе.
     */
    private const BOOT_VERSION = 21;

    public static function run(): void
    {
        self::ensureStorageProtection();
        Db::pdo();
        self::installOnce();

        if ((int)(Db::metaGet('boot_version') ?? '0') >= self::BOOT_VERSION) return;

        self::ensureRoles();
        self::syncRolePermissions();
        self::backfillUserCounters();
        self::backfillLastPostIds();

        if (Stats::isEmpty()) {
            Stats::rebuildAll();
        }

        Db::metaSet('boot_version', (string)self::BOOT_VERSION);
    }

    public static function denyRules(): string
    {
        return "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
             . "<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n";
    }

    private static function ensureStorageProtection(): void
    {
        Files::ensureDir(STORAGE_PATH);
        if (!is_file(STORAGE_PATH . '/.htaccess')) {
            Files::put('.htaccess', self::denyRules());
        }
    }

    // ---------- Первичная установка ----------

    private static function installOnce(): void
    {
        if (Db::metaGet('installed') !== null) return;

        Db::tx(static function (): void {
            if (Db::metaGet('installed') !== null) return;
            self::seed();
            Db::metaSet('installed', date('c'));
        });
    }

    // ---------- Одноразовые пересчёты ----------

    private static function backfillUserCounters(): void
    {
        if (Db::metaGet('user_counters_ready') !== null) return;

        $topics = [];
        foreach (Db::rows('SELECT author_id, COUNT(*) AS n FROM topics GROUP BY author_id') as $row) {
            $topics[(int)$row['author_id']] = (int)$row['n'];
        }
        $posts = [];
        foreach (Db::rows('SELECT author_id, COUNT(*) AS n FROM posts GROUP BY author_id') as $row) {
            $posts[(int)$row['author_id']] = (int)$row['n'];
        }

        foreach (User::ids() as $userId) {
            $t = (int)($topics[$userId] ?? 0);
            $p = (int)($posts[$userId] ?? 0);
            Db::run('UPDATE users SET topics_count = ?, posts_count = ? WHERE id = ?', [$t, $p, $userId]);
        }

        Db::metaSet('user_counters_ready', date('c'));
    }

    private static function backfillLastPostIds(): void
    {
        if (Db::metaGet('last_post_id_ready') !== null) return;

        foreach (Db::rows('SELECT id, section_id, last_post_id FROM topics') as $row) {
            $id = (int)$row['id'];
            $lastId = (int)(Db::scalar('SELECT COALESCE(MAX(id), 0) FROM posts WHERE topic_id = ?', [$id]) ?? 0);
            if ((int)$row['last_post_id'] === $lastId) continue;

            Db::tx(static function () use ($id, $row, $lastId): void {
                Db::run('UPDATE topics SET last_post_id = ? WHERE id = ?', [$lastId, $id]);
                Db::bumpVersion('topics:live');
                Db::bumpVersion('topic:' . $id);
                Db::bumpVersion('section:' . (int)$row['section_id']);
            });
        }

        Db::metaSet('last_post_id_ready', date('c'));
    }

    // ---------- Роли ----------

    private static function ensureRoles(): void
    {
        if (Role::all() !== []) return;

        // Дефолтные права ролей намеренно минимальны: возможности сверх базовых
        // выдаёт администратор в «Ролях». Существующим ролям новые права
        // дописывает syncRolePermissions().
        $base = Gate::emptyPermissions();

        self::insertSystemRole('user', 'Пользователь', 1, true, array_merge($base, [
            'topic.create' => true, 'post.create' => true, 'post.edit' => 'own',
        ]));

        self::insertSystemRole('moderator', 'Модератор', 2, false, array_merge($base, [
            'topic.create' => true, 'post.create' => true,
            'post.edit' => 'all', 'post.delete' => 'all', 'topic.delete' => 'all',
            'topic.pin' => true, 'topic.close' => true, 'topic.move' => true,
        ]));

        self::insertSystemRole('admin', 'Администратор', 3, true, Gate::fullPermissions());

        Gate::flush();
    }

    private static function insertSystemRole(string $name, string $label, int $position, bool $isSystem, array $permissions): void
    {
        Db::run(
            'INSERT INTO roles(name, label, position, is_system, permissions) VALUES(?, ?, ?, ?, ?)',
            [$name, $label, $position, $isSystem ? 1 : 0,
             json_encode($permissions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
        );
    }

    private static function syncRolePermissions(): void
    {
        $definitions = Gate::definitions();

        foreach (Role::all() as $role) {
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
                Role::update((int)$role['id'], ['permissions' => $permissions]);
            }
        }
    }

    // ---------- Демо-данные ----------

    private static function seed(): void
    {
        if (User::count() > 0) {
            error_log('[Installer] маркер установки пуст, но пользователи уже существуют — seed пропущен');
            return;
        }
        if (Category::all() !== []) {
            error_log('[Installer] маркер установки пуст, но категории уже существуют — seed пропущен');
            return;
        }

        $dev  = Category::create('Разработка', 'Языки, инструменты и практики', 1);
        $life = Category::create('Сообщество', 'Жизнь форума и общение', 1);

        Section::create((int)$dev['id'], 'PHP', 'Вопросы по PHP и бэкенду', 1);
        Section::create((int)$dev['id'], 'JavaScript', 'Фронтенд, Node.js и всё вокруг JS', 2);
        $news = Section::create((int)$life['id'], 'Новости форума', 'Объявления администрации', 1);
        Section::create((int)$life['id'], 'Общение', 'Свободные разговоры', 2);

        // Первичный пароль администратора — случайный и одноразовый, выдаётся
        // владельцу сервера один раз в журнал и обязан быть сменён при первом входе.
        $initialPassword = bin2hex(random_bytes(8));
        $admin = User::create('admin', 'admin@example.com', $initialPassword);
        User::setRole((int)$admin['id'], 'admin');
        User::setMustChangePassword((int)$admin['id']);
        error_log('[Installer] Создан администратор admin; первоначальный пароль: ' . $initialPassword . ' — смените его при первом входе.');

        $topic = Topic::create((int)$news['id'], (int)$admin['id'], 'Добро пожаловать на форум!');
        $post = Post::create((int)$topic['id'], (int)$admin['id'], self::welcomeBody());
        Topic::onNewPost((int)$topic['id'], (int)$admin['id'], (int)$post['id']);
    }

    private static function welcomeBody(): string
    {
        $body = <<<'MD'
Это форум на **SQLite**: никакой MySQL — вся база лежит в одном файле `storage/database.sqlite`.
Файлами остаются только бинарники вложений; темы, сообщения, пользователи,
опросы, жалобы и лог модерации живут в таблицах.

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