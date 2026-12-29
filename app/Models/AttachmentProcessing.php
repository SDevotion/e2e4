<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\ImageMeta;

/**
 * Обработка загружаемых изображений (GD): ресайз до рамки, миниатюра-кроп,
 * EXIF-ориентация и лосслессное стирание метаданных. Вынесено из Attachment —
 * там это был самый длинный блок модели.
 *
 * Класс ЧИСТЫЙ: ни БД, ни файловой системы, ни настроек из синглтона — профиль
 * обработки приходит параметром $s (Settings::attachments()). Поэтому он не
 * участвует ни в транзакциях, ни в порядке блокировок, а его контракты можно
 * проверять на байтах напрямую.
 *
 * Стриппинг метаданных и сканирование анимации — в App\Core\ImageMeta (общий
 * компонент с Reaction); здесь остаётся политика вложений: GD-ресайз, кроп
 * миниатюры и поворот по EXIF.
 *
 * processImage меняет $raw/$width/$height ПО ССЫЛКЕ — контракт прежний:
 * вызывающий (Attachment::ingest) читает новые размеры и байты после вызова.
 */
final class AttachmentProcessing
{
    /**
     * Обработка изображения: уменьшение до рамки resize_* (если больше
     * image_max_*), миниатюра-кроп thumb_*, стирание метаданных (EXIF/IPTC/XMP/
     * комментарии) и применение EXIF-ориентации.
     *
     * Приватность: метаданные стираются ВСЕГДА, даже когда ресайз не нужен —
     * раньше оригинал с EXIF (GPS, устройство) сохранялся байт-в-байт. Стриппинг
     * лосслессный (сегменты/чанки), без перекодирования пикселей; перекодирование
     * GD происходит только при ресайзе или повороте по EXIF-ориентации.
     *
     * Анимация: ресайз через GD уплощает многокадровые GIF/WebP в первый кадр,
     * поэтому анимированные оригиналы не перекодируются (кадры сохраняются);
     * миниатюра остаётся статичным кропом первого кадра. Лимит пикселей и размера
     * файла действует до декодирования независимо.
     *
     * Без GD метаданные всё равно стираются (лосслессно), пиксели не трогаются.
     */
    public static function processImage(string &$raw, string $ext, int &$width, int &$height, array $s): ?string
    {
        $isJpeg = ($ext === 'jpg' || $ext === 'jpeg');
        $orientation = $isJpeg ? self::exifOrientation($raw) : 1;
        $animated = self::isAnimatedImage($raw, $ext);

        if (!function_exists('imagecreatetruecolor') || $width <= 0 || $height <= 0) {
            $raw = ImageMeta::stripImageMetadata($raw, $ext);
            return null;
        }
        $src = @imagecreatefromstring($raw);
        if ($src === false) {
            $raw = ImageMeta::stripImageMetadata($raw, $ext);
            return null;
        }

        $thumbData = null;
        $reencoded = false;
        $orientationFailed = false;
        try {
            // EXIF-ориентация: поворачиваем пиксели ДО ресайза/кропа, иначе
            // стриппинг EXIF «положит» фото набок (GD сам ориентацию не читает).
            if ($orientation > 1) {
                $rotated = self::applyOrientation($src, $orientation);
                if ($rotated !== $src) imagedestroy($src);
                $src = $rotated;
                if ($orientation >= 5) {
                    $tmp = $width; $width = $height; $height = $tmp;
                }
                $encoded = self::encodeImage($src, $ext);
                if ($encoded !== null) {
                    $raw = $encoded;
                    $reencoded = true;
                } else {
                    // Энкод не удался — оставляем оригинал с EXIF (браузер сам
                    // повернёт по ориентации), стриппинг ниже пропускаем.
                    $orientationFailed = true;
                }
            }

            if (!$animated && ($width > $s['image_max_width'] || $height > $s['image_max_height'])) {
                $scale = min($s['resize_width'] / $width, $s['resize_height'] / $height, 1.0);
                $nw = max(1, (int)round($width * $scale));
                $nh = max(1, (int)round($height * $scale));
                $dst = imagecreatetruecolor($nw, $nh);
                self::prepareCanvas($dst, $ext);
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $width, $height);
                $encoded = self::encodeImage($dst, $ext);
                if ($encoded !== null) {
                    $raw = $encoded;
                    $width = $nw;
                    $height = $nh;
                    $reencoded = true;
                    imagedestroy($src);
                    $src = $dst;
                } else {
                    imagedestroy($dst);
                }
            }

            // Ресайза/поворота не было — пиксели не перекодируем, только лосслессно
            // вырезаем метаданные. Перекодированный GD-выход метаданных не несёт.
            if (!$reencoded && !$orientationFailed) {
                $raw = ImageMeta::stripImageMetadata($raw, $ext);
            }

            if (!empty($s['thumbs'])) {
                $tw = (int)$s['thumb_width'];
                $th = (int)$s['thumb_height'];
                $dst = imagecreatetruecolor($tw, $th);
                self::prepareCanvas($dst, $ext);
                $scale = max($tw / $width, $th / $height);
                $sw = max(1, (int)round($tw / $scale));
                $sh = max(1, (int)round($th / $scale));
                $sx = (int)max(0, intdiv($width - $sw, 2));
                $sy = (int)max(0, intdiv($height - $sh, 2));
                imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $tw, $th, $sw, $sh);
                $thumbData = self::encodeImage($dst, $ext);
                imagedestroy($dst);
            }
        } finally {
            if ($src instanceof \GdImage) imagedestroy($src);
        }
        return $thumbData;
    }

    /** Анимированный ли оригинал (многокадровый GIF / WebP с флагом ANIM). */
    private static function isAnimatedImage(string $raw, string $ext): bool
    {
        if ($ext === 'gif') {
            return ImageMeta::gifScan($raw, false)[1] > 1;
        }
        if ($ext === 'webp') {
            return ImageMeta::webpScan($raw, false)[1];
        }
        return false;
    }

    /** EXIF Orientation (1..8) из APP1; 1 — если тега/EXIF нет или разбор не удался. */
    private static function exifOrientation(string $raw): int
    {
        $n = strlen($raw);
        if ($n < 4 || substr($raw, 0, 2) !== "\xFF\xD8") return 1;
        $i = 2;
        while ($i + 2 <= $n) {
            if ($raw[$i] !== "\xFF") return 1;
            $j = $i + 1;
            while ($j < $n && $raw[$j] === "\xFF") $j++;
            if ($j >= $n) return 1;
            $marker = ord($raw[$j]);
            $i = $j + 1;
            if ($marker === 0xDA || $marker === 0xD9) return 1;
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) continue;
            if ($i + 2 > $n) return 1;
            $len = (ord($raw[$i]) << 8) | ord($raw[$i + 1]);
            if ($len < 2 || $i + $len > $n) return 1;
            if ($marker === 0xE1) {
                $payload = substr($raw, $i + 2, $len - 2);
                if (str_starts_with($payload, "Exif\x00\x00")) {
                    return self::tiffOrientation(substr($payload, 6));
                }
            }
            $i += $len;
        }
        return 1;
    }

    /** Orientation (0x0112) из IFD0 TIFF-блока EXIF. */
    private static function tiffOrientation(string $tiff): int
    {
        $n = strlen($tiff);
        if ($n < 8) return 1;
        $bo = substr($tiff, 0, 2);
        if ($bo === 'II') $le = true;
        elseif ($bo === 'MM') $le = false;
        else return 1;

        $u16 = static function (int $o) use ($tiff, $n, $le): int {
            if ($o + 2 > $n) return 0;
            $v = unpack($le ? 'v' : 'n', substr($tiff, $o, 2));
            return $v === false ? 0 : (int)$v[1];
        };
        $u32 = static function (int $o) use ($tiff, $n, $le): int {
            if ($o + 4 > $n) return 0;
            $v = unpack($le ? 'V' : 'N', substr($tiff, $o, 4));
            return $v === false ? 0 : (int)$v[1];
        };

        if ($u16(2) !== 42) return 1;
        $ifd = $u32(4);
        if ($ifd <= 0 || $ifd + 2 > $n) return 1;
        $count = $u16($ifd);
        for ($k = 0; $k < $count; $k++) {
            $e = $ifd + 2 + $k * 12;
            if ($e + 12 > $n) return 1;
            if ($u16($e) === 0x0112) {
                $val = $u16($e + 8);
                return ($val >= 1 && $val <= 8) ? $val : 1;
            }
        }
        return 1;
    }

    /**
     * Поворот/отражение пикселей по EXIF-ориентации (GD: положительный угол —
     * против часовой). Ориентации 5..8 меняют ширину и высоту местами.
     */
    private static function applyOrientation(\GdImage $im, int $orientation): \GdImage
    {
        $flipH = static function (\GdImage $im): \GdImage {
            imageflip($im, IMG_FLIP_HORIZONTAL);
            return $im;
        };
        $rot = static function (\GdImage $im, int $deg): \GdImage {
            $r = imagerotate($im, $deg, 0);
            return $r instanceof \GdImage ? $r : $im;
        };
        return match ($orientation) {
            2 => $flipH($im),
            3 => $rot($im, 180),
            4 => (static function (\GdImage $im): \GdImage { imageflip($im, IMG_FLIP_VERTICAL); return $im; })($im),
            5 => $rot($flipH($im), 90),
            6 => $rot($im, 270),
            7 => $rot($flipH($im), 270),
            8 => $rot($im, 90),
            default => $im,
        };
    }

    /** Прозрачность для png/gif/webp, белый фон для jpeg. */
    private static function prepareCanvas(\GdImage $im, string $ext): void
    {
        if ($ext === 'jpg' || $ext === 'jpeg') {
            $white = imagecolorallocate($im, 255, 255, 255);
            imagefill($im, 0, 0, $white);
            return;
        }
        imagealphablending($im, false);
        imagesavealpha($im, true);
        $transparent = imagecolorallocatealpha($im, 0, 0, 0, 127);
        imagefill($im, 0, 0, $transparent);
    }

    private static function encodeImage(\GdImage $im, string $ext): ?string
    {
        ob_start();
        $ok = match ($ext) {
            'jpg', 'jpeg' => imagejpeg($im, null, 85),
            'png'         => imagepng($im, null, 6),
            'gif'         => imagegif($im),
            'webp'        => function_exists('imagewebp') ? imagewebp($im, null, 85) : false,
            default       => false,
        };
        $data = ob_get_clean();
        if (!$ok || $data === false || $data === '') return null;
        return $data;
    }
}