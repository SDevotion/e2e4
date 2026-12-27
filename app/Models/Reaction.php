<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Auth;
use App\Core\ContentVersion;
use App\Core\Db;
use App\Core\Files;
use App\Core\Gate;
use App\Core\Paginator;

/**
 * Реакции: каталог (owner_id NULL — глобальные админа, иначе личные реакции
 * пользователя) и отметки post_reactions (миграция 26). Картинки — per-id
 * файлы storage/reactions/{id}.{ext}: дедупликация не нужна (каталог мал),
 * а блобы вложений не трогаем — Blobs::sweep удалил бы чужие файлы как сирот.
 *
 * Каскады удаления — на внешних ключах таблиц (users/posts/reactions,
 * ON DELETE CASCADE): отметки и личные реакции снимаются сами, модели
 * Post/Topic/User не меняются. Файлы личных реакций удалённого аккаунта
 * (строки ушли по FK) дочистает gcFiles() в cron-группе «dedup».
 *
 * Файловые операции — только ВНЕ транзакций (порядок блокировок движка).
 * Картинки блокируются из пула 256 (Files::isPooledLock знает reactions/):
 * это массовые leaf, сайдкар .lock рядом с каждым файлом не создаётся.
 * Toggle бампает versions('topic:id') в той же транзакции — гостевой
 * micro-cache страницы темы инвалидируется мгновенно; изменения настроек
 * доходят до гостей в пределах TTL (как у «Опросов»).
 *
 * Правила постановки (guard тумблера) и лимит личных реакций проверяются
 * ВНУТРИ транзакции записи, а не снаружи: между внешней проверкой и записью
 * отметку может снять параллельный запрос (тогда проверенное «снятие» стало бы
 * непроверенной постановкой), а два параллельных создания оба прошли бы лимит.
 *
 * is_visible влияет только на список доступных: стоящие отметки остаются,
 * снять свою можно всегда. Удаление реакции снимает отметки каскадом и
 * бампает затронутые темы.
 *
 * Приватная личная реакция: иконка видна всем, но использовать (поставить)
 * её может только автор — usableBy() решает это на сервере.
 *
 * Стриппинг метаданных (stripImageMetadata/jpegStripMetadata/pngStripMetadata/
 * gifScan/webpScan) скопирован из Attachment один в один: общая логика не
 * выносится, чтобы не менять модель вложений. GD не используется — анимация
 * GIF/WebP сохраняется, превышение размеров — отказ, а не ресайз.
 */
final class Reaction
{
    public const TITLE_MIN = 2;
    public const TITLE_MAX = 40;

    /** Потолок пунктов пикера: глобальные → свои → чужие. */
    public const PICKER_LIMIT = 100;

    /** Жёсткий потолок пикселей до декодирования (decompression-bomb). */
    private const MAX_PIXELS = 4000000;

    private const MIME = [
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'webp' => 'image/webp', 'gif' => 'image/gif',
    ];
    private const TYPE = [
        'png' => IMAGETYPE_PNG, 'jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG,
        'webp' => IMAGETYPE_WEBP, 'gif' => IMAGETYPE_GIF,
    ];

    /** @var array<string, array<int, array>> "topic:post" => агрегаты отметок */
    private static array $items = [];
    /** @var array<int, array> метаданные реакций, встреченные на запрос */
    private static array $rows = [];
    /** @var array<int, array>|null кэш пикера на запрос */
    private static ?array $picker = null;

    // ---------- Чтение ----------

    public static function find(int $id): ?array
    {
        $r = Db::row('SELECT * FROM reactions WHERE id = ?', [$id]);
        return $r === null ? null : self::hydrate($r);
    }

