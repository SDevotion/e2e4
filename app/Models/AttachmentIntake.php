<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Blobs;
use App\Core\Db;

/**
 * Приём вложений: проверки загрузки, переиспользование по хэшу (дедуп),
 * запись блоба и строки-ссылки, пробник без передачи байтов. Вынесено из
 * Attachment — это «пишущая» сторона модели, отдельно от реестра и запросов.
 *
 * Вызывается фасадом: Attachment::create() (после проверки HTTP-загрузки в
 * App\Core\Upload) и Attachment::probe(). Приватный Attachment::ingest()
 * остался тонкой обёрткой — на него опираются тесты через Reflection, а
 * is_uploaded_file() по-прежнему единственная точка входа для HTTP.
 *
 * Порядок операций прежний: проверки → поиск переиспользования → GD-обработка
 * (AttachmentProcessing) → запись блобов (Blobs, вне транзакции) → строка
 * (insertRow, своя транзакция); при сбое строки ссылки отпускаются.
 *
 * Счётчики дедупликации живут здесь же (их пишут загрузки и пробник); сводка
 * для админки читает их через counter() — Attachment::dedupStats().
 */
final class AttachmentIntake
{
    /** Предел числа пикселей загружаемого изображения (до декодирования в GD). */
    private const MAX_IMAGE_PIXELS = 40000000; // 40 Мпикс

    /**
     * Версия профиля обработки изображений в src_key. v2: EXIF/метаданные
     * стираются всегда (в т.ч. без ресайза), учитывается EXIF-ориентация,
     * анимация GIF/WebP не убивается ресайзом. Бамп не даёт дедупу переиспользовать
     * старые блобы, сохранённые по прежним правилам.
     */
    private const IMAGE_PROFILE_VERSION = 2;

    /** Накопительные счётчики дедупликации (meta) — для админки и наблюдаемости. */
    public const C_HITS         = 'att_dedup_hits';
    public const C_MISSES       = 'att_dedup_misses';
    public const C_PROBE_HITS   = 'att_dedup_probe_hits';
    public const C_PROBE_MISSES = 'att_dedup_probe_misses';
    public const C_SAVED        = 'att_dedup_saved_bytes';
    public const C_SAVED_UP     = 'att_dedup_saved_upload_bytes';

    /**
     * Ключ переиспользования: SHA-256 исходных байтов + расширение + профиль
     * обработки изображений. Смена настроек ресайза меняет ключ — новая
     * загрузка честно проходит обработку заново. Для не-изображений профиль
     * не участвует.
     */
    private static function srcKey(string $srcHash, string $ext, array $s): string
    {
        $isImage = Attachment::isImageExt($ext);
        $profile = $isImage
            ? 'v' . self::IMAGE_PROFILE_VERSION . ':' . implode(':', [
                !empty($s['thumbs']) ? 1 : 0,
                (int)$s['thumb_width'], (int)$s['thumb_height'],
                (int)$s['image_max_width'], (int)$s['image_max_height'],
                (int)$s['resize_width'], (int)$s['resize_height'],
            ])
            : '-';
        return hash('sha256', $srcHash . '|' . $ext . '|' . $profile);
    }

    /**
     * Общая проверка приёма файла (загрузка и пробник): размер, имя,
     * расширение, лимиты черновиков. Одно место — правила не разъезжаются.
     * @return array{ok:bool,error?:string,name?:string,ext?:string,s?:array,count?:int,total?:int}
     */
    private static function accept(string $rawName, int $size, int $userId): array
    {
        $s = Settings::attachments();

        if ($size <= 0) return ['ok' => false, 'error' => 'Пустой файл.'];
        if ($size > $s['max_file_mb'] * 1048576) {
            return ['ok' => false, 'error' => 'Файл больше ' . $s['max_file_mb'] . ' МБ.'];
        }

        $name = trim($rawName);
        $name = basename(str_replace('\\', '/', $name));
        // Байтовая очистка control-символов (без /u — не даёт null на битом UTF-8).
        $name = (string)preg_replace('/[\x00-\x1F\x7F]/', '', $name);
        $name = mb_convert_encoding($name, 'UTF-8', 'UTF-8');
        $name = mb_substr(trim($name), 0, 120);
        if ($name === '') $name = 'file';

        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === '' || in_array($ext, Attachment::DENIED_EXT, true)) {
            return ['ok' => false, 'error' => 'Этот формат файла запрещён.'];
        }
        if (!in_array($ext, $s['extensions'], true)) {
            return ['ok' => false, 'error' => 'Формат «' . $ext . '» не разрешён. Доступны: ' . implode(', ', $s['extensions']) . '.'];
        }

