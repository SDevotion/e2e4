<?php
declare(strict_types=1);

/**
 * Рекордер адреса возврата для тестов форм (CLI, только ребёнок).
 *
 * redirect() объявлена в helpers.php в ГЛОБАЛЬНОМ namespace, поэтому её
 * header('Location: …') не попадает под рекордер заголовков
 * (tests/header-shim.php перехватывает только App\Controllers\header()).
 * В CLI заголовки не наблюдаемы вовсе — адрес возврата снять нечем.
 *
 * Контроллеры вызывают redirect() БЕЗ квалификатора из своего namespace,
 * значит PHP сначала ищет App\Controllers\redirect() (и то же для Admin).
 * Обёртка запоминает адрес и делегирует глобальной \redirect() — поведение
 * не меняется, добавляется только запись в реестр. Продакшн-код не знает
 * о файле; подключается только tests/child.php.
 */

namespace App\Controllers {
    function redirect(string $path): never
    {
        $GLOBALS['__fs_redirect'] = $path;
        \redirect($path);
    }
}

namespace App\Controllers\Admin {
    function redirect(string $path): never
    {
        $GLOBALS['__fs_redirect'] = $path;
        \redirect($path);
    }
}