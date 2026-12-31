<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\ContentVersion;
use App\Core\Db;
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
 * (этап 4B-1), TTL 7 дней считается по deleted_at. Вложения помечаются
 * deleted_at в своих строках и продолжают держать блобы (Blobs::refs считает
 * и корзинные ссылки), поэтому восстановление в пределах TTL всегда полно —
 * файловых проверок больше нет. Окончательная уборка (gcTrash) снимает строку
 * корзины вместе с помеченными вложениями и отпускает блобы. Восстановление
 * возвращает строку с тем же id, поэтому page() ставит сообщение на своё место.
 *
 * Отметки реакций (post_reactions, миграция 26) живут на внешних ключах:
 * DELETE FROM posts снимает их каскадом. Чтобы корзина оставалась обратимой и
 * для них, moveToTrash кладёт снапшот отметок в строку корзины
 * (trash_posts.reactions, миграция 27), а restore возвращает те, чьи автор и
 * реакция ещё живы. Это единственное место, где модель сообщения знает о
 * реакциях: каскад сам по себе обратимости не даёт.
 *
 * Корзинная механика (этап E.2) вынесена в PostTrash: снапшот при мягком
 * удалении, листинг, TTL-уборка с курсором и возврат отметок реакций.
 * Post хранит линейные точки delete/deleteMany/restore и per-request мемо;
 * публичный API прежний — trashed()/gcTrash() остались тонкими обёртками.
 *
 * Инвалидация кэшей: любая запись бампает versions('topic:{id}') и
 * ContentVersion в одной транзакции с изменением строки.
 *
 * v6 (perf): страница темы читается ОДНИМ запросом — метаданные + тело +
 * строка рендер-кэша (LEFT JOIN render_cache). Превью ленты прогревается
 * пакетно (primeExcerpts).
 *
 * v6.1 (perf): уборка корзины сообщений инкрементальная. Просроченные записи
 * берутся по индексу deleted_at, реконсиляция (запись без живой темы) идёт
 * курсором по PRIMARY KEY; обе фазы под общим бюджетом времени, курсор — в
 * meta. gcTrash возвращает число убранных записей — метрика purged планировщика.
 *
 * v7: мьютекс темы снят со ВСЕХ операций сообщения — файловых частей больше
 * нет (корзина вложений в БД). create/updateBody/delete/deleteMany/restore —
 * чистые транзакции: счётчик post_seq атомарен под BEGIN IMMEDIATE, а
 * параллельные delete/restore сериализуются линейной точкой (DELETE … +
 * SELECT changes()): ровно один вызов получает 1 и двигает счётчики. Файловый
 * замок поверх них плодил сайдкар на каждую тему и давал in_tx под чужой
 * транзакцией (Installer::seed → Post::create).
 */