        $drafts = Attachment::forUser($userId);
        $count  = count($drafts);
        if ($count >= $s['max_files']) {
            return ['ok' => false, 'error' => 'Достигнут лимит: не больше ' . $s['max_files'] . ' файлов.'];
        }
        $total = 0;
        foreach ($drafts as $d) $total += (int)$d['size'];
        if ($total + $size > $s['max_total_mb'] * 1048576) {
            return ['ok' => false, 'error' => 'Превышен суммарный размер вложений: не больше ' . $s['max_total_mb'] . ' МБ.'];
        }

        return ['ok' => true, 'name' => $name, 'ext' => $ext, 's' => $s, 'count' => $count, 'total' => $total];
    }

    /** Живой источник для переиспользования: блоб и миниатюра на диске. */
    private static function reusable(array $rows): ?array
    {
        foreach ($rows as $r) {
            $a = Attachment::hydrate($r);
            if (!Blobs::exists((string)$a['hash'])) continue;
            if (!empty($a['thumb']) && !Blobs::exists((string)$a['thumb_hash'])) continue;
            return $a;
        }
        return null;
    }

    private static function insertRow(array $rec): int
    {
        return (int)Db::tx(static function () use ($rec): int {
            Db::run(
                'INSERT INTO attachments(user_id, topic_id, post_id, scheduled_id, name, ext, size,
                        is_image, width, height, thumb, created_at, hash, thumb_hash, src_key)
                 VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    (int)$rec['user_id'], (int)$rec['topic_id'], (int)$rec['post_id'], (int)$rec['scheduled_id'],
                    (string)$rec['name'], (string)$rec['ext'], (int)$rec['size'],
                    !empty($rec['is_image']) ? 1 : 0, (int)$rec['width'], (int)$rec['height'],
                    !empty($rec['thumb']) ? 1 : 0, (int)$rec['created_at'],
                    (string)$rec['hash'], (string)$rec['thumb_hash'], (string)$rec['src_key'],
                ]
            );
            return (int)Db::pdo()->lastInsertId();
        });
    }

    /** Новая строка-ссылка на существующие блобы (своё имя и владелец). */
    private static function referenceRow(array $src, string $name, string $ext, int $userId, string $srcKey): array
    {
        $record = [
            'user_id'      => $userId,
            'topic_id'     => 0,
            'post_id'      => 0,
            'scheduled_id' => 0,
            'name'         => $name,
            'ext'          => $ext,
            'size'         => (int)$src['size'],
            'is_image'     => !empty($src['is_image']),
            'width'        => (int)$src['width'],
            'height'       => (int)$src['height'],
            'thumb'        => !empty($src['thumb']),
            'created_at'   => time(),
            'hash'         => (string)$src['hash'],
            'thumb_hash'   => (string)$src['thumb_hash'],
            'src_key'      => $srcKey,
        ];
        $record['id'] = self::insertRow($record);
        return $record;
    }

    /**
     * Общая часть загрузки: проверки, переиспользование по хэшу, запись блоба.
     * Отделена от create(), чтобы проверка HTTP-загрузки (App\Core\Upload,
     * is_uploaded_file) оставалась единственной точкой входа для HTTP.
     * @return array{ok: bool, error?: string, attachment?: array}
     */
    public static function ingest(string $tmp, string $rawName, int $userId): array
    {
        $fail = static fn (string $error): array => ['ok' => false, 'error' => $error];

        $size  = (int)@filesize($tmp);
        $check = self::accept($rawName, $size, $userId);
        if (empty($check['ok'])) return $fail((string)$check['error']);

        $s = $check['s']; $name = (string)$check['name']; $ext = (string)$check['ext'];

        $srcHash = @hash_file('sha256', $tmp);
        if ($srcHash === false) return $fail('Не удалось прочитать загруженный файл.');
        $srcKey = self::srcKey($srcHash, $ext, $s);

        // Такое содержимое уже есть — ссылаемся: ни GD, ни записи на диск.
        $reuse = self::reusable(Db::rows(
            'SELECT * FROM attachments WHERE src_key = ? AND ext = ? AND deleted_at = 0 ORDER BY id LIMIT 5',
            [$srcKey, $ext]
        ));
        if ($reuse !== null) {
            $record = self::referenceRow($reuse, $name, $ext, $userId, $srcKey);
            self::count(self::C_HITS);
            self::count(self::C_SAVED, (int)$reuse['size']);
            return ['ok' => true, 'attachment' => Attachment::viewRow($record)];
        }

        $raw = @file_get_contents($tmp);
        if ($raw === false) return $fail('Не удалось прочитать загруженный файл.');

        $isImage = Attachment::isImageExt($ext);
        $width = 0;
        $height = 0;
        $thumbData = null;
        if ($isImage) {
            $info = @getimagesizefromstring($raw);
            if ($info === false) return $fail('Файл «' . $name . '» не является корректным изображением.');
            $width = (int)$info[0];
            $height = (int)$info[1];
            // Защита от decompression-bomb: лимит пикселей ДО декодирования в GD.
            if ($width * $height > self::MAX_IMAGE_PIXELS) {
                return $fail('Разрешение изображения слишком велико (максимум ' . (int)(self::MAX_IMAGE_PIXELS / 1000000) . ' Мпикс).');
            }
            $thumbData = AttachmentProcessing::processImage($raw, $ext, $width, $height, $s);
            $size = strlen($raw);
        }

        $hash      = hash('sha256', $raw);
        $thumbHash = $thumbData !== null ? hash('sha256', $thumbData) : '';

        try {
            Blobs::acquire($hash, $raw);
            if ($thumbHash !== '') Blobs::acquire($thumbHash, $thumbData);
        } catch (\Throwable $e) {
            error_log('[Attachment] не удалось сохранить блоб ' . $hash . ': ' . $e->getMessage());
            return $fail('Не удалось сохранить файл. Попробуйте ещё раз.');
        }

        $record = [
            'user_id'      => $userId,
            'topic_id'     => 0,
            'post_id'      => 0,
            'scheduled_id' => 0,
            'name'         => $name,
            'ext'          => $ext,
            'size'         => $size,
            'is_image'     => $isImage,
            'width'        => $width,
            'height'       => $height,
            'thumb'        => $thumbData !== null,
            'created_at'   => time(),
            'hash'         => $hash,
            'thumb_hash'   => $thumbHash,
            'src_key'      => $srcKey,
        ];

        try {
            $record['id'] = self::insertRow($record);
        } catch (\Throwable $e) {
            // Строка не создалась — отпускаем ссылки; файл-сироту уберёт sweep.
            Blobs::release($hash);
            if ($thumbHash !== '') Blobs::release($thumbHash);
            error_log('[Attachment] не удалось создать вложение: ' . $e->getMessage());
            return $fail('Не удалось сохранить файл. Попробуйте ещё раз.');
        }

        self::count(self::C_MISSES);
        return ['ok' => true, 'attachment' => Attachment::viewRow($record)];
    }

    /**
     * Пробник: клиент прислал только SHA-256 исходного файла — байты не
     * передаются. Если такое содержимое уже есть, создаётся своя ссылка.
     *
     * Приватность: без доказательства владения переиспользуем только СВОИ
     * вложения и уже ОПУБЛИКОВАННЫЕ (post_id > 0).
     *
     * Лимиты пересчитываются по РЕАЛЬНОМУ размеру сохранённого файла, а не по
     * заявленному клиентом. Промах — не ошибка: клиент отправляет файл обычно.
     *
     * @return array{ok:bool,miss?:bool,reused?:bool,error?:string,attachment?:array}
     */
    public static function probe(string $sha256, string $rawName, int $declaredSize, int $userId): array
    {
        $miss = static fn (): array => ['ok' => false, 'miss' => true];

        if (!Attachment::probeEnabled()) return $miss();

        $sha256 = strtolower(trim($sha256));
        if (preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1) return $miss();

        $check = self::accept($rawName, $declaredSize, $userId);
        if (empty($check['ok'])) return ['ok' => false, 'miss' => false, 'error' => (string)$check['error']];

        $s    = $check['s'];
        $name = (string)$check['name'];
        $ext  = (string)$check['ext'];
        $srcKey = self::srcKey($sha256, $ext, $s);

        $src = self::reusable(Db::rows(
            'SELECT * FROM attachments
              WHERE src_key = ? AND ext = ? AND (user_id = ? OR post_id > 0) AND deleted_at = 0
              ORDER BY id LIMIT 5',
            [$srcKey, $ext, $userId]
        ));
        if ($src === null) {
            self::count(self::C_PROBE_MISSES);
            return $miss();
        }

        $storedSize = (int)$src['size'];
        if ((int)$check['count'] >= (int)$s['max_files']
            || (int)$check['total'] + $storedSize > (int)$s['max_total_mb'] * 1048576) {
            self::count(self::C_PROBE_MISSES);
            return $miss();
        }

        $record = self::referenceRow($src, $name, $ext, $userId, $srcKey);
        self::count(self::C_PROBE_HITS);
        self::count(self::C_SAVED, $storedSize);
        self::count(self::C_SAVED_UP, $declaredSize);

        return ['ok' => true, 'reused' => true, 'attachment' => Attachment::viewRow($record)];
    }

    /** Накопительный счётчик в meta (загрузки редки — два запроса не критичны). */
    private static function count(string $key, int $by = 1): void
    {
        if ($by <= 0) return;
        Db::run(
            'INSERT INTO meta(key, value) VALUES(?, ?)
             ON CONFLICT(key) DO UPDATE SET value = CAST(COALESCE(CAST(value AS INTEGER), 0) + ? AS TEXT)',
            [$key, (string)$by, $by]
        );
    }

    public static function counter(string $key): int
    {
        return (int)(Db::metaGet($key) ?? '0');
    }
}