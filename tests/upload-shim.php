<?php
declare(strict_types=1);

/**
 * Подмена is_uploaded_file() для тестов форм с файлами (CLI, только ребёнок).
 *
 * В CLI is_uploaded_file() всегда false, поэтому успешный путь загрузки через
 * контроллер недостижим: формы создания реакции нельзя было проверить вовсе
 * (ни отказ сохранения, ни лог модерации, ни возврат). Рекордер решает это так
 * же, как tests/header-shim.php решает заголовки: контроллеры/модели вызывают
 * is_uploaded_file() БЕЗ квалификатора внутри своего namespace, значит PHP
 * сначала ищет функцию в этом namespace.
 *
 * Подмена включается ТОЛЬКО явным флагом спецификации (fake_uploads) и только
 * для путей STORAGE_PATH/fsupload_* — файлов, которые положил сам тест. Для
 * всего остального вызов делегируется глобальному \is_uploaded_file(), то есть
 * обычное поведение не меняется. Продакшн-код о файле не знает.
 *
 * Оба namespace закрыты намеренно: проверка живёт в App\Core\Upload (после
 * выноса пролога) и в App\Models (модели до выноса) — тест должен работать на
 * обеих ревизиях, не меняя ни ту, ни другую.
 */

namespace App\Core {
    function is_uploaded_file(string $filename): bool
    {
        if (!empty($GLOBALS['__fs_fake_uploads']) && str_starts_with($filename, STORAGE_PATH . '/fsupload_')) {
            return true;
        }
        return \is_uploaded_file($filename);
    }
}

namespace App\Models {
    function is_uploaded_file(string $filename): bool
    {
        if (!empty($GLOBALS['__fs_fake_uploads']) && str_starts_with($filename, STORAGE_PATH . '/fsupload_')) {
            return true;
        }
        return \is_uploaded_file($filename);
    }
}