<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Auth;
use App\Core\ContentVersion;
use App\Core\Db;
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
 * Приватная личная реакция скрыта от чужих: в пикер она не попадает, поставить
 * её нельзя (usableBy). Иконка и название уже стоящих отметок остаются как есть —
 * приватность закрывает обнаружение и использование, а не картинку: подмена
 * значка сломала бы чипы, а состав отметок она не меняет.
 *
 * Право reaction.personal управляет и использованием: после отзыва свои
 * личные реакции не попадают в пикер и не ставятся (availableFor/usableBy),
 * а список «Мои реакции» остаётся доступным для просмотра. Стоящие отметки
 * не трогаются: снять свою можно всегда.
 *
 * Стриппинг метаданных и сканирование анимации — в App\Core\ImageMeta
 * (общий байтовый компонент с Attachment, без GD и без I/O). Анимация
 * GIF/WebP сохраняется, превышение размеров — отказ, а не ресайз.
 *
 * Модель разделена по ответственности, публичный API прежний:
 *  - ReactionCatalog — запись каталога (создание/правка/отображение/удаление);
 *  - ReactionFiles — проверка загрузки и уборка файлов-сирот;
 *  - здесь — чтения, отметки и агрегаты страницы. Отметки остались на фасаде
 *    намеренно: они единственные владеют per-request снапшотами ($items/$rows/
 *    $picker), которые тест-раннер сбрасывает через flush() по именам.
 * Методы каталога и файлов ниже — тонкие обёртки: вызывающие не меняются.
 *
 * Состав отметок для интерфейса: в агрегатах чипов 'users' — первые TIP_USERS
 * имён (тултип при наведении), полный состав с ролями — detailsForPost()
 * (модалка «Реакции»). Оба чтения публичные: счётчики и так видны всем.
 */
final class Reaction
{
    public const TITLE_MIN = 2;
    public const TITLE_MAX = 40;

    /** Потолок пунктов пикера: глобальные → свои → чужие. */
    public const PICKER_LIMIT = 100;

    /**
     * Квота глобального каталога в пикере. Без неё большой каталог админа
     * съедал весь лимит и личные реакции пользователя не попадали в пикер
     * вообще: создать их можно, а поставить нельзя. Своим достаётся всё
     * оставшееся место — не меньше PICKER_LIMIT - PICKER_GLOBAL_QUOTA слотов.
     */
    private const PICKER_GLOBAL_QUOTA = 60;

    /**
     * Сколько имён показываем в тултипе чипа. Остальные прячутся за ссылку
     * «и ещё N человек…» — она открывает модалку с полным составом.
     */
    public const TIP_USERS = 3;

    private const MIME = [
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'webp' => 'image/webp', 'gif' => 'image/gif',
    ];

    /** @var array<string, array<int, array>> "topic:post" => агрегаты отметок */
    private static array $items = [];
    /** @var array<int, array> метаданные реакций, встреченные на запрос */
    private static array $rows = [];
    /** @var array<int, array>|null кэш пикера на запрос */
    private static ?array $picker = null;
    /** @var int для кого посчитан $picker: memo не переживает смену пользователя */
    private static int $pickerFor = -1;

