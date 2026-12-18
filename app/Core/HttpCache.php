<?php
declare(strict_types=1);

namespace App\Core;

/**
 * HTTP-кэш публичных страниц.
 *
 * v3.6: мгновенная инвалидация гостевого кэша при записи контента.
 * v5 (perf): guard() — замок рендера против stampede (App::run);
 * посущностный ключ: главная — глобальный ContentVersion, тема/раздел —
 * версии своих файлов (пост в теме A не сбрасывает кэш темы B).
 * v6: в версию темы добавлен журнал вложений attachments/topic_{id}.jsonl —
 * привязка/удаление файла меняет страницу темы и должно сбрасывать её кэш
 * мгновенно (как posts/polls), а не ждать TTL.
 * v6.2 (perf, F3): имя замка рендера больше не зависит от версии контента —
 * замок защищает рендер страницы, а не конкретную ревизию. После захвата
 * serveHit() перепроверяет кэш, поэтому смена версии во время ожидания
 * корректна; версионно-независимое имя не плодит lock-файл на каждую запись.
 * v6.3 (perf, F7): ключ ЗАПИСи фиксируется на момент промаха (до чтения данных
 * контроллером), а не на момент конца рендера. Иначе запись, пришедшая во время
 * рендера, сохранила бы устаревшее тело под НОВОЙ версией и отдавала его гостям
 * до TTL. Под зафиксированной (старой) версии такое тело просто осиротеет:
 * читатели считают ключ от текущей ревизии и его не увидят, TTL уберёт запись.
 *
 *  - Micro-cache только для гостей без session-cookie: GET '/'|'/section/{id}'|'/topic/{id}'.
 *  - ETag/304 для всех GET-200 HTML; авторизованным — private, no-cache.
 */
final class HttpCache
{
    private const TTL = 60;

    private static int $hits = 0;
    private static int $misses = 0;
    private static int $notModified = 0;

    /**
     * Ключ, под которым будет сохранён результат текущего рендера. Фиксируется
     * на промахе serveHit() (версия до чтения данных) и потребляется finalize().
     * @var string|null
     */
    private static ?string $renderKey = null;

    public static function eligible(): bool
    {
        if (Request::method() !== 'GET') return false;
        if (isset($_COOKIE[session_name()])) return false;
        $path = Request::path();
        return $path === '/' || preg_match('#^/(section|topic)/\d+$#', $path) === 1;
    }

    private static function key(): string
    {
        $page = max(1, (int)($_GET['page'] ?? 1));
        $path = Request::path();
        return Cache::prefix() . ':http:' . self::scopeVersion($path) . ':' . md5($path . '|p=' . $page);
    }

    /**
     * Версия области страницы для ключа micro-cache.
     *
     * Главная зависит от всего контента → глобальный ContentVersion (мгновенная
     * инвалидация при любой записи). Страница темы/раздела — от своих файлов:
     * пост в теме A больше не сбрасывает кэш темы B и раздела C. Боковой сайдбар
     * (недавние/статистика) на закэшированных страницах тем/разделов может
     * отставать до TTL (60 с); основной контент обновляется мгновенно.
     *
     * Тема и раздел (этап 3C-1) версионируются ревизиями БД: versions('topic:{id}')
     * и versions('section:{id}') бампаются в одной транзакции с записью темы.
     * Сообщения (этап 3C-2) тоже в БД: любая их запись бампает versions('topic:{id}')
     * (create/updateBody/delete/restore), отдельная версия журнала не нужна.
     * Опросы (этап 3D) тоже в БД: определение и голоса бампают versions('poll:{id}').
     * Вложения (этап 4A) — метаданные в БД: состав файлов темы бампает
     * versions('attachments:topic:{id}'); сами бинарники остаются файлами.
     *
     * Тема учитывает и состав вложений: bind/remove/moveToTrash/restore бампают
     * versions('attachments:topic:{id}'), поэтому файлы под сообщениями
     * инвалидируются сразу (и закрывается гонка «пост записан, файлы ещё нет»).
     */
    private static function scopeVersion(string $path): string
    {
        if (preg_match('#^/topic/(\d+)$#', $path, $m) === 1) {
            $id = (int)$m[1];
            return 't' . $id . ':' . implode('|', [
                (string)Db::version('topic:' . $id),
                (string)Db::version('poll:' . $id),
                (string)Db::version('attachments:topic:' . $id),
            ]);
        }
        if (preg_match('#^/section/(\d+)$#', $path, $m) === 1) {
            $id = (int)$m[1];
            return 's' . $id . ':' . Db::version('section:' . $id);
        }
        return 'g:' . ContentVersion::get();
    }

