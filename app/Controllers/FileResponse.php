<?php
declare(strict_types=1);

namespace App\Controllers;

/**
 * Общая механика раздачи файлов из закрытого storage: 304, делегирование
 * веб-серверу, разбор Range и потоковая отдача. Вынесено из
 * AttachmentController::serve() и ReactionController::file(), где эти куски
 * были одинаковы.
 *
 * ПОЧЕМУ namespace App\Controllers, а не App\Core: раздача — это HTTP-ответ,
 * он принадлежит слою контроллеров. Плюс контроллеры вызывают header() без
 * квалификатора, и тестовый рекордер (tests/header-shim.php) подменяет именно
 * App\Controllers\header(); в App\Core вызовы ушли бы мимо рекордера.
 *
 * ЧЕГО ЗДЕСЬ НЕТ намеренно — политик, которые у вложений и реакций РАЗНЫЕ:
 *  - формула ETag (вложения: id+размер+миниатюра; реакции: хэш байтов);
 *  - Cache-Control (вложения: сутки; реакции: immutable при совпадении ?v=);
 *  - контуры доступа и момент проверки is_file (вложения — до разбора,
 *    реакции — только в ветке делегирования);
 *  - Content-Length/Accept-Ranges/Content-Range: их ставит вызывающий, а при
 *    делегировании — сам веб-сервер;
 *  - чтение байтов в память (реакции) против потока (вложения).
 *
 * Класс не знает о БД, правах и моделях: только заголовки, статусы и поток.
 */
final class FileResponse
{
    /** Размер куска потоковой отдачи (256 КиБ). */
    private const CHUNK = 262144;

    /**
     * Условный GET: силён ли ETag у клиента / не менялся ли файл с даты.
     * Совпало — отвечает 304 сам и возвращает true (вызывающий завершается).
     *
     * If-Modified-Since учитывается ТОЛЬКО при пустом If-None-Match: пришедший
     * ETag приоритетнее даты. $lastModified = 0 отключает ветку даты целиком
     * (так работает раздача иконок реакций).
     */
    public static function notModified(string $etag, string $cache, int $lastModified = 0): bool
    {
        $inm = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        $ims = (int)strtotime((string)($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
        $fresh = ($inm !== '' && $inm === $etag)
            || ($inm === '' && $lastModified > 0 && $ims > 0 && $ims >= $lastModified);
        if (!$fresh) return false;

        http_response_code(304);
        if (!headers_sent()) {
            header('ETag: ' . $etag);
            header('Cache-Control: ' . $cache);
        }
        return true;
    }

    /**
     * Заголовок делегирования байтов веб-серверу или null, если оно выключено.
     * APP_XACCEL_PREFIX (nginx) приоритетнее APP_XSENDFILE (Apache) — обе
     * константы по умолчанию выключены (public/index.php).
     *
     * $rel — путь внутри storage (для internal-location), $path — абсолютный
     * путь (для mod_xsendfile). Существование файла проверяет вызывающий: у
     * вложений и реакций это делается в разные моменты.
     */
    public static function delegation(string $rel, string $path): ?string
    {
        $accel = defined('APP_XACCEL_PREFIX') ? rtrim((string)APP_XACCEL_PREFIX, '/') : '';
        if ($accel !== '') return 'X-Accel-Redirect: ' . $accel . '/' . ltrim($rel, '/');
        if (defined('APP_XSENDFILE') && (bool)APP_XSENDFILE) return 'X-Sendfile: ' . $path;
        return null;
    }

    /**
     * Общие заголовки раздачи — одинаковые для PHP-пути и делегирования.
     * Порядок полей один для обоих путей: имена полей разные, повторов нет,
     * а порядок разных полей в HTTP смысла не несёт.
     */
    public static function headers(
        string $contentType,
        string $disposition,
        string $etag,
        string $cache,
        int $lastModified = 0
    ): void {
        header('Content-Type: ' . $contentType);
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: ' . $disposition);
        header('ETag: ' . $etag);
        if ($lastModified > 0) header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastModified) . ' GMT');
        header('Cache-Control: ' . $cache);
    }

    /**
     * Content-Disposition с именем файла: filename* (RFC 5987, UTF-8) и
     * ASCII-fallback для старых клиентов. Fallback чистится ПО БАЙТАМ, поэтому
     * кириллическое имя даёт по подчёркиванию на каждый байт, а не на символ.
     */
    public static function disposition(string $name, bool $inline): string
    {
        $asciiName = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'file';
        return ($inline ? 'inline' : 'attachment')
            . '; filename="' . $asciiName . '"'
            . "; filename*=UTF-8''" . rawurlencode($name);
    }

    /**
     * Разбор одиночного Range (докачка). Мультидиапазоны не поддержаны —
     * такой заголовок не подходит под шаблон, и отдаётся 200 целиком.
     *
     * @return array{start:int, end:int, partial:bool, invalid:bool}
     *         invalid — диапазон недосягаем, нужен 416 (rangeNotSatisfiable).
     */
    public static function range(int $length): array
    {
        $start = 0;
        $end = $length - 1;
        $partial = false;
        $header = trim((string)($_SERVER['HTTP_RANGE'] ?? ''));
        if ($header !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', $header, $m) === 1) {
            $s = $m[1];
            $e = $m[2];
            if ($s === '' && $e !== '') {
                $suffix = (int)$e;
                if ($suffix > 0) { $start = max(0, $length - $suffix); $partial = true; }
            } elseif ($s !== '') {
                $start = (int)$s;
                $end = ($e === '') ? $length - 1 : (int)$e;
                $partial = true;
            }
            if ($partial && ($start > $end || $start >= $length)) {
                return ['start' => 0, 'end' => 0, 'partial' => false, 'invalid' => true];
            }
            if ($partial) $end = min($end, $length - 1);
        }
        return ['start' => $start, 'end' => $end, 'partial' => $partial, 'invalid' => false];
    }

    /** 416 на недосягаемый Range: только Content-Range, тело не описываем. */
    public static function rangeNotSatisfiable(int $length): void
    {
        http_response_code(416);
        if (!headers_sent()) header('Content-Range: bytes */' . $length);
    }

    /**
     * Открыть файл на чтение ДО заголовков: неудача — 404 без заголовков
     * раздачи. Отделено от stream(), чтобы порядок ответов не менялся.
     * @return resource|false
     */
    public static function open(string $path)
    {
        return @fopen($path, 'rb');
    }

    /**
     * Потоковая отдача куска [start, end]: файл не держим в памяти.
     * Дескриптор закрывается здесь же.
     * @param resource $fh
     */
    public static function stream($fh, int $start, int $end): void
    {
        if ($start > 0) fseek($fh, $start);
        $remaining = $end - $start + 1;
        while ($remaining > 0 && !feof($fh)) {
            $chunk = fread($fh, min(self::CHUNK, $remaining));
            if ($chunk === false || $chunk === '') break;
            echo $chunk;
            $remaining -= strlen($chunk);
        }
        fclose($fh);
    }
}