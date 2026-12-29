<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Байтовые хелперы изображений без GD и без I/O: лосслессный стриппинг
 * метаданных (JPEG/PNG/GIF/WebP) и сканирование GIF/WebP на анимацию.
 *
 * Вынесено из Models\Reaction и Models\Attachment, где код был побайтово
 * идентичен (осознанная копия «чтобы не менять модель вложений» — решение
 * пересмотрено: компонент чистый, без состояния, без обращений к БД/файлам,
 * поэтому общий код не связывает модели ни транзакциями, ни блокировками).
 *
 * Контракт: при любой неоднозначности разбора возвращается оригинал
 * (fail-safe) — пиксели не страдают никогда. Анимация GIF/WebP сохраняется.
 * Потолок пикселей (decompression-bomb) и ресайз — НЕ здесь: это политики
 * моделей (у вложений GD-ресайз, у реакций отказ при превышении).
 */
final class ImageMeta
{
    /**
     * Лосслессное стирание метаданных изображения. При любой неоднозначности
     * разбора возвращается оригинал (fail-safe) — пиксели не страдают никогда.
     */
    public static function stripImageMetadata(string $raw, string $ext): string
    {
        return match ($ext) {
            'jpg', 'jpeg' => self::jpegStripMetadata($raw),
            'png'         => self::pngStripMetadata($raw),
            'gif'         => self::gifScan($raw, true)[0],
            'webp'        => self::webpScan($raw, true)[0],
            default       => $raw,
        };
    }