    private static function hydrate(array $r): array
    {
        return [
            'id'         => (int)$r['id'],
            'owner_id'   => $r['owner_id'] === null ? 0 : (int)$r['owner_id'],
            'title'      => (string)$r['title'],
            'ext'        => (string)$r['ext'],
            'size'       => (int)$r['size'],
            'width'      => (int)$r['width'],
            'height'     => (int)$r['height'],
            'is_public'  => !empty($r['is_public']),
            'is_visible' => !empty($r['is_visible']),
            'position'   => (int)$r['position'],
            'created_at' => (int)$r['created_at'],
            'updated_at' => (int)$r['updated_at'],
            'username'   => (string)($r['username'] ?? ''),
        ];
    }

    public static function rel(int $id, string $ext): string
    {
        return 'reactions/' . $id . '.' . $ext;
    }

    public static function url(int $id): string
    {
        return url('/reaction/' . $id . '/file');
    }

    public static function mime(array $r): string
    {
        return self::MIME[$r['ext']] ?? 'application/octet-stream';
    }

    /** Глобальный каталог в порядке позиции. */
    public static function catalog(): array
    {
        return array_map([self::class, 'hydrate'],
            Db::rows('SELECT * FROM reactions WHERE owner_id IS NULL ORDER BY position ASC, id ASC'));
    }

    /** Личные реакции пользователя (новые сверху). */
    public static function personalFor(int $userId): array
    {
        return array_map([self::class, 'hydrate'],
            Db::rows('SELECT * FROM reactions WHERE owner_id = ? ORDER BY id DESC', [$userId]));
    }

    /**
     * Страница личных реакций всех пользователей (вкладка админки): COUNT +
     * LIMIT/OFFSET в SQL, а не нарезка полного каталога в памяти. Форма
     * результата совпадает с Paginator::paginate (items/total/page/pages),
     * поэтому ссылки страниц строятся тем же paginate_links().
     *
     * @return array{items: array<int, array>, total: int, page: int, pages: int}
     */
    public static function personalPage(int $page): array
    {
        $total  = (int)(Db::scalar('SELECT COUNT(*) FROM reactions WHERE owner_id IS NOT NULL') ?? 0);
        $pages  = max(1, (int)ceil($total / Paginator::PER_PAGE));
        $page   = min(max(1, $page), $pages);
        $limit  = Paginator::PER_PAGE;
        $offset = ($page - 1) * $limit;

        $items = array_map([self::class, 'hydrate'], Db::rows(
            'SELECT r.*, u.username FROM reactions r LEFT JOIN users u ON u.id = r.owner_id
              WHERE r.owner_id IS NOT NULL ORDER BY r.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        ));

        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * Все личные реакции с именем автора — целиком (экспорт/ревизия).
     * Для постраничного вывода — personalPage(): не грузит весь каталог.
     */
    public static function personalAll(): array
    {
        return array_map([self::class, 'hydrate'], Db::rows(
            'SELECT r.*, u.username FROM reactions r LEFT JOIN users u ON u.id = r.owner_id
              WHERE r.owner_id IS NOT NULL ORDER BY r.id DESC'
        ));
    }

    public static function usageCount(int $reactionId): int
    {
        return (int)(Db::scalar('SELECT COUNT(*) FROM post_reactions WHERE reaction_id = ?', [$reactionId]) ?? 0);
    }

    /**
     * Счётчики использований одним GROUP BY (без N+1): карта reaction_id =>
     * число отметок. Реакции без отметок в карту не попадают — вызывающий
     * подставляет 0. Тот же приём, что primeForPosts для агрегатов страницы.
     *
     * $ids ограничивает подсчёт списком реакций (страница «Мои реакции»:
     * не более personal_limit = 100 id, поэтому пачки не нужны). Без $ids
     * считается весь каталог. Пустой список — пустая карта, без запроса.
     *
     * @param int[]|null $ids
     * @return array<int, int>
     */
    public static function usageCounts(?array $ids = null): array
    {
        $sql = 'SELECT reaction_id, COUNT(*) AS cnt FROM post_reactions';
        $params = [];
        if ($ids !== null) {
            $ids = array_values(array_unique(array_map('intval', $ids)));
            if ($ids === []) return [];
            $sql .= ' WHERE reaction_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $params = $ids;
        }
        $sql .= ' GROUP BY reaction_id';

        $out = [];
        foreach (Db::rows($sql, $params) as $r) {
            $out[(int)$r['reaction_id']] = (int)$r['cnt'];
        }
        return $out;
    }

    // ---------- Валидация загрузки ----------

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

        $raw = self::stripImageMetadata($raw, $ext);
        return ['ok' => true, 'raw' => $raw, 'ext' => $ext, 'width' => $w, 'height' => $h, 'size' => strlen($raw)];
    }

