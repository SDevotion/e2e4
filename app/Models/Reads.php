<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;
use App\Core\Paginator;

/**
 * Непрочитанное (этап 3B): водяные метки в таблицах reads / read_baseline.
 *
 * reads(user_id, topic_id, last_post_id) — метка на тему;
 * read_baseline(user_id, ts)             — отметка «прочитано всё».
 * markAll: удаляем per-topic строки, ставим baseline = now-1 и снимаем
 * граничные метки тем текущей секунды (last_post_at >= now). Карту всех тем
 * не материализуем; в обычную секунду граничных тем нет — запись O(1).
 *
 * v6 (perf): подсчёт и страница непрочитанного считаются SQL-запросом
 * (topics LEFT JOIN reads по PK + baseline), а не проходом по ВСЕМУ индексу
 * живых тем в PHP. Семантика та же:
 *   last_post_id > 0, last_post_at > baseline, last_post_id > метки.
 * Прежний кэш countUnread по ключу «версия всех тем + ревизия меток» убран:
 * он сбрасывался любым сообщением в любой теме и на живом форуме почти всегда
 * был холодным, то есть каждый запрос шапки стоил O(всех тем). Теперь значение
 * всегда свежее и стоит один индексный запрос.
 *
 * v6.2 (perf): ленивая уборка меток в unreadPage сохранена (контракт прежний:
 * после листания меток удалённых тем и тем старше baseline не остаётся), но
 * выполняется дешевле: одна read-only проверка «есть ли что убирать» и один
 * DELETE вместо цикла удалений в транзакции. Когда чистить нечего — записи
 * в БД нет вовсе. mark — один UPSERT с условием «метка движется только вперёд».
 * Уборка меток по всему форуму — Reads::gcOrphans() из cron.
 *
 * v6.3 (perf, F10): страница непрочитанного добирает записи тем одним
 * IN-запросом (Topic::findMany) вместо запроса на каждую карточку.
 * v6.3 (perf, F15): mark() сначала читает текущую метку и не делает запись,
 * если сообщение уже прочитано. На горячем GET вошедшего, который дочитал тему,
 * это read вместо write-UPSERT (чтения не блокируют единственного писателя).
 * Гонка двух отметок по-прежнему разрешается условием UPSERT «только вперёд».
 *
 * v6.4: граница секунды в markAll. baseline = now-1 + снимок last_post_id тем
 * текущей секунды: пост, созданный в ТУ ЖЕ секунду ПОСЛЕ отметки, имеет id
 * больше снятой метки и остаётся непрочитанным. Раньше baseline = now при
 * строгом «last_post_at > baseline» навсегда прятал такие посты. Условия
 * непрочитанного (isUnread/unreadSql/pruneStale) не менялись.
 *
 * v6.5 (perf): шапке нужен только ФАКТ непрочитанного (красная точка в
 * partials/header.php — условие $unread > 0), а не число. Layout зовёт
 * hasUnread() — EXISTS с LIMIT 1 и ранним выходом на первой непрочитанной
 * теме, вместо countUnread(), который обязан досчитать все темы. Точный
 * countUnread() остаётся без изменений: markAll, список /unread и тесты
 * сверяют его с total страницы.
 *
 * v6.8 (perf): нижняя граница скана — «пол прочитанного» (scan floor).
 * Худший случай hasUnread/countUnread — читатель-ветеран, который прочитал
 * ВСЁ поштучно и ни разу не нажал «отметить всё»: baseline = 0, поэтому
 * скан обходил ВСЕ темы форума на каждый запрос шапки (O(всех тем)).
 * Теперь, когда скан не нашёл непрочитанного, мы доказали «прочитано всё
 * до текущего момента» и запоминаем этот момент служебной меткой
 * (meta, ключ reads:scan:{userId}). Следующие запросы сканируют только
 * темы, тронутые после неё, — обычно единицы. Метка — ПОДСКАЗКА, а не
 * данные: её потеря (или сброс) лишь возвращает полный скан, ответ не
 * меняется. Пишется она только при реальном продвижении границы, то есть
 * один раз на «дочитал всё», а не на каждый GET.
 *
 * v6.9 (perf): уборка меток на /unread стала условной по ЭПОХЕ. Проба
 * «есть ли что убирать» обходила ВСЕ метки читателя (O(истории)) на каждый
 * GET /unread — у ветерана с 20k меток это ~5 мс, 98% стоимости страницы.
 * Устаревшая метка может появиться только двумя способами: тема удалена
 * (Topic::delete) либо её last_post_at уехал назад (Topic::refreshAfterDelete
 * после удаления/восстановления сообщения). Оба пути бампают ревизию
 * Reads::STALE_KEY. Пока ревизия и baseline читателя не менялись с прошлой
 * уборки, убирать нечего — проба не выполняется вовсе (два точечных чтения
 * по ключу вместо скана). Контракт прежний: после листания устаревших меток
 * не остаётся; маркер — восстановимая подсказка, его потеря лишь возвращает
 * полную пробу.
 */
