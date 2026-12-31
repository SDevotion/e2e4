<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Cache;
use App\Core\ContentVersion;
use App\Core\Db;
use App\Core\Files;
use App\Core\Paginator;
use App\Core\Queue;

/**
 * Темы в таблице topics (этап 3C-1).
 *
 * Запись темы и строка индекса раздела слиты в одну строку: список раздела —
 * запрос по section_id с сортировкой «закреплённые → горячие → свежие», а не
 * чтение append-only журнала topics/section_{id}.jsonl. Файлы topics/{id}.json,
 * topics/section_{id}.jsonl и topics/meta.json больше не создаются и не читаются;
 * id выдаёт AUTOINCREMENT и не переиспользуется после удаления.
 *
 * Денормализация v5 сохранена: поля последнего сообщения лежат в строке темы,
 * поэтому лента строит карточку без чтения журнала сообщений.
 *
 * Новостные темы (is_news): флаг не влияет на сортировку и счётчики — карточку
 * такой темы лента строит по стартовому сообщению (Feed::forTopic), а ответы
 * продолжают двигать тему по свежести и зажигать «Непрочитанное».
 *
 * Версии для кэшей — ревизии БД вместо mtime:size:inode файлов:
 *   versions('topics:live')  — любая запись темы (ключ liveIndex/ленты/непрочитанного);
 *   versions('topic:{id}')   — страница темы (HttpCache);
 *   versions('section:{id}') — список раздела (HttpCache).
 * Бамп идёт в одной транзакции с записью, ContentVersion — там же.
 *
 * Корзинная уборка (этап E.3) вынесена в TopicTrash: обработчик задачи
 * topic.purge (окончательное удаление тел, legacy-каталога и снятие жалоб)
 * и плановый TTL-проход. Снапшот тел при удалении пишет сам delete() под
 * мьютексом темы; публичный API прежний — purgeTrash()/gcTrash() остались
 * тонкими обёртками.
 *
 * Списочная сторона (этап E.7) вынесена в TopicList: ярусная страница id
 * (pageSlice), список раздела (forSection) и записи страницы одним
 * IN-запросом (findMany). Фасад владеет записью темы, счётчиками, ревизиями
 * и снапшотом $live; публичный API прежний — три метода остались обёртками,
 * а гидратация строки общая (hydrate стал публичным).
 *
 * v6 (perf): списки двухшаговые — сначала id страницы, затем записи страницы
 * одним IN-запросом (findMany). find() остаётся точечным и всегда свежим.
 *
 * v8 (perf): первый шаг — ярусная страница (pageSlice) вместо ORDER BY CASE.
 * Выражение CASE не индексируется, и SQLite сортировал всю выборку временным
 * B-деревом на каждый промах кэша. Теперь порядок «закреплённые → горячие →
 * свежие» собирается из трёх упорядоченных сканов ярусных индексов
 * (idx_topics_section_tier / idx_topics_feed_tier, миграция 28) со склейкой
 * по счётчикам ярусов. Результат и нумерация страниц прежние.
 *
 * v6.1 (perf): уборка корзины тем по TTL целиком переехала в cron (группа
 * «Обслуживание»). Вероятностный вызов из delete() убран: удаление темы — это
 * пользовательский запрос, ему не нужны обход корзины и файловые rmdir.
 *
 * v6.2 (perf, F6): время горячести (now/cutoff) в forSection передаётся binds —
 * текст SQL стабилен по секундам и не вымывает LRU кэш prepared statements.
 *
 * v7: мьютекс темы остался ТОЛЬКО у delete() — единственной операции с
 * файловыми частями (каскад вложений → блобы). Остальные мутации — чистые
 * транзакции: BEGIN IMMEDIATE и так сериализует писателей, а файловый замок
 * поверх них лишь плодил сайдкар на каждую тему и давал in_tx-нарушение, когда
 * вызывающий уже держал транзакцию (Installer::seed → Post::create).
 * refreshAfterDelete читает сообщения ВНУТРИ своей транзакции — иначе снимок
 * мог бы разойтись с параллельным удалением.
 * Stats получает строку, прочитанную ПОСЛЕ коммита: без мьютекса порядок
 * применения агрегата может отличаться от порядка коммитов, а свежее чтение
 * монотонно.
 *
 * v7.1: delete() атомарен в БД-части. Poll::forget (чистая БД-операция) идёт
 * ВНУТРИ общей транзакции savepoint'ом — раньше он коммитился отдельно ДО tx,
 * и сбой tx оставлял тему живой, но уже без опроса. Вложения убираются ПОСЛЕ
 * коммита: remove() берёт leaf-замки блобов и делает файловую работу, что под
 * открытой транзакцией запрещено порядком блокировок (in_tx). Сбой между
 * коммитом и уборкой вложений оставляет лишь осиротевшие строки — их снимает
 * Attachment::gc, блобы освобождает sweep; живая тема больше не теряет части.
 */