    // ---------- CRUD ----------

    /**
     * Создание реакции. $ownerId = 0 — глобальный каталог (в БД NULL).
     * Строка пишется первой, файл — после коммита; сбой записи файла
     * откатывает строку (порядок блокировок движка).
     *
     * Лимит личных реакций проверяется под тем же BEGIN IMMEDIATE, что и
     * вставка: внешняя проверка пропустила бы два параллельных создания.
     * Глобальный каталог (ownerId = 0) лимитом личных не ограничен.
     *
     * @param array $upload результат validateUpload()
     * @return array{ok: bool, error?: string, id?: int}
     */
    public static function create(string $title, int $ownerId, bool $isPublic, int $position, array $upload): array
    {
        $now = time();
        $res = Db::tx(static function () use ($title, $ownerId, $isPublic, $position, $upload, $now): array {
            if ($ownerId > 0) {
                $limit = Settings::reactions()['personal_limit'];
                $have  = (int)(Db::scalar('SELECT COUNT(*) FROM reactions WHERE owner_id = ?', [$ownerId]) ?? 0);
                if ($have >= $limit) {
                    return ['error' => 'Достигнут лимит личных реакций: ' . $limit . '.'];
                }
            }
            Db::run(
                'INSERT INTO reactions(owner_id, title, ext, size, width, height, is_public, is_visible, position, created_at, updated_at)
                 VALUES(?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)',
                [$ownerId > 0 ? $ownerId : null, $title, $upload['ext'], $upload['size'],
                 $upload['width'], $upload['height'], $isPublic ? 1 : 0, $position, $now, $now]
            );
            return ['id' => (int)Db::pdo()->lastInsertId()];
        });
        if (isset($res['error'])) return ['ok' => false, 'error' => (string)$res['error']];
        $id = (int)$res['id'];

        try {
            Files::put(self::rel($id, $upload['ext']), $upload['raw']);
        } catch (\Throwable $e) {
            Db::run('DELETE FROM reactions WHERE id = ?', [$id]);
            error_log('[Reaction] файл не записан: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Не удалось сохранить файл реакции. Попробуйте ещё раз.'];
        }

        ContentVersion::bump();
        return ['ok' => true, 'id' => $id];
    }