    /**
     * Сброс per-request снапшотов (агрегаты, метаданные, пикер). В веб-запросе
     * не нужен: снапшот и так живёт один запрос. В длинном процессе (тесты,
     * воркер) он иначе переживает смену пользователя и снос данных.
     */
    public static function flush(): void
    {
        self::$items = [];
        self::$rows = [];
        self::$picker = null;
        self::$pickerFor = -1;
    }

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
            'hash'       => (string)($r['hash'] ?? ''),
            'is_public'  => !empty($r['is_public']),
            'is_visible' => !empty($r['is_visible']),
            'position'   => (int)$r['position'],
            'created_at' => (int)$r['created_at'],
            'updated_at' => (int)$r['updated_at'],
            'username'   => (string)($r['username'] ?? ''),
        ];
    }

    /**
     * Путь картинки. В имени — префикс хэша байтов: файл НЕИЗМЕНЯЕМ, замена
     * картинки даёт новое имя. Поэтому живой файл никогда не перезаписывается
     * (откат транзакции оставляет лишь сироту, а не чужие байты под старым
     * адресом), а две параллельных правки не мешают друг другу.
     * Пустой хэш — строка без колонки hash: прежнее имя {id}.{ext}.
     */
    public static function rel(int $id, string $ext, string $hash = ''): string
    {
        $v = substr($hash, 0, 16);
        return 'reactions/' . $id . ($v !== '' ? '-' . $v : '') . '.' . $ext;
    }

    /** Версия содержимого для адреса и ETag: префикс хэша байтов. */
    public static function version(array $r): string
    {
        return substr((string)($r['hash'] ?? ''), 0, 16);
    }

    /**
     * Адрес иконки. $v — версия содержимого (version(): префикс хэша байтов).
     * Версия нужна, чтобы замена картинки сразу меняла адрес и браузер не
     * держал старые байты до конца max-age. Именно от содержимого, а не от
     * updated_at: две замены в одну секунду дают один updated_at, и кэш
     * остался бы устаревшим навсегда.
     */
    public static function url(int $id, string $v = ''): string
    {
        return url('/reaction/' . $id . '/file') . ($v !== '' ? '?v=' . $v : '');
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

    // ---------- Валидация ----------

    /**
     * Название реакции: длина и «видимость». Форматирующие символы (zero-width
     * space/joiner, BiDi-override), управляющие и пробельные содержимым не
     * считаются: название из них выглядит пустым, а проверку длины проходит.
     * Комбинирующие знаки и emoji не трогаются — вырезаются только \p{Cf},
     * \p{Cc} и \p{Z}, иначе «👍🏽» и индийская вязь ломались бы зря.
     */
    public static function titleError(string $title): ?string
    {
        $len = mb_strlen($title);
        if ($len < self::TITLE_MIN || $len > self::TITLE_MAX) {
            return 'Название: от ' . self::TITLE_MIN . ' до ' . self::TITLE_MAX . ' символов.';
        }
        $visible = preg_replace('/[\p{Cf}\p{Cc}\p{Z}]+/u', '', $title);
        if ($visible === null || $visible === '') {
            return 'Название должно содержать видимые символы.';
        }
        return null;
    }

    // ---------- Общие помощники (каталог и отметки) ----------

    /**
     * Темы, где реакция стоит. Публично намеренно: список нужен и каталогу
     * (правка/удаление бампают затронутые темы), и отметкам — правило одно.
     * @return int[]
     */
    public static function topicsUsing(int $reactionId): array
    {
        return array_map('intval', array_column(
            Db::rows('SELECT DISTINCT topic_id FROM post_reactions WHERE reaction_id = ?', [$reactionId]), 'topic_id'
        ));
    }

    /**
     * Ревизии темы И её раздела — в той же транзакции, что и запись отметки.
     * Ключ гостевого micro-cache раздела считается от versions('section:id'),
     * поэтому без этого бампа счётчики в карточках ленты раздела отставали бы
     * до TTL, тогда как на главной (ContentVersion) и в теме — обновлялись сразу.
     */
    public static function bumpTopic(int $topicId): void
    {
        Db::bumpVersion('topic:' . $topicId);
        $sectionId = (int)(Db::scalar('SELECT section_id FROM topics WHERE id = ?', [$topicId]) ?? 0);
        if ($sectionId > 0) Db::bumpVersion('section:' . $sectionId);
    }

    // ---------- Запись каталога (ReactionCatalog) ----------

    /**
     * Создание реакции. $ownerId = 0 — глобальный каталог (в БД NULL).
     * Лимит и квота личных проверяются под тем же BEGIN IMMEDIATE, что и вставка.
     * @param array $upload результат validateUpload()
     * @return array{ok: bool, error?: string, id?: int}
     */
    public static function create(string $title, int $ownerId, bool $isPublic, int $position, array $upload): array
    {
        return ReactionCatalog::create($title, $ownerId, $isPublic, $position, $upload);
    }

    /**
     * Правка полей (title/is_public/is_visible/position) и опциональная замена
     * файла. Новый файл пишется в своё имя, старый убирается после коммита.
     */
    public static function update(int $id, array $fields, ?array $upload = null): array
    {
        return ReactionCatalog::update($id, $fields, $upload);
    }

    /** Тумблер «показывать в доступных»: стоящие отметки не затрагивает. */
    public static function setVisible(int $id, bool $visible): bool
    {
        return ReactionCatalog::setVisible($id, $visible);
    }

    /**
     * Удаление реакции: отметки снимаются FK-каскадом, файл удаляется после коммита.
     * @return array{ok: bool, removed: int}
     */
    public static function delete(int $id): array
    {
        return ReactionCatalog::delete($id);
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
     * @param bool|null $desired желаемое состояние: true — поставить, false — снять,
     *        null — тумблер. С желаемым состоянием повтор безопасен: сетевой ретрай
     *        (JS-fallback, «повторить отправку» браузера) не инвертирует результат.
     */
    public static function toggle(int $topicId, int $postId, int $userId, int $reactionId, ?callable $guard = null, ?bool $desired = null): bool|string|null
    {
        return Db::tx(static function () use ($topicId, $postId, $userId, $reactionId, $guard, $desired): bool|string|null {
            $exists = Db::scalar(
                'SELECT 1 FROM post_reactions WHERE topic_id = ? AND post_id = ? AND user_id = ? AND reaction_id = ?',
                [$topicId, $postId, $userId, $reactionId]
            ) !== null;
            // Повтор уже применённого действия — no-op, без бампа ревизий.
            if ($desired === true && $exists) return true;
            if ($desired === false && !$exists) return false;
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
                // Потолок разных реакций на одном сообщении от одного автора
                // отметок: без него один пользователь навешивал весь каталог
                // на каждое сообщение (троттлер ограничивал скорость, не итог).
                $cap = (int)Settings::reactions()['max_per_post'];
                if ($cap > 0) {
                    $have = (int)(Db::scalar(
                        'SELECT COUNT(*) FROM post_reactions WHERE topic_id = ? AND post_id = ? AND user_id = ?',
                        [$topicId, $postId, $userId]
                    ) ?? 0);
                    if ($have >= $cap) {
                        return 'На одном сообщении можно держать не больше ' . $cap . ' реакций. Снимите какую-нибудь.';
                    }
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
                if ($n === 0) {
                    // OR IGNORE гасит и конфликт PK: отметку успел поставить
                    // параллельный запрос (или это повтор). «Родителя нет» —
                    // только если строки действительно нет.
                    return Db::scalar(
                        'SELECT 1 FROM post_reactions WHERE topic_id = ? AND post_id = ? AND user_id = ? AND reaction_id = ?',
                        [$topicId, $postId, $userId, $reactionId]
                    ) !== null ? true : null;
                }
                $added = true;
            }
            self::bumpTopic($topicId);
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
                'users'       => [],
            ];
            $ids[(int)$r['reaction_id']] = true;
        }
        self::loadRows(array_keys($ids));
        if ($ids !== []) self::loadTipNames($topicId, $postIds);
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
                'users'       => [],
            ];
            $ids[(int)$r['reaction_id']] = true;
        }
        self::loadRows(array_keys($ids));
        if ($ids !== []) self::loadTipNamesPairs(array_values($todo));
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

    /**
     * Первые TIP_USERS имён на каждый чип страницы — одним запросом с
     * ROW_NUMBER() (SQLite ≥ 3.25, PHP ≥ 8.1 несёт новее). Порядок — как
     * ставились отметки (created_at, затем user_id при равных секундах).
     *
     * Имена собираются в карту и записываются по ЯВНОМУ индексу
     * self::$items[$key][$i]. Ссылочный foreach здесь запрещён:
     * `foreach (self::$items[$key] ?? [] as &$item)` итерирует КОПИЮ —
     * `??` возвращает значение, а не переменную, — и имена терялись молча.
     * @param int[] $postIds
     */
    private static function loadTipNames(int $topicId, array $postIds): void
    {
        $in = implode(',', array_fill(0, count($postIds), '?'));
        $rows = Db::rows(
            'SELECT t.post_id, t.reaction_id, u.username
               FROM (SELECT post_id, reaction_id, user_id,
                            ROW_NUMBER() OVER (PARTITION BY post_id, reaction_id
                                               ORDER BY created_at ASC, user_id ASC) AS rn
                       FROM post_reactions WHERE topic_id = ? AND post_id IN (' . $in . ')) t
               JOIN users u ON u.id = t.user_id
              WHERE t.rn <= ' . self::TIP_USERS . '
              ORDER BY t.post_id, t.reaction_id, t.rn',
            array_merge([$topicId], $postIds)
        );
        $names = [];
        foreach ($rows as $r) {
            $names[(int)$r['post_id']][(int)$r['reaction_id']][] = (string)$r['username'];
        }
        foreach ($names as $pid => $byReaction) {
            $key = $topicId . ':' . $pid;
            foreach (self::$items[$key] ?? [] as $i => $item) {
                $list = $byReaction[$item['reaction_id']] ?? null;
                if ($list !== null) self::$items[$key][$i]['users'] = $list;
            }
        }
    }

    /**
     * То же для ленты: пары (topic_id, post_id) разных тем, один запрос.
     * Запись — по явному индексу, без ссылочного foreach по выражению
     * (см. loadTipNames: `??` отдаёт копию, ссылки в неё не доезжают).
     * @param array<int, array{0:int,1:int}> $pairs
     */
    private static function loadTipNamesPairs(array $pairs): void
    {
        $conds = [];
        $params = [];
        foreach ($pairs as [$t, $pid]) {
            $conds[] = '(topic_id = ? AND post_id = ?)';
            $params[] = $t;
            $params[] = $pid;
        }
        $rows = Db::rows(
            'SELECT t.topic_id, t.post_id, t.reaction_id, u.username
               FROM (SELECT topic_id, post_id, reaction_id, user_id,
                            ROW_NUMBER() OVER (PARTITION BY topic_id, post_id, reaction_id
                                               ORDER BY created_at ASC, user_id ASC) AS rn
                       FROM post_reactions WHERE ' . implode(' OR ', $conds) . ') t
               JOIN users u ON u.id = t.user_id
              WHERE t.rn <= ' . self::TIP_USERS . '
              ORDER BY t.topic_id, t.post_id, t.reaction_id, t.rn',
            $params
        );
        $names = [];
        foreach ($rows as $r) {
            $names[(int)$r['topic_id'] . ':' . (int)$r['post_id']][(int)$r['reaction_id']][] = (string)$r['username'];
        }
        foreach ($names as $key => $byReaction) {
            foreach (self::$items[$key] ?? [] as $i => $item) {
                $list = $byReaction[$item['reaction_id']] ?? null;
                if ($list !== null) self::$items[$key][$i]['users'] = $list;
            }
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
        $items = self::$items[$key] ?? [];
        // Порядок — по позиции каталога (как в пикере), а не по id реакции:
        // иначе новый чип вставлялся в середину ряда и ряд прыгал под курсором.
        usort($items, static function (array $a, array $b): int {
            $ra = self::$rows[$a['reaction_id']] ?? null;
            $rb = self::$rows[$b['reaction_id']] ?? null;
            $pa = $ra === null ? 0 : (int)$ra['position'];
            $pb = $rb === null ? 0 : (int)$rb['position'];
            return $pa <=> $pb ?: $a['reaction_id'] <=> $b['reaction_id'];
        });
        $out = [];
        foreach ($items as $item) {
            $r = self::$rows[$item['reaction_id']] ?? null;
            if ($r === null) continue;
            $out[] = [
                'id'    => $r['id'],
                'title' => $r['title'],
                'url'   => self::url($r['id'], self::version($r)),
                'count' => $item['count'],
                'mine'  => $item['mine'],
                // Первые TIP_USERS имён для тултипа; полный состав — detailsForPost().
                'users' => $item['users'] ?? [],
            ];
        }
        return $out;
    }

    /**
     * Пикер доступных: глобальные (по позиции) → свои (включая приватные,
     * только с правом reaction.personal) → чужие ПУБЛИЧНЫЕ (новые сверху),
     * всего не больше PICKER_LIMIT. Отзыв права убирает свои личные из
     * пикера: использовать их после отзыва тоже нельзя (usableBy).
     * Глобальные ограничены квотой PICKER_GLOBAL_QUOTA, свои берут всё
     * оставшееся место: большой каталог админа не вытесняет личные реакции.
     * Чужая приватная в пикер не попадает вовсе — она личная: её не показывают
     * другим ни значком, ни замком. Автор свои приватные видит (второй запрос).
     * Скрытые (is_visible=0) не показываются никому.
     */
    public static function availableFor(int $userId): array
    {
        if (self::$picker !== null && self::$pickerFor === $userId) return self::$picker;
        $rows = Db::rows(
            'SELECT * FROM reactions WHERE owner_id IS NULL AND is_visible = 1
              ORDER BY position ASC, id ASC LIMIT ' . self::PICKER_GLOBAL_QUOTA
        );
        $left = self::PICKER_LIMIT - count($rows);
        if ($userId > 0 && $left > 0 && self::personalAllowed($userId)) {
            $rows = array_merge($rows, Db::rows(
                'SELECT * FROM reactions WHERE owner_id = ? AND is_visible = 1 ORDER BY id DESC LIMIT ' . $left, [$userId]
            ));
        }
        $left = self::PICKER_LIMIT - count($rows);
        if ($left > 0) {
            $rows = array_merge($rows, Db::rows(
                'SELECT * FROM reactions WHERE owner_id IS NOT NULL AND owner_id <> ? AND is_visible = 1
                    AND is_public = 1
                  ORDER BY id DESC LIMIT ' . $left, [$userId]
            ));
        }
        $out = [];
        foreach ($rows as $r) {
            $h = self::hydrate($r);
            $out[] = [
                'id'     => $h['id'],
                'title'  => $h['title'],
                'url'    => self::url($h['id'], self::version($h)),
            ];
        }
        self::$pickerFor = $userId;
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

    /**
     * Состав отметок сообщения для модалки «Реакции»: слева те же чипы, что
     * под сообщением (порядок каталога, счётчики), справа полный список
     * пользователей каждой реакции в порядке постановки. В отличие от
     * itemViews(), где 'users' — первые TIP_USERS имён для тултипа, здесь
     * 'users' — полные карточки: id, username, роль (ключ и подпись из roles),
     * готовый стиль аватара (avatar_style — единый источник цвета с author.php).
     *
     * Чтение публичное: счётчики видны всем, приватность реакции ограничивает
     * использование, а не показ состава отметок. Один запрос на все реакции
     * сообщения (без N+1); roleLabel мемоизирован Gate на запрос.
     */
    public static function detailsForPost(int $topicId, int $postId): array
    {
        $items = self::itemsFresh($topicId, $postId);
        if ($items === []) return [];
        $rows = Db::rows(
            'SELECT pr.reaction_id, u.id, u.username, u.role
               FROM post_reactions pr JOIN users u ON u.id = pr.user_id
              WHERE pr.topic_id = ? AND pr.post_id = ?
              ORDER BY pr.created_at ASC, pr.user_id ASC',
            [$topicId, $postId]
        );
        $users = [];
        foreach ($rows as $r) {
            $users[(int)$r['reaction_id']][] = [
                'id'         => (int)$r['id'],
                'username'   => (string)$r['username'],
                'role'       => (string)$r['role'],
                'role_label' => Gate::roleLabel((string)$r['role']),
                'avatar'     => avatar_style((string)$r['username']),
            ];
        }
        foreach ($items as &$item) {
            $item['users'] = $users[$item['id']] ?? [];
        }
        unset($item);
        return $items;
    }

    /**
     * Доступность реакции для постановки (сервер — единственный арбитр).
     * Глобальная — всем; чужая личная — только публичная; СВОЯ личная —
     * лишь с правом reaction.personal: отзыв права закрывает и использование
     * своих реакций (в пикере их тоже нет). Снятие своей отметки этот метод
     * не проверяет — оно разрешено всегда (правила постановки, не снятия).
     */
    public static function usableBy(array $r, int $userId): bool
    {
        if (empty($r['is_visible'])) return false;
        $owner = (int)$r['owner_id'];
        if ($owner === 0) return true;
        if ($owner === $userId) return self::personalAllowed($userId);
        return !empty($r['is_public']);
    }

    /**
     * Право reaction.personal для произвольного пользователя. В веб-запросе
     * это обычно смотрящий (Auth::user() без чтения БД); в тестах/фоне id
     * может не совпадать с сессией — берём строку users. Заблокированный и
     * несуществующий аккаунт права не имеют (Gate вернёт false).
     */
    private static function personalAllowed(int $userId): bool
    {
        if ($userId <= 0) return false;
        $user = Auth::id() === $userId ? Auth::user() : User::find($userId);
        return Gate::allows($user, 'reaction.personal');
    }

    // ---------- Файлы (ReactionFiles) ----------

    /**
     * Проверка файла реакции: размер в КБ, whitelist форматов, реальный тип
     * изображения, размеры в пикселях (без ресайза), потолок пикселей до
     * декодирования, лосслессный стриппинг метаданных.
     *
     * @param array $file элемент $_FILES
     * @param array $s    Settings::reactions()
     * @return array{ok: bool, error?: string, raw?: string, ext?: string, width?: int, height?: int, size?: int}
     */
    public static function validateUpload(array $file, array $s): array
    {
        return ReactionFiles::validateUpload($file, $s);
    }

    /**
     * Уборка файловой части реакций (cron-группа «dedup»): сироты мёртвых id
     * и устаревшие версии живых, со грейсом против гонки с записью.
     */
    public static function gcFiles(): int
    {
        return ReactionFiles::gcFiles();
    }
}