final class Reads
{
    /** @var array<int, array<int,int>> per-request карта меток пользователя */
    private static array $maps = [];

    /** @var array<int, int> per-request baseline пользователя */
    private static array $baselines = [];

    /**
     * Префикс служебной метки «прочитано всё до ts» в таблице meta.
     * Отдельно от read_baseline намеренно: baseline — пользовательская
     * отметка «прочитано всё» (её ставит markAll и видит выдача), а эта
     * метка — восстановимая подсказка оптимизации скана.
     */
    private const SCAN_KEY = 'reads:scan:';

    /**
     * Ревизия «могли появиться устаревшие метки». Бампается ТОЛЬКО там, где
     * метка прочитанного может стать устаревшей: удаление темы и откат её
     * last_post_at назад (Topic::delete / Topic::refreshAfterDelete). Создание
     * сообщений ревизию не двигает — иначе проба снова стала бы горячей.
     * Публична намеренно: бампают её модели темы, а читает Reads.
     */
    public const STALE_KEY = 'reads:stale';

    /**
     * Префикс маркера последней уборки меток читателя в meta.
     * Значение — «ревизия:baseline»: смена любого из двух делает пробу нужной.
     */
    private const PRUNE_KEY = 'reads:prune:';

    private static function versionKey(int $userId): string
    {
        return 'reads:' . $userId;
    }

    /** Карта topic_id => последний прочитанный post_id. */
    public static function map(int $userId): array
    {
        if ($userId <= 0) return [];
        if (isset(self::$maps[$userId])) return self::$maps[$userId];

        $map = [];
        foreach (Db::rows('SELECT topic_id, last_post_id FROM reads WHERE user_id = ?', [$userId]) as $row) {
            $tid = (int)$row['topic_id'];
            if ($tid <= 0) continue;
            $map[$tid] = (int)$row['last_post_id'];
        }
        return self::$maps[$userId] = $map;
    }

