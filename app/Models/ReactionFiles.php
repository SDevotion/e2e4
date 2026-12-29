<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;
use App\Core\Files;
use App\Core\ImageMeta;
use App\Core\Upload;

/**
 * Файловая сторона реакций: проверка загружаемой картинки и уборка
 * файлов-сирот. Вынесено из Reaction — там это были политики байтов и
 * cron-проход, а не работа с каталогом и отметками.
 *
 * Правила приёма (без ресайза, анимация GIF/WebP сохраняется) и потолок
 * пикселей до декодирования живут здесь; байтовые хелперы — в ImageMeta,
 * транспортная проверка HTTP-загрузки — в Upload. Реестр форматов (TYPE)
 * переехал вместе с проверкой: он нужен только ей.
 *
 * Уборка вызывается cron-группой «dedup», не веб-запросом; грейс против
 * гонки с параллельной записью прежний. Имя файла строит Reaction::rel —
 * единая точка правила именования (id + версия байтов).
 */
final class ReactionFiles
{
    /** Жёсткий потолок пикселей до декодирования (decompression-bomb). */
    private const MAX_PIXELS = 4000000;

    /**
     * Файлы моложе этого срока уборка не трогает вообще. Окно закрывает гонку
     * с параллельной записью: у файла, который прямо сейчас кладёт соседний
     * процесс, mtime свежий. Без него уборка снесла бы либо новую картинку
     * ещё не закоммиченного создания, либо цель чужой замены расширения.
     */
    private const GC_GRACE_SEC = 300;

    private const TYPE = [
        'png' => IMAGETYPE_PNG, 'jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG,
        'webp' => IMAGETYPE_WEBP, 'gif' => IMAGETYPE_GIF,
    ];

    /**
     * Проверка файла реакции: размер в КБ, whitelist форматов, реальный тип
     * изображения, размеры в пикселях (без ресайза — анимация сохраняется),
     * потолок пикселей до декодирования, лосслессный стриппинг метаданных.
     *
     * @param array $file элемент $_FILES
     * @param array $s    Settings::reactions()
     * @return array{ok: bool, error?: string, raw?: string, ext?: string, width?: int, height?: int, size?: int}
     */
    public static function validateUpload(array $file, array $s): array
    {
        $up = Upload::check($file);
        if (empty($up['ok'])) return ['ok' => false, 'error' => (string)$up['error']];
        $tmp = (string)$up['tmp'];

        $size = (int)@filesize($tmp);
        if ($size <= 0) return ['ok' => false, 'error' => 'Пустой файл.'];
        if ($size > $s['max_file_kb'] * 1024) {
            return ['ok' => false, 'error' => 'Файл больше ' . $s['max_file_kb'] . ' КБ.'];
        }

        $name = basename(str_replace('\\', '/', (string)($file['name'] ?? '')));
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!isset(self::TYPE[$ext]) || !in_array($ext, $s['formats'], true)) {
            return ['ok' => false, 'error' => 'Формат «' . $ext . '» не разрешён. Доступны: ' . implode(', ', $s['formats']) . '.'];
        }

        $raw = @file_get_contents($tmp);
        if ($raw === false) return ['ok' => false, 'error' => 'Не удалось прочитать загруженный файл.'];

        $info = @getimagesizefromstring($raw);
        if ($info === false || (int)$info[2] !== self::TYPE[$ext]) {
            return ['ok' => false, 'error' => 'Файл не является корректным изображением формата ' . $ext . '.'];
        }
        $w = (int)$info[0];
        $h = (int)$info[1];
        if ($w <= 0 || $h <= 0 || $w * $h > self::MAX_PIXELS) {
            return ['ok' => false, 'error' => 'Недопустимый размер изображения.'];
        }
        if ($w > $s['max_width'] || $h > $s['max_height']) {
            return ['ok' => false, 'error' => 'Изображение больше ' . $s['max_width'] . '×' . $s['max_height']
                . ' пикселей (загружено ' . $w . '×' . $h . '). Уменьшите его перед загрузкой.'];
        }

        $raw = ImageMeta::stripImageMetadata($raw, $ext);
        return ['ok' => true, 'raw' => $raw, 'ext' => $ext, 'width' => $w, 'height' => $h, 'size' => strlen($raw)];
    }

    /**
     * Уборка файловой части реакций. Вызывается cron-группой «dedup»,
     * а не веб-запросом. Два правила:
     *  - id мёртв (аккаунт удалён, личные реакции ушли FK-каскадом) — файл
     *    сирота, снимаем сразу;
     *  - id жив — храним только файл текущей версии строки (ext + хэш).
     *    Прочие файлы того же id — мусор после смены картинки: раньше они
     *    оставались навсегда, потому что уборка судила по одной живости id.
     * Сирот убираем сразу, а вот файлы ЖИВОГО id — только если они не свежие
     * (GC_GRACE_SEC): их прямо сейчас может писать параллельная правка.
     * Запрос живости идёт пачками по 500 — не упереться в лимит переменных
     * SQLite. Сайдкаров .lock рядом с картинками нет: замки реакций из пула.
     */
    public static function gcFiles(): int
    {
        $dir = STORAGE_PATH . '/reactions';
        if (!is_dir($dir)) return 0;
        $byId = [];
        foreach (@scandir($dir) ?: [] as $name) {
            if (preg_match('/^(\d+)(?:-[0-9a-f]{16})?\.(png|jpg|jpeg|webp|gif)$/', $name, $m) === 1) {
                $byId[(int)$m[1]][] = 'reactions/' . $name;
            }
        }
        if ($byId === []) return 0;
        $alive = [];
        foreach (array_chunk(array_keys($byId), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach (Db::rows('SELECT id, ext, hash FROM reactions WHERE id IN (' . $in . ')', $chunk) as $r) {
                $alive[(int)$r['id']] = Reaction::rel((int)$r['id'], (string)$r['ext'], (string)$r['hash']);
            }
        }
        $grace = time() - self::GC_GRACE_SEC;
        $removed = 0;
        foreach ($byId as $id => $rels) {
            $current = $alive[$id] ?? null;
            foreach ($rels as $rel) {
                if ($current === null) {
                    // Мёртвый id — сирота, убираем сразу: живой строки у файла
                    // нет и появиться она уже не может (id не переиспользуется).
                    if (Files::deleteFile($rel)) $removed++;
                    continue;
                }
                if ($rel === $current) continue;
                // Файл живого id другой версии: мусор после смены картинки,
                // но только если он не свежий — сейчас его может писать
                // параллельная правка, у неё mtime всегда новый.
                clearstatcache(true, STORAGE_PATH . '/' . $rel);
                $mtime = @filemtime(STORAGE_PATH . '/' . $rel);
                if ($mtime !== false && $mtime > $grace) continue;
                if (Files::deleteFile($rel)) $removed++;
            }
        }
        return $removed;
    }
}