final class Topic
{
    /** Ревизия агрегата живых тем (бампается на любую запись темы). */
    private const LIVE_KEY = 'topics:live';

    /** @var array<int, array>|null */
    private static ?array $live = null;

    /**
     * Мьютекс темы (только .lock-сайдкар, данных в файле нет). Нужен лишь
     * delete(): под ним идёт файловая часть каскада вложений, и она не должна
     * разойтись с записью в БД. Прочие мутации — чистые транзакции.
     */
    private static function lockPath(int $id): string
    {
        return 'topics/' . $id . '.json';
    }

    /** @return array<string, mixed> */
    public static function hydrate(array $r): array
    {
        $recent = json_decode((string)($r['recent_posts'] ?? '[]'), true);
        if (!is_array($recent)) $recent = [];

        return [
            'id'                   => (int)$r['id'],
            'section_id'           => (int)$r['section_id'],
            'author_id'            => (int)$r['author_id'],
            'title'                => (string)$r['title'],
            'created_at'           => (int)$r['created_at'],
            'last_post_at'         => (int)$r['last_post_at'],
            'last_post_user_id'    => (int)$r['last_post_user_id'],
            'posts_count'          => (int)$r['posts_count'],
            'last_post_id'         => (int)$r['last_post_id'],
            'is_pinned'            => !empty($r['is_pinned']),
            'is_closed'            => !empty($r['is_closed']),
            'is_news'              => !empty($r['is_news']),
            'recent_posts'         => array_values(array_map('intval', $recent)),
            'hot_until'            => (int)$r['hot_until'],
            'last_post_author_id'  => (int)$r['last_post_author_id'],
            'last_post_created_at' => (int)$r['last_post_created_at'],
            'last_post_page'       => (int)$r['last_post_page'],
        ];
    }

