<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\ContentVersion;
use App\Core\Db;
use App\Core\Files;
use App\Core\Paginator;
use App\Core\RenderCache;

/**
 * Сообщения в таблице posts (этап 3C-2): метаданные и тело — одна строка.
 *
 * Файлы posts/topic_{id}.jsonl (метаданные), posts/bodies_{id}_{chunk}.jsonl
 * (тела), posts/meta_{id}.json (счётчик id) больше не создаются и не читаются.
 * Чанкование тел не нужно: страница читается одним запросом LIMIT/OFFSET, а
 * тело отдельного сообщения — точечным SELECT по PRIMARY KEY (topic_id, id).
 *
 * id остаётся per-topic (как в файловой схеме) и выдаётся счётчиком
 * topics.post_seq под BEGIN IMMEDIATE: счётчик не откатывается при удалении,
 * поэтому id удалённого сообщения не переиспользуется.
 *
 * Мягкое удаление обратимо: тело и снапшот метаданных — строка trash_posts
 * (этап 4B-1), TTL 7 дней считается по deleted_at. Бинарники вложений и их
 * манифест остаются файлами в trash/post_{t}_{p}/ — их убирает Files::gcTrash;
 * если каталог уже вычищен, восстановление невозможно (данные не воскресают
 * наполовину). Восстановление возвращает строку с тем же id, поэтому page()
 * ставит сообщение на своё место.
 *
 * Инвалидация кэшей: любая запись бампает versions('topic:{id}') и
 * ContentVersion в одной транзакции с изменением строки.
 *
 * v6 (perf): страница темы читается ОДНИМ запросом — метаданные + тело +
 * строка рендер-кэша (LEFT JOIN render_cache). Превью ленты прогревается
 * пакетно (primeExcerpts).
 *
 * v6.1 (perf): уборка корзины сообщений больше не обходит всю таблицу с
 * is_dir() на каждую строку. Просроченные записи берутся по индексу deleted_at,
 * реконсиляция с файловой частью идёт курсором по PRIMARY KEY; обе фазы под
 * общим бюджетом времени, курсор — в meta (как в Attachment::gc). Строка и её
 * каталог бинарников по-прежнему удаляются вместе.
 */
final class Post
{
    /**
     * Legacy: размер чанка файлового журнала тел (до этапа 3C-2).
     * Оставлен для импортёра старых данных и бенч-сидов.
     */
    public const BODY_CHUNK = 256;

    /** Срок хранения удалённого сообщения в корзине (7 дней). */
    private const TRASH_TTL = 604800;

    /** Курсор инкрементальной уборки корзины в таблице meta. */
    private const GC_CURSOR = 'gc_trash_posts_cursor';
    private const GC_BATCH  = 100;
    private const GC_BUDGET = 0.2;

    /** Колонки метаданных (без тела) — для списков и страниц. */
    private const COLS = 'topic_id, id, author_id, created_at, updated_at, updated_by';

    /** @var array<int, array> отсортированные метаданные по topicId (на запрос) */
    private static array $sorted = [];

    /** @var array<int, array<int, string>> тела: topicId => postId => body (на запрос) */
    private static array $bodyMap = [];

    public static function maxBody(): int
    {
        return Settings::posts()['max_length'];
    }

    /** Минимальный размер сообщения (0 — без минимума). */
    public static function minBody(): int
    {
        return Settings::posts()['min_length'];
    }

    /** Длина превью сообщения в ленте. */
    public static function excerptLength(): int
    {
        return Settings::posts()['excerpt_length'];
    }

    /** @return array{0:int,1:int} [мин, макс] длина заголовка темы из настроек */
    public static function titleLimits(): array
    {
        $s = Settings::posts();
        return [$s['title_min_length'], $s['title_max_length']];
    }

    /** Мьютекс темы: сериализует файловые части операции (корзина, вложения). */
    private static function lockPath(int $topicId): string { return 'topics/' . $topicId . '.json'; }

    private static function trashDir(int $topicId, int $postId): string { return 'trash/post_' . $topicId . '_' . $postId; }

    /** Сброс per-request мемоизации темы (метаданные + тела). */
    private static function forget(int $topicId): void
    {
        unset(self::$sorted[$topicId], self::$bodyMap[$topicId]);
    }