    /**
     * Правка полей (title/is_public/is_visible/position) и опциональная замена
     * файла. Новый файл пишется ДО обновления строки; старый (при смене
     * расширения) удаляется после коммита. Темы, где реакция стоит, бампятся:
     * у чипов меняются подпись/картинка. Если транзакция не удалась, только
     * что записанный файл нового расширения убирается — иначе он остался бы
     * сиротой с живым id, который gcFiles не трогает. При том же расширении
     * байты уже перезаписаны: откатить их нельзя, строка остаётся прежней.
     */
    public static function update(int $id, array $fields, ?array $upload = null): array
    {
        $r = self::find($id);
        if ($r === null) return ['ok' => false, 'error' => 'Реакция не найдена.'];

        $oldRel = self::rel($id, $r['ext']);
        $newRel = $oldRel;
        if ($upload !== null) {
            $newRel = self::rel($id, $upload['ext']);
            try {
                Files::put($newRel, $upload['raw']);
            } catch (\Throwable $e) {
                error_log('[Reaction] файл не записан: ' . $e->getMessage());
                return ['ok' => false, 'error' => 'Не удалось сохранить файл реакции. Попробуйте ещё раз.'];
            }
        }

        $set = ['updated_at' => time()];
        foreach (['title', 'position'] as $k) {
            if (array_key_exists($k, $fields)) $set[$k] = $fields[$k];
        }
        foreach (['is_public', 'is_visible'] as $k) {
            if (array_key_exists($k, $fields)) $set[$k] = !empty($fields[$k]) ? 1 : 0;
        }
        if ($upload !== null) {
            $set['ext'] = $upload['ext'];
            $set['size'] = $upload['size'];
            $set['width'] = $upload['width'];
            $set['height'] = $upload['height'];
        }

        $topics = self::topicsUsing($id);
        try {
            Db::tx(static function () use ($id, $set, $topics): void {
                $parts = [];
                $params = [];
                foreach ($set as $col => $value) {
                    $parts[] = $col . ' = ?';
                    $params[] = $value;
                }
                $params[] = $id;
                Db::run('UPDATE reactions SET ' . implode(', ', $parts) . ' WHERE id = ?', $params);
                foreach ($topics as $t) Db::bumpVersion('topic:' . $t);
                ContentVersion::bump();
            });
        } catch (\Throwable $e) {
            // Строка не обновилась. Файл другого расширения стал бы сиротой
            // с живым id (gcFiles такое не ловит) — убираем его. При том же
            // расширении живой файл уже перезаписан: откатить байты нельзя.
            if ($newRel !== $oldRel) {
                try { Files::deleteFile($newRel); } catch (\Throwable $ignore) {}
            }
            error_log('[Reaction] правка не сохранена: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Не удалось сохранить изменения реакции. Попробуйте ещё раз.'];
        }

        if ($newRel !== $oldRel) Files::deleteFile($oldRel);
        return ['ok' => true];
    }

    /** Тумблер «показывать в доступных»: стоящие отметки не затрагивает. */
    public static function setVisible(int $id, bool $visible): bool
    {
        $n = Db::run('UPDATE reactions SET is_visible = ?, updated_at = ? WHERE id = ?', [$visible ? 1 : 0, time(), $id]);
        if ($n > 0) ContentVersion::bump();
        return $n > 0;
    }

    /**
     * Удаление реакции: отметки снимаются FK-каскадом в той же транзакции,
     * затронутые темы бампятся; файл удаляется после коммита.
     * @return array{ok: bool, removed: int}
     */
    public static function delete(int $id): array
    {
        $r = self::find($id);
        if ($r === null) return ['ok' => false, 'removed' => 0];

        $removed = self::usageCount($id);
        $topics = self::topicsUsing($id);
        Db::tx(static function () use ($id, $topics): void {
            Db::run('DELETE FROM reactions WHERE id = ?', [$id]);
            foreach ($topics as $t) Db::bumpVersion('topic:' . $t);
            ContentVersion::bump();
        });
        Files::deleteFile(self::rel($id, $r['ext']));
        return ['ok' => true, 'removed' => $removed];
    }

    /** @return int[] темы, где реакция стоит (для бампа версий). */
    private static function topicsUsing(int $reactionId): array
    {
        return array_map('intval', array_column(
            Db::rows('SELECT DISTINCT topic_id FROM post_reactions WHERE reaction_id = ?', [$reactionId]), 'topic_id'
        ));
    }

    // ---------- Отметки ----------

    public static function markExists(int $topicId, int $postId, int $userId, int $reactionId): bool
    {
        return Db::scalar(
            'SELECT 1 FROM post_reactions WHERE topic_id = ? AND post_id = ? AND user_id = ? AND reaction_id = ?',
            [$topicId, $postId, $userId, $reactionId]
        ) !== null;
    }

