<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;
use App\Core\Files;

/**
 * Вложения файлов к сообщениям: метаданные в таблице attachments (этап 4A).
 *
 * Запись attachments/{id}.json и журналы-индексы attachments/drafts_{userId},
 * post_{t}_{p}, topic_{t}, scheduled_{id} слиты в одну таблицу: списки — запросы
 * по индексам, счётчик id — AUTOINCREMENT вместо attachments/meta.json.
 *
 * Бинарники остаются файлами attachments/files/{id}.{ext} (+ {id}_thumb.{ext}) —
 * решение про BLOB отменено. Каталог storage закрыт .htaccess, файлы отдаются
 * только через AttachmentController с проверкой права attachment.view.
 *
 * Жизненный цикл: загрузка из модалки создаёт «черновик» (post_id = 0,
 * scheduled_id = 0).
 *  - обычная публикация: bind() привязывает свои свободные черновики к сообщению;
 *  - отложенная публикация: reserve()/syncScheduled() закрепляют черновики за
 *    записью планировщика (scheduled_id > 0), gcDrafts() их не трогает; при выпуске
 *    bind(..., $scheduledId) привязывает именно файлы этой записи, при отмене —
 *    deleteForScheduled();
 *  - мягкое удаление сообщения: moveToTrash() уезжает вместе с сообщением в
 *    trash/post_{t}_{p}/ (бинарники + манифест), восстановление — restoreFromTrash();
 *    окончательная уборка корзины (Files::gcTrash, 7 дней) удаляет и файлы.
 *
 * Инвалидация кэша страницы темы: состав вложений бампает ревизию
 * versions('attachments:topic:{id}') — как раньше менялся журнал темы.
 * ContentVersion не бампится (вложения не влияют на ленту).
 *
 * Изображения (GD): если разрешение больше image_max_width/height — картинка
 * пропорционально уменьшается до рамки resize_width × resize_height;
 * миниатюра — центральный кроп до точного thumb_width × thumb_height.
 * Перед декодированием в GD действует лимит числа пикселей (MAX_IMAGE_PIXELS).
 * Лимиты «на сообщение» (max_files / max_total_mb) проверяются и при привязке
 * (bind/reserve), учитывая уже прикреплённые файлы.
 *
 * v6 (perf): чтения вложений сообщения идут через per-request карту.
 *  - primeForPosts() — один запрос на список пар (тема, сообщение): лента
 *    читает вложения всех карточек страницы разом;
 *  - страница темы: первый вызов точечный, второй по той же теме прогревает
 *    тему целиком одним запросом (с потолком строк), дальше — из памяти.
 *    Потолок защищает от «темы на тысячи файлов»: если он достигнут, тема
 *    считается загруженной частично и непокрытые сообщения читаются точечно.
 * Карта сбрасывается на любой записи состава (bind/remove/trash/restore) —
 * счётчики лимитов и каскады всегда видят актуальные строки.
 * Панель вложений ищет вставленные в текст файлы одним проходом по телу,
 * а не регуляркой на каждое вложение.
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

    private const FILES     = 'attachments/files';
    private const DRAFT_TTL = 604800; // 7 дней

    /** Предел числа пикселей загружаемого изображения (до декодирования в GD). */
    private const MAX_IMAGE_PIXELS = 40000000; // 40 Мпикс

    /** Курсор инкрементального GC в таблице meta. */
    private const GC_CURSOR = 'gc_attachments_cursor';

    /** Потолок строк при прогреве вложений темы целиком (защита от больших тем). */
    private const TOPIC_PREFETCH_LIMIT = 400;

    /** @var array<int, array<int, array>> topicId => postId => строки вложений (на запрос) */
    private static array $postMap = [];

    /** @var array<int, bool> темы, прочитанные целиком (пустой список = вложений нет) */
    private static array $topicLoaded = [];

    /** @var array<int, int> сколько сообщений темы уже спрашивали на этом запросе */
    private static array $asks = [];

    /** Относительный путь бинарника (используется и контроллером раздачи). */
    public static function fileRel(int $id, string $ext, bool $thumb = false): string
    {
        return self::FILES . '/' . $id . ($thumb ? '_thumb' : '') . '.' . $ext;
    }

    /** @return array<string, mixed> */
    private static function hydrate(array $r): array
    {
        return [
            'id'           => (int)$r['id'],
            'user_id'      => (int)$r['user_id'],
            'topic_id'     => (int)$r['topic_id'],
            'post_id'      => (int)$r['post_id'],
            'scheduled_id' => (int)$r['scheduled_id'],
            'name'         => (string)$r['name'],
            'ext'          => (string)$r['ext'],
            'size'         => (int)$r['size'],
            'is_image'     => !empty($r['is_image']),
            'width'        => (int)$r['width'],
            'height'       => (int)$r['height'],
            'thumb'        => !empty($r['thumb']),
            'created_at'   => (int)$r['created_at'],
        ];
    }

    /** @return array<int, array> */
    private static function hydrateAll(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) $out[] = self::hydrate($r);
        return $out;
    }

    /** Состав вложений темы изменился — сбрасываем кэш страницы темы. */
    private static function bumpTopic(int $topicId): void
    {
        if ($topicId > 0) Db::bumpVersion('attachments:topic:' . $topicId);
    }

    /** Сброс per-request карты вложений (после любой записи состава). */
    private static function forget(?int $topicId = null): void
    {
        if ($topicId === null) {
            self::$postMap = [];
            self::$topicLoaded = [];
            self::$asks = [];
            return;
        }
        unset(self::$postMap[$topicId], self::$topicLoaded[$topicId], self::$asks[$topicId]);
    }

    public static function find(int $id): ?array
    {
        if ($id <= 0) return null;
        $row = Db::row('SELECT * FROM attachments WHERE id = ?', [$id]);
        return $row === null ? null : self::hydrate($row);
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
        return self::hydrateAll(Db::rows(
            'SELECT * FROM attachments WHERE user_id = ? AND post_id = 0 AND scheduled_id = 0 ORDER BY id',
            [$userId]
        ));
    }

    /**
     * Вложения сообщения. Чтение через per-request карту: повторные вызовы
     * (панель, снапшот ревизии, каскад удаления) не ходят в БД.
     */
    public static function forPost(int $topicId, int $postId): array
    {
        if ($topicId <= 0 || $postId <= 0) return [];

        if (isset(self::$postMap[$topicId][$postId])) return self::$postMap[$topicId][$postId];
        if (!empty(self::$topicLoaded[$topicId])) return self::$postMap[$topicId][$postId] = [];

        // Второй запрос по той же теме — страница темы: выгоднее прочитать
        // вложения темы целиком одним запросом, чем по одному на сообщение.
        self::$asks[$topicId] = (self::$asks[$topicId] ?? 0) + 1;
        if (self::$asks[$topicId] === 2) {
            self::primeTopic($topicId);
            if (isset(self::$postMap[$topicId][$postId])) return self::$postMap[$topicId][$postId];
            if (!empty(self::$topicLoaded[$topicId])) return self::$postMap[$topicId][$postId] = [];
        }

        $rows = self::hydrateAll(Db::rows(
            'SELECT * FROM attachments WHERE topic_id = ? AND post_id = ? ORDER BY id',
            [$topicId, $postId]
        ));

        return self::$postMap[$topicId][$postId] = $rows;
    }

    /**
     * Прогрев вложений темы одним запросом с потолком строк. Если строк меньше
     * потолка — тема известна целиком (у сообщений без строк вложений нет).
     * Иначе запоминаем только увиденные сообщения, остальные читаются точечно.
     */
    private static function primeTopic(int $topicId): void
    {
        if ($topicId <= 0 || !empty(self::$topicLoaded[$topicId])) return;

        $rows = Db::rows(
            'SELECT * FROM attachments WHERE topic_id = ? AND post_id > 0
              ORDER BY post_id, id LIMIT ' . self::TOPIC_PREFETCH_LIMIT,
            [$topicId]
        );

        $grouped = [];
        foreach ($rows as $r) {
            $postId = (int)$r['post_id'];
            $grouped[$postId][] = self::hydrate($r);
        }
        foreach ($grouped as $postId => $items) {
            self::$postMap[$topicId][$postId] = $items;
        }

        if (count($rows) < self::TOPIC_PREFETCH_LIMIT) {
            self::$topicLoaded[$topicId] = true;
        }
    }

    /**
     * Пакетный прогрев вложений для пар (тема, сообщение) — один запрос на
     * список. Используется лентой: 15 карточек → один запрос вместо пятнадцати.
     * @param array<int, array{0:int,1:int}> $pairs
     */
    public static function primeForPosts(array $pairs): void
    {
        $where  = [];
        $params = [];
        $seen   = [];

        foreach ($pairs as $pair) {
            $topicId = (int)($pair[0] ?? 0);
            $postId  = (int)($pair[1] ?? 0);
            if ($topicId <= 0 || $postId <= 0) continue;
            if (isset(self::$postMap[$topicId][$postId])) continue;

            $key = $topicId . ':' . $postId;
            if (isset($seen[$key])) continue;
            $seen[$key] = true;

            $where[]  = '(topic_id = ? AND post_id = ?)';
            $params[] = $topicId;
            $params[] = $postId;
        }
        if ($where === []) return;

        $grouped = [];
        foreach (Db::rows(
            'SELECT * FROM attachments WHERE ' . implode(' OR ', $where) . ' ORDER BY id',
            $params
        ) as $r) {
            $grouped[(int)$r['topic_id']][(int)$r['post_id']][] = self::hydrate($r);
        }

        // Фиксируем и пустые списки: у сообщения без вложений строки нет.
        foreach ($seen as $key => $_) {
            [$topicId, $postId] = array_map('intval', explode(':', $key));
            self::$postMap[$topicId][$postId] = $grouped[$topicId][$postId] ?? [];
        }
    }

    /** Файлы, закреплённые за отложенной публикацией (ещё не выпущены). */
    public static function forScheduled(int $scheduledId): array
    {
        return self::hydrateAll(Db::rows(
            'SELECT * FROM attachments WHERE scheduled_id = ? AND post_id = 0 ORDER BY id',
            [$scheduledId]
        ));
    }

    /**
     * Вложения под сообщением: все, кроме вставленных в текст — вставка
     * определяется по markdown-ссылке/картинке [...](.../attachment/{id}...) в теле
     * (голое упоминание URL в коде/цитате вложение из панели не убирает).
     * @param string|null $body если передано — не читаем тело повторно
     *                          (оптимизация: рендер страницы уже имеет тело).
     * @return array<int, array> строки viewRow()
     */
    public static function panelForPost(int $topicId, int $postId, ?string $body = null): array
    {
        $items = self::forPost($topicId, $postId);
        if ($items === []) return [];

        if ($body === null) $body = Post::bodyGet($topicId, $postId) ?? '';

        // Один проход по телу вместо регулярки на каждое вложение.
        $inline = [];
        if ($body !== '' && preg_match_all('#\[[^\]]*\]\([^)]*/attachment/(\d+)[^)]*\)#', $body, $m) !== false) {
            foreach ($m[1] as $id) $inline[(int)$id] = true;
        }

        $out = [];
        foreach ($items as $a) {
            $id = (int)$a['id'];
            if (isset($inline[$id])) continue;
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
        ];

        $id = Db::tx(static function () use ($record): int {
            Db::run(
                'INSERT INTO attachments(user_id, topic_id, post_id, scheduled_id, name, ext, size,
                        is_image, width, height, thumb, created_at)
                 VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $record['user_id'], 0, 0, 0, $record['name'], $record['ext'], $record['size'],
                    $record['is_image'] ? 1 : 0, $record['width'], $record['height'],
                    $record['thumb'] ? 1 : 0, $record['created_at'],
                ]
            );
            return (int)Db::pdo()->lastInsertId();
        });

        try {
            Files::put(self::fileRel($id, $ext), $raw);
            if ($thumbData !== null) Files::put(self::fileRel($id, $ext, true), $thumbData);
        } catch (\Throwable $e) {
            // Бинарник не записался — запись не должна остаться сиротой.
            Db::run('DELETE FROM attachments WHERE id = ?', [$id]);
            error_log('[Attachment] не удалось сохранить файл #' . $id . ': ' . $e->getMessage());
            return $fail('Не удалось сохранить файл. Попробуйте ещё раз.');
        }

        $record['id'] = $id;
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

        $n = Db::tx(static function () use ($ids, $userId, $topicId, $postId, $scheduledId, $maxFiles, $maxTotal): int {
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

                $reserved = (int)$a['scheduled_id'];
                if ($scheduledId > 0) {
                    if ($reserved !== $scheduledId) continue;
                } elseif ((int)$a['user_id'] !== $userId || $reserved !== 0) {
                    continue;
                }

                if ($count >= $maxFiles) break;
                $size = (int)$a['size'];
                if ($total + $size > $maxTotal) continue;

                Db::run(
                    'UPDATE attachments SET topic_id = ?, post_id = ?, scheduled_id = 0 WHERE id = ?',
                    [$topicId, $postId, $id]
                );
                $count++;
                $total += $size;
                $n++;
            }
            if ($n > 0) self::bumpTopic($topicId);
            return $n;
        });

        if ($n > 0) self::forget($topicId);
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

        return Db::tx(static function () use ($ids, $userId, $scheduledId, $maxFiles, $maxTotal): int {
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
                    || (int)$a['scheduled_id'] !== 0) continue;

                if ($count >= $maxFiles) break;
                $size = (int)$a['size'];
                if ($total + $size > $maxTotal) continue;

                Db::run('UPDATE attachments SET scheduled_id = ? WHERE id = ?', [$scheduledId, $id]);
                $count++;
                $total += $size;
                $n++;
            }
            return $n;
        });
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

    /** Удаление вложения: бинарники и строка таблицы. */
    public static function remove(int $id): ?array
    {
        $a = self::find($id);
        if ($a === null) return null;

        Files::deleteFile(self::fileRel($id, (string)$a['ext']));
        if (!empty($a['thumb'])) Files::deleteFile(self::fileRel($id, (string)$a['ext'], true));

        Db::run('DELETE FROM attachments WHERE id = ?', [$id]);
        if ((int)$a['post_id'] > 0) self::bumpTopic((int)$a['topic_id']);
        self::forget((int)$a['topic_id']);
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
        foreach (Db::rows('SELECT id FROM attachments WHERE topic_id = ? ORDER BY id', [$topicId]) as $row) {
            if (self::remove((int)$row['id']) !== null) $n++;
        }
        return $n;
    }

    /** Удаление файлов, закреплённых за отложенной публикацией (отмена/удаление записи). */
    public static function deleteForScheduled(int $scheduledId): int
    {
        $n = 0;
        foreach (self::forScheduled($scheduledId) as $a) {
            if (self::remove((int)$a['id']) !== null) $n++;
        }
        return $n;
    }

    /**
     * Мягкое удаление сообщения: бинарники уезжают в каталог корзины сообщения,
     * строки таблицы удаляются. Манифест attachments.json хранит полные записи
     * для восстановления. Окончательная уборка корзины (Files::gcTrash) удаляет
     * каталог вместе с файлами — отдельно чистить нечего.
     * Вызывается под блокировкой темы из Post::moveToTrash().
     */
    public static function moveToTrash(int $topicId, int $postId, string $trashRel): int
    {
        $items = self::forPost($topicId, $postId);
        if ($items === []) return 0;

        Files::ensureDir(STORAGE_PATH . '/' . $trashRel . '/attachments');
        foreach ($items as $a) {
            $id = (int)$a['id'];
            $ext = (string)$a['ext'];
            Files::rename(self::fileRel($id, $ext), $trashRel . '/attachments/' . $id . '.' . $ext);
            if (!empty($a['thumb'])) {
                Files::rename(self::fileRel($id, $ext, true), $trashRel . '/attachments/' . $id . '_thumb.' . $ext);
            }
            Db::run('DELETE FROM attachments WHERE id = ?', [$id]);
        }
        Files::put($trashRel . '/attachments.json', json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        self::bumpTopic($topicId);
        self::forget($topicId);
        return count($items);
    }

    /**
     * Восстановление вложений из корзины сообщения: бинарники возвращаются на
     * место, строки воссоздаются из манифеста с прежними id (ссылки в тексте и
     * снапшоты ревизий остаются валидными).
     * Вызывается под блокировкой темы из Post::restore() до удаления каталога.
     */
    public static function restoreFromTrash(string $trashRel, int $topicId, int $postId): int
    {
        $raw = Files::get($trashRel . '/attachments.json');
        if ($raw === null) return 0;
        $items = json_decode($raw, true);
        if (!is_array($items)) return 0;

        $n = Db::tx(static function () use ($items, $trashRel, $topicId, $postId): int {
            $n = 0;
            foreach ($items as $a) {
                if (!is_array($a) || !isset($a['id'])) continue;
                $id = (int)$a['id'];
                $ext = (string)($a['ext'] ?? '');
                Files::rename($trashRel . '/attachments/' . $id . '.' . $ext, self::fileRel($id, $ext));
                if (!empty($a['thumb'])) {
                    Files::rename($trashRel . '/attachments/' . $id . '_thumb.' . $ext, self::fileRel($id, $ext, true));
                }
                Db::run(
                    'INSERT OR REPLACE INTO attachments(id, user_id, topic_id, post_id, scheduled_id, name, ext,
                            size, is_image, width, height, thumb, created_at)
                     VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $id, (int)($a['user_id'] ?? 0), $topicId, $postId, 0,
                        (string)($a['name'] ?? ''), $ext, (int)($a['size'] ?? 0),
                        !empty($a['is_image']) ? 1 : 0, (int)($a['width'] ?? 0), (int)($a['height'] ?? 0),
                        !empty($a['thumb']) ? 1 : 0, (int)($a['created_at'] ?? time()),
                    ]
                );
                $n++;
            }
            if ($n > 0) self::bumpTopic($topicId);
            return $n;
        });

        self::forget($topicId);
        return $n;
    }

    /** Уборка своих устаревших черновиков (вызывается при загрузке, вероятно 1/20). */
    public static function gcDrafts(int $userId): void
    {
        $cutoff = time() - self::DRAFT_TTL;
        foreach (self::forUser($userId) as $a) {
            if ((int)$a['created_at'] < $cutoff) self::remove((int)$a['id']);
        }
    }

    /**
     * Плановая уборка вложений (bin/cron.php, группа «Обслуживание»).
     * Покадровый обход строк таблицы attachments: курсор в meta + бюджет времени,
     * как в остальных инкрементальных GC:
     *  - осиротевшие привязки (post_id > 0, сообщение исчезло без корзины);
     *  - осиротевшие закрепления (scheduled_id > 0, запись планировщика исчезла
     *    или уже не pending);
     *  - устаревшие свободные черновики (старше DRAFT_TTL).
     * Закреплённые за ожидающей публикацией и живые привязанные файлы не трогаются.
     * Бинарники удалённых сообщений лежат в trash/ и убираются Files::gcTrash.
     */
    public static function gc(bool $force = false): int
    {
        if (!$force && random_int(1, 500) !== 1) return 0;
        $cutoff = time() - self::DRAFT_TTL;
        $removed = 0;

        $cursor = (int)(Db::metaGet(self::GC_CURSOR) ?? '0');
        $deadline = microtime(true) + 0.2;
        $done = true;
        $last = $cursor;

        while (true) {
            $rows = Db::rows(
                'SELECT * FROM attachments WHERE id > ? ORDER BY id LIMIT 50',
                [$last]
            );
            if ($rows === []) break;

            foreach ($rows as $row) {
                $a = self::hydrate($row);
                $last = (int)$a['id'];
                $postId = (int)$a['post_id'];
                if ($postId > 0) {
                    if (Post::find((int)$a['topic_id'], $postId) === null) {
                        self::remove($last);
                        $removed++;
                    }
                } else {
                    $schedId = (int)$a['scheduled_id'];
                    if ($schedId > 0) {
                        $item = ScheduledTopic::find($schedId);
                        if ($item === null || ($item['status'] ?? '') !== 'pending') {
                            self::remove($last);
                            $removed++;
                        }
                    } elseif ((int)$a['created_at'] < $cutoff) {
                        self::remove($last);
                        $removed++;
                    }
                }
                if (microtime(true) >= $deadline) { $done = false; break; }
            }
            if (!$done) break;
        }

        if ($done) {
            Db::run('DELETE FROM meta WHERE key = ?', [self::GC_CURSOR]);
        } else {
            Db::metaSet(self::GC_CURSOR, (string)$last);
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