<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Кэш рендера Markdown → HTML для сообщений темы.
 *
 * Один файл на тему cache/render_{topicId}.ser: карта postId →
 * [sha1(body), html, excerpt, excerptLimit]. Content-addressed: правка тела
 * меняет хэш → перерендер только этого сообщения, остальные берутся готовыми.
 * Тёплая страница темы у вошедшего (без micro-cache) больше не гоняет
 * Markdown-парсер на каждый запрос; лента берёт готовое превью (excerpt),
 * не пересобирая его на каждую карточку. Файл восстановимый (без fsync),
 * лежит в cache/ (вне бэкапа), давние неиспользуемые файлы чистит Cache::gc.
 *
 * Запись — один раз на тему за запрос (flush после рендера страницы), не на каждое
 * сообщение. Карта мемоизируется на запрос.
 */
final class RenderCache
{
    /** @var array<int, array<int, array{0:string,1:?string,2:?string,3:?int}>> topicId => postId => [hash, html, excerpt, excerptLimit] */
    private static array $maps = [];
    /** @var array<int, bool> темы с несброшенными изменениями */
    private static array $dirty = [];

    private static function rel(int $topicId): string
    {
        return 'cache/render_' . $topicId . '.ser';
    }

    /** @return array<int, array{0:string,1:?string,2:?string,3:?int}> */
    private static function map(int $topicId): array
    {
        if (isset(self::$maps[$topicId])) return self::$maps[$topicId];
        $raw = FileDB::get(self::rel($topicId));
        $map = [];
        if ($raw !== null) {
            $value = @unserialize($raw, ['allowed_classes' => false]);
            if (is_array($value)) $map = $value;
        }
        return self::$maps[$topicId] = $map;
    }

    /** HTML сообщения: из кэша по хэшу тела, иначе рендер + обновление карты. */
    public static function render(int $topicId, int $postId, string $body): string
    {
        $hash = sha1($body);
        $map = self::map($topicId);
        $entry = $map[$postId] ?? null;
        if ($entry !== null && $entry[0] === $hash && ($entry[1] ?? null) !== null) {
            return $entry[1];
        }
        $html = Markdown::toHtml($body);
        // Сохраняем уже посчитанное превью (если есть); правка тела сбросит его по хэшу.
        $map[$postId] = [$hash, $html, $entry[2] ?? null, $entry[3] ?? null];
        self::$maps[$topicId] = $map;
        self::$dirty[$topicId] = true;
        return $html;
    }

    /**
     * Превью сообщения для ленты: content-addressed по хэшу тела и лимиту.
     * Лента больше не гоняет Markdown::excerpt на каждую карточку каждого запроса.
     * Хранится в том же файле темы рядом с полным HTML (запись — flush на запрос).
     */
    public static function excerpt(int $topicId, int $postId, string $body, int $limit = 600): string
    {
        $hash = sha1($body);
        $map = self::map($topicId);
        $entry = $map[$postId] ?? null;
        if ($entry !== null && $entry[0] === $hash && isset($entry[2]) && ($entry[3] ?? null) === $limit) {
            return $entry[2];
        }
        $excerpt = Markdown::excerpt($body, $limit);
        // Сохраняем уже посчитанный полный HTML (если есть).
        $map[$postId] = [$hash, $entry[1] ?? null, $excerpt, $limit];
        self::$maps[$topicId] = $map;
        self::$dirty[$topicId] = true;
        return $excerpt;
    }

    /** Сбросить накопленные изменения темы на диск (один раз за запрос). */
    public static function flush(int $topicId): void
    {
        if (empty(self::$dirty[$topicId])) return;
        FileDB::put(self::rel($topicId), serialize(self::$maps[$topicId] ?? []), false);
        unset(self::$dirty[$topicId]);
    }
}