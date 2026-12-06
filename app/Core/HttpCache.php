<?php
declare(strict_types=1);

namespace App\Core;

/**
 * HTTP-кэш публичных страниц.
 *
 * v3.6: ключ включает ContentVersion → публикация/правка/удаление контента
 * мгновенно инвалидирует гостевой кэш (TTL остаётся страховкой на случай
 * пропущенного бампа, например в середине长 запуска воркера).
 *
 *  - Micro-cache только для гостей без session-cookie: GET '/'|'/section/{id}'|'/topic/{id}'.
 *  - ETag/304 для всех GET-200 HTML; авторизованным — private, no-cache.
 */
final class HttpCache
{
    private const TTL = 60; // страховка; основная инвалидация — по ContentVersion

    private static int $hits = 0;
    private static int $misses = 0;
    private static int $notModified = 0;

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
        return Cache::prefix() . ':http:' . ContentVersion::get() . ':' . md5(Request::path() . '|p=' . $page);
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

        $entry = Cache::get(self::key());
        if (!is_array($entry) || (int)($entry['expires'] ?? 0) < time()) {
            self::$misses++;
            return false;
        }

        self::$hits++;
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
            Cache::set(self::key(), [
                'body'    => $body,
                'etag'    => $etag,
                'expires' => time() + self::TTL,
            ]);
        }
        echo $body;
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