final class Post
{
    /**
     * Legacy: размер чанка файлового журнала тел (до этапа 3C-2).
     * Оставлен для импортёра старых данных и бенч-сидов.
     */
    public const BODY_CHUNK = 256;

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
    }

    /**
     * Мягкое удаление: тело и метаданные уезжают в корзину (строка trash_posts),
     * живая строка убирается, вложения помечаются deleted_at, отметки реакций
     * снапшотятся в строку корзины (иначе FK-каскад унёс бы их безвозвратно).
     * Окончательно вычищается по TTL (7 дней) уборкой gcTrash (листинг корзины
     * и cron). Восстановление — self::restore().
     */
    public static function delete(int $topicId, int $postId, ?array &$forgottenReports = null): bool
    {
        $r = Db::row('SELECT ' . self::COLS . ' FROM posts WHERE topic_id = ? AND id = ?', [$topicId, $postId]);
        if ($r === null) return false;
        $row = self::meta($r);

        // Мьютекс темы снят: файловых частей больше нет. Линейная точка —
        // DELETE posts + changes(): ровно один параллельный вызов получит 1.
        // moveToTrash идёт первым, пока пост жив (тело читается из posts).
        $won = Db::tx(static function () use ($topicId, $postId, $row): bool {
            PostTrash::moveToTrash($topicId, $postId, $row);
            Db::run('DELETE FROM posts WHERE topic_id = ? AND id = ?', [$topicId, $postId]);
            if ((int)(Db::scalar('SELECT changes()') ?? 0) === 0) return false;
            Db::bumpVersion('topic:' . $topicId);
            ContentVersion::bump();
            return true;
        });
        if (!$won) return false;

        self::forget($topicId);
        $forgottenReports = Report::forgetForPost($topicId, $postId);
        User::adjustCounters((int)$row['author_id'], 0, -1);
        return true;
    }

    public static function deleteMany(int $topicId, array $postIds, int $authorId, ?array &$forgottenReports = null): int
    {
        $ids = array_values(array_unique(array_map('intval', $postIds)));
        if ($ids === []) return 0;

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
        }

        $deleted = Db::tx(static function () use ($topicId, $existing): int {
            $n = 0;
            foreach ($existing as $id => $row) {
                PostTrash::moveToTrash($topicId, $id, $row);
                Db::run('DELETE FROM posts WHERE topic_id = ? AND id = ?', [$topicId, $id]);
                if ((int)(Db::scalar('SELECT changes()') ?? 0) > 0) $n++;
            }
            if ($n > 0) {
                Db::bumpVersion('topic:' . $topicId);
                ContentVersion::bump();
            }
            return $n;
        });
        if ($deleted === 0) return 0;

        self::forget($topicId);
        $forgottenReports = Report::forgetForPostBatch($topicId, array_keys($existing));
        User::adjustCounters($authorId, 0, -$deleted);
        return $deleted;
    }

    /**
     * Восстановление сообщения из корзины: тело и метаданные возвращаются с тем
     * же id, вложения — снятием отметки deleted_at, отметки реакций — из
     * снапшота строки корзины (пропуская тех, чьи автор или реакция удалены за
     * время хранения). null — если тема удалена, сообщение уже живо, записи
     * корзины нет или срок истёк. Файловых проверок больше нет: блоб жив, пока
     * жива корзинная ссылка.
     */
    public static function restore(int $topicId, int $postId): ?array
    {
        if (Topic::find($topicId) === null) return null;
        if (Db::scalar('SELECT id FROM posts WHERE topic_id = ? AND id = ?', [$topicId, $postId]) !== null) {
            return null; // уже живо
        }
        $t = Db::row('SELECT * FROM trash_posts WHERE topic_id = ? AND post_id = ?', [$topicId, $postId]);
        if ($t === null) return null;

        if ((int)$t['deleted_at'] < time() - PostTrash::TRASH_TTL) {
            PostTrash::dropTrashRow($topicId, $postId);
            return null;
        }

        $row = json_decode((string)$t['row'], true);
        if (!is_array($row) || (int)($row['id'] ?? 0) !== $postId) return null;
        $body = (string)$t['body'];
        $marks = json_decode((string)($t['reactions'] ?? '[]'), true);
        if (!is_array($marks)) $marks = [];

        // Линейная точка — снятие записи корзины: ровно один вызов восстановит.
        $ok = Db::tx(static function () use ($topicId, $postId, $row, $body, $marks): bool {
            Db::run('DELETE FROM trash_posts WHERE topic_id = ? AND post_id = ?', [$topicId, $postId]);
            if ((int)(Db::scalar('SELECT changes()') ?? 0) === 0) return false;
            Db::run(
                'INSERT OR IGNORE INTO posts(topic_id, id, author_id, created_at, updated_at, updated_by, body)
                 VALUES(?, ?, ?, ?, ?, ?, ?)',
                [
                    $topicId, $postId, (int)($row['author_id'] ?? 0), (int)($row['created_at'] ?? time()),
                    (int)($row['updated_at'] ?? 0), (int)($row['updated_by'] ?? 0), $body,
                ]
            );
            Db::run('UPDATE topics SET post_seq = MAX(post_seq, ?) WHERE id = ?', [$postId, $topicId]);
            Attachment::restoreFromTrash($topicId, $postId);
            PostTrash::restoreMarks($topicId, $postId, $marks);
            // Восстановление поднимает last_post_id темы, не сдвигая её
            // last_post_at вперёд (refreshAfterDelete берёт отметку самого
            // сообщения). Тема может стать непрочитанной «в прошлом»,
            // поэтому подсказки пола прочитанного сбрасываются у всех.
            Reads::forgetScanFloors();
            Db::bumpVersion('topic:' . $topicId);
            ContentVersion::bump();
            return true;
        });
        if (!$ok) return null;

        self::forget($topicId);
        User::adjustCounters((int)$row['author_id'], 0, 1);
        return $row;
    }

    /** @return array<int, array> записи корзины сообщений, свежие сверху — см. PostTrash::trashed(). */
    public static function trashed(): array
    {
        return PostTrash::trashed();
    }

    /** TTL-уборка корзины сообщений (метрика purged планировщика) — см. PostTrash::gcTrash(). */
    public static function gcTrash(?float $budget = null): int
    {
        return PostTrash::gcTrash($budget);
    }

    public static function count(int $topicId): int
    {
        return (int)(Db::scalar('SELECT COUNT(*) FROM posts WHERE topic_id = ?', [$topicId]) ?? 0);
    }
}