    /**
     * Метки прочитанного ТОЛЬКО по темам страницы (лента/раздел/непрочитанные).
     * В отличие от map() не грузит всю историю читателя: O(размера страницы)
     * вместо O(всех прочитанных тем пользователя) на каждый просмотр списка.
     * Полная карта map() остаётся для вызывающих, которым нужен весь срез.
     *
     * Если полная карта уже загружена на этом запросе — срез берётся из неё
     * (лишнего запроса нет, mark() её поддерживает). Частичный срез НЕ кладётся
     * в self::$maps: watermark() считает загруженную карту полной, и частичная
     * дала бы ложные нули по незагруженным темам.
     *
     * @param array<int,int> $topicIds
     * @return array<int,int> topicId => last_post_id (только найденные метки)
     */
    public static function mapFor(int $userId, array $topicIds): array
    {
        if ($userId <= 0) return [];

        $ids = [];
        foreach ($topicIds as $topicId) {
            $topicId = (int)$topicId;
            if ($topicId > 0) $ids[$topicId] = true;
        }
        if ($ids === []) return [];
        $ids = array_keys($ids);

        if (isset(self::$maps[$userId])) {
            $out = [];
            foreach ($ids as $topicId) {
                if (isset(self::$maps[$userId][$topicId])) $out[$topicId] = self::$maps[$userId][$topicId];
            }
            return $out;
        }

        $in  = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        foreach (Db::rows(
            'SELECT topic_id, last_post_id FROM reads WHERE user_id = ? AND topic_id IN (' . $in . ')',
            array_merge([$userId], $ids)
        ) as $row) {
            $out[(int)$row['topic_id']] = (int)$row['last_post_id'];
        }
        return $out;
    }

    public static function baseline(int $userId): int
    {
        if ($userId <= 0) return 0;
        if (isset(self::$baselines[$userId])) return self::$baselines[$userId];

        $ts = (int)(Db::scalar('SELECT ts FROM read_baseline WHERE user_id = ?', [$userId]) ?? 0);
        return self::$baselines[$userId] = $ts;
    }

    /**
     * Служебная метка «прочитано всё до ts» (0 — метки нет).
     * Читается из meta точечно по PK; per-request снапшот не заводим,
     * чтобы не добавлять состояние в сброс между запросами/тестами.
     */
    private static function scanHint(int $userId): int
    {
        $hint = (int)(Db::metaGet(self::SCAN_KEY . $userId) ?? 0);
        if ($hint <= 0) return 0;

        // Страховка: метка осмысленна только пока у читателя есть отметки
        // или baseline. Если их нет вовсе (метки сняли в обход модели —
        // бенчмарк, ручная чистка), подсказка устарела: снимаем её и
        // возвращаемся к полному точному скану. Проба — один проход по PK.
        if (self::baseline($userId) === 0
            && Db::scalar('SELECT 1 FROM reads WHERE user_id = ? LIMIT 1', [$userId]) === null) {
            Db::run('DELETE FROM meta WHERE key = ?', [self::SCAN_KEY . $userId]);
            return 0;
        }

        return $hint;
    }

    /**
     * Нижняя граница скана непрочитанного: максимум из пользовательского
     * baseline и доказанной метки. Темы не старше неё прочитаны — их можно
     * не просматривать. Семантика условия непрочитанного не меняется.
     */
    private static function scanFloor(int $userId, int $hint): int
    {
        return max(self::baseline($userId), $hint);
    }

    /**
     * Продвижение метки после скана, не нашедшего непрочитанного.
     *
     * Граница берётся как time() - 1: сообщение, созданное в ТЕКУЩУЮ секунду
     * после скана, имеет last_post_at = time() > границы и останется видимым
     * (то же правило границы секунды, что у markAll). Запись происходит
     * только когда граница реально уходит вперёд и её не перекрывает
     * baseline, — то есть один раз на «дочитал всё», а не на каждый GET.
     *
     * Инвариант: все темы с last_post_at <= метки прочитаны. Его сохраняют
     * все записи меток: mark двигает отметку только вперёд; markAll ставит
     * baseline не ниже метки; pruneStale убирает метки лишь у тем не новее
     * baseline; gcOrphans — у удалённых тем. Восстановление сообщения из
     * корзины поднимает last_post_id у темы со СТАРЫМ last_post_at, поэтому
     * Post::restore сбрасывает метки разом (forgetScanFloors).
     */
    private static function advanceScanHint(int $userId, int $prevHint, int $floor): void
    {
        if ($floor <= $prevHint || $floor <= self::baseline($userId)) return;
        Db::metaSet(self::SCAN_KEY . $userId, (string)$floor);
    }

