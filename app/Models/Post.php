<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;
use App\Core\Markdown;
use App\Core\Paginator;
use App\Core\RenderCache;

/**
 * Сообщения: append-only журнал метаданных + append-only журнал тел.
 *
 * Тела хранятся в журналах posts/bodies_{topicId}_{chunk}.jsonl ({id, body};
 * tombstone {id, deleted:true}) — чанк по BODY_CHUNK сообщений на файл. Это
 * убирает раздувание ФС (каждый мелкий .md занимал целый блок) и ограничивает
 * чтение: страница из PER_PAGE сообщений задевает максимум два чанка, а не
 * весь журнал горячей темы. Семантика журнала (last-wins по id, tombstone,
 * авто-компакция) — общая с метаданными.
 *
 * Legacy: единый журнал posts/bodies_{topicId}.jsonl (до чанкования)
 * прозрачно разбивается на чанки при первом обращении (ensureChunked).
 *
 * v3: мемоизация отсортированных rows().
 * v6: удаление — мягкое: тело уезжает в trash/post_{topic}_{post}/ (7 дней),
 * восстановление возвращает его в журнал. page() сортирует по id (кэш на
 * версию журнала), поэтому восстановленное сообщение встаёт на своё место.
 * v7: rows() кэшируется между запросами (logSorted); pageOf/find — бинарный
 * поиск по отсортированным id; excerpt — через RenderCache (кэш превью ленты).
 * v8: листинг корзины — через append-only индекс trash/post_index.jsonl
 * (без glob по каталогам); ленивая миграция и реконсиляция с gcTrash.
 */
final class Post
{
    public const MAX_BODY = 20000;

    /** Сообщений в одном чанке журнала тел. >= PER_PAGE: страница задевает ≤ 2 чанков. */
    public const BODY_CHUNK = 256;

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

    /** @var array<int, array> отсортированные строки по topicId (на запрос) */
    private static array $sorted = [];

    /** @var array<int, array<int, array<int, string>>> тела: topicId => chunk => postId => body (на запрос) */
    private static array $bodyMap = [];

    private static function log(int $topicId): string { return 'posts/topic_' . $topicId; }
    private static function meta(int $topicId): string { return 'posts/meta_' . $topicId; }
    private static function legacyBodies(int $topicId): string { return 'posts/bodies_' . $topicId; }
    private static function chunkOf(int $postId): int { return intdiv(max(1, $postId) - 1, self::BODY_CHUNK); }
    private static function bodiesChunk(int $topicId, int $chunk): string { return 'posts/bodies_' . $topicId . '_' . $chunk; }
    private static function trashDir(int $topicId, int $postId): string { return 'trash/post_' . $topicId . '_' . $postId; }

    /** Append-only индекс корзины сообщений (листинг без glob по каталогам). */
    private const TRASH_INDEX = 'trash/post_index';
    private static function trashKey(int $topicId, int $postId): int { return ($topicId << 32) | $postId; }

    /** Сброс per-request мемоизации темы (метаданные + тела). */
    private static function forget(int $topicId): void
    {
        unset(self::$sorted[$topicId], self::$bodyMap[$topicId]);
    }

    /**
     * Legacy-журнал тел (до чанкования) прозрачно разбивается на чанки при
     * первом обращении. Идемпотентно: после переноса legacy-файла нет, и
     * проверка сводится к одному is_file. Блокировка темы реентерабельна.
     */
    private static function ensureChunked(int $topicId): void
    {
        $legacy = STORAGE_PATH . '/posts/bodies_' . $topicId . '.jsonl';
        if (!is_file($legacy)) return;

        FileDB::withLock('topics/' . $topicId . '.json', function () use ($topicId, $legacy): void {
            if (!is_file($legacy)) return; // уже разбит другим запросом
            $byChunk = [];
            foreach (FileDB::logRead(self::legacyBodies($topicId)) as $row) {
                $byChunk[self::chunkOf((int)$row['id'])][] = $row;
            }
            foreach ($byChunk as $chunk => $rows) {
                foreach ($rows as $row) {
                    FileDB::logAppend(self::bodiesChunk($topicId, $chunk), $row);
                }
            }
            FileDB::logDelete(self::legacyBodies($topicId));
            unset(self::$bodyMap[$topicId]);
        });
    }

