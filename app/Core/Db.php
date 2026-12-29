<?php
declare(strict_types=1);

namespace App\Core;

/**
 * SQLite-шлюз (PDO). Один коннект на процесс; ленивое подключение.
 * Схема версионируется PRAGMA user_version; миграции идемпотентны под
 * BEGIN IMMEDIATE с повторной проверкой версии. Сама схема (версия и список
 * миграций) живёт в App\Core\Schema — здесь остаётся работа с базой;
 * SCHEMA_VERSION сохранён как ссылка на Schema::VERSION.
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
    /** Версия схемы — единый источник истины в Schema (список миграций там же). */
    public const SCHEMA_VERSION = Schema::VERSION;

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
        Schema::migrate($pdo);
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
}