    /** Метаданные строки в прежнем формате (updated_* — только если была правка). */
    private static function meta(array $r): array
    {
        $row = [
            'id'         => (int)$r['id'],
            'topic_id'   => (int)$r['topic_id'],
            'author_id'  => (int)$r['author_id'],
            'created_at' => (int)$r['created_at'],
        ];
        if ((int)($r['updated_at'] ?? 0) > 0) {
            $row['updated_at'] = (int)$r['updated_at'];
            $row['updated_by'] = (int)($r['updated_by'] ?? 0);
        }
        return $row;
    }

    /** Тело сообщения; null — если сообщения нет (удалено/не создано). */
    public static function bodyGet(int $topicId, int $postId): ?string
    {
        if ($topicId <= 0 || $postId <= 0) return null;
        if (isset(self::$bodyMap[$topicId][$postId])) return self::$bodyMap[$topicId][$postId];

        $body = Db::scalar('SELECT body FROM posts WHERE topic_id = ? AND id = ?', [$topicId, $postId]);
        if ($body === null) return null;

        return self::$bodyMap[$topicId][$postId] = (string)$body;
    }

    /** @return array<int, array> метаданные всех сообщений темы по возрастанию id */
    public static function rows(int $topicId): array
    {
        if (isset(self::$sorted[$topicId])) return self::$sorted[$topicId];

        $rows = [];
        foreach (Db::rows('SELECT ' . self::COLS . ' FROM posts WHERE topic_id = ? ORDER BY id', [$topicId]) as $r) {
            $rows[] = self::meta($r);
        }
        return self::$sorted[$topicId] = $rows;
    }