    /**
     * JPEG: вырезает APP1(Exif/XMP), APP13(IPTC/Photoshop) и COM до SOS.
     * APP0(JFIF), APP2(ICC), APP14(Adobe) и прочие сегменты сохраняются;
     * энтропийные данные после SOS не трогаются.
     */
    private static function jpegStripMetadata(string $raw): string
    {
        $n = strlen($raw);
        if ($n < 4 || substr($raw, 0, 2) !== "\xFF\xD8") return $raw;

        $out = "\xFF\xD8";
        $i = 2;
        while ($i + 2 <= $n) {
            if ($raw[$i] !== "\xFF") return $raw;
            $j = $i + 1;
            while ($j < $n && $raw[$j] === "\xFF") $j++;
            if ($j >= $n) return $raw;
            $marker = ord($raw[$j]);
            $i = $j + 1;

            if ($marker === 0xDA || $marker === 0xD9) {
                return $out . substr($raw, $j - 1);
            }
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                $out .= "\xFF" . chr($marker);
                continue;
            }
            if ($i + 2 > $n) return $raw;
            $len = (ord($raw[$i]) << 8) | ord($raw[$i + 1]);
            if ($len < 2 || $i + $len > $n) return $raw;
            $payload = substr($raw, $i + 2, $len - 2);

            $drop = ($marker === 0xFE) || ($marker === 0xED);
            if (!$drop && $marker === 0xE1) {
                $drop = str_starts_with($payload, "Exif\x00\x00")
                    || str_starts_with($payload, "http://ns.adobe.com/xap/1.0/\x00")
                    || str_starts_with($payload, "http://ns.adobe.com/xmp/extension/\x00");
            }
            if (!$drop) $out .= substr($raw, $i - 2, $len + 2);
            $i += $len;
        }
        return $raw;
    }

    private static function pngStripMetadata(string $raw): string
    {
        $n = strlen($raw);
        if ($n < 8 || substr($raw, 0, 8) !== "\x89PNG\r\n\x1a\n") return $raw;
        $drop = ['tEXt' => true, 'iTXt' => true, 'zTXt' => true, 'eXIf' => true, 'tIME' => true];
        $out = substr($raw, 0, 8);
        $i = 8;
        while ($i + 12 <= $n) {
            $len = unpack('N', substr($raw, $i, 4))[1];
            $type = substr($raw, $i + 4, 4);
            $total = 12 + $len;
            if ($i + $total > $n) return $raw;
            if (!isset($drop[$type])) $out .= substr($raw, $i, $total);
            $i += $total;
            if ($type === 'IEND') return $i === $n ? $out : $raw;
        }
        return $raw;
    }

    /**
     * Обход блоков GIF: считает кадры и (при $strip) вырезает comment-расширения
     * и XMP-расширение приложения. NETSCAPE2.0 (цикл анимации) сохраняется.
     * @return array{0:string,1:int} [байты, число кадров]
     */
    public static function gifScan(string $raw, bool $strip): array
    {
        $n = strlen($raw);
        $sig = substr($raw, 0, 6);
        if ($n < 13 || ($sig !== 'GIF87a' && $sig !== 'GIF89a')) return [$raw, 0];

        $out = substr($raw, 0, 13);
        $i = 13;
        $flags = ord($raw[10]);
        if ($flags & 0x80) {
            $gct = 3 * (1 << (($flags & 0x07) + 1));
            if ($i + $gct > $n) return [$raw, 0];
            $out .= substr($raw, $i, $gct);
            $i += $gct;
        }

        $frames = 0;
        while ($i < $n) {
            $b = ord($raw[$i]);
            if ($b === 0x3B) {
                return [$out . substr($raw, $i), $frames];
            }
            if ($b === 0x21) {
                if ($i + 2 > $n) return [$raw, 0];
                $label = ord($raw[$i + 1]);
                $start = $i;
                $i += 2;
                while ($i < $n) {
                    $len = ord($raw[$i]);
                    $i++;
                    if ($len === 0) break;
                    if ($i + $len > $n) return [$raw, 0];
                    $i += $len;
                }
                $drop = false;
                if ($strip) {
                    if ($label === 0xFE) $drop = true;
                    elseif ($label === 0xFF && $start + 14 <= $n && substr($raw, $start + 3, 8) === 'XMP Data') $drop = true;
                }
                if (!$drop) $out .= substr($raw, $start, $i - $start);
                continue;
            }
            if ($b === 0x2C) {
                $frames++;
                if ($i + 10 > $n) return [$raw, 0];
                $out .= substr($raw, $i, 10);
                $lf = ord($raw[$i + 9]);
                $i += 10;
                if ($lf & 0x80) {
                    $lct = 3 * (1 << (($lf & 0x07) + 1));
                    if ($i + $lct > $n) return [$raw, 0];
                    $out .= substr($raw, $i, $lct);
                    $i += $lct;
                }
                if ($i >= $n) return [$raw, 0];
                $out .= $raw[$i];
                $i++;
                while ($i < $n) {
                    $len = ord($raw[$i]);
                    $out .= $raw[$i];
                    $i++;
                    if ($len === 0) break;
                    if ($i + $len > $n) return [$raw, 0];
                    $out .= substr($raw, $i, $len);
                    $i += $len;
                }
                continue;
            }
            return [$raw, 0];
        }
        return [$raw, 0];
    }

    /**
     * WebP (RIFF): считает анимацию (VP8X ANIM) и при $strip вырезает чанки
     * EXIF/XMP, сбрасывая их флаги в VP8X и пересчитывая размер RIFF.
     * @return array{0:string,1:bool} [байты, анимированный]
     */
    public static function webpScan(string $raw, bool $strip): array
    {
        $n = strlen($raw);
        if ($n < 12 || substr($raw, 0, 4) !== 'RIFF' || substr($raw, 8, 4) !== 'WEBP') return [$raw, false];
        $riffSize = unpack('V', substr($raw, 4, 4))[1];
        $end = 8 + $riffSize;
        if ($end > $n) return [$raw, false];

        $animated = false;
        $changed = false;
        $chunks = [];
        $i = 12;
        while ($i + 8 <= $end) {
            $fourcc = substr($raw, $i, 4);
            $size = unpack('V', substr($raw, $i + 4, 4))[1];
            $padded = $size + ($size & 1);
            if ($i + 8 + $padded > $end) return [$raw, false];
            $payload = substr($raw, $i + 8, $size);

            if ($fourcc === 'VP8X' && $size >= 10) {
                $flags = ord($payload[0]);
                if ($flags & 0x02) $animated = true;
                if ($strip) {
                    $newFlags = $flags & ~0x08 & ~0x04;
                    if ($newFlags !== $flags) {
                        $payload[0] = chr($newFlags);
                        $changed = true;
                    }
                }
            }
            if ($strip && ($fourcc === 'EXIF' || $fourcc === 'XMP ')) {
                $changed = true;
            } else {
                $chunks[] = $fourcc . pack('V', $size) . $payload . str_repeat("\x00", $size & 1);
            }
            $i += 8 + $padded;
        }
        if ($i !== $end) return [$raw, false];
        if (!$strip || !$changed) return [$raw, $animated];
        $body = 'WEBP' . implode('', $chunks);
        return ['RIFF' . pack('V', strlen($body)) . $body, $animated];
    }
}