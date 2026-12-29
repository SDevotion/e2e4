<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Attachment;
use App\Models\AttachmentIntake;
use App\Models\Settings;

/**
 * Пробел C.1: вычисление src_key из профиля обработки изображений.
 *
 * src_key = SHA-256(хэш исходных байтов | расширение | профиль). Для изображений
 * профиль = «v{VERSION}:thumbs:thumb_w:thumb_h:img_max_w:img_max_h:resize_w:resize_h»;
 * для не-изображений профиль = «-» (настройки обработки не участвуют). Смена
 * настроек обработки меняет ключ изображения — повторная загрузка тех же байтов
 * честно проходит обработку заново, а дедуп не переиспользует старый блоб.
 *
 * Закрепляет ТЕКУЩЕЕ поведение (продакшн не меняется): точную формулу и версию
 * профиля через Reflection по AttachmentIntake::srcKey, независимость
 * не-изображений от профиля, инвалидацию переиспользования при смене настроек
 * (загрузка и пробник). Загрузка идёт через приватный Attachment::ingest
 * (Reflection), как в attachmentdedup.php.
 */

/** Загрузка без $_FILES: приватный ingest() принимает путь к временному файлу. */
function srckeyUpload(int $userId, string $name, string $data): array
{
    $tmp = STORAGE_PATH . '/srckey_' . bin2hex(random_bytes(6)) . '.upload';
    file_put_contents($tmp, $data);
    $m = new ReflectionMethod(Attachment::class, 'ingest');
    $m->setAccessible(true);
    $res = $m->invoke(null, $tmp, $name, $userId);
    @unlink($tmp);
    return $res;
}

/** Небольшой PNG для поведенческих проверок (GD). */
function srckeyPng(): string
{
    $im = imagecreatetruecolor(8, 8);
    imagefill($im, 0, 0, imagecolorallocate($im, 10, 20, 30));
    ob_start();
    imagepng($im);
    $png = (string)ob_get_clean();
    imagedestroy($im);
    return $png;
}

/** Приватный srcKey через Reflection. */
function srckeyCall(string $srcHash, string $ext, array $s): string
{
    $m = new ReflectionMethod(AttachmentIntake::class, 'srcKey');
    $m->setAccessible(true);
    return (string)$m->invoke(null, $srcHash, $ext, $s);
}

test('src_key: ключ изображения — точная формула и версия профиля v2', function () {
    $s = Settings::attachments();
    $srcHash = hash('sha256', 'исходные байты');
    // Дефолтный профиль: thumbs=1, миниатюра 240x160, рамка 1920x1080, ресайз 1280x720.
    $expected = hash('sha256', $srcHash . '|png|v2:1:240:160:1920:1080:1280:720');
    assertSame($expected, srckeyCall($srcHash, 'png', $s));
});

test('src_key: не-изображение не зависит от настроек обработки', function () {
    $srcHash = hash('sha256', 'байты');
    $s = Settings::attachments();
    $expected = hash('sha256', $srcHash . '|txt|-');
    assertSame($expected, srckeyCall($srcHash, 'txt', $s));

    // Меняем настройки обработки изображений — ключ txt не меняется.
    $s2 = $s;
    $s2['thumbs'] = false;
    $s2['thumb_width'] = 999;
    $s2['image_max_width'] = 800;
    $s2['resize_width'] = 640;
    assertSame($expected, srckeyCall($srcHash, 'txt', $s2));
});

test('src_key: смена любого поля обработки изображений меняет ключ', function () {
    $srcHash = hash('sha256', 'байты');
    $base = Settings::attachments();
    $k0 = srckeyCall($srcHash, 'png', $base);
    $changes = [
        'thumbs'           => false,
        'thumb_width'      => $base['thumb_width'] + 1,
        'thumb_height'     => $base['thumb_height'] + 1,
        'image_max_width'  => $base['image_max_width'] + 1,
        'image_max_height' => $base['image_max_height'] + 1,
        'resize_width'     => $base['resize_width'] + 1,
        'resize_height'    => $base['resize_height'] + 1,
    ];
    foreach ($changes as $field => $value) {
        $s = $base;
        $s[$field] = $value;
        assertTrue(srckeyCall($srcHash, 'png', $s) !== $k0, 'поле ' . $field . ' должно менять src_key');
    }
});