    /** Запись изменяемых полей темы (id и author_id неизменны). */
    private static function save(array $t): void
    {
        Db::run(
            'UPDATE topics SET section_id = ?, title = ?, last_post_at = ?, last_post_user_id = ?,
             posts_count = ?, last_post_id = ?, is_pinned = ?, is_closed = ?, is_news = ?, hot_until = ?,
             recent_posts = ?, last_post_author_id = ?, last_post_created_at = ?, last_post_page = ?
             WHERE id = ?',
            [
                (int)$t['section_id'], (string)$t['title'], (int)$t['last_post_at'], (int)$t['last_post_user_id'],
                (int)$t['posts_count'], (int)$t['last_post_id'], !empty($t['is_pinned']) ? 1 : 0,
                !empty($t['is_closed']) ? 1 : 0, !empty($t['is_news']) ? 1 : 0, (int)$t['hot_until'],
                json_encode(array_values($t['recent_posts'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                (int)$t['last_post_author_id'], (int)$t['last_post_created_at'], (int)$t['last_post_page'],
                (int)$t['id'],
            ]
        );
    }

    /** Ревизии темы/раздела/агрегата + глобальная версия контента — в одной tx. */
    private static function bump(int $topicId, int $sectionId, ?int $alsoSection = null): void
    {
        Db::bumpVersion(self::LIVE_KEY);
        Db::bumpVersion('topic:' . $topicId);
        Db::bumpVersion('section:' . $sectionId);
        if ($alsoSection !== null && $alsoSection !== $sectionId) {
            Db::bumpVersion('section:' . $alsoSection);
        }
        ContentVersion::bump();
    }

    private static function forgetLive(): void
    {
        self::$live = null;
    }

    /**
     * Структурная версия агрегата живых тем: ревизия БД, бамп на каждую запись
     * темы. Ею ключуются liveIndex/лента/непрочитанное.
     */
    public static function liveVersion(): string
    {
        return (string)Db::version(self::LIVE_KEY);
    }

    /**
     * @return array<int, array> id => строка живого индекса
     *
     * В рантайме приложения не используется (лента/разделы считают SQL), но
     * остаётся наблюдаемым контрактом тестов (topics/reads/news/hot/feed/
     * anonymize) и бенчмарка — удаление сломает набор тестов.
     */
    public static function liveIndex(): array
    {
        if (self::$live !== null) return self::$live;

        $key = Cache::prefix() . ':live:' . self::liveVersion();
        $cached = Cache::get($key);
        if (is_array($cached)) return self::$live = $cached;

        $rows = [];
        foreach (Db::rows(
            'SELECT id, section_id, last_post_id, last_post_at, is_pinned, is_news, hot_until,
                    last_post_author_id, last_post_created_at, last_post_page
             FROM topics'
        ) as $r) {
            $id = (int)$r['id'];
            $rows[$id] = [
                'id'                   => $id,
                'section_id'           => (int)$r['section_id'],
                'last_post_id'         => (int)$r['last_post_id'],
                'last_post_at'         => (int)$r['last_post_at'],
                'is_pinned'            => !empty($r['is_pinned']),
                'is_news'              => !empty($r['is_news']),
                'hot_until'            => (int)$r['hot_until'],
                'last_post_author_id'  => (int)$r['last_post_author_id'],
                'last_post_created_at' => (int)$r['last_post_created_at'],
                'last_post_page'       => (int)$r['last_post_page'],
            ];
        }

        Cache::set($key, $rows);
        return self::$live = $rows;
    }

    public static function find(int $id): ?array
    {
        if ($id <= 0) return null;
        $row = Db::row('SELECT * FROM topics WHERE id = ?', [$id]);
        return $row === null ? null : self::hydrate($row);
    }

    /**
     * Записи тем одним IN-запросом (страница ленты/раздела) — см. TopicList::findMany().
     * @param array<int,int> $ids
     * @return array<int, array>
     */
    public static function findMany(array $ids): array
    {
        return TopicList::findMany($ids);
    }

    /**
     * Страница списка id по ярусам (закреплённые → горячие → свежие) — см. TopicList::pageSlice().
     * @return array{ids: array<int,int>, total: int, page: int, pages: int}
     */
    public static function pageSlice(?int $sectionId, int $page, bool $requirePosts): array
    {
        return TopicList::pageSlice($sectionId, $page, $requirePosts);
    }

    /** Список раздела: ярусная страница id + записи страницы — см. TopicList::forSection(). */
    public static function forSection(int $sectionId, int $page): array
    {
        return TopicList::forSection($sectionId, $page);
    }

    public static function create(int $sectionId, int $authorId, string $title): array
    {
        $now = time();
        $topic = Db::tx(static function () use ($sectionId, $authorId, $title, $now): array {
            Db::run(
                'INSERT INTO topics(section_id, author_id, title, created_at, last_post_at, last_post_user_id)
                 VALUES(?, ?, ?, ?, ?, ?)',
                [$sectionId, $authorId, $title, $now, $now, $authorId]
            );
            $id = (int)Db::pdo()->lastInsertId();
            self::bump($id, $sectionId);
            return self::find($id) ?? [];
        });

        self::forgetLive();
        User::adjustCounters($authorId, 1, 0);
        Stats::onTopicCreated($topic);
        return $topic;
    }

    public static function onNewPost(int $topicId, int $userId, int $postId): void
    {
        $topic = Db::tx(static function () use ($topicId, $userId, $postId): ?array {
            $row = Db::row('SELECT * FROM topics WHERE id = ?', [$topicId]);
            if ($row === null) return null;
            $data = self::hydrate($row);

            $now  = time();
            $data['posts_count']          = (int)$data['posts_count'] + 1;
            $data['last_post_at']         = $now;
            $data['last_post_user_id']    = $userId;
            $data['last_post_id']         = max((int)$data['last_post_id'], $postId);
            $data['last_post_author_id']  = $userId;
            $data['last_post_created_at'] = $now;
            $data['last_post_page']       = intdiv(max(0, (int)$data['posts_count'] - 1), Paginator::PER_PAGE) + 1;

            HotTopics::track($data, $now);
            self::save($data);
            self::bump($topicId, (int)$data['section_id']);
            return $data;
        });

        if ($topic === null) return;
        self::forgetLive();
        // Агрегату отдаём строку ПОСЛЕ коммита: без мьютекса темы два параллельных
        // ответа могут применить Stats в порядке, отличном от порядка коммитов.
        // Свежее чтение монотонно, снапшот своей транзакции — нет.
        Stats::onNewPost(self::find($topicId) ?? $topic);
    }

    public static function toggleFlag(int $id, string $flag): ?array
    {
        if (!in_array($flag, ['is_pinned', 'is_closed', 'is_news'], true)) return null;

        $topic = Db::tx(static function () use ($id, $flag): ?array {
            $row = Db::row('SELECT * FROM topics WHERE id = ?', [$id]);
            if ($row === null) return null;
            $data = self::hydrate($row);
            $data[$flag] = empty($data[$flag]);
            self::save($data);
            self::bump($id, (int)$data['section_id']);
            return $data;
        });

        if ($topic === null) return null;
        self::forgetLive();
        return $topic;
    }

    public static function moveTo(int $id, int $sectionId): ?array
    {
        $moved = Db::tx(static function () use ($id, $sectionId): ?array {
            $row = Db::row('SELECT * FROM topics WHERE id = ?', [$id]);
            if ($row === null) return null;
            $data = self::hydrate($row);
            $from = (int)$data['section_id'];
            $data['section_id'] = $sectionId;
            self::save($data);
            self::bump($id, $sectionId, $from);
            return ['topic' => $data, 'from' => $from];
        });

        if ($moved === null) return null;
        self::forgetLive();
        Stats::onTopicMoved($moved['topic'], $moved['from']);
        return $moved['topic'];
    }

    public static function rename(int $id, string $title): ?array
    {
        $topic = Db::tx(static function () use ($id, $title): ?array {
            $row = Db::row('SELECT * FROM topics WHERE id = ?', [$id]);
            if ($row === null) return null;
            $data = self::hydrate($row);
            $data['title'] = $title;
            self::save($data);
            self::bump($id, (int)$data['section_id']);
            return $data;
        });

        if ($topic === null) return null;
        self::forgetLive();
        Stats::onTopicChanged($topic);
        return $topic;
    }

    /**
     * Пересчёт сводки темы после удаления/восстановления сообщения.
     *
     * v6.10 (perf): сводка считается SQL-агрегатами, а не проходом по всему
     * журналу сообщений в PHP. Раньше Post::rows() грузил ВСЕ сообщения темы
     * на каждое удаление одного сообщения: в мегатопике на 20k сообщений это
     * ~16 МБ массивов и ~30 мс под write-локом единственного писателя — и так
     * на каждое модераторское действие (и на каждую тему в каскаде user.purge).
     * Теперь: COUNT по покрывающему PK, последнее сообщение — ORDER BY id DESC
     * LIMIT 1, кольцо горячести — N отметок окна по idx_posts_created.
     * Память O(1) вместо O(сообщений темы).
     *
     * Чтения идут ВНУТРИ транзакции: BEGIN IMMEDIATE сериализует её с
     * параллельным удалением, иначе снимок разошёлся бы с записью.
     */
    public static function refreshAfterDelete(int $topicId): void
    {
        $topic = Db::tx(static function () use ($topicId): ?array {
            $now   = time();
            $count = (int)(Db::scalar('SELECT COUNT(*) FROM posts WHERE topic_id = ?', [$topicId]) ?? 0);
            $last  = $count > 0
                ? Db::row(
                    'SELECT id, author_id, created_at FROM posts WHERE topic_id = ? ORDER BY id DESC LIMIT 1',
                    [$topicId]
                )
                : null;

            $row = Db::row('SELECT * FROM topics WHERE id = ?', [$topicId]);
            if ($row === null) return null;
            $data = self::hydrate($row);

            $data['posts_count']          = $count;
            $data['last_post_at']         = $last ? (int)$last['created_at'] : (int)$data['created_at'];
            $data['last_post_user_id']    = $last ? (int)$last['author_id'] : (int)$data['author_id'];
            $data['last_post_id']         = $last ? (int)$last['id'] : 0;
            $data['last_post_author_id']  = $last ? (int)$last['author_id'] : 0;
            $data['last_post_created_at'] = $last ? (int)$last['created_at'] : 0;
            $data['last_post_page']       = $last ? intdiv(max(0, $count - 1), Paginator::PER_PAGE) + 1 : 0;

            // Кольцо горячести: N самых свежих отметок окна — те же, что
            // прежний проход по журналу с сортировкой и срезом хвоста.
            // Отметки берёт idx_posts_created (topic_id, created_at), поэтому
            // читается не весь журнал, а только хвост окна.
            $rules = HotTopics::rules();
            $sql = 'SELECT created_at FROM posts WHERE topic_id = ? AND created_at > ? ORDER BY created_at DESC';
            // posts <= 0 — «без нормы»: прежний срез -0 отдавал всё окно.
            if ((int)$rules['posts'] > 0) $sql .= ' LIMIT ' . (int)$rules['posts'];
            HotTopics::rebuild($data, Db::rows($sql, [$topicId, $now - (int)$rules['window']]), $now);
            self::save($data);
            self::bump($topicId, (int)$data['section_id']);
            // last_post_at мог уехать НАЗАД — метки прочитанного старше него
            // становятся устаревшими. Reads::pruneStale узнаёт об этом по
            // ревизии и снова выполняет пробу уборки (v6.9).
            Db::bumpVersion(Reads::STALE_KEY);
            return $data;
        });

        if ($topic === null) return;
        self::forgetLive();
        Stats::onTopicChanged(self::find($topicId) ?? $topic);
    }

    public static function delete(int $id, int $actorId = 0, string $actorName = ''): bool
    {
        if ($actorId === 0 && $actorName === '') {
            [$actorId, $actorName] = ModerationLog::actor();
        }

        return Files::withLock(self::lockPath($id), static function () use ($id, $actorId, $actorName): bool {
            $topic = self::find($id);
            if (!$topic) return false;

            $postsByAuthor = [];
            foreach (Db::rows('SELECT author_id, COUNT(*) AS n FROM posts WHERE topic_id = ? GROUP BY author_id', [$id]) as $row) {
                $postsByAuthor[(int)$row['author_id']] = (int)$row['n'];
            }

            // Тела сообщений — в корзину темы строкой trash_topics (этап 4B-2),
            // затем topic.purge дочистит. Ключ корзины прежний, поэтому payload
            // задачи не меняется; файловый каталог больше не создаётся.
            $trashKey = 'topic_' . $id . '_' . bin2hex(random_bytes(4));
            $bodies = Db::rows('SELECT id, body FROM posts WHERE topic_id = ? ORDER BY id', [$id]);

            // БД-часть каскада — ОДНА транзакция: опрос (Poll::forget — чистая
            // БД-операция, вложенность savepoint'ом), корзина, сообщения, тема,
            // просмотры. Раньше Poll::forget коммитился отдельно ДО этой tx, и
            // сбой tx оставлял тему живой, но уже без опроса (частичный сбой).
            Db::tx(static function () use ($id, $topic, $trashKey, $bodies): void {
                Poll::forget($id);

                if ($bodies !== []) {
                    $rows = [];
                    foreach ($bodies as $b) {
                        $rows[] = ['id' => (int)$b['id'], 'body' => (string)$b['body']];
                    }
                    Db::run(
                        'INSERT INTO trash_topics(trash_key, topic_id, bodies, deleted_at) VALUES(?, ?, ?, ?)',
                        [$trashKey, $id, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time()]
                    );
                }
                Db::run('DELETE FROM posts WHERE topic_id = ?', [$id]);
                Db::run('DELETE FROM topics WHERE id = ?', [$id]);
                Db::run('DELETE FROM views WHERE topic_id = ?', [$id]);
                self::bump($id, (int)$topic['section_id']);
                // Темы нет — метки прочитанного по ней осиротели (v6.9).
                Db::bumpVersion(Reads::STALE_KEY);
            });

            // Вложения темы убираем ПОСЛЕ коммита, всё ещё под блокировкой темы
            // (единое правило каскада для всех путей удаления: контроллер,
            // user.purge). remove() берёт leaf-замки блобов и делает файловую
            // работу — под открытой транзакцией это запрещено порядком
            // блокировок (in_tx). Если процесс упадёт между коммитом и уборкой,
            // осиротевшие строки вложений снимет Attachment::gc, блобы освободит
            // sweep — живая тема при этом уже удалена целиком, частичного
            // состояния «тема без файлов» нет.
            Attachment::deleteForTopic($id);

            self::forgetLive();

            Queue::enqueue('topic.purge', [
                'topic_id'   => $id,
                'trash'      => 'trash/' . $trashKey,
                'topic'      => $topic,
                'actor_id'   => $actorId,
                'actor_name' => $actorName,
            ]);

            User::adjustCounters((int)$topic['author_id'], -1, 0);
            foreach ($postsByAuthor as $authorId => $count) {
                User::adjustCounters((int)$authorId, 0, -$count);
            }
            Stats::onTopicDeleted($topic);

            // Retention корзины обеспечивает плановая уборка (Cron → gcTrash):
            // пользовательский запрос удаления не обходит корзину и файловую ФС.
            return true;
        });
    }

    /** Окончательная уборка корзины темы (задача topic.purge) — см. TopicTrash::purgeTrash(). */
    public static function purgeTrash(array $payload): void
    {
        TopicTrash::purgeTrash($payload);
    }

    /** TTL-уборка корзины тем, 7 дней (плановый проход Cron) — см. TopicTrash::gcTrash(). */
    public static function gcTrash(): int
    {
        return TopicTrash::gcTrash();
    }

    /**
     * Инвалидация списков раздела/ленты без изменения счётчиков — после правки
     * тела сообщения (превью берётся из тела). Раньше это была перезапись строки
     * индекса, теперь — бамп ревизий темы/раздела/агрегата.
     */
    public static function touchIndex(int $topicId): void
    {
        $topic = self::find($topicId);
        if (!$topic) return;
        Db::tx(static function () use ($topicId, $topic): void {
            self::bump($topicId, (int)$topic['section_id']);
        });
        self::forgetLive();
    }

    public static function countBySection(int $sectionId): int
    {
        return (int)Db::scalar('SELECT COUNT(*) FROM topics WHERE section_id = ?', [$sectionId]);
    }

    public static function count(): int { return Stats::totals()['topics']; }
    public static function totalPosts(): int { return Stats::totals()['posts']; }
    public static function recent(int $limit = 5): array { return Stats::recent($limit); }
}