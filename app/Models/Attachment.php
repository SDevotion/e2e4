<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;

/**
 * Вложения файлов к сообщениям.
 *
 * Хранилище: запись attachments/{id}.json (FileDB::record*), бинарники в
 * attachments/files/{id}.{ext} (+ {id}_thumb.{ext} — миниатюра). Каталог
 * storage закрыт .htaccess — файлы отдаются только через AttachmentController
 * с проверкой права attachment.view.
 *
 * Жизненный цикл: загрузка из модалки создаёт «черновик» (post_id = 0,
 * scheduled_id = 0) в журнале attachments/drafts_{userId}.
 *  - обычная публикация: bind() привязывает свои черновики к сообщению;
 *  - отложенная публикация: reserve()/syncScheduled() закрепляют черновики за
 *    записью планировщика (scheduled_id > 0, журнал attachments/scheduled_{id}),
 *    gcDrafts() их не трогает; при выпуске bind(..., $scheduledId) привязывает
 *    именно файлы этой записи, при отмене/удалении — deleteForScheduled();
 *  - мягкое удаление сообщения: moveToTrash() уезжает вместе с сообщением в
 *    trash/post_{t}_{p}/ (бинарники + манифест), восстановление — restoreFromTrash();
 *    окончательная уборка корзины (FileDB::gcTrash, 7 дней) удаляет и файлы.
 *
 * Изображения (GD): если разрешение больше image_max_width/height — картинка
 * пропорционально уменьшается до рамки resize_width × resize_height;
 * миниатюра — центральный кроп до точного thumb_width × thumb_height.
 * Перед декодированием в GD действует лимит числа пикселей (MAX_IMAGE_PIXELS).
 * Лимиты «на сообщение» (max_files / max_total_mb) проверяются и при привязке
 * (bind/reserve), учитывая уже прикреплённые файлы.
 */
