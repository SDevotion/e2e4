<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Кэш рендера Markdown → HTML для сообщений темы.
 *
 * Один файл на тему cache/render_{topicId}.v2.ser: карта postId →
 * [sha1(body), html, excerpt, excerptLimit]. Content-addressed: правка тела
 * меняет хэш → перерендер только этого сообщения, остальные берутся готовыми.
 * Тёплая страница темы у вошедшего (без micro-cache) больше не гоняет
 * Markdown-парсер на каждый запрос; лента берёт готовое превью (excerpt),
 * не пересобирая его на каждую карточку. Файл восстановимый (без fsync),
 * лежит в cache/ (вне бэкапа), давние неиспользуемые файлы чистит Cache::gc.
 *
 * Запись — один раз на тему за запрос (flush после рендера страницы), не на каждое
 * сообщение. Карта мемоизируется на запрос.
 *
 * Вариант «без права attachment.view» (inline-вложения заглушены) НЕ кэшируется:
 * он зависит от роли смотрящего, а карта content-addressed только по телу.
 * Такие запросы рендерятся заново; гостей дополнительно закрывает micro-cache.
 * Это исключает «дрожание» кэша между гостевым и авторизованным рендером.
 *
 * v2: производные значения (html/excerpt) переносятся между записями ТОЛЬКО
 * при совпадении хэша тела. Раньше старое превью сохранялось под НОВЫМ хэшем,
 * и лента после правки сообщения навсегда показывала прежний текст. Суффикс
 * .v2 в имени файла сбрасывает карты, «отравленные» прежней логикой; старые
 * файлы render_{id}.ser убирает Cache::gc (glob render_*.ser покрывает оба).
 */
final class RenderCache
{
    /** @var array<int, array<int, array{0:string,1:?string,2:?string,3:?int}>> topicId => postId => [hash, html, excerpt, excerptLimit] */
    private static array $maps = [];
    /** @var array<int, bool> темы с несброшенными изменениями */
    private static array $dirty = [];

    private static function rel(int $topicId): string
    {
        // v2 — новая версия формата карты (см. docblock класса).
        return 'cache/render_' . $topicId . '.v2.ser';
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
        $hash = sha1($body);
        $map = self::map($topicId);
        $entry = $map[$postId] ?? null;
        if ($entry !== null && $entry[0] === $hash && ($entry[1] ?? null) !== null) {
            return $entry[1];
        }
        $html = Markdown::toHtml($body);
        // Превью переносим ТОЛЬКО если оно посчитано для ТОГО ЖЕ хэша тела.
        // Иначе старое превью сохранялось под новым хэшем, и excerpt() ниже
        // считал его актуальным: главная после правки не обновлялась.
        $sameBody = $entry !== null && $entry[0] === $hash;
        $map[$postId] = [
            $hash,
            $html,
            $sameBody ? ($entry[2] ?? null) : null,
            $sameBody ? ($entry[3] ?? null) : null,
        ];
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
        if (self::hideAttachments()) {
            return Markdown::hideAttachments(Markdown::excerpt($body, $limit));
        }
        $hash = sha1($body);
        $map = self::map($topicId);
        $entry = $map[$postId] ?? null;
        if ($entry !== null && $entry[0] === $hash && isset($entry[2]) && ($entry[3] ?? null) === $limit) {
            return $entry[2];
        }
        $excerpt = Markdown::excerpt($body, $limit);
        // Полный HTML переносим только для того же хэша тела (симметрично render()):
        // иначе устаревший HTML прежней версии тела выдавался бы за актуальный.
        $sameBody = $entry !== null && $entry[0] === $hash;
        $map[$postId] = [$hash, $sameBody ? ($entry[1] ?? null) : null, $excerpt, $limit];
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