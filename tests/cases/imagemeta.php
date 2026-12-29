<?php
declare(strict_types=1);

use App\Core\ImageMeta;

/**
 * Байтовые фикстуры форматов для App\Core\ImageMeta (этап 2 рефакторинга).
 *
 * Компонент вынесен из Attachment/Reaction, где был побайтово идентичен, но
 * проверялся только косвенно (загрузка целиком). Здесь закреплены его
 * контракты на рукотворных файлах: что вырезается, что сохраняется, сколько
 * кадров насчитано и что при любой неоднозначности разбора возвращается
 * ОРИГИНАЛ (fail-safe — пиксели не страдают никогда).
 *
 * Фикстуры собираются побайтово, а не через GD: GD не умеет писать
 * многокадровые GIF/анимированный WebP и не кладёт EXIF/XMP-сегменты.
 */

/** JPEG-сегмент: маркер + длина (включая сами 2 байта длины) + полезное. */
function imSeg(string $marker, string $payload): string
{
    return "\xFF" . $marker . pack('n', strlen($payload) + 2) . $payload;
}

/** JPEG: SOI + сегменты + SOS + энтропийные данные + EOI. */
function imJpeg(array $segments, string $tail = "\x00\x11\x22\x33\xFF\xD9"): string
{
    return "\xFF\xD8" . implode('', $segments) . imSeg("\xDA", "\x00\x0C\x03") . $tail;
}

function imPngChunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

function imPng(array $chunks, string $trailing = ''): string
{
    return "\x89PNG\r\n\x1a\n" . implode('', $chunks) . $trailing;
}

/** Дескриптор кадра GIF + минимальный LZW-поток (сканер байтов его не декодирует). */
function imGifFrame(): string
{
    return "\x2C" . pack('vvvv', 0, 0, 1, 1) . "\x00"   // дескриптор: 10 байт, без LCT
        . "\x02" . "\x01\x04" . "\x00";                  // min code size + блок + терминатор
}

/** Расширение GIF: 0x21 + метка + подблоки + терминатор. */
function imGifExt(string $label, string $payload): string
{
    return "\x21" . $label . chr(strlen($payload)) . $payload . "\x00";
}

function imGif(array $parts, string $sig = 'GIF89a'): string
{
    // Заголовок (6) + логический экран (7): 1x1, без глобальной палитры.
    return $sig . pack('vv', 1, 1) . "\x00\x00\x00" . implode('', $parts) . "\x3B";
}

function imWebpChunk(string $fourcc, string $payload): string
{
    return $fourcc . pack('V', strlen($payload)) . $payload . str_repeat("\x00", strlen($payload) & 1);
}

function imWebp(array $chunks, ?int $riffSize = null): string
{
    $body = 'WEBP' . implode('', $chunks);
    return 'RIFF' . pack('V', $riffSize ?? strlen($body)) . $body;
}

/** VP8X: флаги (ANIM=0x02, EXIF=0x08, XMP=0x04) + резерв + размеры-1 (3 байта LE). */
function imVp8x(int $flags): string
{
    return imWebpChunk('VP8X', chr($flags) . "\x00\x00\x00" . "\x00\x00\x00" . "\x00\x00\x00");
}

// ---------- JPEG ----------

test('imagemeta: JPEG вырезает Exif/XMP/IPTC/COM, сохраняя JFIF/ICC и пиксели', function () {
    $jfif = imSeg("\xE0", "JFIF\x00\x01\x02");
    $exif = imSeg("\xE1", "Exif\x00\x00II\x2A\x00");
    $xmp  = imSeg("\xE1", "http://ns.adobe.com/xap/1.0/\x00<xmp/>");
    $xmpExt = imSeg("\xE1", "http://ns.adobe.com/xmp/extension/\x00<data/>");
    $app1other = imSeg("\xE1", 'urn:example:keep');
    $icc  = imSeg("\xE2", "ICC_PROFILE\x00\x01\x01");
    $iptc = imSeg("\xED", 'Photoshop 3.0');
    $com  = imSeg("\xFE", 'комментарий');
    $sos  = imSeg("\xDA", "\x00\x0C\x03") . "\x00\x11\x22\x33\xFF\xD9";

    $raw = "\xFF\xD8" . $jfif . $exif . $xmp . $xmpExt . $app1other . $icc . $iptc . $com . $sos;
    $out = ImageMeta::stripImageMetadata($raw, 'jpg');

    assertSame("\xFF\xD8" . $jfif . $app1other . $icc . $sos, $out, 'остались только немета-сегменты');
    assertTrue(str_contains($out, "ICC_PROFILE\x00"), 'ICC-профиль сохранён');
    assertFalse(str_contains($out, 'Exif'), 'Exif вырезан');
    assertFalse(str_contains($out, 'Photoshop'), 'IPTC вырезан');
    assertSame($out, ImageMeta::stripImageMetadata($raw, 'jpeg'), 'jpeg — тот же путь, что jpg');
});