    /**
     * Сброс подсказки у ВСЕХ пользователей. Нужен, когда тема может стать
     * непрочитанной, не сдвигая last_post_at вперёд (восстановление
     * сообщения из корзины). Операция редкая, стоимость — один DELETE по
     * префиксу ключа; после сброса первый скан снова полный и точный.
     */
    public static function forgetScanFloors(): void
    {
        Db::run('DELETE FROM meta WHERE key LIKE \'' . self::SCAN_KEY . '%\'');
    }

    public static function watermark(int $userId, int $topicId): int
    {
        if ($userId <= 0 || $topicId <= 0) return 0;

        // Если карта уже загружена на этом запросе — берём из неё.
        if (isset(self::$maps[$userId])) return (int)(self::$maps[$userId][$topicId] ?? 0);

        return (int)(Db::scalar(
            'SELECT last_post_id FROM reads WHERE user_id = ? AND topic_id = ?',
            [$userId, $topicId]
        ) ?? 0);
    }

    public static function isUnread(array $topic, array $map, int $baseline): bool
    {
        if ((int)($topic['last_post_at'] ?? 0) <= $baseline) return false;
        $id = (int)($topic['id'] ?? 0);
        return (int)($topic['last_post_id'] ?? 0) > (int)($map[$id] ?? 0);
    }

    /**
     * Метка движется только вперёд. Сначала читаем текущую метку: если сообщение
     * уже прочитано, запись не нужна (F15). Иначе один UPSERT с условием в
     * DO UPDATE — он не даёт ни отката метки, ни лишней записи при гонке.
     */
    public static function mark(int $userId, int $topicId, int $postId): void
    {
        if ($userId <= 0 || $topicId <= 0 || $postId <= 0) return;

        // Уже прочитано не дальше этой отметки — записи в БД нет (read не блокирует
        // писателя). Гонка параллельных отметок разрешается условием UPSERT ниже.
        if ($postId <= self::watermark($userId, $topicId)) return;

        Db::run(
            'INSERT INTO reads(user_id, topic_id, last_post_id) VALUES(?, ?, ?)
             ON CONFLICT(user_id, topic_id) DO UPDATE SET last_post_id = excluded.last_post_id
             WHERE excluded.last_post_id > reads.last_post_id',
            [$userId, $topicId, $postId]
        );

        if (isset(self::$maps[$userId])) {
            $current = (int)(self::$maps[$userId][$topicId] ?? 0);
            if ($postId > $current) self::$maps[$userId][$topicId] = $postId;
        }
    }

    /**
     * «Отметить всё прочитанным»: считаем непрочитанные, затем baseline + сброс
     * меток + граничный снимок текущей секунды.
     *
     * Граница секунды: baseline ставится на now-1, а темы, активные в текущую
     * секунду (last_post_at >= now), получают метку своего last_post_id на
     * момент отметки. Пост, созданный в ту же секунду ПОСЛЕ markAll, имеет
     * больший id и остаётся непрочитанным; всё, что было до отметки, прочитано.
     * В обычную секунду активных тем нет — запись остаётся O(1).
     */
    public static function markAll(int $userId): int
    {
        if ($userId <= 0) return 0;

        $count = self::countUnread($userId);
        $now = time();
        $baseline = $now - 1;

        Db::tx(static function () use ($userId, $now, $baseline): void {
            // Заодно уходят метки удалённых тем — отдельный проход не нужен.
            Db::run('DELETE FROM reads WHERE user_id = ?', [$userId]);
            // Граничный снимок: «прочитано до этого id» для тем текущей секунды.
            Db::run(
                'INSERT INTO reads(user_id, topic_id, last_post_id)
                 SELECT ?, id, last_post_id FROM topics WHERE last_post_at >= ?',
                [$userId, $now]
            );
            Db::run(
                'INSERT INTO read_baseline(user_id, ts) VALUES(?, ?)
                 ON CONFLICT(user_id) DO UPDATE SET ts = excluded.ts',
                [$userId, $baseline]
            );
            // Подсказка скана больше не нужна: baseline её перекрывает.
            Db::run('DELETE FROM meta WHERE key = ?', [self::SCAN_KEY . $userId]);
            // Метки после markAll заведомо свежие (только граничные темы) —
            // проба уборки не нужна до следующей смены эпохи.
            Db::metaSet(self::PRUNE_KEY . $userId, Db::version(self::STALE_KEY) . ':' . $baseline);
            Db::bumpVersion(self::versionKey($userId));
        });

        // Карта меток изменилась (появились граничные строки) — снапшот запроса
        // больше не годится, перечитаем лениво при следующем обращении.
        unset(self::$maps[$userId]);
        self::$baselines[$userId] = $baseline;

        return $count;
    }

