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
 * v6.4: самодельный flock в guard() заменён единым фасадом Lock. Ожидание 2 с,
 * пауза 5 мс и деградация в null сохранены; освобождающий callable идемпотентен,
 * захват участвует в общем реестре и в наблюдении за порядком блокировок.
 * v6.5: замок рендера берётся из ПУЛА на 256 слотов (locks/http_{xx}.lock), а не
 * по файлу на каждый «адрес × страница». Число файлов замков стало константой.
 * Коллизия слота лишь сериализует два рендера: guard ждёт до 2 с и деградирует
 * в рендер без замка — корректность не меняется. Пул НЕ удаляется уборкой:
 * unlink файла замка между проверкой flock и удалением дал бы двух владельцев
 * на разных inode. StorageGC::gcHttpLocks() снят вместе с TTL-эвристикой.
 *
 * v6.12 (perf): ключ записи АДРЕСНЫЙ, ревизия контента лежит в значении.
 * Раньше ревизия входила в ключ, поэтому каждая публикация создавала НОВУЮ
 * строку кэша, а прежняя оставалась мусором до TTL таблицы (600 с). Замерено:
 * 60 визитов гостя на главную с публикацией между ними — 59 промахов, 59 строк
 * по ~61 КБ (3.5 МБ), и все они мертвы для micro-cache сразу после выхода новой
 * ревизии, но лежат в БД ещё 600 с. На живом форуме это десятки МБ мёртвого HTML
 * per адрес: раздувание файла БД и бэкапов, вытеснение рабочих страниц из
 * 8-МБ page cache и лишние write-транзакции единственного писателя.
 * Теперь ключ постоянен для «адрес + страница», а ревизия сравнивается при
 * чтении: новая запись ПЕРЕЗАПИСЫВАЕТ прежнюю (UPSERT по тому же ключу), мусор
 * не создаётся вовсе. Инвалидация остаётся мгновенной (ревизия не совпала —
 * промах), изоляция адресов и правило F7 сохранены: ревизия фиксируется на
 * промахе, а не в конце рендера. Строка живёт в таблице ровно TTL micro-cache.
 *
 *  - Micro-cache только для гостей без session-cookie: GET '/'|'/section/{id}'|'/topic/{id}'.
 *  - ETag/304 для всех GET-200 HTML; авторизованным — private, no-cache.
 */
final class HttpCache
{
    private const TTL = 60;

    /** Ожидание замка рендера и пауза поллинга (прежние значения guard). */
    private const GUARD_WAIT_SEC = 2.0;
    private const GUARD_POLL_US  = 5000;

    private static int $hits = 0;
    private static int $misses = 0;
    private static int $notModified = 0;

    /**
     * Адресный ключ, под которым будет сохранён результат текущего рендера.
     * Фиксируется на промахе serveHit() и потребляется finalize().
     * @var string|null
     */
    private static ?string $renderKey = null;

    /**
     * Ревизия контента, зафиксированная на промахе (правило F7). Запись,
     * пришедшая во время рендера, сдвинет текущую ревизию — сохранённое тело
     * останется под СТАРОЙ и читатели его не увидят (промах по ревизии).
     * @var string|null
     */
    private static ?string $renderScope = null;

    public static function eligible(): bool
    {
        if (Request::method() !== 'GET') return false;
        if (isset($_COOKIE[session_name()])) return false;
        // Remember-me: держатель постоянной cookie — не гость, даже без сессии.
        if (isset($_COOKIE[RememberMe::COOKIE_NAME])) return false;
        $path = Request::path();
        return $path === '/' || preg_match('#^/(section|topic)/\d+$#', $path) === 1;
    }

    /**
     * Адресный ключ: постоянен для «адрес + страница», ревизия в него НЕ входит.
     * Благодаря этому новая запись перезаписывает прежнюю, а не плодит строки.
     */
    private static function key(): string
    {
        $page = max(1, (int)($_GET['page'] ?? 1));
        return Cache::prefix() . ':http:' . md5(Request::path() . '|p=' . $page);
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
     * Опросы (этап 3D) тоже в БД: определение и голоса бампает versions('poll:{id}').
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

        $key   = self::key();
        $scope = self::scopeVersion(Request::path());
        $entry = Cache::get($key);
        if (!is_array($entry)
            || (string)($entry['scope'] ?? '') !== $scope
            || (int)($entry['expires'] ?? 0) < time()) {
            self::$misses++;
            // Промах: фиксируем адрес и ревизию до чтения данных контроллером (F7).
            // Повторный промах после захвата замка перезафиксирует более свежую
            // ревизию — рендер начнётся после неё, значит тело ей соответствует.
            self::$renderKey   = $key;
            self::$renderScope = $scope;
            return false;
        }

        self::$hits++;
        // Отдаём из кэша — запись в finalize не понадобится.
        self::$renderKey = null;
        self::$renderScope = null;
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
        // Адрес и ревизия — зафиксированные на промахе (F7); если промаха не
        // было (прямой вызов finalize), берём текущие — прежнее поведение.
        $storeKey   = self::$renderKey ?? self::key();
        $storeScope = self::$renderScope ?? self::scopeVersion(Request::path());
        self::$renderKey = null;
        self::$renderScope = null;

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
            Cache::set($storeKey, [
                'scope'   => $storeScope,
                'body'    => $body,
                'etag'    => $etag,
                'expires' => time() + self::TTL,
            ], self::TTL);
        }
        echo $body;
    }

    /**
     * Замок рендера против stampede: при промахе micro-cache только один процесс
     * рендерит страницу, остальные ждут (до 2 с) и подхватывают готовый кэш.
     * Инвалидация по ContentVersion остаётся мгновенной. null — рендер без замка
     * (деградация при недоступности flock). Используется только в App::run.
     *
     * Слот пула (256), а не файл на страницу: число замков константно. Коллизия
     * слота сериализует два рендера, но не ломает корректность — после захвата
     * serveHit() перепроверяет кэш СВОЕЙ страницы.
     * @return callable|null
     */
    public static function guard(): ?callable
    {
        if (!self::eligible()) return null;
        $id   = self::lockId();
        $file = STORAGE_PATH . '/locks/http_' . substr(sha1($id), 0, 2) . '.lock';
        return Lock::guard($file, self::GUARD_WAIT_SEC, self::GUARD_POLL_US, $id);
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