    /**
     * Тело сообщения из журнала; null — если сообщения нет (tombstone/не создано).
     * Читается только чанк, содержащий postId (мемоизация на запрос).
     */
    public static function bodyGet(int $topicId, int $postId): ?string
    {
        self::ensureChunked($topicId);
        $chunk = self::chunkOf($postId);
        if (!isset(self::$bodyMap[$topicId][$chunk])) {
            $map = [];
            foreach (FileDB::logRead(self::bodiesChunk($topicId, $chunk)) as $row) {
                $map[(int)$row['id']] = (string)($row['body'] ?? '');
            }
            self::$bodyMap[$topicId][$chunk] = $map;
        }
        return self::$bodyMap[$topicId][$chunk][$postId] ?? null;
    }

    public static function rows(int $topicId): array
    {
        if (isset(self::$sorted[$topicId])) return self::$sorted[$topicId];
        // logSorted кэширует отсортированный журнал между запросами (версия файла):
        // usort не на каждый запрос авторизованного (landing/pageOf/find/first).
        $rows = FileDB::logSorted(
            self::log($topicId),
            static fn (array $a, array $b): int => (int)$a['id'] <=> (int)$b['id'],
            'post'
        );
        return self::$sorted[$topicId] = $rows;
    }

    public static function page(int $topicId, int $page): array
    {
        // Сортируем по id: восстановление дописывает строку в конец журнала,
        // и без сортировки восстановленное сообщение встало бы последним.
        // logSorted кэширует результат на версию журнала — usort не на каждый запрос.
        $result = FileDB::logSlice(
            self::log($topicId),
            $page,
            Paginator::PER_PAGE,
            static fn (array $a, array $b): int => (int)$a['id'] <=> (int)$b['id'],
            'post'
        );

        foreach ($result['items'] as &$row) {
            $row['html'] = RenderCache::render($topicId, (int)$row['id'], self::bodyGet($topicId, (int)$row['id']) ?? '');
        }
        unset($row);
        RenderCache::flush($topicId);

        return $result;
    }

    public static function pageOf(int $topicId, int $postId): int
    {
        $rows = self::rows($topicId);
        $lo = 0;
        $hi = count($rows) - 1;
        while ($lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            $id = (int)$rows[$mid]['id'];
            if ($id === $postId) return intdiv($mid, Paginator::PER_PAGE) + 1;
            if ($id < $postId) $lo = $mid + 1; else $hi = $mid - 1;
        }
        return 1;
    }

    public static function pages(int $topicId): int
    {
        return max(1, (int)ceil(self::count($topicId) / Paginator::PER_PAGE));
    }

    public static function create(int $topicId, int $authorId, string $body): array
    {
        return FileDB::withLock('topics/' . $topicId . '.json', function () use ($topicId, $authorId, $body): array {
            self::ensureChunked($topicId);
            if (Topic::find($topicId) === null) {
                throw new \RuntimeException('Тема не найдена: ' . $topicId);
            }

            $id = FileDB::mutate(self::meta($topicId), function (array &$meta): int {
                $meta['next_id'] = (int)($meta['next_id'] ?? 0) + 1;
                return (int)$meta['next_id'];
            });

            $post = ['id' => $id, 'topic_id' => $topicId, 'author_id' => $authorId, 'created_at' => time()];

            FileDB::logAppend(self::bodiesChunk($topicId, self::chunkOf($id)), ['id' => $id, 'body' => $body]);
            FileDB::logAppend(self::log($topicId), $post);
            self::forget($topicId);

            User::adjustCounters($authorId, 0, 1);
            Reads::mark($authorId, $topicId, $id);
            return $post;
        });
    }

    public static function find(int $topicId, int $postId): ?array
    {
        $rows = self::rows($topicId);
        $lo = 0;
        $hi = count($rows) - 1;
        while ($lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            $id = (int)$rows[$mid]['id'];
            if ($id === $postId) {
                $row = $rows[$mid];
                $row['body'] = self::bodyGet($topicId, $postId) ?? '';
                return $row;
            }
            if ($id < $postId) $lo = $mid + 1; else $hi = $mid - 1;
        }
        return null;
    }

    public static function rendered(int $topicId, int $postId): string
    {
        $html = RenderCache::render($topicId, $postId, self::bodyGet($topicId, $postId) ?? '');
        RenderCache::flush($topicId);
        return $html;
    }

    /** Превью сообщения для ленты: ограниченный по длине HTML с форматированием. */
    public static function excerpt(int $topicId, int $postId, ?int $limit = null): string
    {
        $limit ??= self::excerptLength();
        $html = RenderCache::excerpt($topicId, $postId, self::bodyGet($topicId, $postId) ?? '', $limit);
        RenderCache::flush($topicId);
        return $html;
    }

