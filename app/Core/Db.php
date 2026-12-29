<?php
declare(strict_types=1);

namespace App\Core;

/**
 * SQLite-шлюз (PDO). Один коннект на процесс; ленивое подключение.
 * Схема версионируется PRAGMA user_version; миграции идемпотентны под
 * BEGIN IMMEDIATE с повторной проверкой версии.
 * WAL, busy_timeout, synchronous=NORMAL, foreign_keys=ON.
 * tx() — BEGIN IMMEDIATE, вложенность через savepoints.
 * version()/bumpVersion() — посущностные ревизии для ключей кэша
 * (замена mtime:size:inode файлов); бамп в одной транзакции с записью.
 *
 * v5.1: конверсия в WAL повторяется при SQLITE_BUSY (гонка первого открытия).
 * v8 (этап 3C-1): таблица topics — записи тем и списки разделов без файлов.
 * v9 (этап 3C-2): таблица posts (метаданные + тело) и счётчик id темы post_seq.
 * v10 (этап 3C-3): post_revisions (история правок) и render_cache (Markdown → HTML).
 * v11 (этап 3D): polls, poll_votes, poll_snapshots — опросы и история голосов.
 * v12 (этап 3E): scheduled — отложенные публикации (запись + индекс в одной таблице).
 * v13 (этап 4A): attachments — метаданные вложений и реестр блобов attachment_blobs:
 * бинарники контент-адресуемые (один файл на уникальное содержимое), строка
 * вложения — ссылка по hash/thumb_hash; src_key — сигнатура исходных байтов.
 * v14 (этап 4B-1): trash_posts — корзина сообщений (тело + снапшот метаданных).
 * v15 (этап 4B-2): trash_topics — корзина тем (тела сообщений удалённой темы).
 * v16 (этап 5A): reports — жалобы вместо журнала reports.jsonl.
 * v17 (этап 5C): stats_sections/stats_recent/authors — агрегаты вместо stats.json.
 * v18 (этап 5B-2): moderation_log — лог модерации вместо журнала moderation.jsonl.
 * v19 (этап 5D): cache — кэш вместо шардов cache/b/* и blob-файлов cache/*.
 * v20 (perf): покрывающие индексы под сортировку списков (лента/раздел) и под
 * подсчёт непрочитанного: сортировка идёт по узким индексным записям, а полные
 * строки читаются только для страницы.
 * v21 (perf): sql_q/sql_ms в cpu_log — число SQL-запросов и их время на запрос;
 * сводка админки показывает стоимость SQL рядом с CPU.
 * v22 (perf, F12): value_hash в cache — дедуп записи сравнивает длину и хэш,
 * а не сам блоб: SQLite больше не читает/сравнивает сотни КБ на каждом set.
 * v23: is_news в topics/scheduled — новостные темы: карточка ленты всегда
 * показывает стартовое сообщение; сортировка и счётчики не затрагиваются.
 * v24: advisory-локи удалены целиком. Взаимное исключение — flock через
 * App\Core\Lock (ядро освобождает замок при падении процесса, TTL не нужен),
 * дроссели и отметки — meta/cron_jobs. Таблица locks больше не создаётся
 * (строка убрана из миграции 1) и снимается миграцией 24 у баз, уже стоявших
 * на v1…v23. Методы lock()/unlock()/locked() удалены; возврат старого паттерна
 * ловит сканер tests/cases/_locksrc.php.
 * v25: корзина вложений переезжает в БД — мягкое удаление помечает строки
 * attachments.deleted_at, они продолжают держать блобы (Blobs::refs считает
 * и корзинные ссылки); каталог корзины и манифест больше не создаются.
 * TTL-уборка строк и освобождение блобов — Post::gcTrash.
 * v26: реакции — каталог reactions (owner_id NULL — глобальные админа,
 * иначе личные реакции пользователя) и отметки post_reactions. Картинки —
 * per-id файлы storage/reactions/{id}.{ext}: в attachment_blobs их класть
 * нельзя, Blobs::sweep удалил бы блобы без ссылок в attachments. Внешние
 * ключи ON DELETE CASCADE — только у новых таблиц (у существующих их нет
 * намеренно, см. миграцию 6): отметки и личные реакции снимаются сами при
 * удалении сообщения/темы/пользователя/реакции, модели Post/Topic/User
 * не меняются. Файлы-сироты дочистает Reaction::gcFiles() (cron-группа «dedup»).
 * v27: отметки реакций снапшотятся в строку корзины сообщения
 * (trash_posts.reactions). Мягкое удаление снимает их FK-каскадом вместе со
 * строкой posts, поэтому восстановление возвращает не только тело и вложения,
 * но и реакции — те, чьи автор и реакция ещё живы. Post — единственная модель
 * из Post/Topic/User, которую реакции трогают: без снапшота обратимость
 * корзины была бы неполной.
 * v28 (perf): ярусные индексы списков. Порядок «закреплённые → горячие →
 * свежие» больше не считается выражением CASE (по нему индекс невозможен,
 * SQLite строил временное B-дерево на каждый промах кэша). Список читается
 * тремя ярусами, каждый — упорядоченный скан индекса с равенством по
 * is_pinned (и section_id для раздела), поэтому ORDER BY last_post_at DESC,
 * id DESC обслуживается индексом без сортировки. hot_until и last_post_id
 * добавлены хвостом — индекс остаётся покрывающим для фильтров ярусов.
 *
 * v6 (perf): подготовленные запросы кэшируются на процесс, курсоры закрываются
 * сразу после выборки, ведутся счётчики запросов/времени SQL (stats()).
 * optimize() — обновление статистики планировщика, вызывается из cron.
 * v6.3 (perf, F8): version() мемоизируется на запрос; bumpVersion() сбрасывает
 * мемо ключа, чтобы запись в том же процессе была видна сразу. Кросс-процессная
 * свежесть сохраняется: мемо живёт только в пределах запроса (как снапшоты
 * Settings/Section/Stats), а ключ записи HttpCache фиксируется на промахе (F7).
 *
 * v6.4: inTransaction() — состояние write-транзакции для наблюдателя блокировок
 * (Lock): файловый замок под открытой транзакцией держит единственного писателя.
 * Метод опирается на собственный счётчик вложенности и не открывает соединение.
 * Откат в tx() — безусловный, но защищён от вторичной ошибки: опираться на
 * PDO::inTransaction() нельзя — SQLite-драйвер не помечает транзакцию, открытую
 * через exec('BEGIN'), и «умный» пропуск отката оставлял её открытой.
 */