final class Attachment
{
    private const MIME = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'gif' => 'image/gif', 'webp' => 'image/webp',
        'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8',
        'csv' => 'text/csv; charset=utf-8', 'json' => 'application/json',
        'zip' => 'application/zip', 'rar' => 'application/vnd.rar',
        '7z'  => 'application/x-7z-compressed', 'gz' => 'application/gzip',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4',
    ];

    /** Запрещены всегда, даже если администратор добавит их в список форматов. */
    public const DENIED_EXT = [
        'php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'phar', 'cgi', 'pl', 'py',
        'sh', 'exe', 'bat', 'cmd', 'js', 'html', 'htm', 'xhtml', 'svg', 'svgz', 'htaccess',
    ];

    private const META      = 'attachments/meta';
    private const DIR       = 'attachments';
    private const FILES     = 'attachments/files';
    private const DRAFT_TTL = 604800; // 7 дней

    /** Предел числа пикселей загружаемого изображения (до декодирования в GD). */
    private const MAX_IMAGE_PIXELS = 40000000; // 40 Мпикс

    /** Относительный путь бинарника (используется и контроллером раздачи). */
    public static function fileRel(int $id, string $ext, bool $thumb = false): string
    {
        return self::FILES . '/' . $id . ($thumb ? '_thumb' : '') . '.' . $ext;
    }

    private static function drafts(int $userId): string { return 'attachments/drafts_' . $userId; }
    private static function postIndex(int $t, int $p): string { return 'attachments/post_' . $t . '_' . $p; }
    private static function topicIndex(int $t): string { return 'attachments/topic_' . $t; }
    private static function scheduledIndex(int $id): string { return 'attachments/scheduled_' . $id; }

    public static function find(int $id): ?array
    {
        return FileDB::recordGet(self::DIR, $id);
    }

    public static function mime(array $a): string
    {
        return self::MIME[(string)($a['ext'] ?? '')] ?? 'application/octet-stream';
    }

    public static function url(int $id): string
    {
        return url('/attachment/' . $id);
    }

    public static function thumbUrl(array $a): string
    {
        return !empty($a['thumb'])
            ? url('/attachment/' . (int)$a['id'] . '/thumb')
            : self::url((int)$a['id']);
    }

    public static function formatSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            $mb = number_format($bytes / 1048576, 1, ',', '');
            // Убираем «,0» для целых мегабайт: «5,0 МБ» → «5 МБ»
            return rtrim(rtrim($mb, '0'), ',') . ' МБ';
        }
        return max(1, (int)round($bytes / 1024)) . ' КБ';
    }

    /** Строка для шаблонов и JS модалки. */
    public static function viewRow(array $a): array
    {
        return [
            'id'         => (int)$a['id'],
            'name'       => (string)$a['name'],
            'ext'        => (string)($a['ext'] ?? ''),
            'size'       => (int)$a['size'],
            'size_human' => self::formatSize((int)$a['size']),
            'is_image'   => !empty($a['is_image']),
            'url'        => self::url((int)$a['id']),
            'thumb_url'  => self::thumbUrl($a),
            'user_id'    => (int)$a['user_id'],
        ];
    }

    /** Свободные черновики пользователя (не опубликованы и не закреплены за планировщиком). */
    public static function forUser(int $userId): array
    {
        $out = [];
        foreach (FileDB::logRead(self::drafts($userId)) as $row) {
            $a = self::find((int)$row['id']);
            if ($a !== null && (int)$a['post_id'] === 0 && (int)($a['scheduled_id'] ?? 0) === 0) $out[] = $a;
        }
        return $out;
    }

    /** Вложения сообщения. */
    public static function forPost(int $topicId, int $postId): array
    {
        $out = [];
        foreach (FileDB::logRead(self::postIndex($topicId, $postId)) as $row) {
            $a = self::find((int)$row['id']);
            if ($a !== null) $out[] = $a;
        }
        return $out;
    }

    /** Файлы, закреплённые за отложенной публикацией (ещё не выпущены). */
    public static function forScheduled(int $scheduledId): array
    {
        $out = [];
        foreach (FileDB::logRead(self::scheduledIndex($scheduledId)) as $row) {
            $a = self::find((int)$row['id']);
            if ($a !== null && (int)$a['post_id'] === 0) $out[] = $a;
        }
        return $out;
    }

    /**
     * Вложения под сообщением: все, кроме вставленных в текст — вставка
     * определяется по markdown-ссылке/картинке [...](.../attachment/{id}...) в теле
     * (голое упоминание URL в коде/цитате вложение из панели не убирает).
     * @param string|null $body если передано — не читаем журнал тел повторно
     *                          (оптимизация: рендер страницы уже имеет тело).
     * @return array<int, array> строки viewRow()
     */
    public static function panelForPost(int $topicId, int $postId, ?string $body = null): array
    {
        $items = self::forPost($topicId, $postId);
        if ($items === []) return [];

        if ($body === null) $body = Post::bodyGet($topicId, $postId) ?? '';
        $out = [];
        foreach ($items as $a) {
            $id = (int)$a['id'];
            if ($body !== '' && preg_match('#\[[^\]]*\]\([^)]*/attachment/' . $id . '(?!\d)[^)]*\)#', $body) === 1) continue;
            $out[] = self::viewRow($a);
        }
        return $out;
    }

    /**
     * Компактный снапшот вложений сообщения для истории правок: id, имя, размер,
     * тип и наличие миниатюры. Хранится в ревизии, чтобы каждая версия показывала
     * свои файлы даже после их последующего удаления (живость ссылки проверяется
     * при рендере через find()).
     * @return array<int, array{id:int,name:string,size:int,is_image:bool,thumb:bool}>
     */
    public static function snapshotForPost(int $topicId, int $postId): array
    {
        return array_map(static fn (array $a): array => [
            'id'       => (int)$a['id'],
            'name'     => (string)$a['name'],
            'size'     => (int)$a['size'],
            'is_image' => !empty($a['is_image']),
            'thumb'    => !empty($a['thumb']),
        ], self::forPost($topicId, $postId));
    }

    /** Лимиты «на сообщение/публикацию»: [max_files, max_total_bytes]. */
    private static function limits(): array
    {
        $s = Settings::attachments();
        return [(int)$s['max_files'], (int)$s['max_total_mb'] * 1048576];
    }

    /** Ограничения для клиентской проверки в модалке (сервер проверяет повторно). */
    public static function jsLimits(): array
    {
        $s = Settings::attachments();
        return [
            'max_files'       => $s['max_files'],
            'max_file_bytes'  => $s['max_file_mb'] * 1048576,
            'max_total_bytes' => $s['max_total_mb'] * 1048576,
            'extensions'      => $s['extensions'],
        ];
    }

    /**
     * Загрузка файла (элемент $_FILES) в черновики пользователя.
     * @return array{ok: bool, error?: string, attachment?: array}
     */
    public static function create(array $file, int $userId): array
    {
        $s = Settings::attachments();
        $fail = static fn (string $error): array => ['ok' => false, 'error' => $error];

        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            return $fail(in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'Файл больше допустимого размера загрузки (ограничение PHP: upload_max_filesize / post_max_size).'
                : 'Не удалось загрузить файл. Попробуйте ещё раз.');
        }

        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) return $fail('Не удалось прочитать загруженный файл.');

        $size = (int)@filesize($tmp);
        if ($size <= 0) return $fail('Пустой файл.');
        if ($size > $s['max_file_mb'] * 1048576) {
            return $fail('Файл больше ' . $s['max_file_mb'] . ' МБ.');
        }

        $name = trim((string)($file['name'] ?? ''));
        $name = basename(str_replace('\\', '/', $name));
        // Байтовая очистка control-символов (без /u — не даёт null на битом UTF-8)
        // и замена невалидных UTF-8 последовательностей, чтобы имя не «схлопывалось».
        $name = (string)preg_replace('/[\x00-\x1F\x7F]/', '', $name);
        $name = mb_convert_encoding($name, 'UTF-8', 'UTF-8');
        $name = mb_substr(trim($name), 0, 120);
        if ($name === '') $name = 'file';

        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === '' || in_array($ext, self::DENIED_EXT, true)) {
            return $fail('Этот формат файла запрещён.');
        }
        if (!in_array($ext, $s['extensions'], true)) {
            return $fail('Формат «' . $ext . '» не разрешён. Доступны: ' . implode(', ', $s['extensions']) . '.');
        }

        $drafts = self::forUser($userId);
        if (count($drafts) >= $s['max_files']) {
            return $fail('Достигнут лимит: не больше ' . $s['max_files'] . ' файлов.');
        }
        $total = $size;
        foreach ($drafts as $d) $total += (int)$d['size'];
        if ($total > $s['max_total_mb'] * 1048576) {
            return $fail('Превышен суммарный размер вложений: не больше ' . $s['max_total_mb'] . ' МБ.');
        }

        $raw = @file_get_contents($tmp);
        if ($raw === false) return $fail('Не удалось прочитать загруженный файл.');

        $isImage = isset(self::MIME[$ext]) && str_starts_with(self::MIME[$ext], 'image/');
        $width = 0;
        $height = 0;
        $thumbData = null;
        if ($isImage) {
            $info = @getimagesizefromstring($raw);
            if ($info === false) return $fail('Файл «' . $name . '» не является корректным изображением.');
            $width = (int)$info[0];
            $height = (int)$info[1];
            // Защита от decompression-bomb: лимит пикселей проверяем ДО декодирования
            // в GD (imagecreatefromstring выделил бы width*height*4 байт памяти).
            if ($width * $height > self::MAX_IMAGE_PIXELS) {
                return $fail('Разрешение изображения слишком велико (максимум ' . (int)(self::MAX_IMAGE_PIXELS / 1000000) . ' Мпикс).');
            }
            $thumbData = self::processImage($raw, $ext, $width, $height, $s);
            $size = strlen($raw);
        }

        $id = FileDB::mutate(self::META, function (array &$meta): int {
            $meta['next_id'] = (int)($meta['next_id'] ?? 0) + 1;
            return (int)$meta['next_id'];
        });

        FileDB::put(self::fileRel($id, $ext), $raw);
        if ($thumbData !== null) FileDB::put(self::fileRel($id, $ext, true), $thumbData);

        $record = [
            'id'           => $id,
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
        ];
        FileDB::recordCreate(self::DIR, $id, $record);
        FileDB::logAppend(self::drafts($userId), ['id' => $id]);

        return ['ok' => true, 'attachment' => self::viewRow($record)];
    }

    /**
     * Привязка черновиков к опубликованному сообщению.
     *
     * Обычная публикация ($scheduledId = 0): только свои свободные черновики.
     * Выпуск отложенной публикации ($scheduledId > 0): только файлы, закреплённые
     * именно за этой записью планировщика (владелец не важен — список проверен
     * при закреплении). Чужие/уже привязанные id молча пропускаются.
     * Лимиты «на сообщение» учитывают уже привязанные файлы (повторные правки
     * не накапливают сверх max_files / max_total_mb). Возвращает число привязанных.
     */
    public static function bind(array $ids, int $userId, int $topicId, int $postId, int $scheduledId = 0): int
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        [$maxFiles, $maxTotal] = self::limits();
        $count = 0;
        $total = 0;
        foreach (self::forPost($topicId, $postId) as $e) {
            $count++;
            $total += (int)$e['size'];
        }
        $n = 0;
        foreach ($ids as $id) {
            if ($id <= 0) continue;
            $a = self::find($id);
            if ($a === null || (int)$a['post_id'] !== 0) continue;

            $reserved = (int)($a['scheduled_id'] ?? 0);
            if ($scheduledId > 0) {
                if ($reserved !== $scheduledId) continue;
            } elseif ((int)$a['user_id'] !== $userId || $reserved !== 0) {
                continue;
            }

            if ($count >= $maxFiles) break;
            $size = (int)$a['size'];
            if ($total + $size > $maxTotal) continue;

            $a['topic_id'] = $topicId;
            $a['post_id'] = $postId;
            $a['scheduled_id'] = 0;
            FileDB::recordPut(self::DIR, $id, $a);
            FileDB::logAppend(self::postIndex($topicId, $postId), ['id' => $id]);
            FileDB::logAppend(self::topicIndex($topicId), ['id' => $id]);
            if ($reserved > 0) {
                FileDB::logAppend(self::scheduledIndex($reserved), ['id' => $id, 'deleted' => true]);
            } else {
                FileDB::logAppend(self::drafts($userId), ['id' => $id, 'deleted' => true]);
            }
            $count++;
            $total += $size;
            $n++;
        }
        return $n;
    }

    /**
     * Закрепление своих свободных черновиков за отложенной публикацией.
     * Лимиты «на публикацию» учитывают уже закреплённые файлы.
     */
    public static function reserve(array $ids, int $userId, int $scheduledId): int
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        [$maxFiles, $maxTotal] = self::limits();
        $count = 0;
        $total = 0;
        foreach (self::forScheduled($scheduledId) as $e) {
            $count++;
            $total += (int)$e['size'];
        }
        $n = 0;
        foreach ($ids as $id) {
            if ($id <= 0 || $scheduledId <= 0) continue;
            $a = self::find($id);
            if ($a === null || (int)$a['user_id'] !== $userId || (int)$a['post_id'] !== 0
                || (int)($a['scheduled_id'] ?? 0) !== 0) continue;

            if ($count >= $maxFiles) break;
            $size = (int)$a['size'];
            if ($total + $size > $maxTotal) continue;

            $a['scheduled_id'] = $scheduledId;
            FileDB::recordPut(self::DIR, $id, $a);
            FileDB::logAppend(self::scheduledIndex($scheduledId), ['id' => $id]);
            FileDB::logAppend(self::drafts($userId), ['id' => $id, 'deleted' => true]);
            $count++;
            $total += $size;
            $n++;
        }
        return $n;
    }

    /**
     * Синхронизация списка файлов отложенной публикации с формой: новые свои
     * черновики закрепляются, убранные из списка — удаляются. Вызывается при
     * создании и правке отложенной публикации.
     */
    public static function syncScheduled(array $ids, int $userId, int $scheduledId): void
    {
        if ($scheduledId <= 0) return;
        $keep = array_flip(array_values(array_unique(array_map('intval', $ids))));
        foreach (self::forScheduled($scheduledId) as $a) {
            if (!isset($keep[(int)$a['id']])) self::remove((int)$a['id']);
        }
        self::reserve($ids, $userId, $scheduledId);
    }

    /** Удаление вложения: бинарники, запись и строки журналов (tombstone). */
    public static function remove(int $id): ?array
    {
        $a = self::find($id);
        if ($a === null) return null;

        FileDB::deleteFile(self::fileRel($id, (string)$a['ext']));
        if (!empty($a['thumb'])) FileDB::deleteFile(self::fileRel($id, (string)$a['ext'], true));

        if ((int)$a['post_id'] > 0) {
            FileDB::logAppend(self::postIndex((int)$a['topic_id'], (int)$a['post_id']), ['id' => $id, 'deleted' => true]);
            FileDB::logAppend(self::topicIndex((int)$a['topic_id']), ['id' => $id, 'deleted' => true]);
        } elseif ((int)($a['scheduled_id'] ?? 0) > 0) {
            FileDB::logAppend(self::scheduledIndex((int)$a['scheduled_id']), ['id' => $id, 'deleted' => true]);
        } else {
            FileDB::logAppend(self::drafts((int)$a['user_id']), ['id' => $id, 'deleted' => true]);
        }
        FileDB::recordDelete(self::DIR, $id);
        return $a;
    }

    /** Окончательная очистка вложений сообщения (без корзины). */
    public static function deleteForPost(int $topicId, int $postId): int
    {
        $n = 0;
        foreach (self::forPost($topicId, $postId) as $a) {
            if (self::remove((int)$a['id']) !== null) $n++;
        }
        return $n;
    }

    /** Очистка вложений темы (удаление темы необратимо). */
    public static function deleteForTopic(int $topicId): int
    {
        $n = 0;
        foreach (FileDB::logRead(self::topicIndex($topicId)) as $row) {
            if (self::remove((int)$row['id']) !== null) $n++;
        }
        FileDB::logDelete(self::topicIndex($topicId));
        return $n;
    }

    /** Удаление файлов, закреплённых за отложенной публикацией (отмена/удаление записи). */
    public static function deleteForScheduled(int $scheduledId): int
    {
        $n = 0;
        foreach (self::forScheduled($scheduledId) as $a) {
            if (self::remove((int)$a['id']) !== null) $n++;
        }
        FileDB::logDelete(self::scheduledIndex($scheduledId));
        return $n;
    }

    /**
     * Мягкое удаление сообщения: бинарники уезжают в каталог корзины сообщения,
     * записи удаляются, журналы получают tombstone. Манифест attachments.json
     * хранит полные записи для восстановления. Окончательная уборка корзины
     * (FileDB::gcTrash) удаляет каталог вместе с файлами — отдельно чистить нечего.
     * Вызывается под блокировкой темы из Post::moveToTrash().
     */
    public static function moveToTrash(int $topicId, int $postId, string $trashRel): int
    {
        $items = self::forPost($topicId, $postId);
        if ($items === []) return 0;

        FileDB::ensureDir(STORAGE_PATH . '/' . $trashRel . '/attachments');
        foreach ($items as $a) {
            $id = (int)$a['id'];
            $ext = (string)$a['ext'];
            FileDB::rename(self::fileRel($id, $ext), $trashRel . '/attachments/' . $id . '.' . $ext);
            if (!empty($a['thumb'])) {
                FileDB::rename(self::fileRel($id, $ext, true), $trashRel . '/attachments/' . $id . '_thumb.' . $ext);
            }
            FileDB::recordDelete(self::DIR, $id);
            FileDB::logAppend(self::postIndex($topicId, $postId), ['id' => $id, 'deleted' => true]);
            FileDB::logAppend(self::topicIndex($topicId), ['id' => $id, 'deleted' => true]);
        }
        FileDB::put($trashRel . '/attachments.json', json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return count($items);
    }

    /**
     * Восстановление вложений из корзины сообщения: бинарники возвращаются на
     * место, записи воссоздаются из манифеста, журналы снова получают строки.
     * Вызывается под блокировкой темы из Post::restore() до удаления каталога.
     */
    public static function restoreFromTrash(string $trashRel, int $topicId, int $postId): int
    {
        $raw = FileDB::get($trashRel . '/attachments.json');
        if ($raw === null) return 0;
        $items = json_decode($raw, true);
        if (!is_array($items)) return 0;

        $n = 0;
        foreach ($items as $a) {
            if (!is_array($a) || !isset($a['id'])) continue;
            $id = (int)$a['id'];
            $ext = (string)($a['ext'] ?? '');
            FileDB::rename($trashRel . '/attachments/' . $id . '.' . $ext, self::fileRel($id, $ext));
            if (!empty($a['thumb'])) {
                FileDB::rename($trashRel . '/attachments/' . $id . '_thumb.' . $ext, self::fileRel($id, $ext, true));
            }
            FileDB::recordPut(self::DIR, $id, $a);
            FileDB::logAppend(self::postIndex($topicId, $postId), ['id' => $id]);
            FileDB::logAppend(self::topicIndex($topicId), ['id' => $id]);
            $n++;
        }
        return $n;
    }

    /** Уборка своих устаревших черновиков (вызывается при загрузке, вероятно 1/20). */
    public static function gcDrafts(int $userId): void
    {
        $cutoff = time() - self::DRAFT_TTL;
        $removed = false;
        foreach (self::forUser($userId) as $a) {
            if ((int)$a['created_at'] < $cutoff) {
                self::remove((int)$a['id']);
                $removed = true;
            }
        }
        // Компакция журнала черновиков: убираем tombstone от удалённых записей.
        if ($removed) FileDB::compactLog(self::drafts($userId));
    }

    /**
     * Плановая уборка вложений (псевдо-cron / bin/cron.php, группа «Обслуживание»).
     * Покадровый обход ТОЛЬКО записей attachments/{id}.json (не всего хранилища):
     * курсор + бюджет времени, как в остальных инкрементальных GC (#1):
     *  - осиротевшие привязки (post_id > 0, сообщение исчезло без корзины);
     *  - осиротевшие закрепления (scheduled_id > 0, запись планировщика исчезла
     *    или уже не pending);
     *  - устаревшие свободные черновики (старше DRAFT_TTL).
     * Закреплённые за ожидающей публикацией и живые привязанные файлы не трогаются.
     * Бинарники удалённых сообщений лежат в trash/ и убираются FileDB::gcTrash.
     */
    public static function gc(bool $force = false): int
    {
        if (!$force && random_int(1, 500) !== 1) return 0;
        $cutoff = time() - self::DRAFT_TTL;
        $removed = 0;
        $compactSet = [];

        $dir = STORAGE_PATH . '/attachments';
        if (!is_dir($dir)) return 0;

        // Курсор прошлого прохода (имя последнего обработанного файла). Журналы
        // (*.jsonl), meta.json и бинарники files/ в выборку не попадают.
        $stateRel = 'cron/gc_attach_dir_state';
        $cursor = (string)(FileDB::jsonRead($stateRel)['cursor'] ?? '');
        $files = glob($dir . '/*.json') ?: [];
        sort($files);

        $deadline = microtime(true) + 0.2;
        $last = null;
        $done = true;
        foreach ($files as $file) {
            if ($cursor !== '' && $file <= $cursor) continue;
            $last = $file;
            if (preg_match('/^(\d+)\.json$/', basename($file), $m) === 1) {
                $id = (int)$m[1];
                $a = self::find($id);
                if ($a !== null) {
                    $postId = (int)$a['post_id'];
                    if ($postId > 0) {
                        if (Post::find((int)$a['topic_id'], $postId) === null) {
                            self::remove($id);
                            $removed++;
                            $compactSet['post_' . $a['topic_id'] . '_' . $postId] = true;
                            $compactSet['topic_' . $a['topic_id']] = true;
                        }
                    } else {
                        $schedId = (int)($a['scheduled_id'] ?? 0);
                        if ($schedId > 0) {
                            $item = ScheduledTopic::find($schedId);
                            if ($item === null || ($item['status'] ?? '') !== 'pending') {
                                self::remove($id);
                                $removed++;
                                $compactSet['scheduled_' . $schedId] = true;
                            }
                        } elseif ((int)$a['created_at'] < $cutoff) {
                            self::remove($id);
                            $removed++;
                            $compactSet['drafts_' . $a['user_id']] = true;
                        }
                    }
                }
            }
            if (microtime(true) >= $deadline) { $done = false; break; }
        }

        if ($done) {
            FileDB::deleteFile($stateRel . '.json');
        } else {
            FileDB::put($stateRel . '.json', json_encode(['cursor' => $last]), false);
        }

        // Компакция затронутых журналов: убираем накопленные tombstone.
        foreach (array_keys($compactSet) as $journalSuffix) {
            FileDB::compactLog('attachments/' . $journalSuffix);
        }
        return $removed;
    }

    /**
     * Обработка изображения: уменьшение до рамки resize_* (если больше
     * image_max_*) и миниатюра-кроп thumb_*. Без GD оригинал сохраняется как есть.
     * $raw/$width/$height обновляются при успешном уменьшении; возвращается
     * бинарник миниатюры или null.
     */
    private static function processImage(string &$raw, string $ext, int &$width, int &$height, array $s): ?string
    {
        if (!function_exists('imagecreatetruecolor') || $width <= 0 || $height <= 0) return null;
        $src = @imagecreatefromstring($raw);
        if ($src === false) return null;

        $thumbData = null;
        try {
            if ($width > $s['image_max_width'] || $height > $s['image_max_height']) {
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
                    imagedestroy($src);
                    $src = $dst;
                } else {
                    imagedestroy($dst);
                }
            }

            if (!empty($s['thumbs'])) {
                $tw = (int)$s['thumb_width'];
                $th = (int)$s['thumb_height'];
                $dst = imagecreatetruecolor($tw, $th);
                self::prepareCanvas($dst, $ext);
                // Центральный кроп: миниатюра ровно thumb_width × thumb_height.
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