    public static function first(int $topicId): ?array
    {
        $rows = self::rows($topicId);
        if ($rows === []) return null;

        $row = $rows[0];
        $id  = (int)$row['id'];
        $row['body'] = self::bodyGet($topicId, $id) ?? '';
        $row['html'] = RenderCache::render($topicId, $id, $row['body']);
        RenderCache::flush($topicId);

        return $row;
    }

    public static function isFirst(int $topicId, int $postId): bool
    {
        $rows = self::rows($topicId);
        return $rows !== [] && (int)$rows[0]['id'] === $postId;
    }

    public static function updateBody(int $topicId, int $postId, int $editorId, string $body): ?array
    {
        return FileDB::withLock('topics/' . $topicId . '.json', function () use ($topicId, $postId, $editorId, $body): ?array {
            self::ensureChunked($topicId);
            $post = self::find($topicId, $postId);
            if (!$post) return null;

            unset($post['body']);
            $post['updated_at'] = time();
            $post['updated_by'] = $editorId;

            FileDB::logAppend(self::bodiesChunk($topicId, self::chunkOf($postId)), ['id' => $postId, 'body' => $body]);
            FileDB::logAppend(self::log($topicId), $post);
            self::forget($topicId);
            // Превью в списке раздела/ленты берётся из тела — обновляем индекс.
            Topic::touchIndex($topicId);
            return $post;
        });
    }

    /**
     * Мягкое удаление: тело и метаданные уезжают в корзину (trash/post_{t}_{p}/),
     * в журналах остаются tombstone. Окончательно вычищает FileDB::gcTrash через
     * 7 дней. Восстановление — self::restore().
     */
    public static function delete(int $topicId, int $postId, ?array &$forgottenReports = null): bool
    {
        return FileDB::withLock('topics/' . $topicId . '.json', function () use ($topicId, $postId, &$forgottenReports): bool {
            self::ensureChunked($topicId);
            $row = null;
            foreach (self::rows($topicId) as $r) {
                if ((int)$r['id'] === $postId) { $row = $r; break; }
            }
            if ($row === null) return false;

            self::moveToTrash($topicId, $postId, $row);
            FileDB::logAppend(self::bodiesChunk($topicId, self::chunkOf($postId)), ['id' => $postId, 'deleted' => true]);
            FileDB::logAppend(self::log($topicId), ['id' => $postId, 'deleted' => true]);
            self::forget($topicId);
            $forgottenReports = Report::forgetForPost($topicId, $postId);
            User::adjustCounters((int)$row['author_id'], 0, -1);
            return true;
        });
    }

    public static function deleteMany(int $topicId, array $postIds, int $authorId, ?array &$forgottenReports = null): int
    {
        $set = array_flip(array_map('intval', $postIds));
        if ($set === []) return 0;

        return FileDB::withLock('topics/' . $topicId . '.json', function () use ($topicId, $set, $authorId, &$forgottenReports): int {
            self::ensureChunked($topicId);
            $existing = [];
            foreach (self::rows($topicId) as $row) {
                $id = (int)$row['id'];
                if (isset($set[$id]) && (int)$row['author_id'] === $authorId) {
                    $existing[$id] = $row;
                }
            }
            if ($existing === []) return 0;

            foreach ($existing as $id => $row) {
                self::moveToTrash($topicId, $id, $row);
                FileDB::logAppend(self::bodiesChunk($topicId, self::chunkOf($id)), ['id' => $id, 'deleted' => true]);
                FileDB::logAppend(self::log($topicId), ['id' => $id, 'deleted' => true]);
            }
            self::forget($topicId);

            $forgottenReports = Report::forgetForPostBatch($topicId, array_keys($existing));
            User::adjustCounters($authorId, 0, -count($existing));
            return count($existing);
        });
    }

    /**
     * Восстановление сообщения из корзины: возвращает тело и строку журнала
     * (снимает tombstone повторной записью), счётчики автора. null — если тема
     * удалена, сообщение уже живо или запись корзины отсутствует/истекла.
     */
    public static function restore(int $topicId, int $postId): ?array
    {
        return FileDB::withLock('topics/' . $topicId . '.json', function () use ($topicId, $postId): ?array {
            self::ensureChunked($topicId);
            if (Topic::find($topicId) === null) return null;
            foreach (self::rows($topicId) as $r) {
                if ((int)$r['id'] === $postId) return null; // уже живо
            }

            $rel = self::trashDir($topicId, $postId);
            $metaRaw = FileDB::get($rel . '/meta.json');
            if ($metaRaw === null) return null;
            $meta = json_decode($metaRaw, true);
            $row = is_array($meta['row'] ?? null) ? $meta['row'] : null;
            if ($row === null || (int)($row['id'] ?? 0) !== $postId) return null;
            $body = FileDB::get($rel . '/body.md');
            if ($body === null) return null;

            FileDB::logAppend(self::bodiesChunk($topicId, self::chunkOf($postId)), ['id' => $postId, 'body' => $body]);
            FileDB::logAppend(self::log($topicId), $row); // повторная запись снимает tombstone
            // Вложения возвращаются из корзины до удаления её каталога.
            Attachment::restoreFromTrash($rel, $topicId, $postId);
            FileDB::deleteDir($rel);
            FileDB::logAppend(self::TRASH_INDEX, ['id' => self::trashKey($topicId, $postId), 'deleted' => true]);
            self::forget($topicId);
            User::adjustCounters((int)$row['author_id'], 0, 1);
            return $row;
        });
    }