    /**
     * Атомарный тумблер: true — поставлена, false — снята, null — родитель
     * исчез (сообщение/реакция/пользователь удалены параллельно), строка —
     * отказ правил постановки. Версия темы бампается в той же транзакции.
     *
     * Про FK и OR IGNORE: INSERT OR IGNORE гасит только UNIQUE/NOT NULL/CHECK/
     * PK, а нарушение внешнего ключа приходит исключением (проверено на
     * SQLite). Поэтому исчезновение родителя ловится явно и превращается в
     * null — иначе договорённость «null — родителя нет» не выполнялась бы.
     *
     * $guard вызывается ВНУТРИ транзакции и только при постановке: возвращает
     * строку-ошибку (ставить нельзя) или null. Снятие своей отметки правил
     * постановки не требует и guard не вызывает. Проверять доступность снаружи
     * нельзя: под BEGIN IMMEDIATE чтение существования и запись неразрывны, а
     * снаружи между ними отметку может снять другой запрос.
     *
     * @param (callable(): ?string)|null $guard
     */
    public static function toggle(int $topicId, int $postId, int $userId, int $reactionId, ?callable $guard = null): bool|string|null
    {
        return Db::tx(static function () use ($topicId, $postId, $userId, $reactionId, $guard): bool|string|null {
            $exists = Db::scalar(
                'SELECT 1 FROM post_reactions WHERE topic_id = ? AND post_id = ? AND user_id = ? AND reaction_id = ?',
                [$topicId, $postId, $userId, $reactionId]
            ) !== null;
            if ($exists) {
                Db::run(
                    'DELETE FROM post_reactions WHERE topic_id = ? AND post_id = ? AND user_id = ? AND reaction_id = ?',
                    [$topicId, $postId, $userId, $reactionId]
                );
                $added = false;
            } else {
                if ($guard !== null) {
                    $error = $guard();
                    if (is_string($error) && $error !== '') return $error;
                }
                try {
                    $n = Db::run(
                        'INSERT OR IGNORE INTO post_reactions(topic_id, post_id, user_id, reaction_id, created_at) VALUES(?, ?, ?, ?, ?)',
                        [$topicId, $postId, $userId, $reactionId, time()]
                    );
                } catch (\PDOException $e) {
                    // Родитель исчез между чтением и вставкой (FK). Нарушение
                    // целостности — не ошибка запроса: отметки просто нет.
                    if ((string)$e->getCode() === '23000') return null;
                    throw $e;
                }
                if ($n === 0) return null;
                $added = true;
            }
            Db::bumpVersion('topic:' . $topicId);
            ContentVersion::bump();
            return $added;
        });
    }

    // ---------- Агрегаты для страницы темы ----------

    /** Батч на страницу: один GROUP BY + один запрос метаданных (без N+1). */
    public static function primeForPosts(int $topicId, array $postIds): void
    {
        $postIds = array_values(array_unique(array_filter(array_map('intval', $postIds))));
        if ($postIds === []) return;
        $in = implode(',', array_fill(0, count($postIds), '?'));
        $rows = Db::rows(
            'SELECT post_id, reaction_id, COUNT(*) AS cnt, SUM(user_id = ?) AS mine
               FROM post_reactions WHERE topic_id = ? AND post_id IN (' . $in . ')
              GROUP BY post_id, reaction_id',
            array_merge([Auth::id(), $topicId], $postIds)
        );
        foreach ($postIds as $pid) self::$items[$topicId . ':' . $pid] = [];
        $ids = [];
        foreach ($rows as $r) {
            self::$items[$topicId . ':' . (int)$r['post_id']][] = [
                'reaction_id' => (int)$r['reaction_id'],
                'count'       => (int)$r['cnt'],
                'mine'        => (int)$r['mine'] > 0,
            ];
            $ids[(int)$r['reaction_id']] = true;
        }
        self::loadRows(array_keys($ids));
    }

