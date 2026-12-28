<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Кэш рендера Markdown → HTML в таблице render_cache (этап 3C-3).
 *
 * Строка на сообщение: (topic_id, post_id, body_hash, html, excerpt,
 * excerpt_limit, updated_at). Content-addressed: правка тела меняет хэш →
 * перерендер только этого сообщения, остальные берутся готовыми. Тёплая
 * страница темы у вошедшего (без micro-cache) не гоняет Markdown-парсер,
 * лента берёт готовое превью, не пересобирая его на каждую карточку.
 *
 * Файлы cache/render_{id}.v2.ser больше не создаются и не читаются. Кэш
 * восстановимый: вне бэкапа, ContentVersion не бампит.
 *
 * Вариант «без права attachment.view» (inline-вложения заглушены) НЕ кэшируется:
 * он зависит от роли смотрящего, а кэш content-addressed только по телу.
 * Такие запросы рендерятся заново; гостей дополнительно закрывает micro-cache.
 *
 * v2: производные (html/excerpt) переносятся между записями ТОЛЬКО при
 * совпадении хэша тела — иначе лента после правки показывала прежний текст.
 *
 * v6 (perf): prime() прогревает строки кэша, прочитанные одним JOIN-запросом
 * (страница темы, лента); flushAll() сбрасывает накопленное одной транзакцией.
 *
 * v6.1 (perf): вероятностная уборка (сироты + давние строки) выполняется ПОСЛЕ
 * отдачи ответа, в shutdown-хуке, а не внутри пользовательского запроса.
 * Полный проход по render_cache с NOT EXISTS по posts — это десятки миллисекунд
 * на базе в 100k сообщений; в ответе пользователю ему делать нечего.
 * Частота срабатывания и сроки хранения не изменились.
 *
 * v3: в хэш тела подмешана Markdown::RENDER_VERSION. Исправление парсера
 * (v7: URL с подчёркиваниями больше не ломаются) иначе не дошло бы до уже
 * закэшированных сообщений: ключ совпадал бы, и старый HTML жил до правки
 * тела или TTL. Бамп версии = одноразовый перерендер при первом просмотре.
 */
final class RenderCache
{
    /** @var array<int, array<int, array{0:string,1:?string,2:?string,3:?int}|null>> topicId => postId => [hash, html, excerpt, limit] */
    private static array $maps = [];
    /** @var array<int, array<int, bool>> темы и сообщения с несброшенными изменениями */
    private static array $dirty = [];

    /** @var bool уборка уже поставлена в очередь на конец процесса */
    private static bool $gcQueued = false;

    /** Давние неиспользуемые строки убираются через столько секунд (7 суток). */
    private const TTL = 604800;

    /** @return array{0:string,1:?string,2:?string,3:?int}|null */
    private static function entry(int $topicId, int $postId): ?array
    {
        if (array_key_exists($topicId, self::$maps) && array_key_exists($postId, self::$maps[$topicId])) {
            return self::$maps[$topicId][$postId];
        }

        $row = Db::row(
            'SELECT body_hash, html, excerpt, excerpt_limit FROM render_cache WHERE topic_id = ? AND post_id = ?',
            [$topicId, $postId]
        );
        $entry = $row === null ? null : [
            (string)$row['body_hash'],
            $row['html'] === null ? null : (string)$row['html'],
            $row['excerpt'] === null ? null : (string)$row['excerpt'],
            $row['excerpt_limit'] === null ? null : (int)$row['excerpt_limit'],
        ];
        self::$maps[$topicId][$postId] = $entry;
        return $entry;
    }

    /**
     * Прогрев строки кэша из пакетного чтения. null — строки в БД нет (это тоже
     * запоминается, чтобы entry() не ходил за ней повторно). Уже известное или
     * изменённое на этом запросе значение не перезаписывается.
     * @param array{0:string,1:?string,2:?string,3:?int}|null $entry
     */
    public static function prime(int $topicId, int $postId, ?array $entry): void
    {
        if ($topicId <= 0 || $postId <= 0) return;
        if (isset(self::$dirty[$topicId][$postId])) return;
        if (array_key_exists($topicId, self::$maps) && array_key_exists($postId, self::$maps[$topicId])) return;

        self::$maps[$topicId][$postId] = $entry;
    }

    private static function put(int $topicId, int $postId, array $entry): void
    {
        self::$maps[$topicId][$postId] = $entry;
        self::$dirty[$topicId][$postId] = true;
    }

    /** Нужно ли заглушать inline-вложения для текущего смотрящего. */
    private static function hideAttachments(): bool
    {
        return !Gate::allows(Auth::user(), 'attachment.view');
    }