final class Db
{
    public const SCHEMA_VERSION = 28;

    private const DB_FILE         = 'database.sqlite';
    private const BUSY_TIMEOUT_MS = 10000;
    private const WAL_RETRIES     = 40;      // × 50 мс = до 2 с ожидания конверсии
    private const WAL_RETRY_SLEEP = 50000;

    /** Потолок кэша подготовленных запросов на процесс (LRU по факту вставки). */
    private const STMT_CACHE_MAX = 128;

    private static ?\PDO $pdo = null;
    private static int $txDepth = 0;

    /** @var array<string, \PDOStatement> подготовленные запросы процесса */
    private static array $stmts = [];

    /** @var array<string, int> per-request мемо ревизий (F8) */
    private static array $versions = [];

    private static int $queries = 0;
    private static float $sqlMs = 0.0;

    /** @var array<int, string[]> */
    private const MIGRATIONS = [
        1 => [
            'CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)',
            'CREATE TABLE IF NOT EXISTS versions (key TEXT PRIMARY KEY, rev INTEGER NOT NULL DEFAULT 0)',
            "INSERT OR IGNORE INTO versions(key, rev) VALUES ('global', 0)",
            'CREATE TABLE IF NOT EXISTS settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)',
            // Таблица locks здесь больше не создаётся (v24): advisory-локи
            // заменены flock. Не возвращать — поймает сканер _locksrc.php.
        ],
        2 => [
            'CREATE TABLE IF NOT EXISTS queue (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                type TEXT NOT NULL,
                payload TEXT NOT NULL DEFAULT \'{}\',
                status TEXT NOT NULL DEFAULT \'pending\',
                attempts INTEGER NOT NULL DEFAULT 0,
                error TEXT,
                created_at INTEGER NOT NULL,
                failed_at INTEGER
            )',
            'CREATE INDEX IF NOT EXISTS idx_queue_ready ON queue(status, id)',
            'CREATE TABLE IF NOT EXISTS rate_limits (
                key TEXT PRIMARY KEY,
                reset_at INTEGER NOT NULL,
                count INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS cpu_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                day TEXT NOT NULL,
                t INTEGER NOT NULL,
                method TEXT,
                path TEXT,
                cpu REAL NOT NULL DEFAULT 0,
                wall REAL NOT NULL DEFAULT 0,
                mem INTEGER NOT NULL DEFAULT 0,
                ch INTEGER NOT NULL DEFAULT 0,
                cm INTEGER NOT NULL DEFAULT 0,
                hh INTEGER NOT NULL DEFAULT 0,
                hm INTEGER NOT NULL DEFAULT 0,
                nm INTEGER NOT NULL DEFAULT 0,
                w INTEGER NOT NULL DEFAULT 1,
                slow INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE INDEX IF NOT EXISTS idx_cpu_day ON cpu_log(day)',
        ],
        3 => [
            'CREATE TABLE IF NOT EXISTS cron_jobs (
                name TEXT PRIMARY KEY,
                last_run INTEGER NOT NULL DEFAULT 0,
                runs INTEGER NOT NULL DEFAULT 0,
                stats TEXT NOT NULL DEFAULT \'{}\'
            )',
        ],
        4 => [
            // name_key/email_key — mb_strtolower в PHP (SQLite lower() не знает Unicode).
            'CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL,
                name_key TEXT NOT NULL,
                email TEXT NOT NULL,
                email_key TEXT NOT NULL,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT \'user\',
                is_blocked INTEGER NOT NULL DEFAULT 0,
                is_activated INTEGER NOT NULL DEFAULT 1,
                created_at INTEGER NOT NULL,
                about TEXT NOT NULL DEFAULT \'\',
                location TEXT NOT NULL DEFAULT \'\',
                website TEXT NOT NULL DEFAULT \'\',
                topics_count INTEGER NOT NULL DEFAULT 0,
                posts_count INTEGER NOT NULL DEFAULT 0,
                password_changed_at INTEGER NOT NULL DEFAULT 0,
                must_change_password INTEGER NOT NULL DEFAULT 0,
                anonymized INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE UNIQUE INDEX IF NOT EXISTS ux_users_name ON users(name_key)',
            'CREATE UNIQUE INDEX IF NOT EXISTS ux_users_email ON users(email_key)',
            'CREATE INDEX IF NOT EXISTS idx_users_role ON users(role)',
            'CREATE TABLE IF NOT EXISTS roles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                label TEXT NOT NULL,
                position INTEGER NOT NULL DEFAULT 0,
                is_system INTEGER NOT NULL DEFAULT 0,
                permissions TEXT NOT NULL DEFAULT \'{}\'
            )',
            'CREATE UNIQUE INDEX IF NOT EXISTS ux_roles_name ON roles(name)',
        ],
        5 => [
            // Сессии PHP: свой handler (SessionStore), файлы sess_* больше не нужны.
            'CREATE TABLE IF NOT EXISTS sessions (
                id TEXT PRIMARY KEY,
                data TEXT NOT NULL DEFAULT \'\',
                expires_at INTEGER NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_sessions_expires ON sessions(expires_at)',
            // Токены активации и сброса пароля: хранится только SHA-256.
            'CREATE TABLE IF NOT EXISTS auth_tokens (
                kind TEXT NOT NULL,
                hash TEXT NOT NULL,
                user_id INTEGER NOT NULL,
                created_at INTEGER NOT NULL,
                expires_at INTEGER NOT NULL,
                PRIMARY KEY (kind, hash)
            )',
            'CREATE INDEX IF NOT EXISTS idx_auth_tokens_user ON auth_tokens(kind, user_id)',
            'CREATE INDEX IF NOT EXISTS idx_auth_tokens_expires ON auth_tokens(expires_at)',
        ],
        6 => [
            // Структура форума (этап 3A). Внешних ключей нет намеренно: порядок
            // удаления проверяется в админке (Section::countByCategory), а тесты
            // и импортёр могут создавать разделы раньше категорий.
            'CREATE TABLE IF NOT EXISTS categories (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL,
                description TEXT NOT NULL DEFAULT \'\',
                position INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE INDEX IF NOT EXISTS idx_categories_position ON categories(position, id)',
            'CREATE TABLE IF NOT EXISTS sections (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                category_id INTEGER NOT NULL,
                title TEXT NOT NULL,
                description TEXT NOT NULL DEFAULT \'\',
                position INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE INDEX IF NOT EXISTS idx_sections_category ON sections(category_id, position, id)',
            'CREATE INDEX IF NOT EXISTS idx_sections_position ON sections(position, id)',
        ],
        7 => [
            // Непрочитанное (этап 3B): per-topic водяные метки + отдельный baseline
            // вместо ключа 0 в общем JSON. markAll = DELETE меток + upsert baseline.
            'CREATE TABLE IF NOT EXISTS reads (
                user_id INTEGER NOT NULL,
                topic_id INTEGER NOT NULL,
                last_post_id INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (user_id, topic_id)
            )',
            'CREATE TABLE IF NOT EXISTS read_baseline (
                user_id INTEGER PRIMARY KEY,
                ts INTEGER NOT NULL DEFAULT 0
            )',
            // Счётчик просмотров: инкремент через UPSERT, без fsync-эквивалента.
            'CREATE TABLE IF NOT EXISTS views (
                topic_id INTEGER PRIMARY KEY,
                views INTEGER NOT NULL DEFAULT 0
            )',
        ],
        8 => [
            // Темы (этап 3C-1). Строка темы = бывший topics/{id}.json; индекс
            // раздела topics/section_{id}.jsonl больше не нужен: список раздела —
            // запрос по section_id с сортировкой «закреплённые → горячие → свежие».
            // Денормализованные поля последнего сообщения остаются в строке:
            // лента строит карточку без чтения журнала сообщений.
            'CREATE TABLE IF NOT EXISTS topics (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                section_id INTEGER NOT NULL,
                author_id INTEGER NOT NULL,
                title TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                last_post_at INTEGER NOT NULL,
                last_post_user_id INTEGER NOT NULL DEFAULT 0,
                last_post_id INTEGER NOT NULL DEFAULT 0,
                posts_count INTEGER NOT NULL DEFAULT 0,
                is_pinned INTEGER NOT NULL DEFAULT 0,
                is_closed INTEGER NOT NULL DEFAULT 0,
                hot_until INTEGER NOT NULL DEFAULT 0,
                recent_posts TEXT NOT NULL DEFAULT \'[]\',
                last_post_author_id INTEGER NOT NULL DEFAULT 0,
                last_post_created_at INTEGER NOT NULL DEFAULT 0,
                last_post_page INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE INDEX IF NOT EXISTS idx_topics_section ON topics(section_id, last_post_at DESC, id DESC)',
            'CREATE INDEX IF NOT EXISTS idx_topics_recent ON topics(last_post_at DESC, id DESC)',
            'CREATE INDEX IF NOT EXISTS idx_topics_author ON topics(author_id)',
        ],
        9 => [
            // Сообщения (этап 3C-2). Метаданные и тело — одна строка: журналы
            // posts/topic_{id}.jsonl, posts/bodies_{id}_{chunk}.jsonl и
            // posts/meta_{id}.json больше не нужны. id — per-topic (как раньше),
            // выдаётся счётчиком topics.post_seq под BEGIN IMMEDIATE.
            'CREATE TABLE IF NOT EXISTS posts (
                topic_id INTEGER NOT NULL,
                id INTEGER NOT NULL,
                author_id INTEGER NOT NULL,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL DEFAULT 0,
                updated_by INTEGER NOT NULL DEFAULT 0,
                body TEXT NOT NULL DEFAULT \'\',
                PRIMARY KEY (topic_id, id)
            )',
            'CREATE INDEX IF NOT EXISTS idx_posts_author ON posts(author_id)',
            'CREATE INDEX IF NOT EXISTS idx_posts_created ON posts(topic_id, created_at)',
            // Счётчик выданных id темы: не откатывается при удалении сообщений.
            'ALTER TABLE topics ADD COLUMN post_seq INTEGER NOT NULL DEFAULT 0',
        ],
        10 => [
            // История правок (этап 3C-3) вместо журнала revisions/post_{t}_{p}.jsonl.
            // id — монотонная микросекундная отметка, file — публичный токен версии
            // (прежний формат имени, ссылки истории не меняются).
            'CREATE TABLE IF NOT EXISTS post_revisions (
                topic_id INTEGER NOT NULL,
                post_id INTEGER NOT NULL,
                id INTEGER NOT NULL,
                file TEXT NOT NULL,
                body TEXT NOT NULL DEFAULT \'\',
                editor_id INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL,
                attachments TEXT NOT NULL DEFAULT \'[]\',
                PRIMARY KEY (topic_id, post_id, id)
            )',
            'CREATE UNIQUE INDEX IF NOT EXISTS ux_post_revisions_file ON post_revisions(topic_id, post_id, file)',
            // Восстановимый кэш рендера (этап 3C-3) вместо cache/render_{id}.v2.ser.
            // Content-addressed по хэшу тела; html/excerpt nullable — заполняются
            // по мере обращения. Version bump НЕ делает: это производные данные.
            'CREATE TABLE IF NOT EXISTS render_cache (
                topic_id INTEGER NOT NULL,
                post_id INTEGER NOT NULL,
                body_hash TEXT NOT NULL,
                html TEXT,
                excerpt TEXT,
                excerpt_limit INTEGER,
                updated_at INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (topic_id, post_id)
            )',
            'CREATE INDEX IF NOT EXISTS idx_render_cache_updated ON render_cache(updated_at)',
        ],
        11 => [
            // Опросы (этап 3D) вместо polls/topic_{id}.json и polls/votes_{id}.json.
            // Счётчики остаются денормализованными в строке опроса: страница темы
            // показывает результаты без чтения карты голосов (как Stats для ленты).
            'CREATE TABLE IF NOT EXISTS polls (
                topic_id INTEGER PRIMARY KEY,
                author_id INTEGER NOT NULL,
                question TEXT NOT NULL,
                options TEXT NOT NULL DEFAULT \'[]\',
                multiple INTEGER NOT NULL DEFAULT 0,
                max_choices INTEGER NOT NULL DEFAULT 1,
                allow_revoke INTEGER NOT NULL DEFAULT 0,
                duration INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL,
                ends_at INTEGER NOT NULL DEFAULT 0,
                counts TEXT NOT NULL DEFAULT \'{}\',
                voters INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE INDEX IF NOT EXISTS idx_polls_ends ON polls(ends_at)',
            // Карта голосов: одна строка на участника опроса.
            'CREATE TABLE IF NOT EXISTS poll_votes (
                topic_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                options TEXT NOT NULL DEFAULT \'[]\',
                created_at INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (topic_id, user_id)
            )',
            // Снапшоты голосов перед правкой/удалением вместо revisions/poll_{id}/*.json.
            'CREATE TABLE IF NOT EXISTS poll_snapshots (
                topic_id INTEGER NOT NULL,
                id INTEGER NOT NULL,
                reason TEXT NOT NULL,
                poll TEXT NOT NULL,
                votes TEXT NOT NULL,
                saved_at INTEGER NOT NULL,
                PRIMARY KEY (topic_id, id)
            )',
        ],
        12 => [
            // Отложенные публикации (этап 3E): запись scheduled/{id}.json и строка
            // индекса scheduled/index.jsonl слиты в одну строку; счётчик id —
            // AUTOINCREMENT вместо scheduled/meta.json. Списки и планировщик
            // читают таблицу по (status, publish_at), а не весь журнал.
            // ВНИМАНИЕ: is_news здесь быть НЕ должно — колонку добавляет миграция 23
            // (ALTER и для topics, и для scheduled). Дубль в CREATE даёт
            // «duplicate column name» на первой же миграции чистой базы.
            'CREATE TABLE IF NOT EXISTS scheduled (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                kind TEXT NOT NULL DEFAULT \'topic\',
                target_topic_id INTEGER NOT NULL DEFAULT 0,
                section_id INTEGER NOT NULL DEFAULT 0,
                author_id INTEGER NOT NULL,
                author_name TEXT NOT NULL DEFAULT \'\',
                title TEXT NOT NULL DEFAULT \'\',
                body TEXT NOT NULL DEFAULT \'\',
                poll TEXT,
                attachments TEXT NOT NULL DEFAULT \'[]\',
                is_pinned INTEGER NOT NULL DEFAULT 0,
                is_closed INTEGER NOT NULL DEFAULT 0,
                publish_at INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT \'pending\',
                topic_id INTEGER NOT NULL DEFAULT 0,
                post_id INTEGER NOT NULL DEFAULT 0,
                error TEXT NOT NULL DEFAULT \'\',
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_scheduled_due ON scheduled(status, publish_at, id)',
            'CREATE INDEX IF NOT EXISTS idx_scheduled_author ON scheduled(author_id, status)',
            'CREATE INDEX IF NOT EXISTS idx_scheduled_topic ON scheduled(target_topic_id, status)',
        ],
        13 => [
            // Вложения (этап 4A): метаданные в таблице attachments, списки — запросы
            // по индексам. Бинарники контент-адресуемые: один физический файл на
            // уникальное содержимое, путь выводится из хэша
            // (attachments/files/{xx}/{hash}.bin), строка вложения — ссылка.
            //   hash       — SHA-256 байтов в хранилище (после обработки GD);
            //   thumb_hash — SHA-256 миниатюры ('' — миниатюры нет);
            //   src_key    — SHA-256 исходных байтов + ext + профиль настроек
            //                изображений: повторная загрузка пропускает GD и
            //                запись, а пробник обходится без передачи байтов.
            // Реестр attachment_blobs — каталог блобов (размер + момент создания):
            // дешёвая сводка и уборка сирот. Ссылок считаем запросом по attachments,
            // поэтому счётчик в реестре не хранится и не может разойтись.
            'CREATE TABLE IF NOT EXISTS attachments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                topic_id INTEGER NOT NULL DEFAULT 0,
                post_id INTEGER NOT NULL DEFAULT 0,
                scheduled_id INTEGER NOT NULL DEFAULT 0,
                name TEXT NOT NULL,
                ext TEXT NOT NULL,
                size INTEGER NOT NULL DEFAULT 0,
                is_image INTEGER NOT NULL DEFAULT 0,
                width INTEGER NOT NULL DEFAULT 0,
                height INTEGER NOT NULL DEFAULT 0,
                thumb INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL,
                hash TEXT NOT NULL DEFAULT \'\',
                thumb_hash TEXT NOT NULL DEFAULT \'\',
                src_key TEXT NOT NULL DEFAULT \'\'
            )',
            'CREATE INDEX IF NOT EXISTS idx_att_post ON attachments(topic_id, post_id, id)',
            'CREATE INDEX IF NOT EXISTS idx_att_topic ON attachments(topic_id, id)',
            'CREATE INDEX IF NOT EXISTS idx_att_drafts ON attachments(user_id, post_id, scheduled_id, id)',
            'CREATE INDEX IF NOT EXISTS idx_att_scheduled ON attachments(scheduled_id, post_id, id)',
            'CREATE INDEX IF NOT EXISTS idx_att_created ON attachments(created_at)',
            'CREATE TABLE IF NOT EXISTS attachment_blobs (
                hash TEXT PRIMARY KEY,
                size INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_att_blobs_created ON attachment_blobs(created_at)',
            'CREATE INDEX IF NOT EXISTS idx_att_hash ON attachments(hash)',
            'CREATE INDEX IF NOT EXISTS idx_att_thumb_hash ON attachments(thumb_hash)',
            'CREATE INDEX IF NOT EXISTS idx_att_src ON attachments(src_key, id)',
        ],
        14 => [
            // Корзина сообщений (этап 4B-1) вместо trash/post_{t}_{p}/body.md,
            // meta.json и журнала trash/post_index.jsonl. Тело и снапшот метаданных
            // лежат в строке; TTL считается по deleted_at, а не по mtime каталога.
            // Вложения корзины живут в БД: строки attachments помечаются deleted_at
            // (миграция 25) и держат блобы, пока не истечёт TTL; окончательная уборка
            // строк и файлов — Post::gcTrash. Файловый каталог корзины не создаётся.
            'CREATE TABLE IF NOT EXISTS trash_posts (
                topic_id INTEGER NOT NULL,
                post_id INTEGER NOT NULL,
                row TEXT NOT NULL,
                body TEXT NOT NULL DEFAULT \'\',
                topic_title TEXT NOT NULL DEFAULT \'\',
                author_name TEXT NOT NULL DEFAULT \'\',
                excerpt TEXT NOT NULL DEFAULT \'\',
                deleted_at INTEGER NOT NULL,
                actor_id INTEGER NOT NULL DEFAULT 0,
                actor_name TEXT NOT NULL DEFAULT \'\',
                att_count INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (topic_id, post_id)
            )',
            'CREATE INDEX IF NOT EXISTS idx_trash_posts_deleted ON trash_posts(deleted_at)',
        ],
        15 => [
            // Корзина тем (этап 4B-2) вместо trash/topic_{id}_{hex}/bodies.jsonl.
            // Тела сообщений удалённой темы — JSON-массив в строке; ключ корзины
            // прежний, поэтому payload задачи topic.purge не меняется.
            'CREATE TABLE IF NOT EXISTS trash_topics (
                trash_key TEXT PRIMARY KEY,
                topic_id INTEGER NOT NULL,
                bodies TEXT NOT NULL DEFAULT \'[]\',
                deleted_at INTEGER NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_trash_topics_deleted ON trash_topics(deleted_at)',
            'CREATE INDEX IF NOT EXISTS idx_trash_topics_topic ON trash_topics(topic_id)',
        ],
        16 => [
            // Жалобы (этап 5A) вместо append-only журнала reports.jsonl и счётчика
            // reports/meta.json. Решение по жалобе — атомарный UPDATE по статусу,
            // снятие жалоб вместе с контентом — DELETE (tombstone-строки не нужны).
            'CREATE TABLE IF NOT EXISTS reports (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                type TEXT NOT NULL,
                target_id INTEGER NOT NULL,
                topic_id INTEGER NOT NULL DEFAULT 0,
                target_title TEXT NOT NULL DEFAULT \'\',
                author_id INTEGER NOT NULL,
                author_name TEXT NOT NULL DEFAULT \'\',
                reason TEXT NOT NULL DEFAULT \'\',
                created_at INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT \'open\',
                resolved_by INTEGER NOT NULL DEFAULT 0,
                resolved_name TEXT NOT NULL DEFAULT \'\',
                resolved_at INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE INDEX IF NOT EXISTS idx_reports_status ON reports(status, id DESC)',
            'CREATE INDEX IF NOT EXISTS idx_reports_author ON reports(author_id, status)',
            'CREATE INDEX IF NOT EXISTS idx_reports_target ON reports(type, target_id)',
            'CREATE INDEX IF NOT EXISTS idx_reports_topic ON reports(topic_id)',
        ],
        17 => [
            // Агрегаты (этап 5C) вместо storage/stats.json и stats/authors.json.
            // Счётчики раздела — строка на раздел; лента «последних тем» — строка
            // на тему с потолком 10 (touched хранит порядок касания при равных
            // отметках времени, как прежний стабильный usort).
            'CREATE TABLE IF NOT EXISTS stats_sections (
                section_id INTEGER PRIMARY KEY,
                topics INTEGER NOT NULL DEFAULT 0,
                posts INTEGER NOT NULL DEFAULT 0,
                last TEXT
            )',
            'CREATE TABLE IF NOT EXISTS stats_recent (
                topic_id INTEGER PRIMARY KEY,
                title TEXT NOT NULL DEFAULT \'\',
                posts_count INTEGER NOT NULL DEFAULT 0,
                last_post_at INTEGER NOT NULL,
                last_post_user_id INTEGER NOT NULL DEFAULT 0,
                touched INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE INDEX IF NOT EXISTS idx_stats_recent_at ON stats_recent(last_post_at DESC, touched)',
            // Топ авторов: абсолютный счётчик тем, обновляется из User::adjustCounters.
            'CREATE TABLE IF NOT EXISTS authors (
                user_id INTEGER PRIMARY KEY,
                topics_count INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE INDEX IF NOT EXISTS idx_authors_topics ON authors(topics_count DESC, user_id)',
        ],
        18 => [
            // Лог модерации (этап 5B-2) вместо append-only журнала moderation.jsonl
            // и счётчика moderation/meta.json. Запись — один INSERT, уборка — DELETE
            // по сроку и потолку (tombstone-строки и компакция больше не нужны).
            // Снапшоты актора/объекта остаются в строке: лог осмыслен и после
            // удаления тем, сообщений и пользователей.
            'CREATE TABLE IF NOT EXISTS moderation_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                action TEXT NOT NULL,
                actor_id INTEGER NOT NULL DEFAULT 0,
                actor_name TEXT NOT NULL DEFAULT \'\',
                details TEXT NOT NULL DEFAULT \'\',
                topic_id INTEGER NOT NULL DEFAULT 0,
                context TEXT,
                created_at INTEGER NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_moderation_topic ON moderation_log(topic_id, id DESC)',
            'CREATE INDEX IF NOT EXISTS idx_moderation_actor ON moderation_log(actor_id, id DESC)',
            'CREATE INDEX IF NOT EXISTS idx_moderation_at ON moderation_log(created_at)',
        ],
        19 => [
            // Кэш (этап 5D) вместо файлового хранилища: шарды cache/b/* и
            // blob-файлы cache/lb, ls, http, agg больше не создаются. Одна строка
            // на ключ, значение — serialize() в BLOB; grp нужен для forgetGroup,
            // expires_at — для TTL и уборки. Кэш восстановимый: вне бэкапа.
            'CREATE TABLE IF NOT EXISTS cache (
                key TEXT PRIMARY KEY,
                grp TEXT NOT NULL DEFAULT \'\',
                value BLOB NOT NULL,
                expires_at INTEGER NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_cache_expires ON cache(expires_at)',
            'CREATE INDEX IF NOT EXISTS idx_cache_group ON cache(grp)',
        ],
        20 => [
            // Покрывающие индексы под списки (этап perf). Порядок «закреплённые →
            // горячие → свежие» считается выражением CASE, поэтому индекс по нему
            // невозможен: вместо этого индекс покрывает ВСЕ колонки, которые нужны для
            // фильтра и сортировки — SQLite сканирует узкие индексные записи и
            // сортирует их, а полные строки (title, recent_posts) читает только для
            // 15 тем страницы вторым запросом.
            'CREATE INDEX IF NOT EXISTS idx_topics_feed_sort
                ON topics(last_post_id, is_pinned, hot_until, last_post_at DESC, id DESC)',
            'CREATE INDEX IF NOT EXISTS idx_topics_section_sort
                ON topics(section_id, is_pinned, hot_until, last_post_at DESC, id DESC)',
            // Подсчёт/страница непрочитанного: темы фильтруются по свежести,
            // метка берётся из reads по PK — покрываем колонки темы целиком.
            'CREATE INDEX IF NOT EXISTS idx_topics_unread
                ON topics(last_post_at, last_post_id, id)',
        ],
        21 => [
            // SQL-метрики в CPU-логе: число запросов и суммарное время SQL за
            // запрос. Пишутся той же строкой профайлера (без дополнительных
            // обращений к БД), агрегируются в сводке админки. Строки, записанные
            // до обновления, получают 0 и в среднем не участвуют.
            'ALTER TABLE cpu_log ADD COLUMN sql_q INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE cpu_log ADD COLUMN sql_ms REAL NOT NULL DEFAULT 0',
        ],
        22 => [
            // Хэш значения кэша (F12): дедуп записи сравнивает длину и sha1, а не
            // сам блоб. Старые строки получают пустой хэш и при первой перезаписи
            // наполняют его; кэш восстановимый, вне бэкапа, ContentVersion не бампит.
            'ALTER TABLE cache ADD COLUMN value_hash TEXT NOT NULL DEFAULT \'\'',
        ],
        23 => [
            // Новостные темы: is_news в topics и scheduled. DEFAULT 0 — существующие
            // темы и черновики поведение не меняют. Флаг читается только карточкой
            // ленты (Feed), в сортировке списков не участвует — индексы v20 целы.
            'ALTER TABLE topics ADD COLUMN is_news INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE scheduled ADD COLUMN is_news INTEGER NOT NULL DEFAULT 0',
        ],
        24 => [
            // Advisory-локи удалены: взаимное исключение — flock (App\Core\Lock),
            // дроссели и отметки — meta/cron_jobs. Таблица не создаётся с миграции 1
            // (строка убрана); здесь она снимается у базы, уже стоявшей на v1…v23.
            // DROP IF EXISTS идемпотентен и для чистой установки — no-op.
            'DROP TABLE IF EXISTS locks',
        ],
        25 => [
            // Корзина вложений переезжает в БД: мягкое удаление — отметка deleted_at.
            // Строка остаётся и держит ссылку на блоб (Blobs::refs считает и корзинные),
            // каталог корзины и манифест больше не создаются. TTL — Post::gcTrash.
            'ALTER TABLE attachments ADD COLUMN deleted_at INTEGER NOT NULL DEFAULT 0',
            'CREATE INDEX IF NOT EXISTS idx_attachments_deleted ON attachments(deleted_at)',
        ],
        26 => [
            // Реакции: каталог и отметки. owner_id NULL — глобальный каталог
            // (админка), иначе личная реакция пользователя. hash — SHA-256 байтов
            // картинки: входит в имя файла (reactions/{id}-{hash16}.{ext}), в ETag
            // и в ?v= адреса, поэтому файл неизменяем, а кэш можно держать долго.
            // В attachment_blobs их класть
            // нельзя — Blobs::sweep удалил бы блобы без ссылок в attachments.
            // Внешние ключи — только у новых таблиц (у существующих их нет
            // намеренно, миграция 6): отметки снимаются каскадом при удалении
            // сообщения/темы/пользователя/реакции, модели Post/Topic/User не
            // меняются. Файлы личных реакций удалённого аккаунта дочистает
            // Reaction::gcFiles() (cron-группа «dedup», а не веб-запрос).
            'CREATE TABLE IF NOT EXISTS reactions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                owner_id INTEGER REFERENCES users(id) ON DELETE CASCADE,
                title TEXT NOT NULL,
                ext TEXT NOT NULL,
                size INTEGER NOT NULL DEFAULT 0,
                width INTEGER NOT NULL DEFAULT 0,
                height INTEGER NOT NULL DEFAULT 0,
                hash TEXT NOT NULL DEFAULT \'\',
                is_public INTEGER NOT NULL DEFAULT 1,
                is_visible INTEGER NOT NULL DEFAULT 1,
                position INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL DEFAULT 0
            )',
            'CREATE INDEX IF NOT EXISTS idx_reactions_owner ON reactions(owner_id, position, id)',
            // Третий запрос пикера: is_visible = 1 + owner_id <> ? + ORDER BY id DESC.
            // Без этого индекса SQLite сканировал весь каталог личных реакций и
            // сортировал его на КАЖДОЙ странице темы и ленты, включая гостевую.
            'CREATE INDEX IF NOT EXISTS idx_reactions_visible ON reactions(is_visible, id DESC, owner_id)',
            'CREATE TABLE IF NOT EXISTS post_reactions (
                topic_id INTEGER NOT NULL,
                post_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                reaction_id INTEGER NOT NULL REFERENCES reactions(id) ON DELETE CASCADE,
                created_at INTEGER NOT NULL,
                PRIMARY KEY (topic_id, post_id, user_id, reaction_id),
                FOREIGN KEY (topic_id, post_id) REFERENCES posts(topic_id, id) ON DELETE CASCADE
            )',
            'CREATE INDEX IF NOT EXISTS idx_pr_reaction ON post_reactions(reaction_id, topic_id)',
            'CREATE INDEX IF NOT EXISTS idx_pr_user ON post_reactions(user_id, topic_id)',
        ],
        27 => [
            // Отметки реакций переживают мягкое удаление сообщения: DELETE FROM
            // posts снимает их FK-каскадом, поэтому снапшот кладётся в строку
            // корзины рядом с телом и метаданными (как att_count для вложений).
            // Восстановление возвращает отметки, чьи автор и реакция ещё живы;
            // остальные пропускаются. Окончательная уборка корзины снимает
            // снапшот вместе со строкой — отдельный TTL не нужен.
            'ALTER TABLE trash_posts ADD COLUMN reactions TEXT NOT NULL DEFAULT \'[]\'',
        ],
        28 => [
            // Ярусные индексы списков (perf). Ведущие колонки — равенства
            // (section_id, is_pinned), затем ключ сортировки списка; hot_until
            // и last_post_id в хвосте делают индекс покрывающим для фильтра
            // горячести и для «есть сообщения». Порядок колонок важен: у
            // индексов v20 между is_pinned и last_post_at стоит hot_until,
            // поэтому сортировку по свежести они обслужить не могут.
            'CREATE INDEX IF NOT EXISTS idx_topics_feed_tier
                ON topics(is_pinned, last_post_at DESC, id DESC, hot_until, last_post_id)',
            'CREATE INDEX IF NOT EXISTS idx_topics_section_tier
                ON topics(section_id, is_pinned, last_post_at DESC, id DESC, hot_until, last_post_id)',
        ],
    ];

    public static function path(): string
    {
        return STORAGE_PATH . '/' . self::DB_FILE;
    }

    public static function pdo(): \PDO
    {
        if (self::$pdo !== null) return self::$pdo;

        $dir = STORAGE_PATH;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать каталог хранилища: ' . $dir);
        }

        $pdo = new \PDO('sqlite:' . self::path(), null, null, [
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout = ' . self::BUSY_TIMEOUT_MS);
        self::enableWal($pdo);
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA foreign_keys = ON');

        self::$pdo = $pdo;
        self::migrate($pdo);
        return $pdo;
    }

    /**
     * Конверсия в WAL берёт кратковременный эксклюзивный лок. Если несколько
     * процессов открыли свежую БД одновременно, возможен SQLITE_BUSY даже с
     * busy_timeout — повторяем с паузой, вместо того чтобы падать.
     */
    private static function enableWal(\PDO $pdo): void
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                $pdo->exec('PRAGMA journal_mode = WAL');
                return;
            } catch (\PDOException $e) {
                $busy = stripos($e->getMessage(), 'locked') !== false
                     || stripos($e->getMessage(), 'busy') !== false;
                if (!$busy || $attempt >= self::WAL_RETRIES) throw $e;
                usleep(self::WAL_RETRY_SLEEP);
            }
        }
    }

    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();

        if (self::$txDepth > 0) {
            $sp = 'sp' . self::$txDepth;
            $pdo->exec('SAVEPOINT ' . $sp);
            self::$txDepth++;
            try {
                $result = $fn();
                $pdo->exec('RELEASE SAVEPOINT ' . $sp);
                self::$txDepth--;
                return $result;
            } catch (\Throwable $e) {
                // Глубину снимаем до отката, чтобы счётчик не протёк, даже если
                // откат бросит вторично. Сам откат — безусловный: полагаться на
                // PDO::inTransaction() нельзя — драйвер не помечает транзакцию,
                // открытую через exec('SAVEPOINT'), и пропуск оставлял её открытой.
                self::$txDepth--;
                try {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . $sp);
                    $pdo->exec('RELEASE SAVEPOINT ' . $sp);
                } catch (\Throwable $e2) {
                    error_log('[Db] savepoint rollback: ' . $e2->getMessage());
                }
                throw $e;
            }
        }

        $pdo->exec('BEGIN IMMEDIATE');
        self::$txDepth = 1;
        try {
            $result = $fn();
            $pdo->exec('COMMIT');
            self::$txDepth = 0;
            return $result;
        } catch (\Throwable $e) {
            self::$txDepth = 0;
            // Откат безусловный: мы точно открыли транзакцию (см. $txDepth).
            // try/catch страхует от вторичной ошибки, если SQLite уже откатил
            // её сам (например, при SQLITE_FULL) — иначе она заместила бы
            // исходную причину падения.
            try {
                $pdo->exec('ROLLBACK');
            } catch (\Throwable $e2) {
                error_log('[Db] rollback: ' . $e2->getMessage());
            }
            throw $e;
        }
    }

    /**
     * Открыта ли write-транзакция. НЕ создаёт соединение: наблюдателю
     * блокировок (Lock) нужен ответ и там, где БД ещё не подключали.
     * Источник истины — собственный счётчик вложенности; на него можно
     * положиться, в отличие от PDO::inTransaction() при BEGIN через exec().
     */
    public static function inTransaction(): bool
    {
        if (self::$txDepth > 0) return true;
        return self::$pdo !== null && self::$pdo->inTransaction();
    }

    public static function run(string $sql, array $params = []): int
    {
        $t  = microtime(true);
        $st = self::statement($sql);
        $st->execute($params);
        $n = $st->rowCount();
        $st->closeCursor();
        self::track($t);
        return $n;
    }

    /** @return array<string, mixed>|null */
    public static function row(string $sql, array $params = []): ?array
    {
        $t  = microtime(true);
        $st = self::statement($sql);
        $st->execute($params);
        $row = $st->fetch();
        $st->closeCursor();
        self::track($t);
        return $row === false ? null : $row;
    }

    /** @return array<int, array<string, mixed>> */
    public static function rows(string $sql, array $params = []): array
    {
        $t  = microtime(true);
        $st = self::statement($sql);
        $st->execute($params);
        $rows = $st->fetchAll();
        $st->closeCursor();
        self::track($t);
        return $rows;
    }

    public static function scalar(string $sql, array $params = []): mixed
    {
        $t  = microtime(true);
        $st = self::statement($sql);
        $st->execute($params);
        $v = $st->fetchColumn();
        $st->closeCursor();
        self::track($t);
        return $v === false ? null : $v;
    }

    /**
     * Подготовленный запрос из кэша процесса. Разбор SQL и построение плана
     * делаются один раз на текст запроса, а не на каждый вызов: горячие пути
     * (лента, страница темы, шапка) повторяют одни и те же десятки запросов.
     * Кэш ограничен потолком; при переполнении снимается самая ранняя запись.
     */
    private static function statement(string $sql): \PDOStatement
    {
        if (isset(self::$stmts[$sql])) return self::$stmts[$sql];

        $st = self::pdo()->prepare($sql);
        if (count(self::$stmts) >= self::STMT_CACHE_MAX) {
            array_shift(self::$stmts);
        }
        return self::$stmts[$sql] = $st;
    }

    private static function track(float $startedAt): void
    {
        self::$queries++;
        self::$sqlMs += (microtime(true) - $startedAt) * 1000;
    }

    /** Счётчики запросов текущего процесса/запроса (наблюдаемость). */
    public static function stats(): array
    {
        return [
            'queries' => self::$queries,
            'sql_ms'  => self::$sqlMs,
            'cached'  => count(self::$stmts),
        ];
    }

    /**
     * Обновление статистики планировщика (ANALYZE по необходимости).
     * Дёшево на небольших изменениях; вызывать из cron, не из пользовательского запроса.
     */
    public static function optimize(): void
    {
        self::pdo()->exec('PRAGMA optimize');
    }

    public static function metaGet(string $key): ?string
    {
        $v = self::scalar('SELECT value FROM meta WHERE key = ?', [$key]);
        return $v === null ? null : (string)$v;
    }

    public static function metaSet(string $key, string $value): void
    {
        self::run(
            'INSERT INTO meta(key, value) VALUES(?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value',
            [$key, $value]
        );
    }

    /**
     * Ревизия сущности для ключей кэша (0 — сущность ещё не менялась).
     * Per-request мемо (F8): повторные чтения одной ревизии в пределах запроса
     * не ходят в БД. Бамп в том же процессе сбрасывает мемо ключа.
     */
    public static function version(string $key): int
    {
        if (isset(self::$versions[$key])) return self::$versions[$key];
        return self::$versions[$key] = (int)(self::scalar('SELECT rev FROM versions WHERE key = ?', [$key]) ?? 0);
    }

    /** Бамп ревизии; вызывать в одной транзакции с записью сущности. */
    public static function bumpVersion(string $key): void
    {
        self::run(
            'INSERT INTO versions(key, rev) VALUES(?, 1) ON CONFLICT(key) DO UPDATE SET rev = rev + 1',
            [$key]
        );
        // Запись в этом же процессе должна быть видна сразу (F8).
        unset(self::$versions[$key]);
    }

    public static function reset(): void
    {
        // Подготовленные запросы привязаны к соединению — вместе с ним и сбрасываем.
        self::$stmts = [];
        self::$pdo = null;
        self::$txDepth = 0;
        self::$queries = 0;
        self::$sqlMs = 0.0;
        self::$versions = [];
    }

    private static function migrate(\PDO $pdo): void
    {
        $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
        if ($v >= self::SCHEMA_VERSION) return;

        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
            for ($i = $v + 1; $i <= self::SCHEMA_VERSION; $i++) {
                foreach (self::MIGRATIONS[$i] ?? [] as $sql) {
                    $pdo->exec($sql);
                }
            }
            $pdo->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }
}