    /**
     * Количество непрочитанных тем для шапки: один запрос по индексу тем
     * и PK меток. Всегда актуально (кэш между запросами не нужен).
     */
    public static function countUnread(int $userId): int
    {
        if ($userId <= 0) return 0;

        $hint  = self::scanHint($userId);
        $floor = self::scanFloor($userId, $hint);

        $count = (int)(Db::scalar(self::unreadSql('COUNT(*)'), [$userId, $floor]) ?? 0);
        if ($count === 0) self::advanceScanHint($userId, $hint, time() - 1);

        return $count;
    }

    /**
     * Есть ли хоть одно непрочитанное — для красной точки в шапке.
     * То же условие unreadSql, что у countUnread(), но SELECT 1 … LIMIT 1:
     * скан обрывается на первой непрочитанной теме (у активного читателя —
     * первые записи индекса), тогда как COUNT(*) всегда досчитывает все.
     * Эквивалент countUnread() > 0. Только чтение — write-транзакции на GET
     * нет (инвариант v6.4). ORDER BY last_post_at DESC разворачивает скан
     * idx_topics_unread от свежих тем: «всё прочитано, один новый ответ» —
     * тоже ранний выход, а не проход по всей истории. Худший случай (всё
     * прочитано, baseline=0, свежих нет) — тот же покрывающий скан, что у
     * COUNT, без агрегации.
     */
    public static function hasUnread(int $userId): bool
    {
        if ($userId <= 0) return false;

        $hint  = self::scanHint($userId);
        $floor = self::scanFloor($userId, $hint);

        if (Db::scalar(
            self::unreadSql('1') . ' ORDER BY t.last_post_at DESC LIMIT 1',
            [$userId, $floor]
        ) !== null) return true;

        // Непрочитанного нет — доказали «прочитано всё до сейчас».
        self::advanceScanHint($userId, $hint, time() - 1);
        return false;
    }

    public static function forgetForUser(int $userId): void
    {
        if ($userId <= 0) return;
        Db::tx(static function () use ($userId): void {
            Db::run('DELETE FROM reads WHERE user_id = ?', [$userId]);
            Db::run('DELETE FROM read_baseline WHERE user_id = ?', [$userId]);
            Db::run('DELETE FROM meta WHERE key = ?', [self::SCAN_KEY . $userId]);
            Db::run('DELETE FROM meta WHERE key = ?', [self::PRUNE_KEY . $userId]);
            Db::bumpVersion(self::versionKey($userId));
        });

        unset(self::$maps[$userId], self::$baselines[$userId]);
    }