    /**
     * Идентификатор замка рендера: только адрес и страница, без версии контента.
     * Версионно-независимое имя не создаёт новый lock-файл на каждую запись (F3).
     */
    private static function lockId(): string
    {
        $page = max(1, (int)($_GET['page'] ?? 1));
        return Request::path() . '|p=' . $page;
    }

    private static function clientHas(string $etag): bool
    {
        $header = (string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
        if ($header === '') return false;
        $etag = trim($etag);
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if (str_starts_with($candidate, 'W/')) $candidate = substr($candidate, 2);
            if ($candidate === $etag || $candidate === '*') return true;
        }
        return false;
    }

    private static function hasSetCookie(): bool
    {
        foreach (headers_list() as $header) {
            if (stripos($header, 'Set-Cookie:') === 0) return true;
        }
        return false;
    }

    public static function serveHit(): bool
    {
        if (!self::eligible()) return false;

        $key = self::key();
        $entry = Cache::get($key);
        if (!is_array($entry) || (int)($entry['expires'] ?? 0) < time()) {
            self::$misses++;
            // Промах: фиксируем ключ (версию) до чтения данных контроллером (F7).
            // Повторный промах после захвата замка перезафиксирует более свежую
            // версию — рендер начнётся после неё, значит тело ей соответствует.
            self::$renderKey = $key;
            return false;
        }

        self::$hits++;
        // Отдаём из кэша — запись в finalize не понадобится.
        self::$renderKey = null;
        $etag = (string)$entry['etag'];
        if (!headers_sent()) {
            header('ETag: ' . $etag);
            header('Cache-Control: public, max-age=' . self::TTL);
            header('Vary: Cookie');
        }
        if (self::clientHas($etag)) {
            self::$notModified++;
            http_response_code(304);
            return true;
        }
        echo (string)$entry['body'];
        return true;
    }

    public static function finalize(string $body, bool $cacheable): void
    {
        // Ключ записи — зафиксированный на промахе (F7); если промаха не было
        // (прямой вызов finalize), falls back на текущий ключ — прежнее поведение.
        $storeKey = self::$renderKey;
        self::$renderKey = null;

        $status = http_response_code();
        if ($status !== 200) {
            echo $body;
            return;
        }

        $etag = '"' . sha1($body) . '"';
        if (!headers_sent()) {
            header('ETag: ' . $etag);
            if ($cacheable) {
                header('Cache-Control: public, max-age=' . self::TTL);
                header('Vary: Cookie');
            } else {
                header('Cache-Control: private, no-cache');
            }
        }

        if (self::clientHas($etag)) {
            self::$notModified++;
            http_response_code(304);
            echo '';
            return;
        }

        if ($cacheable && !self::hasSetCookie()) {
            Cache::set($storeKey ?? self::key(), [
                'body'    => $body,
                'etag'    => $etag,
                'expires' => time() + self::TTL,
            ]);
        }
        echo $body;
    }

    /**
     * Замок рендера против stampede: при промахе micro-cache только один процесс
     * рендерит страницу, остальные ждут (до 2 с) и подхватывают готовый кэш.
     * Инвалидация по ContentVersion остаётся мгновенной. null — рендер без замка
     * (деградация при недоступности flock). Используется только в App::run.
     * @return callable|null
     */
    public static function guard(): ?callable
    {
        if (!self::eligible()) return null;
        $dir = STORAGE_PATH . '/locks';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $file = $dir . '/http_' . sha1(self::lockId()) . '.lock';
        $fh = @fopen($file, 'c+');
        if ($fh === false) return null;

        $deadline = microtime(true) + 2.0;
        while (!@flock($fh, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) { fclose($fh); return null; }
            usleep(5000);
        }
        return static function () use ($fh): void {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        };
    }

    public static function counters(): array
    {
        $total = self::$hits + self::$misses;
        return [
            'hits'         => self::$hits,
            'misses'       => self::$misses,
            'total'        => $total,
            'percent'      => $total > 0 ? self::$hits / $total * 100 : 0.0,
            'not_modified' => self::$notModified,
        ];
    }
}