    /** HTML сообщения: из кэша по хэшу тела, иначе рендер + обновление карты. */
    public static function render(int $topicId, int $postId, string $body): string
    {
        if (self::hideAttachments()) {
            return Markdown::hideAttachments(Markdown::toHtml($body));
        }
        $hash  = sha1(Markdown::RENDER_VERSION . "\0" . $body);
        $entry = self::entry($topicId, $postId);
        if ($entry !== null && $entry[0] === $hash && $entry[1] !== null) {
            return $entry[1];
        }

        $html = Markdown::toHtml($body);
        // Превью переносим ТОЛЬКО если оно посчитано для ТОГО ЖЕ хэша тела.
        $sameBody = $entry !== null && $entry[0] === $hash;
        self::put($topicId, $postId, [
            $hash,
            $html,
            $sameBody ? $entry[2] : null,
            $sameBody ? $entry[3] : null,
        ]);
        return $html;
    }

    /**
     * Превью сообщения для ленты: content-addressed по хэшу тела и лимиту.
     * Хранится в той же строке рядом с полным HTML (запись — flush на запрос).
     */
    public static function excerpt(int $topicId, int $postId, string $body, int $limit = 600): string
    {
        if (self::hideAttachments()) {
            return Markdown::hideAttachments(Markdown::excerpt($body, $limit));
        }
        $hash  = sha1(Markdown::RENDER_VERSION . "\0" . $body);
        $entry = self::entry($topicId, $postId);
        if ($entry !== null && $entry[0] === $hash && $entry[2] !== null && $entry[3] === $limit) {
            return $entry[2];
        }

        $excerpt  = Markdown::excerpt($body, $limit);
        $sameBody = $entry !== null && $entry[0] === $hash;
        self::put($topicId, $postId, [$hash, $sameBody ? $entry[1] : null, $excerpt, $limit]);
        return $excerpt;
    }

    /** Сбросить накопленные изменения темы в БД (один раз за запрос). */
    public static function flush(int $topicId): void
    {
        if (empty(self::$dirty[$topicId])) return;

        $now = time();
        Db::tx(static function () use ($topicId, $now): void {
            foreach (array_keys(self::$dirty[$topicId]) as $postId) {
                self::writeEntry($topicId, (int)$postId, $now);
            }
        });
        unset(self::$dirty[$topicId]);

        // Редкая уборка — после ответа, а не в латентности запроса.
        if (random_int(1, 50) === 1) self::queueGc();
    }

    /**
     * Сброс всех накопленных изменений одной транзакцией — для списков, где
     * карточек много, а тем у них столько же (лента главной/раздела).
     * Раньше каждая карточка звала flush() своей темой: до 15 транзакций на
     * страницу и во столько же раз чаще срабатывал вероятностный GC.
     */
    public static function flushAll(): void
    {
        if (self::$dirty === []) return;

        $now   = time();
        $dirty = self::$dirty;
        Db::tx(static function () use ($dirty, $now): void {
            foreach ($dirty as $topicId => $posts) {
                foreach (array_keys($posts) as $postId) {
                    self::writeEntry((int)$topicId, (int)$postId, $now);
                }
            }
        });
        self::$dirty = [];

        if (random_int(1, 200) === 1) self::queueGc();
    }

    /** UPSERT одной строки кэша (общий для flush/flushAll). */
    private static function writeEntry(int $topicId, int $postId, int $now): void
    {
        $entry = self::$maps[$topicId][$postId] ?? null;
        if ($entry === null) return;

        Db::run(
            'INSERT INTO render_cache(topic_id, post_id, body_hash, html, excerpt, excerpt_limit, updated_at)
             VALUES(?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(topic_id, post_id) DO UPDATE SET
                body_hash = excluded.body_hash, html = excluded.html, excerpt = excluded.excerpt,
                excerpt_limit = excluded.excerpt_limit, updated_at = excluded.updated_at',
            [$topicId, $postId, $entry[0], $entry[1], $entry[2], $entry[3], $now]
        );
    }

    /**
     * Уборка после отдачи ответа. Регистрируется один раз на процесс/запрос.
     * Если хранилище уже удалено (тесты сносят каталог, деинсталляция), уборка
     * пропускается: обращение к БД пересоздало бы файл и каталог.
     */
    private static function queueGc(): void
    {
        if (self::$gcQueued) return;
        self::$gcQueued = true;

        register_shutdown_function(static function (): void {
            self::$gcQueued = false;
            if (!is_file(Db::path())) return;
            try {
                self::gc();
            } catch (\Throwable $e) {
                error_log('[RenderCache] gc: ' . $e->getMessage());
            }
        });
    }

    /** Уборка кэша рендера: сообщения удалены или строка давно не использовалась. */
    public static function gc(): void
    {
        Db::run('DELETE FROM render_cache WHERE updated_at < ?', [time() - self::TTL]);
        Db::run(
            'DELETE FROM render_cache
              WHERE NOT EXISTS (SELECT 1 FROM posts p WHERE p.topic_id = render_cache.topic_id AND p.id = render_cache.post_id)'
        );
    }
}