test('imagemeta: JPEG без метаданных не меняется, TEM/RSTn сохраняются', function () {
    $clean = imJpeg([imSeg("\xE0", "JFIF\x00\x01\x02"), imSeg("\xDB", "\x00\x08\x08")]);
    assertSame($clean, ImageMeta::stripImageMetadata($clean, 'jpg'), 'нечего вырезать — байты те же');

    $withMarkers = "\xFF\xD8" . "\xFF\x01" . "\xFF\xD0" . imSeg("\xFE", 'x')
        . imSeg("\xDA", "\x00\x0C\x03") . "\xFF\xD9";
    $out = ImageMeta::stripImageMetadata($withMarkers, 'jpg');
    assertSame("\xFF\xD8\xFF\x01\xFF\xD0" . imSeg("\xDA", "\x00\x0C\x03") . "\xFF\xD9", $out,
        'одиночные маркеры TEM/RSTn не теряются');
});

test('imagemeta: JPEG fail-safe — битая длина, обрезанный файл, не-JPEG', function () {
    // Длина сегента больше остатка файла.
    $bad = "\xFF\xD8" . "\xFF\xE1" . pack('n', 500) . 'Exif';
    assertSame($bad, ImageMeta::stripImageMetadata($bad, 'jpg'), 'обрезанная длина — оригинал');

    // Длина меньше 2 (некорректный сегмент).
    $bad2 = "\xFF\xD8" . "\xFF\xE1" . pack('n', 1) . 'xx';
    assertSame($bad2, ImageMeta::stripImageMetadata($bad2, 'jpg'));

    // Нет маркера там, где он ожидается.
    $bad3 = "\xFF\xD8" . 'не маркер';
    assertSame($bad3, ImageMeta::stripImageMetadata($bad3, 'jpg'));

    // Совсем не JPEG и пустая строка.
    assertSame('GIF89a', ImageMeta::stripImageMetadata('GIF89a', 'jpg'));
    assertSame('', ImageMeta::stripImageMetadata('', 'jpg'));
    assertSame("\xFF", ImageMeta::stripImageMetadata("\xFF", 'jpg'));
});

// ---------- PNG ----------

test('imagemeta: PNG вырезает tEXt/iTXt/zTXt/eXIf/tIME, критические чанки целы', function () {
    $ihdr = imPngChunk('IHDR', pack('NN', 1, 1) . "\x08\x02\x00\x00\x00");
    $text = imPngChunk('tEXt', "Comment\x00секрет");
    $itxt = imPngChunk('iTXt', "XML\x00\x00\x00\x00\x00<xmp/>");
    $ztxt = imPngChunk('zTXt', "Software\x00\x00x");
    $exif = imPngChunk('eXIf', "II\x2A\x00");
    $time = imPngChunk('tIME', "\x07\xE9\x01\x01\x00\x00\x00");
    $plte = imPngChunk('PLTE', "\xFF\x00\x00");
    $idat = imPngChunk('IDAT', "\x78\x9C\x63\x00\x00\x00\x02\x00\x01");
    $iend = imPngChunk('IEND', '');

    $raw = imPng([$ihdr, $text, $itxt, $ztxt, $exif, $time, $plte, $idat, $iend]);
    $out = ImageMeta::stripImageMetadata($raw, 'png');

    assertSame(imPng([$ihdr, $plte, $idat, $iend]), $out, 'метаданные вырезаны, порядок и CRC сохранены');
    assertFalse(str_contains($out, 'секрет'), 'текстовый комментарий ушёл');
    assertFalse(str_contains($out, 'eXIf'));
});