    /** @return array<int, array> записи корзины сообщений, свежие сверху */
    public static function trashed(): array
    {
        self::ensureTrashIndex();
        $out = [];
        foreach (FileDB::logRead(self::TRASH_INDEX) as $r) {
            $tid = (int)($r['topic_id'] ?? 0);
            $pid = (int)($r['post_id'] ?? 0);
            if ($tid <= 0 || $pid <= 0) continue;
            // Каталог мог быть вычищен gcTrash (7 дней) — снимаем запись с индекса.
            if (!is_dir(STORAGE_PATH . '/trash/post_' . $tid . '_' . $pid)) {
                FileDB::logAppend(self::TRASH_INDEX, ['id' => self::trashKey($tid, $pid), 'deleted' => true]);
                continue;
            }
            unset($r['id']);
            $out[] = $r;
        }
        usort($out, static fn (array $a, array $b): int => (int)($b['deleted_at'] ?? 0) <=> (int)($a['deleted_at'] ?? 0));
        return $out;
    }

    /**
     * Ленивая миграция индекса корзины: для установок, где корзина существовала
     * до журнала, один раз собираем индекс из каталогов trash/post_*. Маркер
     * отдельно от файла журнала: новая запись могла создать журнал раньше
     * миграции; last-wins по ключу дедуплицирует повторные строки.
     */
    private static function ensureTrashIndex(): void
    {
        $marker = STORAGE_PATH . '/trash/.index_migrated';
        if (is_file($marker)) return;
        FileDB::withLock(self::TRASH_INDEX . '.jsonl', static function () use ($marker): void {
            if (is_file($marker)) return;
            foreach (glob(STORAGE_PATH . '/trash/post_*', GLOB_ONLYDIR) ?: [] as $sub) {
                $rel = substr($sub, strlen(STORAGE_PATH) + 1);
                $raw = FileDB::get($rel . '/meta.json');
                if ($raw === null) continue;
                $m = json_decode($raw, true);
                if (!is_array($m) || !isset($m['post_id'], $m['topic_id'])) continue;
                FileDB::logAppend(self::TRASH_INDEX, ['id' => self::trashKey((int)$m['topic_id'], (int)$m['post_id'])] + $m);
            }
            FileDB::put('trash/.index_migrated', '1', false);
        });
    }

    /** Перенос тела в корзину + снапшот метаданных для восстановления и UI. */
    private static function moveToTrash(int $topicId, int $postId, array $row): void
    {
        $rel = self::trashDir($topicId, $postId);
        $body = self::bodyGet($topicId, $postId) ?? '';

        FileDB::ensureDir(STORAGE_PATH . '/' . $rel);
        FileDB::put($rel . '/body.md', $body);

        [$actorId, $actorName] = ModerationLog::actor();
        $topic = Topic::find($topicId);
        $author = User::find((int)$row['author_id']);
        $meta = [
            'row'         => $row,
            'topic_id'    => $topicId,
            'post_id'     => $postId,
            'topic_title' => (string)($topic['title'] ?? ''),
            'author_name' => (string)($author['username'] ?? ''),
            'deleted_at'  => time(),
            'actor_id'    => $actorId,
            'actor_name'  => $actorName,
            'excerpt'     => mb_substr($body, 0, 200),
        ];
        FileDB::put($rel . '/meta.json', json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        // Индекс корзины: одна append-строка на удаление (листинг читает журнал).
        FileDB::logAppend(self::TRASH_INDEX, ['id' => self::trashKey($topicId, $postId)] + $meta);

        // Вложения уезжают в корзину вместе с сообщением (бинарники + манифест).
        // Окончательная уборка gcTrash удалит каталог вместе с файлами.
        Attachment::moveToTrash($topicId, $postId, $rel);
    }

    public static function count(int $topicId): int
    {
        return count(self::rows($topicId));
    }
}