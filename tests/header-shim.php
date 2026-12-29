<?php
declare(strict_types=1);

/**
 * Рекордер заголовков для тестов раздачи файлов (CLI).
 *
 * В CLI SAPI header() ничего не делает, а headers_list() всегда пуст — снять
 * ETag/Cache-Control/Content-Range штатно нечем. Контроллеры вызывают header()
 * БЕЗ квалификатора внутри namespace App\Controllers, поэтому PHP сначала ищет
 * App\Controllers\header() и только потом глобальную функцию. Этот файл
 * подставляет свою функцию-перехватчик.
 *
 * Поведение не меняется: перехватчик пишет строку в реестр и делегирует
 * глобальному \header() с теми же аргументами. Продакшн-код не знает о файле
 * и не меняется; подключается только тестами (cases/fileserve.php, child.php).
 */

namespace App\Controllers;

function header(string $header, bool $replace = true, int $response_code = 0): void
{
    $GLOBALS['__fs_headers'][] = $header;
    \header($header, $replace, $response_code);
}