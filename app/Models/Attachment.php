<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Blobs;
use App\Core\Db;
use App\Core\Upload;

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
 * действует лимит числа пикселей (MAX_IMAGE_PIXELS). Стриппинг метаданных
 * и сканирование анимации — в App\Core\ImageMeta (общий байтовый компонент
 * с Reaction, без GD и без I/O).
 *
 * Чтения вложений сообщения идут через per-request карту
 * (primeForPosts/primeTopic), панель ищет вставленные в текст файлы одним
 * проходом по телу. Карта сбрасывается на любой записи состава.
 *
 * Обслуживание хранилища (уборка блобов-сирот, сверка с диском) — cron-группа
 * 'dedup' (dedupGc); уборка самих строк вложений — gc().
 *
 * Модель разделена по ответственности, публичный API прежний:
 *  - AttachmentIntake — приём файла, дедуп по хэшу, пробник, счётчики;
 *  - AttachmentProcessing — GD-обработка изображений (чистая, без БД/I/O);
 *  - AttachmentMaintenance — уборки и сверка (cron-сторона);
 *  - здесь — реестр и запросы, per-request карта чтений, привязки и корзина.
 * Методы приёма и обслуживания — тонкие обёртки: вызывающие не меняются.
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

    /** Потолок хэширования файла в браузере (память вкладки), 32 МиБ. */
    private const PROBE_HASH_MAX = 33554432;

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

    /**
     * Приведение строки таблицы к контракту модели. Публично намеренно:
     * это единая точка маппинга для sibling-хелперов (обслуживание), чтобы
     * не дублировать ни SQL, ни приведение типов.
     * @return array<string, mixed>
     */
    public static function hydrate(array $r): array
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

    /**
     * Расширение относится к изображениям (по реестру MIME). Публично
     * намеренно: единая точка знания о форматах для AttachmentIntake —
     * ключ переиспользования и ветка GD-обработки спрашивают её, а не
     * копируют проверку по своему массиву.
     */
    public static function isImageExt(string $ext): bool
    {
        return isset(self::MIME[$ext]) && str_starts_with(self::MIME[$ext], 'image/');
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
     * Загрузка файла (элемент $_FILES) в черновики пользователя.
     * @return array{ok: bool, error?: string, attachment?: array}
     */
    public static function create(array $file, int $userId): array
    {
        $up = Upload::check($file);
        if (empty($up['ok'])) return ['ok' => false, 'error' => (string)$up['error']];

        return self::ingest((string)$up['tmp'], (string)$up['name'], $userId);
    }

    /**
     * Общая часть загрузки: проверки, переиспользование по хэшу, запись блоба.
     * Отделена от create(), чтобы проверка HTTP-загрузки (App\Core\Upload,
     * is_uploaded_file) оставалась единственной точкой входа для HTTP.
     * @return array{ok: bool, error?: string, attachment?: array}
     */
    private static function ingest(string $tmp, string $rawName, int $userId): array
    {
        return AttachmentIntake::ingest($tmp, $rawName, $userId);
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
        return AttachmentIntake::probe($sha256, $rawName, $declaredSize, $userId);
    }

    /**
     * Привязка черновиков к опубликованному сообщению.
     * Лимиты «на сообщение» учитывают уже привязанные файлы.
     *
     * v6.7 (perf): пустой список — выход ДО транзакции. Большинство сообщений
     * публикуется без вложений, а прежний код и для них брал BEGIN IMMEDIATE
     * (чтение состава файла + пустой цикл + n=0): лишний захват единственного
     * писателя на каждый ответ. Результат тот же — 0, без записи и без бампа
     * ревизии темы; неположительные id отсекаются здесь, а не внутри цикла.
     */
    public static function bind(array $ids, int $userId, int $topicId, int $postId, int $scheduledId = 0): int
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0
        )));
        if ($ids === []) return 0;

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
        $audit = json_decode((string)(Db::metaGet(AttachmentMaintenance::AUDIT_META) ?? ''), true);

        return [
            'probe_enabled'      => self::probeEnabled(),
            'attachments'        => (int)(Db::scalar('SELECT COUNT(*) FROM attachments') ?? 0),
            'blobs'              => (int)(Db::scalar('SELECT COUNT(*) FROM attachment_blobs') ?? 0),
            'logical_bytes'      => $logical,
            'physical_bytes'     => $physical,
            'saved_bytes'        => max(0, $logical - $physical),
            'hits'               => AttachmentIntake::counter(AttachmentIntake::C_HITS),
            'misses'             => AttachmentIntake::counter(AttachmentIntake::C_MISSES),
            'probe_hits'         => AttachmentIntake::counter(AttachmentIntake::C_PROBE_HITS),
            'probe_misses'       => AttachmentIntake::counter(AttachmentIntake::C_PROBE_MISSES),
            'reused_bytes'       => AttachmentIntake::counter(AttachmentIntake::C_SAVED),
            'saved_upload_bytes' => AttachmentIntake::counter(AttachmentIntake::C_SAVED_UP),
            'audit'              => is_array($audit) ? $audit : ['checked' => 0, 'missing' => 0, 'done' => false, 'at' => 0],
        ];
    }

    // ---------- Обслуживание (AttachmentMaintenance) ----------

    /** Уборка своих устаревших черновиков (вызывается при загрузке, вероятно 1/20). */
    public static function gcDrafts(int $userId): void
    {
        AttachmentMaintenance::gcDrafts($userId);
    }

    /**
     * Плановая уборка вложений: осиротевшие привязки и закрепления, устаревшие
     * свободные черновики. Курсор в meta + бюджет времени.
     */
    public static function gc(bool $force = false): int
    {
        return AttachmentMaintenance::gc($force);
    }

    /**
     * Обслуживание хранилища — cron-группа 'dedup': уборка блобов-сирот и
     * сверка реестра с диском. Возвращает число удалённых объектов.
     */
    public static function dedupGc(bool $force = false): int
    {
        return AttachmentMaintenance::dedupGc($force);
    }

    /**
     * Сверка реестра блобов с диском (наблюдаемость): бюджетный проход курсором,
     * накопительный итог цикла в meta.
     * @return array{checked:int,missing:int,done:bool,at:int}
     */
    public static function dedupAudit(int $limit = 200): array
    {
        return AttachmentMaintenance::dedupAudit($limit);
    }
}