<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Пролог приёма загруженного файла (элемент $_FILES): код ошибки PHP-загрузки
 * и подтверждение, что файл пришёл именно HTTP-загрузкой (is_uploaded_file).
 *
 * Вынесено из Attachment::create() и Reaction::validateUpload(), где пролог
 * был идентичен. Проверка is_uploaded_file() остаётся на HTTP-границе:
 * внутренние пути (Attachment::ingest, тестовые фабрики) работают с путём
 * напрямую и этот класс не вызывают.
 *
 * Класс ничего не знает о доменных лимитах (размер/форматы/пиксели) — это
 * политики моделей; здесь только транспортный уровень загрузки PHP.
 */
final class Upload
{
    /**
     * @param array $file элемент $_FILES
     * @return array{ok: bool, error?: string, tmp?: string, name?: string}
     */
    public static function check(array $file): array
    {
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'error' => in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'Файл больше допустимого размера загрузки (ограничение PHP: upload_max_filesize / post_max_size).'
                : 'Не удалось загрузить файл. Попробуйте ещё раз.'];
        }

        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return ['ok' => false, 'error' => 'Не удалось прочитать загруженный файл.'];
        }

        return ['ok' => true, 'tmp' => $tmp, 'name' => (string)($file['name'] ?? '')];
    }
}