test('src_key: изображение переиспользуется при тех же настройках и пересоздаётся при смене профиля', function () {
    if (!function_exists('imagecreatetruecolor')) {
        assertTrue(true, 'GD недоступен — проверка изображений пропущена');
        return;
    }
    $png = srckeyPng();
    $a = srckeyUpload(10, 'a.png', $png);
    assertTrue(!empty($a['ok']));
    $ra = Attachment::find((int)$a['attachment']['id']);

    // Те же настройки — дедуп-попадание, ключ тот же.
    $b = srckeyUpload(10, 'b.png', $png);
    assertTrue(!empty($b['ok']));
    $rb = Attachment::find((int)$b['attachment']['id']);
    assertSame($ra['src_key'], $rb['src_key'], 'при тех же настройках ключ совпадает');
    assertSame(1, Attachment::dedupStats()['hits'], 'вторая загрузка — попадание');

    // Смена профиля обработки — ключ меняется, переиспользования нет.
    $s = Settings::attachments();
    $s['resize_width'] = 640;
    Settings::saveAttachments($s);
    resetLocalSnapshots();

    $c = srckeyUpload(10, 'c.png', $png);
    assertTrue(!empty($c['ok']));
    $rc = Attachment::find((int)$c['attachment']['id']);
    assertTrue($rc['src_key'] !== $ra['src_key'], 'профиль сменил ключ');
    assertSame(1, Attachment::dedupStats()['hits'], 'третья загрузка — не попадание');
    assertSame(2, Attachment::dedupStats()['misses'], 'первая и третья — промахи, вторая — попадание');
    // 8x8 не ресайзится: байты те же, блоб контент-адресуемый — дубля файла нет.
    assertSame($ra['hash'], $rc['hash'], 'содержимое то же — блоб не дублирован');
});

test('src_key: не-изображение переиспользуется даже после смены настроек обработки', function () {
    $data = 'общий текст';
    $a = srckeyUpload(10, 'a.txt', $data);
    assertTrue(!empty($a['ok']));
    $ra = Attachment::find((int)$a['attachment']['id']);

    $s = Settings::attachments();
    $s['resize_width'] = 640;
    $s['thumbs'] = false;
    Settings::saveAttachments($s);
    resetLocalSnapshots();

    $b = srckeyUpload(10, 'b.txt', $data);
    assertTrue(!empty($b['ok']));
    $rb = Attachment::find((int)$b['attachment']['id']);
    assertSame($ra['src_key'], $rb['src_key'], 'профиль изображений не влияет на txt');
    assertSame(1, Attachment::dedupStats()['hits'], 'вторая загрузка — попадание');
    assertSame(1, (int)Db::scalar('SELECT COUNT(*) FROM attachment_blobs'), 'файл не дублирован');
});

test('src_key: пробник изображения промахивается после смены профиля обработки', function () {
    if (!function_exists('imagecreatetruecolor')) {
        assertTrue(true, 'GD недоступен — проверка изображений пропущена');
        return;
    }
    $png = srckeyPng();
    $a = srckeyUpload(10, 'a.png', $png);
    assertTrue(!empty($a['ok']));
    $srcHash = hash('sha256', $png);

    // При тех же настройках пробник находит своё содержимое без передачи байтов.
    $hit = Attachment::probe($srcHash, 'copy.png', strlen($png), 10);
    assertTrue(!empty($hit['ok']) && !empty($hit['reused']), 'свой черновик находится пробником');

    // Смена профиля обработки — ключ другой, пробник промахивается.
    $s = Settings::attachments();
    $s['resize_width'] = 640;
    Settings::saveAttachments($s);
    resetLocalSnapshots();

    $miss = Attachment::probe($srcHash, 'copy2.png', strlen($png), 10);
    assertFalse(!empty($miss['ok']));
    assertTrue(!empty($miss['miss']), 'смена профиля — пробник промахивается');
});