test('imagemeta: PNG fail-safe — мусор после IEND, обрезанный чанк, чужая сигнатура', function () {
    $ihdr = imPngChunk('IHDR', pack('NN', 1, 1) . "\x08\x02\x00\x00\x00");
    $iend = imPngChunk('IEND', '');

    $trailing = imPng([$ihdr, $iend], 'хвост');
    assertSame($trailing, ImageMeta::stripImageMetadata($trailing, 'png'), 'байты после IEND — оригинал');

    $truncated = "\x89PNG\r\n\x1a\n" . pack('N', 100) . 'tEXt' . 'коротко';
    assertSame($truncated, ImageMeta::stripImageMetadata($truncated, 'png'));

    $noIend = imPng([$ihdr, imPngChunk('tEXt', "a\x00b")]);
    assertSame($noIend, ImageMeta::stripImageMetadata($noIend, 'png'), 'без IEND разбор не завершён — оригинал');

    assertSame("\x89PNG\r\n\x1a", ImageMeta::stripImageMetadata("\x89PNG\r\n\x1a", 'png'));
});

// ---------- GIF ----------

test('imagemeta: GIF считает кадры и вырезает comment/XMP, сохраняя NETSCAPE', function () {
    $netscape = imGifExt("\xFF", 'NETSCAPE2.0' . "\x03\x01\x00\x00");
    $comment  = imGifExt("\xFE", 'секретный комментарий');
    $xmp      = imGifExt("\xFF", 'XMP DataXMP<xmp/>');
    $frame    = imGifFrame();

    $raw = imGif([$netscape, $comment, $frame, $xmp, $frame]);

    [$scanned, $frames] = ImageMeta::gifScan($raw, false);
    assertSame(2, $frames, 'два кадра — анимация');
    assertSame($raw, $scanned, 'без strip байты не меняются');

    [$stripped, $frames2] = ImageMeta::gifScan($raw, true);
    assertSame(2, $frames2, 'стриппинг не меняет число кадров');
    assertSame(imGif([$netscape, $frame, $frame]), $stripped, 'comment и XMP вырезаны, цикл анимации сохранён');
    assertFalse(str_contains($stripped, 'секретный'));
    assertTrue(str_contains($stripped, 'NETSCAPE2.0'), 'NETSCAPE2.0 остаётся — иначе анимация не зациклится');
    assertSame($stripped, ImageMeta::stripImageMetadata($raw, 'gif'));
});

test('imagemeta: GIF один кадр — не анимация, глобальная палитра сохраняется', function () {
    $gct = str_repeat("\x10\x20\x30", 2); // 2 цвета
    $raw = 'GIF87a' . pack('vv', 1, 1) . "\x80\x00\x00" . $gct . imGifFrame() . "\x3B";

    [$bytes, $frames] = ImageMeta::gifScan($raw, false);
    assertSame(1, $frames, 'один кадр');
    assertSame($raw, $bytes);
    assertTrue(str_contains($bytes, $gct), 'глобальная палитра на месте');
});

test('imagemeta: GIF fail-safe — чужая сигнатура, обрезанная палитра, неизвестный блок', function () {
    $raw = imGif([imGifFrame()]);
    $notGif = 'NOTGIF' . substr($raw, 6);
    assertSame([$notGif, 0], ImageMeta::gifScan($notGif, false), 'чужая сигнатура — вход без изменений');
    $shortGif = substr($raw, 0, 8);
    assertSame([$shortGif, 0], ImageMeta::gifScan($shortGif, false), 'короче заголовка');

    // Флаг глобальной палитры стоит, а самой палитры нет.
    $badGct = 'GIF89a' . pack('vv', 1, 1) . "\x87\x00\x00";
    assertSame([$badGct, 0], ImageMeta::gifScan($badGct, false));

    // Неизвестный тип блока вместо кадра/расширения/трейлера.
    $badBlock = imGif([]);
    $badBlock = substr($badBlock, 0, 13) . "\x99" . "\x3B";
    assertSame([$badBlock, 0], ImageMeta::gifScan($badBlock, false));
});

// ---------- WebP ----------

