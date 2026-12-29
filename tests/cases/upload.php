<?php
declare(strict_types=1);

use App\Core\Upload;

/**
 * Пролог HTTP-загрузки (Upload::check): коды ошибок PHP и подтверждение
 * is_uploaded_file. Вынесен из Attachment::create и Reaction::validateUpload
 * байт-в-байт; сообщения закреплены тестом, чтобы общий компонент не разъехался
 * с прежним поведением моделей (до выноса ветки не были покрыты вовсе).
 *
 * Успешный путь (ok=true) в CLI недостижим: is_uploaded_file возвращает false
 * для обычных файлов — поэтому загрузки в тестах идут через Attachment::ingest
 * и фабрики. Здесь закреплены все отказные ветки пролога.
 */

test('upload: UPLOAD_ERR_INI_SIZE и FORM_SIZE — сообщение про лимит PHP', function () {
    foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE] as $code) {
        $res = Upload::check(['error' => $code, 'tmp_name' => '/tmp/x', 'name' => 'a.txt']);
        assertFalse($res['ok']);
        assertSame('Файл больше допустимого размера загрузки (ограничение PHP: upload_max_filesize / post_max_size).', $res['error']);
    }
});

test('upload: прочие коды ошибок и отсутствие файла — общая ошибка загрузки', function () {
    foreach ([UPLOAD_ERR_NO_FILE, UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION] as $code) {
        $res = Upload::check(['error' => $code]);
        assertFalse($res['ok']);
        assertSame('Не удалось загрузить файл. Попробуйте ещё раз.', $res['error']);
    }
    $res = Upload::check([]);
    assertFalse($res['ok'], 'без error — как UPLOAD_ERR_NO_FILE');
    assertSame('Не удалось загрузить файл. Попробуйте ещё раз.', $res['error']);
});

test('upload: пустой tmp_name и не-загруженный файл — ошибка чтения', function () {
    $res = Upload::check(['error' => UPLOAD_ERR_OK, 'tmp_name' => '', 'name' => 'a.txt']);
    assertFalse($res['ok']);
    assertSame('Не удалось прочитать загруженный файл.', $res['error']);

    $tmp = STORAGE_PATH . '/upload_' . bin2hex(random_bytes(4)) . '.tmp';
    file_put_contents($tmp, 'x');
    $res = Upload::check(['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp, 'name' => 'a.txt']);
    assertFalse($res['ok'], 'обычный файл не проходит is_uploaded_file');
    assertSame('Не удалось прочитать загруженный файл.', $res['error']);
    @unlink($tmp);
});