    /**
     * Батч для ленты: карточки — посты РАЗНЫХ тем. Один запрос по парам
     * (topic_id, post_id), без N+1 на страницу. Пустые post_id пропускаются,
     * уже праймленные пары не перечитываются.
     * @param array<int, array{0:int,1:int}> $pairs
     */
    public static function primeForPairs(array $pairs): void
    {
        $todo = [];
        foreach ($pairs as $p) {
            $t = (int)($p[0] ?? 0);
            $pid = (int)($p[1] ?? 0);
            if ($t > 0 && $pid > 0 && !isset(self::$items[$t . ':' . $pid])) {
                $todo[$t . ':' . $pid] = [$t, $pid];
            }
        }
        if ($todo === []) return;
        $conds = [];
        $params = [Auth::id()];
        foreach ($todo as [$t, $pid]) {
            $conds[] = '(topic_id = ? AND post_id = ?)';
            $params[] = $t;
            $params[] = $pid;
        }
        $rows = Db::rows(
            'SELECT topic_id, post_id, reaction_id, COUNT(*) AS cnt, SUM(user_id = ?) AS mine
               FROM post_reactions WHERE ' . implode(' OR ', $conds) . '
              GROUP BY topic_id, post_id, reaction_id',
            $params
        );
        foreach ($todo as $key => $tp) self::$items[$key] = [];
        $ids = [];
        foreach ($rows as $r) {
            self::$items[(int)$r['topic_id'] . ':' . (int)$r['post_id']][] = [
                'reaction_id' => (int)$r['reaction_id'],
                'count'       => (int)$r['cnt'],
                'mine'        => (int)$r['mine'] > 0,
            ];
            $ids[(int)$r['reaction_id']] = true;
        }
        self::loadRows(array_keys($ids));
    }

    /** @param int[] $ids */
    private static function loadRows(array $ids): void
    {
        $ids = array_values(array_diff(array_map('intval', $ids), array_keys(self::$rows)));
        if ($ids === []) return;
        $in = implode(',', array_fill(0, count($ids), '?'));
        foreach (Db::rows('SELECT * FROM reactions WHERE id IN (' . $in . ')', $ids) as $r) {
            self::$rows[(int)$r['id']] = self::hydrate($r);
        }
    }

    /** Свежие агрегаты одного поста — для JSON-ответа тумблера. */
    public static function itemsFresh(int $topicId, int $postId): array
    {
        unset(self::$items[$topicId . ':' . $postId]);
        self::primeForPosts($topicId, [$postId]);
        return self::itemViews($topicId, $postId);
    }

    private static function itemViews(int $topicId, int $postId): array
    {
        $key = $topicId . ':' . $postId;
        if (!isset(self::$items[$key])) self::primeForPosts($topicId, [$postId]);
        $out = [];
        foreach (self::$items[$key] ?? [] as $item) {
            $r = self::$rows[$item['reaction_id']] ?? null;
            if ($r === null) continue;
            $out[] = [
                'id'    => $r['id'],
                'title' => $r['title'],
                'url'   => self::url($r['id']),
                'count' => $item['count'],
                'mine'  => $item['mine'],
            ];
        }
        return $out;
    }

    /**
     * Пикер доступных: глобальные (по позиции) → свои (включая приватные) →
     * чужие (публичные и приватные, новые сверху), всего не больше PICKER_LIMIT.
     * Приватная чужая реакция видна всем (иконка), но использовать её может
     * только автор — таким пунктам ставится флаг locked (замок в UI).
     * Скрытые (is_visible=0) не показываются никому.
     */
    public static function availableFor(int $userId): array
    {
        if (self::$picker !== null) return self::$picker;
        $rows = Db::rows('SELECT * FROM reactions WHERE owner_id IS NULL AND is_visible = 1 ORDER BY position ASC, id ASC');
        if ($userId > 0) {
            $rows = array_merge($rows, Db::rows(
                'SELECT * FROM reactions WHERE owner_id = ? AND is_visible = 1 ORDER BY id DESC', [$userId]
            ));
        }
        $rows = array_slice($rows, 0, self::PICKER_LIMIT);
        $left = self::PICKER_LIMIT - count($rows);
        if ($left > 0) {
            $rows = array_merge($rows, Db::rows(
                'SELECT * FROM reactions WHERE owner_id IS NOT NULL AND owner_id <> ? AND is_visible = 1
                  ORDER BY id DESC LIMIT ' . $left, [$userId]
            ));
        }
        $out = [];
        foreach ($rows as $r) {
            $h = self::hydrate($r);
            $out[] = [
                'id'     => $h['id'],
                'title'  => $h['title'],
                'url'    => self::url($h['id']),
                'locked' => $h['owner_id'] > 0 && !$h['is_public'] && $h['owner_id'] !== $userId,
            ];
        }
        return self::$picker = $out;
    }

