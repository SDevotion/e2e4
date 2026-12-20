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
 * Первичная установка + миграции.
 *
 * Этап 0: маркеры установки/миграций/boot — в таблице meta.
 * Этап 2A: роли и пользователи в SQLite (roles/users).
 * Этап 3A: категории и разделы в SQLite (categories/sections); разовый импорт
 * legacy-коллекций categories.json/sections.json под маркером structure_imported.
 * Этап 3C-1: темы в SQLite (topics); разовый импорт topics/{id}.json и индексов
 * разделов под маркером topics_imported (legacy-файлы сохраняются как .bak).
 * Этап 3C-2: сообщения в SQLite (posts); разовый импорт журналов метаданных и тел
 * под маркером posts_imported (legacy-файлы сохраняются как .bak).
 * Этап 3C-3: история правок в SQLite (post_revisions); разовый импорт журналов
 * revisions/post_{t}_{p}.jsonl под маркером revisions_imported.
 * Этап 3D: опросы в SQLite (polls/poll_votes/poll_snapshots); разовый импорт
 * polls/*.json и revisions/poll_{id}/ под маркером polls_imported.
 * Этап 3E: отложенные публикации в SQLite (scheduled); разовый импорт
 * scheduled/*.json и индекса под маркером scheduled_imported.
 * Этап 4A: метаданные вложений в SQLite (attachments); разовый импорт
 * attachments/*.json и журналов под маркером attachments_imported.
 * Этап 4B: корзина в SQLite (trash_posts/trash_topics); разовый импорт файловой
 * корзины под маркером trash_imported (бинарники вложений остаются на месте).
 * Этап 5A: жалобы в SQLite (reports); разовый импорт журнала reports.jsonl
 * под маркером reports_imported (legacy-файлы сохраняются как .bak).
 * Этап 5C: агрегаты в SQLite (stats_sections/stats_recent/authors); legacy
 * stats.json и stats/authors.json уходят в .bak, агрегат пересчитывается.
 * Этап 5B-2: лог модерации в SQLite (moderation_log); разовый импорт журнала
 * moderation.jsonl под маркером moderation_imported (legacy-файлы — в .bak).
 * Этап 5E-3b: legacy-файлы читаются через App\Core\Legacy (разовый импорт),
 * защита хранилища — через Files; прежний I/O-шлюз установщику больше не нужен.
 * Первичный пароль администратора выдаётся один раз в журнал сервера.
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
     * 15: вложения в SQLite (этап 4A) — метаданные перенесены, бинарники файлами.
     * 16: корзина в SQLite (этап 4B) — записи и тела удалённых тем перенесены.
     * 17: жалобы в SQLite (этап 5A) — журнал жалоб перенесён в таблицу reports.
     * 18: агрегаты в SQLite (этап 5C) — счётчики разделов, лента и топ авторов.
     * 19: лог модерации в SQLite (этап 5B-2) — журнал перенесён в moderation_log.
     * 20: право topic.news («Новостная тема») — syncRolePermissions дописывает
     * его в наборы прав всех ролей (admin — включено, остальные — выключено).
     */
    private const BOOT_VERSION = 20;

    public static function run(): void
    {
        self::ensureStorageProtection();
        Db::pdo();
        self::migrateStorage();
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

    // ---------- Миграции (ровно один раз, под маркером в meta) ----------

    private static function migrateStorage(): void
    {
        if (Db::metaGet('storage_migrated') !== null) return;

        Db::tx(static function (): void {
            if (Db::metaGet('storage_migrated') !== null) return;

            self::importLegacyStructure();
            self::importLegacyUsers();
            self::migrateTopics();
            self::importLegacyTopics();
            self::migratePosts();
            self::importLegacyPosts();
            self::importLegacyRevisions();
            self::importLegacyPolls();
            self::importLegacyScheduled();
            self::importLegacyAttachments();
            self::importLegacyTrash();
            self::importLegacyReports();
            self::importLegacyStats();
            self::importLegacyModeration();

            Db::metaSet('storage_migrated', date('c'));
        });
    }

    private static function preserveLegacy(string $file): void
    {
        $bak = $file . '.' . date('Ymd_His') . '.bak';
        if (!@rename($file, $bak)) {
            error_log('[Installer] не удалось сохранить legacy-файл: ' . $file);
        }
    }

    /**
     * Разовый импорт файловых категорий/разделов в таблицы (этап 3A).
     * Id сохраняются — на них ссылаются темы, статистика и строки индексов.
     */
    private static function importLegacyStructure(): void
    {
        if (Db::metaGet('structure_imported') !== null) return;

        Db::tx(static function (): void {
            if (Db::metaGet('structure_imported') !== null) return;

            if (Category::all() === []) {
                foreach (Legacy::all('categories') as $c) {
                    $id = (int)($c['id'] ?? 0);
                    if ($id <= 0) continue;
                    Db::run(
                        'INSERT OR IGNORE INTO categories(id, title, description, position) VALUES(?, ?, ?, ?)',
                        [$id, (string)($c['title'] ?? ''), (string)($c['description'] ?? ''), (int)($c['position'] ?? 0)]
                    );
                }
            }

            if (Section::all() === []) {
                foreach (Legacy::all('sections') as $s) {
                    $id = (int)($s['id'] ?? 0);
                    if ($id <= 0) continue;
                    Db::run(
                        'INSERT OR IGNORE INTO sections(id, category_id, title, description, position) VALUES(?, ?, ?, ?, ?)',
                        [$id, (int)($s['category_id'] ?? 0), (string)($s['title'] ?? ''),
                         (string)($s['description'] ?? ''), (int)($s['position'] ?? 0)]
                    );
                }
            }

            Db::metaSet('structure_imported', date('c'));
        });
    }

    /**
     * Разовый импорт файловых пользователей в таблицу users (этап 2A).
     */
    private static function importLegacyUsers(): void
    {
        if (Db::metaGet('users_imported') !== null) return;

        Db::tx(static function (): void {
            if (Db::metaGet('users_imported') !== null) return;

            if ((int)Db::scalar('SELECT COUNT(*) FROM users') === 0) {
                $index = Legacy::jsonRead('users/index');
                $ids = $index['ids'] ?? [];
                if (!is_array($ids) || $ids === []) {
                    $ids = array_map(
                        static fn (array $r): int => (int)$r['id'],
                        Legacy::logRead('users/ids')
                    );
                }

                $counts = [];
                foreach ($ids as $rawId) {
                    $id = (int)$rawId;
                    if ($id <= 0) continue;
                    $u = Legacy::recordGet('users', $id);
                    if (!$u) continue;

                    $username = (string)($u['username'] ?? '');
                    $email    = mb_strtolower((string)($u['email'] ?? ''));
                    if ($username === '' || $email === '') continue;
                    $role = (string)($u['role'] ?? 'user');

                    try {
                        Db::run(
                            'INSERT INTO users(id, username, name_key, email, email_key, password_hash, role,
                                is_blocked, is_activated, created_at, about, location, website,
                                topics_count, posts_count, password_changed_at, must_change_password, anonymized)
                             VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                            [
                                $id, $username, mb_strtolower($username), $email, $email,
                                (string)($u['password_hash'] ?? ''), $role,
                                !empty($u['is_blocked']) ? 1 : 0,
                                User::isActivated($u) ? 1 : 0,
                                (int)($u['created_at'] ?? time()),
                                (string)($u['about'] ?? ''), (string)($u['location'] ?? ''), (string)($u['website'] ?? ''),
                                (int)($u['topics_count'] ?? 0), (int)($u['posts_count'] ?? 0),
                                (int)($u['password_changed_at'] ?? 0),
                                !empty($u['must_change_password']) ? 1 : 0,
                                !empty($u['anonymized']) ? 1 : 0,
                            ]
                        );
                        $counts[$role] = (int)($counts[$role] ?? 0) + 1;
                    } catch (\Throwable $e) {
                        error_log('[Installer] пропуск legacy-пользователя #' . $id . ': ' . $e->getMessage());
                    }
                }

                if ($counts !== []) {
                    Db::metaSet('role_counts', json_encode($counts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                }
            }

            Db::metaSet('users_imported', date('c'));
        });
    }

    /**
     * Legacy-коллекция topics.json (до записей «тема на файл») — сразу в таблицу.
     */
    private static function migrateTopics(): void
    {
        $legacy = STORAGE_PATH . '/topics.json';
        if (!is_file($legacy)) return;

        $busy = (int)Db::scalar('SELECT COUNT(*) FROM topics') > 0
             || (int)(Legacy::jsonRead('topics/meta')['next_id'] ?? 0) > 0;
        if ($busy) {
            self::preserveLegacy($legacy);
            error_log('[Installer] topics.json найден рядом с живыми темами — миграция пропущена, файл сохранён как .bak');
            return;
        }

        foreach (Legacy::all('topics') as $topic) {
            self::insertImportedTopic($topic, []);
        }
        self::preserveLegacy($legacy);
    }

    /**
     * Разовый импорт файловых тем в таблицу topics (этап 3C-1).
     * Запись topics/{id}.json — основной источник; строка индекса раздела даёт
     * last_post_id/hot_until записям, созданным до денормализации. Импорт
     * идемпотентен (INSERT OR IGNORE + маркер), legacy-файлы уходят в .bak.
     */
    private static function importLegacyTopics(): void
    {
        if (Db::metaGet('topics_imported') !== null) return;

        Db::tx(static function (): void {
            if (Db::metaGet('topics_imported') !== null) return;

            $index = [];
            $journals = glob(STORAGE_PATH . '/topics/section_*.jsonl') ?: [];
            foreach ($journals as $file) {
                foreach (Legacy::logRead('topics/' . basename($file, '.jsonl')) as $row) {
                    $index[(int)$row['id']] = $row;
                }
            }

            $imported = 0;
            foreach (glob(STORAGE_PATH . '/topics/*.json') ?: [] as $file) {
                $name = basename($file, '.json');
                if ($name === 'meta') continue;
                $id = (int)$name;
                if ($id <= 0) continue;
                $topic = Legacy::recordGet('topics', $id);
                if (!$topic) continue;
                $imported += self::insertImportedTopic($topic, $index[$id] ?? []);
                self::preserveLegacy($file);
            }

            // Legacy-счётчики просмотров views/topic_{id}.json — в таблицу views.
            foreach (glob(STORAGE_PATH . '/views/topic_*.json') ?: [] as $file) {
                $id = (int)substr(basename($file, '.json'), 6);
                $views = (int)(Legacy::jsonRead('views/topic_' . $id)['views'] ?? 0);
                if ($id > 0 && $views > 0) {
                    Db::run(
                        'INSERT INTO views(topic_id, views) VALUES(?, ?)
                         ON CONFLICT(topic_id) DO UPDATE SET views = MAX(views, excluded.views)',
                        [$id, $views]
                    );
                }
                self::preserveLegacy($file);
            }

            foreach ($journals as $file) self::preserveLegacy($file);
            $meta = STORAGE_PATH . '/topics/meta.json';
            if (is_file($meta)) self::preserveLegacy($meta);

            if ($imported > 0) Db::bumpVersion('topics:live');
            Db::metaSet('topics_imported', date('c'));
        });
    }

    /** Строка темы из legacy-записи (+ строка индекса как fallback). 1 — вставлена. */
    private static function insertImportedTopic(array $topic, array $indexRow): int
    {
        $id = (int)($topic['id'] ?? 0);
        if ($id <= 0) return 0;

        $pick = static function (string $key, int $default = 0) use ($topic, $indexRow): int {
            return (int)($topic[$key] ?? $indexRow[$key] ?? $default);
        };
        $recent = $topic['recent_posts'] ?? [];
        if (!is_array($recent)) $recent = [];
        $createdAt = (int)($topic['created_at'] ?? time());

        return Db::run(
            'INSERT OR IGNORE INTO topics(id, section_id, author_id, title, created_at, last_post_at,
                    last_post_user_id, posts_count, last_post_id, is_pinned, is_closed, hot_until,
                    recent_posts, last_post_author_id, last_post_created_at, last_post_page)
             VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $id, (int)($topic['section_id'] ?? 0), (int)($topic['author_id'] ?? 0),
                (string)($topic['title'] ?? ''), $createdAt,
                $pick('last_post_at', $createdAt),
                $pick('last_post_user_id', (int)($topic['author_id'] ?? 0)),
                $pick('posts_count'), $pick('last_post_id'),
                (!empty($topic['is_pinned']) || !empty($indexRow['is_pinned'])) ? 1 : 0,
                !empty($topic['is_closed']) ? 1 : 0,
                $pick('hot_until'),
                json_encode(array_values(array_map('intval', $recent)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $pick('last_post_author_id'), $pick('last_post_created_at'), $pick('last_post_page'),
            ]
        );
    }

    /**
     * Разовый импорт файловых сообщений в таблицу posts (этап 3C-2).
     * Метаданные — из журнала posts/topic_{id}.jsonl (last-wins/tombstone уже
     * применены logRead), тела — из чанков posts/bodies_{id}_{c}.jsonl и legacy
     * posts/bodies_{id}.jsonl. Счётчик id темы берётся из posts/meta_{id}.json
     * (next_id), чтобы id удалённых сообщений не переиспользовались.
     */
    private static function importLegacyPosts(): void
    {
        if (Db::metaGet('posts_imported') !== null) return;

        Db::tx(static function (): void {
            if (Db::metaGet('posts_imported') !== null) return;

            $imported = 0;
            foreach (Db::rows('SELECT id FROM topics') as $t) {
                $tid = (int)$t['id'];

                $bodies = [];
                $bodyFiles = array_merge(
                    glob(STORAGE_PATH . '/posts/bodies_' . $tid . '.jsonl') ?: [],
                    glob(STORAGE_PATH . '/posts/bodies_' . $tid . '_*.jsonl') ?: []
                );
                foreach ($bodyFiles as $file) {
                    foreach (Legacy::logRead('posts/' . basename($file, '.jsonl')) as $row) {
                        $bodies[(int)$row['id']] = (string)($row['body'] ?? '');
                    }
                    self::preserveLegacy($file);
                }

                $seq = (int)(Legacy::jsonRead('posts/meta_' . $tid)['next_id'] ?? 0);
                $journal = STORAGE_PATH . '/posts/topic_' . $tid . '.jsonl';
                if (is_file($journal)) {
                    foreach (Legacy::logRead('posts/topic_' . $tid) as $row) {
                        $pid = (int)$row['id'];
                        if ($pid <= 0) continue;
                        $seq = max($seq, $pid);
                        $imported += Db::run(
                            'INSERT OR IGNORE INTO posts(topic_id, id, author_id, created_at, updated_at, updated_by, body)
                             VALUES(?, ?, ?, ?, ?, ?, ?)',
                            [
                                $tid, $pid, (int)($row['author_id'] ?? 0), (int)($row['created_at'] ?? time()),
                                (int)($row['updated_at'] ?? 0), (int)($row['updated_by'] ?? 0),
                                $bodies[$pid] ?? '',
                            ]
                        );
                    }
                    self::preserveLegacy($journal);
                }

                if ($seq > 0) {
                    Db::run('UPDATE topics SET post_seq = MAX(post_seq, ?) WHERE id = ?', [$seq, $tid]);
                }
                $meta = STORAGE_PATH . '/posts/meta_' . $tid . '.json';
                if (is_file($meta)) self::preserveLegacy($meta);
            }

            if ($imported > 0) {
                Db::bumpVersion('topics:live');
                ContentVersion::bump();
            }
            Db::metaSet('posts_imported', date('c'));
        });
    }

    /**
     * Разовый импорт журналов ревизий в таблицу post_revisions (этап 3C-3).
     * revisions/post_{topic}_{post}.jsonl → строки; retention (MAX_PER_POST)
     * применяется сразу. Снапшоты опросов revisions/poll_{id}/ остаются файлами
     * до этапа 3D. Кэш рендера не импортируется — он восстановимый.
     */
    private static function importLegacyRevisions(): void
    {
        if (Db::metaGet('revisions_imported') !== null) return;

        Db::tx(static function (): void {
            if (Db::metaGet('revisions_imported') !== null) return;

            $imported = 0;
            foreach (glob(STORAGE_PATH . '/revisions/post_*.jsonl') ?: [] as $file) {
                if (preg_match('/^post_(\d+)_(\d+)\.jsonl$/', basename($file), $m) !== 1) continue;
                $topicId = (int)$m[1];
                $postId  = (int)$m[2];

                foreach (Legacy::logRead('revisions/' . basename($file, '.jsonl')) as $row) {
                    $id = (int)($row['id'] ?? 0);
                    $token = (string)($row['file'] ?? '');
                    if ($id <= 0 || $token === '') continue;
                    $attachments = $row['attachments'] ?? [];
                    if (!is_array($attachments)) $attachments = [];

                    $imported += Db::run(
                        'INSERT OR IGNORE INTO post_revisions(topic_id, post_id, id, file, body, editor_id, created_at, attachments)
                         VALUES(?, ?, ?, ?, ?, ?, ?, ?)',
                        [
                            $topicId, $postId, $id, $token, (string)($row['body'] ?? ''),
                            (int)($row['editor_id'] ?? 0), (int)($row['created_at'] ?? time()),
                            json_encode($attachments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        ]
                    );
                }

                // Retention: не более MAX_PER_POST свежих версий на сообщение.
                Db::run(
                    'DELETE FROM post_revisions
                      WHERE topic_id = ? AND post_id = ?
                        AND id NOT IN (SELECT id FROM post_revisions WHERE topic_id = ? AND post_id = ?
                                        ORDER BY id DESC LIMIT ?)',
                    [$topicId, $postId, $topicId, $postId, \App\Models\ContentRevision::MAX_PER_POST]
                );

                self::preserveLegacy($file);
            }

            if ($imported > 0) Db::bumpVersion('topics:live');
            Db::metaSet('revisions_imported', date('c'));
        });
    }

    /**
     * Разовый импорт опросов в таблицы polls/poll_votes/poll_snapshots (этап 3D).
     * Определение — polls/topic_{id}.json (legacy allow_change → allow_revoke),
     * голоса — polls/votes_{id}.json, снапшоты — revisions/poll_{id}/*.json
     * (хронология по отметке в имени файла, retention MAX_SNAPSHOTS).
     */
    private static function importLegacyPolls(): void
    {
        if (Db::metaGet('polls_imported') !== null) return;

        Db::tx(static function (): void {
            if (Db::metaGet('polls_imported') !== null) return;

            $imported = 0;
            foreach (glob(STORAGE_PATH . '/polls/topic_*.json') ?: [] as $file) {
                if (preg_match('/^topic_(\d+)\.json$/', basename($file), $m) !== 1) continue;
                $tid  = (int)$m[1];
                $data = Legacy::jsonRead('polls/topic_' . $tid);
                if ($data === []) continue;

                // Совместимость: «можно менять голос» → «можно снять голос».
                if (!array_key_exists('allow_revoke', $data)) {
                    $data['allow_revoke'] = !empty($data['allow_change']);
                }
                $options = is_array($data['options'] ?? null) ? $data['options'] : [];
                $counts  = is_array($data['counts'] ?? null) ? $data['counts'] : [];
                $now     = time();

                $imported += Db::run(
                    'INSERT OR IGNORE INTO polls(topic_id, author_id, question, options, multiple, max_choices,
                            allow_revoke, duration, created_at, updated_at, ends_at, counts, voters)
                     VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $tid, (int)($data['author_id'] ?? 0), (string)($data['question'] ?? ''),
                        json_encode($options, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        !empty($data['multiple']) ? 1 : 0, max(1, (int)($data['max_choices'] ?? 1)),
                        !empty($data['allow_revoke']) ? 1 : 0, (int)($data['duration'] ?? 0),
                        (int)($data['created_at'] ?? $now), (int)($data['updated_at'] ?? $now),
                        (int)($data['ends_at'] ?? 0),
                        json_encode($counts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        (int)($data['voters'] ?? 0),
                    ]
                );

                foreach (Legacy::jsonRead('polls/votes_' . $tid) as $userId => $ids) {
                    $userId = (int)$userId;
                    if ($userId <= 0) continue;
                    $ids = array_values(array_map('intval', (array)$ids));
                    sort($ids);
                    Db::run(
                        'INSERT OR IGNORE INTO poll_votes(topic_id, user_id, options, created_at) VALUES(?, ?, ?, ?)',
                        [$tid, $userId, json_encode($ids), (int)($data['updated_at'] ?? $now)]
                    );
                }

                self::preserveLegacy($file);
                $votesFile = STORAGE_PATH . '/polls/votes_' . $tid . '.json';
                if (is_file($votesFile)) self::preserveLegacy($votesFile);
            }

            // Снапшоты голосов: имя начинается с отметки времени → sort = хронология.
            foreach (glob(STORAGE_PATH . '/revisions/poll_*', GLOB_ONLYDIR) ?: [] as $dir) {
                if (preg_match('/^poll_(\d+)$/', basename($dir), $m) !== 1) continue;
                $tid   = (int)$m[1];
                $files = glob($dir . '/*.json') ?: [];
                sort($files);
                $lastId = 0;
                foreach ($files as $snapFile) {
                    $raw = Legacy::get('revisions/' . basename($dir) . '/' . basename($snapFile));
                    if ($raw === null) continue;
                    $snap = json_decode($raw, true);
                    if (!is_array($snap) || !isset($snap['poll'], $snap['votes'])) continue;

                    $id = self::snapshotId(basename($snapFile), (int)($snap['saved_at'] ?? time()));
                    if ($id <= $lastId) $id = $lastId + 1;
                    $lastId = $id;

                    Db::run(
                        'INSERT OR IGNORE INTO poll_snapshots(topic_id, id, reason, poll, votes, saved_at)
                         VALUES(?, ?, ?, ?, ?, ?)',
                        [
                            $tid, $id, (string)($snap['reason'] ?? 'edit'),
                            json_encode($snap['poll'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            json_encode($snap['votes'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            (int)($snap['saved_at'] ?? time()),
                        ]
                    );
                }

                Db::run(
                    'DELETE FROM poll_snapshots
                      WHERE topic_id = ?
                        AND id NOT IN (SELECT id FROM poll_snapshots WHERE topic_id = ?
                                        ORDER BY id DESC LIMIT ' . \App\Models\Poll::MAX_SNAPSHOTS . ')',
                    [$tid, $tid]
                );

                $bak = $dir . '.' . date('Ymd_His') . '.bak';
                if (!@rename($dir, $bak)) {
                    error_log('[Installer] не удалось сохранить legacy-каталог: ' . $dir);
                }
            }

            if ($imported > 0) {
                Db::bumpVersion('topics:live');
                ContentVersion::bump();
            }
            Db::metaSet('polls_imported', date('c'));
        });
    }

    /** Микросекундная отметка снапшота из имени файла Ymd_His_uuuuuu_reason.json. */
    private static function snapshotId(string $name, int $fallback): int
    {
        if (preg_match('/^(\d{8})_(\d{6})_(\d{6})_/', $name, $m) === 1) {
            $dt = \DateTimeImmutable::createFromFormat('Ymd_His', $m[1] . '_' . $m[2]);
            if ($dt !== false) return (int)$dt->getTimestamp() * 1000000 + (int)$m[3];
        }
        return $fallback * 1000000;
    }

    /**
     * Разовый импорт отложенных публикаций в таблицу scheduled (этап 3E).
     * Запись scheduled/{id}.json — основной источник; строка индекса даёт
     * status/publish_at записям, у которых их нет. Id сохраняются (на них
     * ссылаются закреплённые вложения attachments/scheduled_{id}.jsonl).
     */
    private static function importLegacyScheduled(): void
    {
        if (Db::metaGet('scheduled_imported') !== null) return;

        Db::tx(static function (): void {
            if (Db::metaGet('scheduled_imported') !== null) return;

            $index = [];
            $journal = STORAGE_PATH . '/scheduled/index.jsonl';
            if (is_file($journal)) {
                foreach (Legacy::logRead('scheduled/index') as $row) {
                    $index[(int)$row['id']] = $row;
                }
            }

            $imported = 0;
            foreach (glob(STORAGE_PATH . '/scheduled/*.json') ?: [] as $file) {
                $name = basename($file, '.json');
                if ($name === 'meta') continue;
                $id = (int)$name;
                if ($id <= 0) continue;
                $item = Legacy::recordGet('scheduled', $id);
                if (!$item) continue;

                $row  = $index[$id] ?? [];
                $poll = $item['poll'] ?? null;
                $atts = is_array($item['attachments'] ?? null) ? $item['attachments'] : [];
                $now  = time();

                $imported += Db::run(
                    'INSERT OR IGNORE INTO scheduled(id, kind, target_topic_id, section_id, author_id, author_name,
                            title, body, poll, attachments, is_pinned, is_closed, publish_at, status,
                            topic_id, post_id, error, created_at, updated_at)
                     VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $id,
                        (string)($item['kind'] ?? $row['kind'] ?? 'topic'),
                        (int)($item['target_topic_id'] ?? $row['target_topic_id'] ?? 0),
                        (int)($item['section_id'] ?? $row['section_id'] ?? 0),
                        (int)($item['author_id'] ?? $row['author_id'] ?? 0),
                        (string)($item['author_name'] ?? ''),
                        (string)($item['title'] ?? ''),
                        (string)($item['body'] ?? ''),
                        is_array($poll) ? json_encode($poll, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                        json_encode(array_values(array_map('intval', $atts))),
                        !empty($item['is_pinned']) ? 1 : 0,
                        !empty($item['is_closed']) ? 1 : 0,
                        (int)($item['publish_at'] ?? $row['publish_at'] ?? $now),
                        (string)($item['status'] ?? $row['status'] ?? 'pending'),
                        (int)($item['topic_id'] ?? 0), (int)($item['post_id'] ?? 0),
                        (string)($item['error'] ?? ''),
                        (int)($item['created_at'] ?? $now), (int)($item['updated_at'] ?? $now),
                    ]
                );
                self::preserveLegacy($file);
            }

            if (is_file($journal)) self::preserveLegacy($journal);
            foreach (['meta.json', 'tick.lock'] as $service) {
                $path = STORAGE_PATH . '/scheduled/' . $service;
                if (is_file($path)) self::preserveLegacy($path);
            }

            if ($imported > 0) Db::bumpVersion('scheduled');
            Db::metaSet('scheduled_imported', date('c'));
        });
    }

    /**
     * Разовый импорт метаданных вложений в таблицу attachments (этап 4A).
     * Запись attachments/{id}.json — источник истины (в ней уже есть topic_id,
     * post_id, scheduled_id); журналы-индексы дают только состав, поэтому
     * достаточно перенести записи. Бинарники attachments/files/* не трогаются.
     * Id сохраняются: на них ссылаются ссылки в текстах и снапшоты ревизий.
     */
    private static function importLegacyAttachments(): void
    {
        if (Db::metaGet('attachments_imported') !== null) return;

        Db::tx(static function (): void {
            if (Db::metaGet('attachments_imported') !== null) return;

            $imported = 0;
            foreach (glob(STORAGE_PATH . '/attachments/*.json') ?: [] as $file) {
                $name = basename($file, '.json');
                if ($name === 'meta') continue;
                $id = (int)$name;
                if ($id <= 0) continue;
                $a = Legacy::recordGet('attachments', $id);
                if (!$a) continue;

                $imported += Db::run(
                    'INSERT OR IGNORE INTO attachments(id, user_id, topic_id, post_id, scheduled_id, name, ext,
                            size, is_image, width, height, thumb, created_at)
                     VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $id, (int)($a['user_id'] ?? 0), (int)($a['topic_id'] ?? 0), (int)($a['post_id'] ?? 0),
                        (int)($a['scheduled_id'] ?? 0), (string)($a['name'] ?? ''), (string)($a['ext'] ?? ''),
                        (int)($a['size'] ?? 0), !empty($a['is_image']) ? 1 : 0,
                        (int)($a['width'] ?? 0), (int)($a['height'] ?? 0), !empty($a['thumb']) ? 1 : 0,
                        (int)($a['created_at'] ?? time()),
                    ]
                );
                self::preserveLegacy($file);
            }

            // Журналы-индексы и счётчик id больше не нужны.
            foreach (glob(STORAGE_PATH . '/attachments/*.jsonl') ?: [] as $journal) {
                self::preserveLegacy($journal);
            }
            $meta = STORAGE_PATH . '/attachments/meta.json';
            if (is_file($meta)) self::preserveLegacy($meta);

            if ($imported > 0) Db::bumpVersion('topics:live');
            Db::metaSet('attachments_imported', date('c'));
        });
    }

    /**
     * Разовый импорт файловой корзины в таблицы trash_posts/trash_topics (этап 4B).
     *
     * Корзина сообщений: trash/post_{t}_{p}/meta.json + body.md → строка; каталог
     * с бинарниками вложений и манифестом attachments.json остаётся на месте —
     * восстановление берёт тело из БД, файлы из каталога. deleted_at берётся из
     * снапшота (TTL не сбрасывается), att_count — из манифеста.
     *
     * Корзина тем: trash/topic_{id}_{hex}/*.jsonl (тела и legacy-чанки) → строка
     * с тем же ключом, чтобы уже поставленная задача topic.purge отработала.
     */
    private static function importLegacyTrash(): void
    {
        if (Db::metaGet('trash_imported') !== null) return;

        Db::tx(static function (): void {
            if (Db::metaGet('trash_imported') !== null) return;

            foreach (glob(STORAGE_PATH . '/trash/post_*', GLOB_ONLYDIR) ?: [] as $dir) {
                if (preg_match('/^post_(\d+)_(\d+)$/', basename($dir), $m) !== 1) continue;
                $tid = (int)$m[1];
                $pid = (int)$m[2];
                $rel = 'trash/' . basename($dir);

                $raw = Legacy::get($rel . '/meta.json');
                if ($raw === null) continue;
                $meta = json_decode($raw, true);
                if (!is_array($meta) || !is_array($meta['row'] ?? null)) continue;
                $body = Legacy::get($rel . '/body.md');
                if ($body === null) continue;

                $attCount = 0;
                $manifest = Legacy::get($rel . '/attachments.json');
                if ($manifest !== null) {
                    $items = json_decode($manifest, true);
                    if (is_array($items)) $attCount = count($items);
                }

                Db::run(
                    'INSERT OR IGNORE INTO trash_posts(topic_id, post_id, row, body, topic_title, author_name,
                            excerpt, deleted_at, actor_id, actor_name, att_count)
                     VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $tid, $pid,
                        json_encode($meta['row'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        $body,
                        (string)($meta['topic_title'] ?? ''), (string)($meta['author_name'] ?? ''),
                        (string)($meta['excerpt'] ?? mb_substr($body, 0, 200)),
                        (int)($meta['deleted_at'] ?? ((int)@filemtime($dir) ?: time())),
                        (int)($meta['actor_id'] ?? 0), (string)($meta['actor_name'] ?? ''), $attCount,
                    ]
                );

                // Файловые метаданные больше не читаются — сохраняем как .bak.
                self::preserveLegacy($dir . '/meta.json');
                self::preserveLegacy($dir . '/body.md');
            }

            foreach (glob(STORAGE_PATH . '/trash/topic_*', GLOB_ONLYDIR) ?: [] as $dir) {
                if (preg_match('/^topic_(\d+)_([0-9a-f]+)$/', basename($dir), $m) !== 1) continue;
                $tid = (int)$m[1];
                $key = basename($dir);
                $rel = 'trash/' . $key;

                $bodies = [];
                foreach (glob(STORAGE_PATH . '/' . $rel . '/*.jsonl') ?: [] as $journal) {
                    foreach (Legacy::logRead($rel . '/' . basename($journal, '.jsonl')) as $row) {
                        $pid = (int)($row['id'] ?? 0);
                        if ($pid <= 0) continue;
                        $bodies[$pid] = (string)($row['body'] ?? '');
                    }
                    self::preserveLegacy($journal);
                }
                if ($bodies === []) continue;

                ksort($bodies);
                $rows = [];
                foreach ($bodies as $pid => $body) {
                    $rows[] = ['id' => (int)$pid, 'body' => $body];
                }
                Db::run(
                    'INSERT OR IGNORE INTO trash_topics(trash_key, topic_id, bodies, deleted_at) VALUES(?, ?, ?, ?)',
                    [$key, $tid, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                     (int)@filemtime($dir) ?: time()]
                );
            }

            // Журнал индекса корзины и его маркер больше не нужны.
            foreach (['post_index.jsonl', '.index_migrated'] as $service) {
                $path = STORAGE_PATH . '/trash/' . $service;
                if (is_file($path)) self::preserveLegacy($path);
            }

            Db::metaSet('trash_imported', date('c'));
        });
    }

    /**
     * Разовый импорт журнала жалоб в таблицу reports (этап 5A).
     * reports.jsonl читается через logRead (last-wins и tombstone уже применены),
     * поэтому решённые жалобы переносятся со статусом и данными модератора,
     * а снятые — не воскресают. Счётчик продолжается от reports/meta.json:
     * id снятых жалоб не переиспользуется (на них ссылается лог модерации).
     */
    private static function importLegacyReports(): void
    {
        if (Db::metaGet('reports_imported') !== null) return;

        Db::tx(static function (): void {
            if (Db::metaGet('reports_imported') !== null) return;

            $maxId = 0;
            foreach (Legacy::logRead('reports') as $row) {
                $id = (int)($row['id'] ?? 0);
                if ($id <= 0) continue;
                $maxId = max($maxId, $id);

                Db::run(
                    'INSERT OR IGNORE INTO reports(id, type, target_id, topic_id, target_title, author_id,
                            author_name, reason, created_at, status, resolved_by, resolved_name, resolved_at)
                     VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $id, (string)($row['type'] ?? 'topic'), (int)($row['target_id'] ?? 0),
                        (int)($row['topic_id'] ?? 0), (string)($row['target_title'] ?? ''),
                        (int)($row['author_id'] ?? 0), (string)($row['author_name'] ?? ''),
                        (string)($row['reason'] ?? ''), (int)($row['created_at'] ?? time()),
                        (string)($row['status'] ?? 'open'), (int)($row['resolved_by'] ?? 0),
                        (string)($row['resolved_name'] ?? ''), (int)($row['resolved_at'] ?? 0),
                    ]
                );
            }

            // AUTOINCREMENT сам подхватит max(id) вставленных строк; legacy-счётчик
            // может быть выше (жалобы снимались) — берём максимум из двух.
            $seq = max($maxId, (int)(Legacy::jsonRead('reports/meta')['next_id'] ?? 0));
            if ($seq > 0 && Db::scalar("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_sequence'") !== null) {
                $bumped = Db::run('UPDATE sqlite_sequence SET seq = MAX(seq, ?) WHERE name = ?', [$seq, 'reports']);
                if ($bumped === 0) {
                    Db::run('INSERT INTO sqlite_sequence(name, seq) VALUES(?, ?)', ['reports', $seq]);
                }
            }

            foreach (['reports.jsonl', 'reports/meta.json'] as $legacy) {
                $path = STORAGE_PATH . '/' . $legacy;
                if (is_file($path)) self::preserveLegacy($path);
            }

            Db::metaSet('reports_imported', date('c'));
        });
    }

    /**
     * Разовый перенос агрегатов в таблицы (этап 5C).
     * stats.json и stats/authors.json — восстановимые агрегаты: вместо переноса
     * чисел они пересчитываются по таблицам topics/users (единственный источник
     * истины), а сами файлы сохраняются как .bak. Лента «последних тем»
     * восстанавливается по последним темам разделов — как и любой rebuildAll().
     */
    private static function importLegacyStats(): void
    {
        if (Db::metaGet('stats_imported') !== null) return;

        Db::tx(static function (): void {
            if (Db::metaGet('stats_imported') !== null) return;

            foreach (['stats.json', 'stats/authors.json'] as $legacy) {
                $path = STORAGE_PATH . '/' . $legacy;
                if (is_file($path)) self::preserveLegacy($path);
            }

            Stats::rebuildAll();
            Db::metaSet('stats_imported', date('c'));
        });
    }

    /**
     * Разовый импорт журнала лога модерации в таблицу moderation_log (этап 5B-2).
     * moderation.jsonl читается через logRead (last-wins и tombstone уже применены),
     * поэтому снятые уборкой записи не воскресают, а контекст и снапшоты актора
     * переносятся как есть. Счётчик продолжается от moderation/meta.json:
     * id записей не переиспользуется (на них ссылается разбор инцидентов).
     */
    private static function importLegacyModeration(): void
    {
        if (Db::metaGet('moderation_imported') !== null) return;

        Db::tx(static function (): void {
            if (Db::metaGet('moderation_imported') !== null) return;

            $maxId = 0;
            foreach (Legacy::logRead('moderation') as $row) {
                $id = (int)($row['id'] ?? 0);
                if ($id <= 0) continue;
                $maxId = max($maxId, $id);
                $context = $row['context'] ?? [];

                Db::run(
                    'INSERT OR IGNORE INTO moderation_log(id, action, actor_id, actor_name, details,
                            topic_id, context, created_at)
                     VALUES(?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $id, (string)($row['action'] ?? ''), (int)($row['actor_id'] ?? 0),
                        (string)($row['actor_name'] ?? ''), (string)($row['details'] ?? ''),
                        (int)($row['topic_id'] ?? 0),
                        (is_array($context) && $context !== [])
                            ? json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                            : null,
                        (int)($row['created_at'] ?? time()),
                    ]
                );
            }

            // AUTOINCREMENT подхватит max(id) вставленных строк; legacy-счётчик
            // может быть выше (записи снимались уборкой) — берём максимум из двух.
            $seq = max($maxId, (int)(Legacy::jsonRead('moderation/meta')['next_id'] ?? 0));
            if ($seq > 0 && Db::scalar("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_sequence'") !== null) {
                $bumped = Db::run('UPDATE sqlite_sequence SET seq = MAX(seq, ?) WHERE name = ?', [$seq, 'moderation_log']);
                if ($bumped === 0) {
                    Db::run('INSERT INTO sqlite_sequence(name, seq) VALUES(?, ?)', ['moderation_log', $seq]);
                }
            }

            foreach (['moderation.jsonl', 'moderation/meta.json'] as $legacy) {
                $path = STORAGE_PATH . '/' . $legacy;
                if (is_file($path)) self::preserveLegacy($path);
            }

            Db::metaSet('moderation_imported', date('c'));
        });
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
            foreach (Legacy::all('posts/' . $name) as $post) {
                $nextId = max($nextId, (int)$post['id']);
                Legacy::logAppend('posts/' . $name, $post);
            }
            Legacy::mutate('posts/meta_' . $id, function (array &$data) use ($nextId): void {
                $data['next_id'] = $nextId;
            });
            self::preserveLegacy($file);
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

        // Разовый перенос legacy-коллекции ролей (существующие установки).
        $legacy = Legacy::all('roles');
        if ($legacy !== []) {
            foreach ($legacy as $role) {
                Db::run(
                    'INSERT INTO roles(name, label, position, is_system, permissions) VALUES(?, ?, ?, ?, ?)',
                    [
                        (string)($role['name'] ?? ''),
                        (string)($role['label'] ?? ''),
                        (int)($role['position'] ?? 0),
                        !empty($role['is_system']) ? 1 : 0,
                        json_encode((array)($role['permissions'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]
                );
            }
            Gate::flush();
            return;
        }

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
Файлами остаются только бинарники вложений и их корзина; темы, сообщения, пользователи,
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