    public static function page(int $topicId, int $page): array
    {
        $total  = self::count($topicId);
        $pages  = max(1, (int)ceil($total / Paginator::PER_PAGE));
        $page   = min(max(1, $page), $pages);
        $limit  = Paginator::PER_PAGE;
        $offset = ($page - 1) * Paginator::PER_PAGE;

        $items = [];
        foreach (Db::rows(
            'SELECT p.topic_id, p.id, p.author_id, p.created_at, p.updated_at, p.updated_by, p.body,
                    rc.body_hash, rc.html, rc.excerpt, rc.excerpt_limit
               FROM posts p
               LEFT JOIN render_cache rc ON rc.topic_id = p.topic_id AND rc.post_id = p.id
              WHERE p.topic_id = ?
              ORDER BY p.id LIMIT ' . $limit . ' OFFSET ' . $offset,
            [$topicId]
        ) as $r) {
            $postId = (int)$r['id'];
            $body   = (string)$r['body'];

            self::$bodyMap[$topicId][$postId] = $body;
            RenderCache::prime($topicId, $postId, self::cacheEntry($r));

            $row = self::meta($r);
            $row['html'] = RenderCache::render($topicId, $postId, $body);
            $items[] = $row;
        }
        RenderCache::flush($topicId);

        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * Прогрев тел и строк рендер-кэша для пар (тема, сообщение) одним запросом.
     * Используется лентой: 15 карточек → один запрос вместо тридцати.
     * Уже известные на этом запросе тела не перезаписываются.
     * @param array<int, array{0:int,1:int}> $pairs
     */
    public static function primeExcerpts(array $pairs): void
    {
        $where  = [];
        $params = [];
        $seen   = [];

        foreach ($pairs as $pair) {
            $topicId = (int)($pair[0] ?? 0);
            $postId  = (int)($pair[1] ?? 0);
            if ($topicId <= 0 || $postId <= 0) continue;

            $key = $topicId . ':' . $postId;
            if (isset($seen[$key])) continue;
            $seen[$key] = true;

            $where[]  = '(p.topic_id = ? AND p.id = ?)';
            $params[] = $topicId;
            $params[] = $postId;
        }
        if ($where === []) return;

        foreach (Db::rows(
            'SELECT p.topic_id, p.id, p.body, rc.body_hash, rc.html, rc.excerpt, rc.excerpt_limit
               FROM posts p
               LEFT JOIN render_cache rc ON rc.topic_id = p.topic_id AND rc.post_id = p.id
              WHERE ' . implode(' OR ', $where),
            $params
        ) as $r) {
            $topicId = (int)$r['topic_id'];
            $postId  = (int)$r['id'];

            if (!isset(self::$bodyMap[$topicId][$postId])) {
                self::$bodyMap[$topicId][$postId] = (string)$r['body'];
            }
            RenderCache::prime($topicId, $postId, self::cacheEntry($r));
        }
    }

    /** Строка LEFT JOIN render_cache → запись кэша (null — строки нет). */
    private static function cacheEntry(array $r): ?array
    {
        if (($r['body_hash'] ?? null) === null) return null;

        return [
            (string)$r['body_hash'],
            $r['html'] === null ? null : (string)$r['html'],
            $r['excerpt'] === null ? null : (string)$r['excerpt'],
            $r['excerpt_limit'] === null ? null : (int)$r['excerpt_limit'],
        ];
    }

    /** Страница сообщения: позиция в порядке id (COUNT вместо бинарного поиска). */
    public static function pageOf(int $topicId, int $postId): int
    {
        if (self::find($topicId, $postId) === null) return 1;
        $before = (int)(Db::scalar('SELECT COUNT(*) FROM posts WHERE topic_id = ? AND id < ?', [$topicId, $postId]) ?? 0);
        return intdiv($before, Paginator::PER_PAGE) + 1;
    }

    public static function pages(int $topicId): int
    {
        return max(1, (int)ceil(self::count($topicId) / Paginator::PER_PAGE));
    }

    public static function create(int $topicId, int $authorId, string $body): array
    {
        return Files::withLock(self::lockPath($topicId), static function () use ($topicId, $authorId, $body): array {
            $post = Db::tx(static function () use ($topicId, $authorId, $body): array {
                if (Topic::find($topicId) === null) {
                    throw new \RuntimeException('Тема не найдена: ' . $topicId);
                }

                // Счётчик темы: атомарно под BEGIN IMMEDIATE, без переиспользования id.
                Db::run('UPDATE topics SET post_seq = post_seq + 1 WHERE id = ?', [$topicId]);
                $id  = (int)Db::scalar('SELECT post_seq FROM topics WHERE id = ?', [$topicId]);
                $now = time();

                Db::run(
                    'INSERT INTO posts(topic_id, id, author_id, created_at, body) VALUES(?, ?, ?, ?, ?)',
                    [$topicId, $id, $authorId, $now, $body]
                );
                Db::bumpVersion('topic:' . $topicId);
                ContentVersion::bump();

                return ['id' => $id, 'topic_id' => $topicId, 'author_id' => $authorId, 'created_at' => $now];
            });

            self::forget($topicId);
            User::adjustCounters($authorId, 0, 1);
            Reads::mark($authorId, $topicId, (int)$post['id']);
            return $post;
        });
    }

    public static function find(int $topicId, int $postId): ?array
    {
        $r = Db::row('SELECT ' . self::COLS . ', body FROM posts WHERE topic_id = ? AND id = ?', [$topicId, $postId]);
        if ($r === null) return null;

        $row = self::meta($r);
        $row['body'] = (string)$r['body'];
        self::$bodyMap[$topicId][$postId] = $row['body'];
        return $row;
    }

    public static function rendered(int $topicId, int $postId): string
    {
        $html = RenderCache::render($topicId, $postId, self::bodyGet($topicId, $postId) ?? '');
        RenderCache::flush($topicId);
        return $html;
    }

    /**
     * Превью сообщения для ленты: ограниченный по длине HTML с форматированием.
     * $flush=false — сброс рендер-кэша делает вызывающий один раз на страницу
     * (Feed::forTopics → RenderCache::flushAll), а не на каждую карточку.
     */
    public static function excerpt(int $topicId, int $postId, ?int $limit = null, bool $flush = true): string
    {
        $limit ??= self::excerptLength();
        $html = RenderCache::excerpt($topicId, $postId, self::bodyGet($topicId, $postId) ?? '', $limit);
        if ($flush) RenderCache::flush($topicId);
        return $html;
    }

    public static function first(int $topicId): ?array
    {
        // Тело могло уже прийти со страницей/прогревом — повторно не читаем.
        $r = Db::row('SELECT ' . self::COLS . ' FROM posts WHERE topic_id = ? ORDER BY id LIMIT 1', [$topicId]);
        if ($r === null) return null;

        $row = self::meta($r);
        $row['body'] = self::bodyGet($topicId, (int)$row['id']) ?? '';
        $row['html'] = RenderCache::render($topicId, (int)$row['id'], $row['body']);
        RenderCache::flush($topicId);
        return $row;
    }

    public static function isFirst(int $topicId, int $postId): bool
    {
        $first = Db::scalar('SELECT id FROM posts WHERE topic_id = ? ORDER BY id LIMIT 1', [$topicId]);
        return $first !== null && (int)$first === $postId;
    }

    public static function updateBody(int $topicId, int $postId, int $editorId, string $body): ?array
    {
        return Files::withLock(self::lockPath($topicId), static function () use ($topicId, $postId, $editorId, $body): ?array {
            $post = Db::tx(static function () use ($topicId, $postId, $editorId, $body): ?array {
                $r = Db::row('SELECT ' . self::COLS . ' FROM posts WHERE topic_id = ? AND id = ?', [$topicId, $postId]);
                if ($r === null) return null;

                $now = time();
                Db::run(
                    'UPDATE posts SET body = ?, updated_at = ?, updated_by = ? WHERE topic_id = ? AND id = ?',
                    [$body, $now, $editorId, $topicId, $postId]
                );
                Db::bumpVersion('topic:' . $topicId);
                ContentVersion::bump();

                $row = self::meta($r);
                $row['updated_at'] = $now;
                $row['updated_by'] = $editorId;
                return $row;
            });

            if ($post === null) return null;
            self::forget($topicId);
            // Превью в списке раздела/ленты берётся из тела — обновляем ревизии.
            Topic::touchIndex($topicId);
            return $post;
        });
    }

    /**
     * Мягкое удаление: тело и метаданные уезжают в корзину (строка trash_posts),
     * живая строка убирается. Окончательно вычищается по TTL (7 дней) при
     * листинге корзины; бинарники вложений — Files::gcTrash.
     * Восстановление — self::restore().
     */
    public static function delete(int $topicId, int $postId, ?array &$forgottenReports = null): bool
    {
        return Files::withLock(self::lockPath($topicId), static function () use ($topicId, $postId, &$forgottenReports): bool {
            $r = Db::row('SELECT ' . self::COLS . ' FROM posts WHERE topic_id = ? AND id = ?', [$topicId, $postId]);
            if ($r === null) return false;
            $row = self::meta($r);

            self::moveToTrash($topicId, $postId, $row);

            Db::tx(static function () use ($topicId, $postId): void {
                Db::run('DELETE FROM posts WHERE topic_id = ? AND id = ?', [$topicId, $postId]);
                Db::bumpVersion('topic:' . $topicId);
                ContentVersion::bump();
            });
            self::forget($topicId);

            $forgottenReports = Report::forgetForPost($topicId, $postId);
            User::adjustCounters((int)$row['author_id'], 0, -1);
            return true;
        });
    }

    public static function deleteMany(int $topicId, array $postIds, int $authorId, ?array &$forgottenReports = null): int
    {
        $ids = array_values(array_unique(array_map('intval', $postIds)));
        if ($ids === []) return 0;

        return Files::withLock(self::lockPath($topicId), static function () use ($topicId, $ids, $authorId, &$forgottenReports): int {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $rows = Db::rows(
                'SELECT ' . self::COLS . " FROM posts WHERE topic_id = ? AND author_id = ? AND id IN ({$in}) ORDER BY id",
                array_merge([$topicId, $authorId], $ids)
            );
            if ($rows === []) return 0;

            $existing = [];
            foreach ($rows as $r) {
                $row = self::meta($r);
                $existing[(int)$row['id']] = $row;
                self::moveToTrash($topicId, (int)$row['id'], $row);
            }

            Db::tx(static function () use ($topicId, $existing): void {
                foreach (array_keys($existing) as $id) {
                    Db::run('DELETE FROM posts WHERE topic_id = ? AND id = ?', [$topicId, $id]);
                }
                Db::bumpVersion('topic:' . $topicId);
                ContentVersion::bump();
            });
            self::forget($topicId);

            $forgottenReports = Report::forgetForPostBatch($topicId, array_keys($existing));
            User::adjustCounters($authorId, 0, -count($existing));
            return count($existing);
        });
    }

    /**
     * Восстановление сообщения из корзины: возвращает тело и метаданные в
     * таблицу с тем же id, счётчики автора. null — если тема удалена, сообщение
     * уже живо, записи корзины нет, срок истёк или бинарники вложений вычищены.
     */
    public static function restore(int $topicId, int $postId): ?array
    {
        return Files::withLock(self::lockPath($topicId), static function () use ($topicId, $postId): ?array {
            if (Topic::find($topicId) === null) return null;
            if (Db::scalar('SELECT id FROM posts WHERE topic_id = ? AND id = ?', [$topicId, $postId]) !== null) {
                return null; // уже живо
            }

            $t = Db::row('SELECT * FROM trash_posts WHERE topic_id = ? AND post_id = ?', [$topicId, $postId]);
            if ($t === null) return null;

            $rel = self::trashDir($topicId, $postId);
            if ((int)$t['deleted_at'] < time() - self::TRASH_TTL) {
                self::dropTrashRow($topicId, $postId, $rel);
                return null;
            }
            // Вложения были, а каталог уже вычищен планировщиком — воскресить
            // сообщение без его файлов нельзя (как и в файловой схеме).
            if ((int)$t['att_count'] > 0 && !is_dir(STORAGE_PATH . '/' . $rel . '/attachments')) {
                return null;
            }

            $row = json_decode((string)$t['row'], true);
            if (!is_array($row) || (int)($row['id'] ?? 0) !== $postId) return null;
            $body = (string)$t['body'];

            Db::tx(static function () use ($topicId, $postId, $row, $body): void {
                Db::run(
                    'INSERT OR IGNORE INTO posts(topic_id, id, author_id, created_at, updated_at, updated_by, body)
                     VALUES(?, ?, ?, ?, ?, ?, ?)',
                    [
                        $topicId, $postId, (int)($row['author_id'] ?? 0), (int)($row['created_at'] ?? time()),
                        (int)($row['updated_at'] ?? 0), (int)($row['updated_by'] ?? 0), $body,
                    ]
                );
                // Счётчик не должен отстать от восстановленного id.
                Db::run('UPDATE topics SET post_seq = MAX(post_seq, ?) WHERE id = ?', [$postId, $topicId]);
                Db::run('DELETE FROM trash_posts WHERE topic_id = ? AND post_id = ?', [$topicId, $postId]);
                Db::bumpVersion('topic:' . $topicId);
                ContentVersion::bump();
            });

            // Вложения возвращаются из корзины до удаления её каталога.
            Attachment::restoreFromTrash($rel, $topicId, $postId);
            Files::deleteDir($rel);
            self::forget($topicId);
            User::adjustCounters((int)$row['author_id'], 0, 1);
            return $row;
        });
    }

    /** @return array<int, array> записи корзины сообщений, свежие сверху */
    public static function trashed(): array
    {
        self::gcTrash();

        $out = [];
        foreach (Db::rows('SELECT * FROM trash_posts ORDER BY deleted_at DESC, topic_id ASC, post_id ASC') as $r) {
            $row = json_decode((string)$r['row'], true);
            $out[] = [
                'row'         => is_array($row) ? $row : [],
                'topic_id'    => (int)$r['topic_id'],
                'post_id'     => (int)$r['post_id'],
                'topic_title' => (string)$r['topic_title'],
                'author_name' => (string)$r['author_name'],
                'deleted_at'  => (int)$r['deleted_at'],
                'actor_id'    => (int)$r['actor_id'],
                'actor_name'  => (string)$r['actor_name'],
                'excerpt'     => (string)$r['excerpt'],
            ];
        }
        return $out;
    }

    /**
     * Уборка корзины: TTL (7 дней от deleted_at) и реконсиляция с файловой
     * частью (каталог бинарников уже вычищен Files::gcTrash → строка тоже уходит).
     * Вызывается при листинге корзины (страница модерации).
     *
     * Инкрементально, с бюджетом времени:
     *  1) просроченные записи — по индексу deleted_at, пачками;
     *  2) реконсиляция — курсором по PRIMARY KEY (topic_id, post_id), курсор в meta.
     * Полный обход таблицы с is_dir() на каждую строку больше не выполняется:
     * на большой корзине листинг не должен ждать файловую систему.
     */
    private static function gcTrash(): void
    {
        $cutoff   = time() - self::TRASH_TTL;
        $deadline = microtime(true) + self::GC_BUDGET;

        // 1) Просроченные: индекс по deleted_at, строка и каталог удаляются вместе.
        while (microtime(true) < $deadline) {
            $expired = Db::rows(
                'SELECT topic_id, post_id FROM trash_posts WHERE deleted_at < ?
                  ORDER BY deleted_at LIMIT ' . self::GC_BATCH,
                [$cutoff]
            );
            if ($expired === []) break;

            foreach ($expired as $r) {
                $topicId = (int)$r['topic_id'];
                $postId  = (int)$r['post_id'];
                self::dropTrashRow($topicId, $postId, self::trashDir($topicId, $postId));
                if (microtime(true) >= $deadline) break 2;
            }
        }

        // 2) Реконсиляция с файловой частью: курсор по PK, возобновляемо.
        $parts     = explode(':', (string)(Db::metaGet(self::GC_CURSOR) ?? '0:0'));
        $lastTopic = (int)($parts[0] ?? 0);
        $lastPost  = (int)($parts[1] ?? 0);
        $done      = true;

        while (microtime(true) < $deadline) {
            $rows = Db::rows(
                'SELECT topic_id, post_id, att_count FROM trash_posts
                  WHERE topic_id > ? OR (topic_id = ? AND post_id > ?)
                  ORDER BY topic_id, post_id LIMIT ' . self::GC_BATCH,
                [$lastTopic, $lastTopic, $lastPost]
            );
            if ($rows === []) break;

            foreach ($rows as $r) {
                $topicId   = (int)$r['topic_id'];
                $postId    = (int)$r['post_id'];
                $lastTopic = $topicId;
                $lastPost  = $postId;

                $rel = self::trashDir($topicId, $postId);
                if ((int)$r['att_count'] > 0 && !is_dir(STORAGE_PATH . '/' . $rel . '/attachments')) {
                    self::dropTrashRow($topicId, $postId, $rel);
                }
                if (microtime(true) >= $deadline) { $done = false; break 2; }
            }
        }
        if (microtime(true) >= $deadline) $done = false;

        if ($done) {
            Db::run('DELETE FROM meta WHERE key = ?', [self::GC_CURSOR]);
        } else {
            Db::metaSet(self::GC_CURSOR, $lastTopic . ':' . $lastPost);
        }
    }

    /** Снять запись корзины и её файловый каталог (бинарники вложений). */
    private static function dropTrashRow(int $topicId, int $postId, string $rel): void
    {
        Db::run('DELETE FROM trash_posts WHERE topic_id = ? AND post_id = ?', [$topicId, $postId]);
        Files::deleteDir($rel);
    }

    /** Перенос тела в корзину + снапшот метаданных для восстановления и UI. */
    private static function moveToTrash(int $topicId, int $postId, array $row): void
    {
        $rel  = self::trashDir($topicId, $postId);
        $body = self::bodyGet($topicId, $postId) ?? '';

        [$actorId, $actorName] = ModerationLog::actor();
        $topic  = Topic::find($topicId);
        $author = User::find((int)$row['author_id']);
        $attCount = count(Attachment::forPost($topicId, $postId));

        Db::run(
            'INSERT OR REPLACE INTO trash_posts(topic_id, post_id, row, body, topic_title, author_name,
                    excerpt, deleted_at, actor_id, actor_name, att_count)
             VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $topicId, $postId,
                json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $body,
                (string)($topic['title'] ?? ''),
                (string)($author['username'] ?? ''),
                mb_substr($body, 0, 200),
                time(), $actorId, $actorName, $attCount,
            ]
        );

        // Вложения уезжают в корзину вместе с сообщением (бинарники + манифест).
        // Окончательная уборка gcTrash удалит каталог вместе с файлами.
        Attachment::moveToTrash($topicId, $postId, $rel);
    }

    public static function count(int $topicId): int
    {
        return (int)(Db::scalar('SELECT COUNT(*) FROM posts WHERE topic_id = ?', [$topicId]) ?? 0);
    }
}