    /**
     * Данные партиала под сообщением. Счётчики видны всем. Пикер — при праве
     * reaction.use, открытой теме и разрешении на свои сообщения; гостю пикер
     * тоже показывается, но клик по пункту открывает окно входа (data-auth-open).
     *
     * can_use — есть ли право reaction.use вообще (сервер первой строкой
     * тумблера его требует); can_add — можно ли ставить в этой теме/на этот
     * пост. Партиал рисует интерактивные чипы только при can_use, иначе
     * неинтерактивные span: не предлагать действие, которое сервер отклонит.
     */
    public static function panelForPost(int $topicId, int $postId, int $authorId, bool $closed): array
    {
        $s = Settings::reactions();
        if (!$s['enabled']) return ['enabled' => false, 'items' => [], 'picker' => [], 'can_add' => false, 'can_use' => false, 'guest' => false];
        $userId = Auth::id();
        $guest = $userId === 0;
        $canUse = !$guest && Gate::allows(Auth::user(), 'reaction.use');
        $canAdd = $canUse && !$closed
            && (!empty($s['allow_self']) || $userId !== $authorId);
        return [
            'enabled' => true,
            'items'   => self::itemViews($topicId, $postId),
            'picker'  => ($canAdd || $guest) ? self::availableFor($userId) : [],
            'can_add' => $canAdd,
            'can_use' => $canUse,
            'guest'   => $guest,
        ];
    }

    /** Доступность реакции для постановки (сервер — единственный арбитр). */
    public static function usableBy(array $r, int $userId): bool
    {
        if (empty($r['is_visible'])) return false;
        return (int)$r['owner_id'] === 0 || !empty($r['is_public']) || (int)$r['owner_id'] === $userId;
    }

    // ---------- Уборка файлов-сирот ----------

    /**
     * Файлы без строки в reactions: остаются после удаления аккаунта
     * (личные реакции уходят FK-каскадом, файлы не знает SQLite). Вызывается
     * cron-группой «dedup», а не веб-запросом. Проверяется только id: файл
     * живого id не трогаем (гонка записи при создании/замене), старые
     * расширения доубирает update()/delete(). Запрос живости id идёт пачками
     * по 500 — на большом каталоге не упереться в лимит переменных SQLite.
     * Сайдкаров .lock рядом с картинками нет: замки реакций — из пула.
     */
    public static function gcFiles(): int
    {
        $dir = STORAGE_PATH . '/reactions';
        if (!is_dir($dir)) return 0;
        $byId = [];
        foreach (@scandir($dir) ?: [] as $name) {
            if (preg_match('/^(\d+)\.(png|jpg|jpeg|webp|gif)$/', $name, $m) === 1) {
                $byId[(int)$m[1]][] = 'reactions/' . $name;
            }
        }
        if ($byId === []) return 0;
        $alive = [];
        foreach (array_chunk(array_keys($byId), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach (Db::rows('SELECT id FROM reactions WHERE id IN (' . $in . ')', $chunk) as $r) {
                $alive[(int)$r['id']] = true;
            }
        }
        $removed = 0;
        foreach ($byId as $id => $rels) {
            if (isset($alive[$id])) continue;
            foreach ($rels as $rel) {
                if (Files::deleteFile($rel)) $removed++;
            }
        }
        return $removed;
    }

    // ---------- Стриппинг метаданных (копия Attachment, один в один) ----------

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
}