    public static function unreadPage(int $userId, int $page): array
    {
        if ($userId <= 0) return Paginator::paginate([], $page);

        $baseline = self::baseline($userId);
        $hint     = self::scanHint($userId);
        // Уборка идёт по baseline (она удаляет метки), а скан — по полу
        // прочитанного: подсказка ничего не удаляет, только сужает просмотр.
        self::pruneStale($userId, $baseline);

        $params = [$userId, self::scanFloor($userId, $hint)];
        $total  = (int)(Db::scalar(self::unreadSql('COUNT(*)'), $params) ?? 0);
        if ($total === 0) self::advanceScanHint($userId, $hint, time() - 1);
        $pages = max(1, (int)ceil($total / Paginator::PER_PAGE));
        $page  = min(max(1, $page), $pages);
        $limit = Paginator::PER_PAGE;
        $offset = ($page - 1) * Paginator::PER_PAGE;

        // Сначала id страницы, затем записи одним IN-запросом (F10):
        // порядок входного списка сохраняется, отсутствующие темы пропускаются.
        $ids = [];
        foreach (Db::rows(
            self::unreadSql('t.id') . " ORDER BY t.last_post_at DESC, t.id DESC LIMIT {$limit} OFFSET {$offset}",
            $params
        ) as $row) {
            $ids[] = (int)$row['id'];
        }

        return ['items' => Topic::findMany($ids), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * Уборка меток удалённых тем и тем старше baseline — при листании
     * непрочитанного (контракт прежний: после листания устаревших меток нет).
     *
     * v6.9: проба выполняется только когда эпоха уборки изменилась — ревизия
     * STALE_KEY (удаление темы / откат last_post_at) или baseline читателя.
     * В обычной жизни между двумя визитами /unread ничего не удаляют, и
     * скан всех меток не нужен: два точечных чтения по ключу вместо O(истории).
     * Маркера нет (первый визит, чистка meta) — проба выполняется, как раньше.
     *
     * Запись маркера — одна на эпоху, а не на каждый GET; когда убирать
     * нечего, самих меток не трогаем. Маркер — подсказка: его потеря стоит
     * одной полной пробы, но не меняет ни выдачу, ни состав меток.
     */
    private static function pruneStale(int $userId, int $baseline): void
    {
        $stamp = Db::version(self::STALE_KEY) . ':' . $baseline;
        if (Db::metaGet(self::PRUNE_KEY . $userId) === $stamp) return;

        $has = Db::scalar(
            'SELECT 1 FROM reads r
              WHERE r.user_id = ?
                AND NOT EXISTS (SELECT 1 FROM topics t WHERE t.id = r.topic_id AND t.last_post_at > ?)
              LIMIT 1',
            [$userId, $baseline]
        );

        if ($has !== null) {
            Db::run(
                'DELETE FROM reads
                  WHERE user_id = ?
                    AND NOT EXISTS (SELECT 1 FROM topics t WHERE t.id = reads.topic_id AND t.last_post_at > ?)',
                [$userId, $baseline]
            );

            // Карта меток изменилась — снапшот запроса больше не годится.
            unset(self::$maps[$userId]);
        }

        // Эпоха обработана: до следующего удаления/baseline проба не нужна.
        Db::metaSet(self::PRUNE_KEY . $userId, $stamp);
    }

    /**
     * Уборка меток удалённых тем по всему форуму (для cron, группа «Обслуживание»).
     * На результат выдачи не влияет (SQL считает только живые темы) — это
     * гигиена таблицы: метки исчезнувших тем иначе копились бы у всех читателей.
     * @return int число удалённых строк
     */
    public static function gcOrphans(): int
    {
        $n = Db::run(
            'DELETE FROM reads
              WHERE NOT EXISTS (SELECT 1 FROM topics t WHERE t.id = reads.topic_id)'
        );

        self::$maps = [];
        return $n;
    }

    /**
     * Общее условие непрочитанного для COUNT и страницы — ровно то, что
     * проверял прежний PHP-проход по индексу живых тем.
     */
    private static function unreadSql(string $select): string
    {
        return 'SELECT ' . $select . '
                  FROM topics t
                  LEFT JOIN reads r ON r.topic_id = t.id AND r.user_id = ?
                 WHERE t.last_post_id > 0
                   AND t.last_post_at > ?
                   AND t.last_post_id > COALESCE(r.last_post_id, 0)';
    }
}