test('imagemeta: WebP вырезает EXIF/XMP, сбрасывает их флаги и пересчитывает RIFF', function () {
    $vp8x = imVp8x(0x02 | 0x08 | 0x04);       // ANIM + EXIF + XMP
    $anim = imWebpChunk('ANIM', "\x00\x00\x00\x00");
    $exif = imWebpChunk('EXIF', "II\x2A\x00");
    $xmp  = imWebpChunk('XMP ', '<xmp/>');
    $vp8  = imWebpChunk('VP8 ', "\x30\x01\x00\x9D\x01\x2A");

    $raw = imWebp([$vp8x, $anim, $exif, $xmp, $vp8]);
    [$stripped, $animated] = ImageMeta::webpScan($raw, true);

    assertTrue($animated, 'анимация распознана по флагу ANIM');
    assertSame(imWebp([imVp8x(0x02), $anim, $vp8]), $stripped, 'EXIF/XMP ушли, флаги сброшены, размер пересчитан');
    assertFalse(str_contains($stripped, 'EXIF'));
    assertFalse(str_contains($stripped, 'XMP '));
    assertSame($stripped, ImageMeta::stripImageMetadata($raw, 'webp'));

    [$scanned, $animated2] = ImageMeta::webpScan($raw, false);
    assertSame($raw, $scanned, 'без strip байты те же');
    assertTrue($animated2);
});

test('imagemeta: WebP нечётный чанк выравнивается, без метаданных байты те же', function () {
    $odd = imWebpChunk('VP8L', "\x2F\x00\x00\x00\x10"); // 5 байт — нечётная длина
    $raw = imWebp([imVp8x(0x08), $odd]);                 // только EXIF-флаг, самого чанка нет
    [$stripped, $animated] = ImageMeta::webpScan($raw, true);

    assertFalse($animated);
    assertSame(imWebp([imVp8x(0x00), $odd]), $stripped, 'флаг сброшен, паддинг нечётного чанка сохранён');

    $clean = imWebp([imVp8x(0x02), $odd]);
    [$same, $anim] = ImageMeta::webpScan($clean, true);
    assertSame($clean, $same, 'вырезать нечего — оригинал');
    assertTrue($anim);
});

test('imagemeta: WebP fail-safe — битый размер RIFF, обрезанный чанк, не WebP', function () {
    $chunk = imWebpChunk('EXIF', 'abcd');
    $badSize = imWebp([imVp8x(0x08), $chunk], 9999);
    assertSame([$badSize, false], ImageMeta::webpScan($badSize, true), 'RIFF больше файла');

    $truncated = 'RIFF' . pack('V', 4 + 8 + 20) . 'WEBP' . 'EXIF' . pack('V', 20) . '短';
    assertSame([$truncated, false], ImageMeta::webpScan($truncated, true));

    // Заявленный размер RIFF авторитетен: байты ЗА ним — мусор, при стриппинге
    // они отбрасываются (пересборка идёт по чанкам внутри заявленной длины).
    $tail = imWebp([imVp8x(0x08), $chunk], 4 + strlen(imVp8x(0x08)));
    [$cut, $anim] = ImageMeta::webpScan($tail, true);
    assertFalse($anim);
    assertSame(imWebp([imVp8x(0x00)]), $cut, 'хвост за заявленным размером отброшен');

    // Заявленный размер не совпадает с границей чанка — обход не сходится, оригинал.
    $misaligned = imWebp([imVp8x(0x08), $chunk], 4 + strlen(imVp8x(0x08)) + 5);
    assertSame([$misaligned, false], ImageMeta::webpScan($misaligned, true));

    $notWebp = 'RIFF' . pack('V', 4) . 'AVI ';
    assertSame([$notWebp, false], ImageMeta::webpScan($notWebp, true));
    assertSame(['', false], ImageMeta::webpScan('', true));
});

// ---------- Диспетчер ----------

test('imagemeta: stripImageMetadata маршрутизирует по расширению, неизвестное не трогает', function () {
    $jpeg = imJpeg([imSeg("\xFE", 'x')]);
    assertTrue(ImageMeta::stripImageMetadata($jpeg, 'jpg') !== $jpeg);
    assertTrue(ImageMeta::stripImageMetadata($jpeg, 'JPG') === $jpeg, 'регистр расширения — не наша забота');

    $png = imPng([imPngChunk('IHDR', pack('NN', 1, 1) . "\x08\x02\x00\x00\x00"),
                  imPngChunk('tEXt', "a\x00b"), imPngChunk('IEND', '')]);
    assertTrue(ImageMeta::stripImageMetadata($png, 'png') !== $png);

    $unknown = 'произвольные байты';
    assertSame($unknown, ImageMeta::stripImageMetadata($unknown, 'pdf'));
    assertSame($unknown, ImageMeta::stripImageMetadata($unknown, ''));
});