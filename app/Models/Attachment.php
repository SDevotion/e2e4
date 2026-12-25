<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Blobs;
use App\Core\Db;
use App\Core\Files;

/**
 * Вложения файлов к сообщениям: метаданные в таблице attachments.
 *
 * Хранилище контент-адресуемое (App\Core\Blobs): один физический файл на
 * уникальное содержимое, путь выводится из хэша. Строка вложения — ссылка:
 *  - hash       — SHA-256 байтов, которые лежат в хранилище (после GD);
 *  - thumb_hash — SHA-256 миниатюры ('' — миниатюры нет);
 *  - src_key    — SHA-256 исходных байтов + расширение + профиль настроек
 *                 изображений: по нему повторная загрузка пропускает и GD,
 *                 и запись, а пробник обходится без передачи байтов.
 * Удаление строки отпускает ссылку; файл уходит только когда ссылок не
 * осталось. Корзина вложений — в БД: мягкое удаление помечает строку
 * deleted_at, она продолжает держать блоб, поэтому файл не переносится и
 * не копируется.
 *
 * Пробник (probe): клиент присылает только SHA-256 исходного файла. Без
 * доказательства владения переиспользуются только СВОИ вложения и уже
 * ОПУБЛИКОВАННЫЕ — иначе пробник стал бы оракулом наличия чужого файла.
 * Тумблер attachments.dedup_probe отключает только сетевую оптимизацию;
 * само хранилище всегда контент-адресуемое.
 *
 * Жизненный цикл: загрузка создаёт «черновик» (post_id = 0, scheduled_id = 0).
 *  - обычная публикация: bind() привязывает свои свободные черновики;
 *  - отложенная: reserve()/syncScheduled() закрепляют за записью планировщика,
 *    при выпуске bind(..., $scheduledId), при отмене deleteForScheduled();
 *  - мягкое удаление: moveToTrash() помечает строки deleted_at (файлы не
 *    двигаются), restoreFromTrash() снимает отметку, окончательная уборка —
 *    Post::gcTrash по TTL (строки + освобождение блобов).
 *
 * Инвалидация кэша страницы темы: versions('attachments:topic:{id}').
 * ContentVersion не бампится (вложения не влияют на ленту).
 *
 * Изображения (GD): уменьшение до рамки resize_* при превышении image_max_*,
 * миниатюра — центральный кроп thumb_width × thumb_height; до декодирования
 * действует лимит числа пикселей (MAX_IMAGE_PIXELS).
 *
 * Чтения вложений сообщения идут через per-request карту
 * (primeForPosts/primeTopic), панель ищет вставленные в текст файлы одним
 * проходом по телу. Карта сбрасывается на любой записи состава.
 *
 * Обслуживание хранилища (уборка блобов-сирот, сверка с диском) — cron-группа
 * 'dedup' (dedupGc); уборка самих строк вложений — gc().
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

    private const DRAFT_TTL = 604800; // 7 дней

    /** Предел числа пикселей загружаемого изображения (до декодирования в GD). */
    private const MAX_IMAGE_PIXELS = 40000000; // 40 Мпикс

    /** Потолок хэширования файла в браузере (память вкладки), 32 МиБ. */
    private const PROBE_HASH_MAX = 33554432;

    /**
     * Версия профиля обработки изображений в src_key. v2: EXIF/метаданные
     * стираются всегда (в т.ч. без ресайза), учитывается EXIF-ориентация,
     * анимация GIF/WebP не убивается ресайзом. Бамп не даёт дедупу переиспользовать
     * старые блобы, сохранённые по прежним правилам.
     */
    private const IMAGE_PROFILE_VERSION = 2;

    /** Курсоры инкрементальных проходов в таблице meta. */
    private const GC_CURSOR    = 'gc_attachments_cursor';
    private const AUDIT_CURSOR = 'gc_att_audit_cursor';
    private const AUDIT_META   = 'att_dedup_audit';

    /** Накопительные счётчики дедупликации (meta) — для админки и наблюдаемости. */
    private const C_HITS         = 'att_dedup_hits';
    private const C_MISSES       = 'att_dedup_misses';
    private const C_PROBE_HITS   = 'att_dedup_probe_hits';
    private const C_PROBE_MISSES = 'att_dedup_probe_misses';
    private const C_SAVED        = 'att_dedup_saved_bytes';
    private const C_SAVED_UP     = 'att_dedup_saved_upload_bytes';

    /** Потолок строк при прогреве вложений темы целиком (защита от больших тем). */
    private const TOPIC_PREFETCH_LIMIT = 400;

    /** @var array<int, array<int, array>> topicId => postId => строки вложений (на запрос) */
    private static array $postMap = [];

    /** @var array<int, bool> темы, прочитанные целиком */
    private static array $topicLoaded = [];

    /** @var array<int, int> сколько сообщений темы уже спрашивали на этом запросе */
    private static array $asks = [];

    /** Путь файла вложения (блоб по хэшу); null — файла нет. */
    public static function filePath(array $a, bool $thumb = false): ?string
    {
        $hash = (string)($thumb ? $a['thumb_hash'] : $a['hash']);
        if ($hash === '') return null;
        return Blobs::exists($hash) ? Blobs::rel($hash) : null;
    }

    /** Пробник по хэшу включён (по умолчанию — да). */
    public static function probeEnabled(): bool
    {
        $s = Settings::attachments();
        return array_key_exists('dedup_probe', $s) ? !empty($s['dedup_probe']) : true;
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
            'hash'         => (string)$r['hash'],
            'thumb_hash'   => (string)$r['thumb_hash'],
            'src_key'      => (string)$r['src_key'],
            'deleted_at'   => (int)($r['deleted_at'] ?? 0),
        ];
    }

    /** @return array<int, array> */
    private static function hydrateAll(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) $out[] = self::hydrate($r);
        return $out;
    }

    private static function bumpTopic(int $topicId): void
    {
        if ($topicId > 0) Db::bumpVersion('attachments:topic:' . $topicId);
    }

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

    private static function counter(string $key): int
    {
        return (int)(Db::metaGet($key) ?? '0');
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
            return rtrim(rtrim($mb, '0'), ',') . ' МБ';
        }
        return max(1, (int)round($bytes / 1024)) . ' КБ';
    }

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

    public static function forUser(int $userId): array
    {
        return self::hydrateAll(Db::rows(
            'SELECT * FROM attachments WHERE user_id = ? AND post_id = 0 AND scheduled_id = 0 AND deleted_at = 0 ORDER BY id',
            [$userId]
        ));
    }

    public static function forPost(int $topicId, int $postId): array
    {
        if ($topicId <= 0 || $postId <= 0) return [];

        if (isset(self::$postMap[$topicId][$postId])) return self::$postMap[$topicId][$postId];
        if (!empty(self::$topicLoaded[$topicId])) return self::$postMap[$topicId][$postId] = [];

        self::$asks[$topicId] = (self::$asks[$topicId] ?? 0) + 1;
        if (self::$asks[$topicId] === 2) {
            self::primeTopic($topicId);
            if (isset(self::$postMap[$topicId][$postId])) return self::$postMap[$topicId][$postId];
            if (!empty(self::$topicLoaded[$topicId])) return self::$postMap[$topicId][$postId] = [];
        }

        $rows = self::hydrateAll(Db::rows(
            'SELECT * FROM attachments WHERE topic_id = ? AND post_id = ? AND deleted_at = 0 ORDER BY id',
            [$topicId, $postId]
        ));

        return self::$postMap[$topicId][$postId] = $rows;
    }

    private static function primeTopic(int $topicId): void
    {
        if ($topicId <= 0 || !empty(self::$topicLoaded[$topicId])) return;

        $rows = Db::rows(
            'SELECT * FROM attachments WHERE topic_id = ? AND post_id > 0 AND deleted_at = 0
              ORDER BY post_id, id LIMIT ' . self::TOPIC_PREFETCH_LIMIT,
            [$topicId]
        );

        $grouped = [];
        foreach ($rows as $r) {
            $grouped[(int)$r['post_id']][] = self::hydrate($r);
        }
        foreach ($grouped as $postId => $items) {
            self::$postMap[$topicId][$postId] = $items;
        }

        if (count($rows) < self::TOPIC_PREFETCH_LIMIT) {
            self::$topicLoaded[$topicId] = true;
        }
    }

    /**
     * Пакетный прогрев вложений для пар (тема, сообщение) — один запрос на список.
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
            'SELECT * FROM attachments WHERE (' . implode(' OR ', $where) . ') AND deleted_at = 0 ORDER BY id',
            $params
        ) as $r) {
            $grouped[(int)$r['topic_id']][(int)$r['post_id']][] = self::hydrate($r);
        }

        foreach ($seen as $key => $_) {
            [$topicId, $postId] = array_map('intval', explode(':', $key));
            self::$postMap[$topicId][$postId] = $grouped[$topicId][$postId] ?? [];
        }
    }

    public static function forScheduled(int $scheduledId): array
    {
        return self::hydrateAll(Db::rows(
            'SELECT * FROM attachments WHERE scheduled_id = ? AND post_id = 0 AND deleted_at = 0 ORDER BY id',
            [$scheduledId]
        ));
    }

    /**
     * Вложения под сообщением: все, кроме вставленных в текст markdown-ссылкой.
     * @return array<int, array> строки viewRow()
     */
    public static function panelForPost(int $topicId, int $postId, ?string $body = null): array
    {
        $items = self::forPost($topicId, $postId);
        if ($items === []) return [];

        if ($body === null) $body = Post::bodyGet($topicId, $postId) ?? '';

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
     * Компактный снапшот вложений сообщения для истории правок.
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

    /**
     * Ограничения для клиентской проверки в модалке (сервер проверяет повторно).
     * Здесь же — доступность пробника и потолок хэширования в браузере.
     */
    public static function jsLimits(): array
    {
        $s = Settings::attachments();
        return [
            'max_files'            => $s['max_files'],
            'max_file_bytes'       => $s['max_file_mb'] * 1048576,
            'max_total_bytes'      => $s['max_total_mb'] * 1048576,
            'extensions'           => $s['extensions'],
            'dedup_probe'          => self::probeEnabled(),
            'probe_hash_max_bytes' => self::PROBE_HASH_MAX,
        ];
    }

    /**
     * Ключ переиспользования: SHA-256 исходных байтов + расширение + профиль
     * обработки изображений. Смена настроек ресайза меняет ключ — новая
     * загрузка честно проходит обработку заново. Для не-изображений профиль
     * не участвует.
     */
    private static function srcKey(string $srcHash, string $ext, array $s): string
    {
        $isImage = isset(self::MIME[$ext]) && str_starts_with(self::MIME[$ext], 'image/');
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
        if ($ext === '' || in_array($ext, self::DENIED_EXT, true)) {
            return ['ok' => false, 'error' => 'Этот формат файла запрещён.'];
        }
        if (!in_array($ext, $s['extensions'], true)) {
            return ['ok' => false, 'error' => 'Формат «' . $ext . '» не разрешён. Доступны: ' . implode(', ', $s['extensions']) . '.'];
        }

        $drafts = self::forUser($userId);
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
            $a = self::hydrate($r);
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
     * Загрузка файла (элемент $_FILES) в черновики пользователя.
     * @return array{ok: bool, error?: string, attachment?: array}
     */
    public static function create(array $file, int $userId): array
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

        return self::ingest($tmp, (string)($file['name'] ?? ''), $userId);
    }

    /**
     * Общая часть загрузки: проверки, переиспользование по хэшу, запись блоба.
     * Отделена от create(), чтобы is_uploaded_file() оставался единственной
     * точкой входа для HTTP.
     * @return array{ok: bool, error?: string, attachment?: array}
     */
    private static function ingest(string $tmp, string $rawName, int $userId): array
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
            return ['ok' => true, 'attachment' => self::viewRow($record)];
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
            // Защита от decompression-bomb: лимит пикселей ДО декодирования в GD.
            if ($width * $height > self::MAX_IMAGE_PIXELS) {
                return $fail('Разрешение изображения слишком велико (максимум ' . (int)(self::MAX_IMAGE_PIXELS / 1000000) . ' Мпикс).');
            }
            $thumbData = self::processImage($raw, $ext, $width, $height, $s);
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
        return ['ok' => true, 'attachment' => self::viewRow($record)];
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

        if (!self::probeEnabled()) return $miss();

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

        return ['ok' => true, 'reused' => true, 'attachment' => self::viewRow($record)];
    }

    /**
     * Привязка черновиков к опубликованному сообщению.
     * Лимиты «на сообщение» учитывают уже привязанные файлы.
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

    /** Закрепление своих свободных черновиков за отложенной публикацией. */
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

    /** Синхронизация списка файлов отложенной публикации с формой. */
    public static function syncScheduled(array $ids, int $userId, int $scheduledId): void
    {
        if ($scheduledId <= 0) return;
        $keep = array_flip(array_values(array_unique(array_map('intval', $ids))));
        foreach (self::forScheduled($scheduledId) as $a) {
            if (!isset($keep[(int)$a['id']])) self::remove((int)$a['id']);
        }
        self::reserve($ids, $userId, $scheduledId);
    }

    /**
     * Удаление вложения: строка снимается первой, затем отпускаются ссылки.
     * Физически файл удаляется только если ссылок больше нет.
     */
    public static function remove(int $id): ?array
    {
        $a = self::find($id);
        if ($a === null) return null;

        Db::run('DELETE FROM attachments WHERE id = ?', [$id]);

        Blobs::release((string)$a['hash']);
        if ((string)$a['thumb_hash'] !== '') Blobs::release((string)$a['thumb_hash']);

        if ((int)$a['post_id'] > 0) self::bumpTopic((int)$a['topic_id']);
        self::forget((int)$a['topic_id']);
        return $a;
    }

    public static function deleteForPost(int $topicId, int $postId): int
    {
        $n = 0;
        foreach (self::forPost($topicId, $postId) as $a) {
            if (self::remove((int)$a['id']) !== null) $n++;
        }
        return $n;
    }

    public static function deleteForTopic(int $topicId): int
    {
        $n = 0;
        foreach (Db::rows('SELECT id FROM attachments WHERE topic_id = ? ORDER BY id', [$topicId]) as $row) {
            if (self::remove((int)$row['id']) !== null) $n++;
        }
        return $n;
    }

    public static function deleteForScheduled(int $scheduledId): int
    {
        $n = 0;
        foreach (self::forScheduled($scheduledId) as $a) {
            if (self::remove((int)$a['id']) !== null) $n++;
        }
        return $n;
    }

    /**
     * Мягкое удаление вложений сообщения: строки остаются и держат ссылки на
     * блобы (Blobs::refs считает и корзинные), только помечаются deleted_at.
     * Ни каталога корзины, ни манифеста, ни копии/переноса файла — блоб жив,
     * пока жива хотя бы одна ссылка, включая корзинную. Жёсткое удаление строк
     * и файлов — Post::gcTrash по TTL.
     */
    public static function moveToTrash(int $topicId, int $postId): int
    {
        $n = (int)(Db::scalar(
            'SELECT COUNT(*) FROM attachments WHERE topic_id = ? AND post_id = ? AND deleted_at = 0',
            [$topicId, $postId]
        ) ?? 0);
        if ($n === 0) return 0;

        Db::run(
            'UPDATE attachments SET deleted_at = ? WHERE topic_id = ? AND post_id = ? AND deleted_at = 0',
            [time(), $topicId, $postId]
        );
        self::bumpTopic($topicId);
        self::forget($topicId);
        return $n;
    }

    /**
     * Восстановление вложений из корзины: отметка deleted_at снимается. Строки
     * (и их id) всё это время оставались в таблице — ссылки в тексте и снапшоты
     * ревизий не прерывались, блоб жив. Никаких файловых операций.
     */
    public static function restoreFromTrash(int $topicId, int $postId): int
    {
        $n = (int)(Db::scalar(
            'SELECT COUNT(*) FROM attachments WHERE topic_id = ? AND post_id = ? AND deleted_at > 0',
            [$topicId, $postId]
        ) ?? 0);
        if ($n === 0) return 0;

        Db::run(
            'UPDATE attachments SET deleted_at = 0 WHERE topic_id = ? AND post_id = ? AND deleted_at > 0',
            [$topicId, $postId]
        );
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
     * Плановая уборка вложений: осиротевшие привязки и закрепления, устаревшие
     * свободные черновики. Курсор в meta + бюджет времени. Обслуживание
     * хранилища — отдельная cron-группа 'dedup' (dedupGc).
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
            $rows = Db::rows('SELECT * FROM attachments WHERE id > ? AND deleted_at = 0 ORDER BY id LIMIT 50', [$last]);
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
     * Обслуживание хранилища — cron-группа 'dedup': уборка блобов-сирот и
     * сверка реестра с диском. Возвращает число удалённых объектов.
     */
    public static function dedupGc(bool $force = false): int
    {
        $removed = 0;
        try {
            $removed = Blobs::sweep($force ? 0.5 : 0.1);
        } catch (\Throwable $e) {
            error_log('[Attachment] уборка блобов: ' . $e->getMessage());
        }
        self::dedupAudit($force ? 1000 : 200);
        return $removed;
    }

    /**
     * Сверка реестра блобов с диском (наблюдаемость): бюджетный проход курсором,
     * накопительный итог цикла в meta. Расхождение — сигнал о потере файлов
     * (диск, ручное вмешательство, неполное восстановление бэкапа).
     * @return array{checked:int,missing:int,done:bool,at:int}
     */
    public static function dedupAudit(int $limit = 200): array
    {
        $limit  = max(1, $limit);
        $cursor = (string)(Db::metaGet(self::AUDIT_CURSOR) ?? '');

        $acc = ['checked' => 0, 'missing' => 0, 'done' => false, 'at' => 0];
        if ($cursor !== '') {
            $prev = json_decode((string)(Db::metaGet(self::AUDIT_META) ?? ''), true);
            if (is_array($prev)) $acc = array_merge($acc, $prev);
        }

        $rows = Db::rows(
            'SELECT hash FROM attachment_blobs WHERE hash > ? ORDER BY hash LIMIT ' . $limit,
            [$cursor]
        );
        foreach ($rows as $r) {
            $hash   = (string)$r['hash'];
            $cursor = $hash;
            $acc['checked']++;
            $file = Files::path(Blobs::rel($hash));
            clearstatcache(true, $file);
            if (!is_file($file)) $acc['missing']++;
        }

        $done = count($rows) < $limit;
        if ($done) {
            Db::run('DELETE FROM meta WHERE key = ?', [self::AUDIT_CURSOR]);
        } else {
            Db::metaSet(self::AUDIT_CURSOR, $cursor);
        }

        $acc['done'] = $done;
        $acc['at']   = time();
        Db::metaSet(self::AUDIT_META, json_encode($acc, JSON_UNESCAPED_UNICODE));

        if ($done && $acc['missing'] > 0) {
            error_log('[Attachment] реестр блобов расходится с диском: отсутствует файлов — ' . $acc['missing']);
        }
        return $acc;
    }

    /**
     * Сводка хранилища для админки: ссылки/уникальные файлы, занятое место,
     * экономия диска и трафика, попадания/промахи, итог сверки с диском.
     * Оценка приблизительная: size строки — основной файл, реестр учитывает
     * и миниатюры.
     */
    public static function dedupStats(): array
    {
        $logical  = (int)(Db::scalar('SELECT COALESCE(SUM(size), 0) FROM attachments') ?? 0);
        $physical = (int)(Db::scalar('SELECT COALESCE(SUM(size), 0) FROM attachment_blobs') ?? 0);
        $audit = json_decode((string)(Db::metaGet(self::AUDIT_META) ?? ''), true);

        return [
            'probe_enabled'      => self::probeEnabled(),
            'attachments'        => (int)(Db::scalar('SELECT COUNT(*) FROM attachments') ?? 0),
            'blobs'              => (int)(Db::scalar('SELECT COUNT(*) FROM attachment_blobs') ?? 0),
            'logical_bytes'      => $logical,
            'physical_bytes'     => $physical,
            'saved_bytes'        => max(0, $logical - $physical),
            'hits'               => self::counter(self::C_HITS),
            'misses'             => self::counter(self::C_MISSES),
            'probe_hits'         => self::counter(self::C_PROBE_HITS),
            'probe_misses'       => self::counter(self::C_PROBE_MISSES),
            'reused_bytes'       => self::counter(self::C_SAVED),
            'saved_upload_bytes' => self::counter(self::C_SAVED_UP),
            'audit'              => is_array($audit) ? $audit : ['checked' => 0, 'missing' => 0, 'done' => false, 'at' => 0],
        ];
    }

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
    private static function processImage(string &$raw, string $ext, int &$width, int &$height, array $s): ?string
    {
        $isJpeg = ($ext === 'jpg' || $ext === 'jpeg');
        $orientation = $isJpeg ? self::exifOrientation($raw) : 1;
        $animated = self::isAnimatedImage($raw, $ext);

        if (!function_exists('imagecreatetruecolor') || $width <= 0 || $height <= 0) {
            $raw = self::stripImageMetadata($raw, $ext);
            return null;
        }
        $src = @imagecreatefromstring($raw);
        if ($src === false) {
            $raw = self::stripImageMetadata($raw, $ext);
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
                $raw = self::stripImageMetadata($raw, $ext);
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
            return self::gifScan($raw, false)[1] > 1;
        }
        if ($ext === 'webp') {
            return self::webpScan($raw, false)[1];
        }
        return false;
    }

    /**
     * Лосслессное стирание метаданных изображения. При любой неоднозначности
     * разбора возвращается оригинал (fail-safe) — пиксели не страдают никогда.
     */
    private static function stripImageMetadata(string $raw, string $ext): string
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

    /** PNG: вырезает tEXt/iTXt/zTXt/eXIf/tIME; критические и цветовые чанки целы. */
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
    private static function gifScan(string $raw, bool $strip): array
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
    private static function webpScan(string $raw, bool $strip): array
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