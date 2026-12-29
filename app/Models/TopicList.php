<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;
use App\Core\Paginator;

/**
 * Списки тем: ярусная страница id и записи страницы одним запросом.
 * Вынесено из Topic — это читающая списочная сторона модели, отдельно от
 * записи темы, её счётчиков и ревизий (этап E.7, тот же приём, что
 * Post → PostTrash и User → UserPurge).
 *
 * Инварианты сохранены дословно:
 *  - порядок «закреплённые → горячие → свежие» собирается из трёх
 *    упорядоченных сканов ярусных индексов (миграция 28) со склейкой по
 *    счётчикам ярусов; ORDER BY CASE и его временное B-дерево не нужны;
 *  - при выключенной горячести яруса «горячие» нет вовсе — все
 *    незакреплённые идут третьим ярусом (условие NOT не добавляется);
 *  - время горячести (now/cutoff) передаётся binds: текст SQL стабилен по
 *    секундам и не вымывает LRU кэш prepared statements;
 *  - правила горячести берутся ОДНИМ снимком HotTopics::rules() на вызов;
 *  - записи страницы гидратируются тем же Topic::hydrate, что и find():
 *    формат строки один на все чтения, результат не кэшируется.
 *
 * Класс только читает: транзакций не открывает, замков не берёт, ревизий не
 * бампает. Per-request снапшот Topic::$live и версия агрегата topics:live
 * остались на фасаде (их пишут bump()/forgetLive() при записи темы) — этот
 * класс к ним не обращается. Вызывающие (Feed::page, Reads, контроллеры,
 * тесты) не меняются: Topic::pageSlice/forSection/findMany — обёртки.
 */
final class TopicList
{
    /**
     * Записи тем одним IN-запросом (страница ленты/раздела). Порядок — как во
     * входном списке id, отсутствующие темы пропускаются. Результат не
     * кэшируется между вызовами: тему могут изменить в обход модели.
     * @param array<int,int> $ids
     * @return array<int, array>
     */
    public static function findMany(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
        if ($ids === []) return [];

        $in = implode(',', array_fill(0, count($ids), '?'));
        $byId = [];
        foreach (Db::rows('SELECT * FROM topics WHERE id IN (' . $in . ')', $ids) as $r) {
            $topic = Topic::hydrate($r);
            $byId[(int)$topic['id']] = $topic;
        }

        $out = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) $out[] = $byId[$id];
        }
        return $out;
    }

    /**
     * Страница списка id по ЯРУСАМ (закреплённые → горячие → свежие).
     *
     * Раньше порядок считался выражением CASE в ORDER BY: индекс по нему
     * невозможен, и SQLite строил временное B-дерево по ВСЕМ темам выборки
     * на каждый промах кэша (O(N log N)). Теперь каждый ярус — отдельный
     * упорядоченный скан ярусного индекса (миграция 28): равенство по
     * is_pinned (и section_id для раздела), затем ORDER BY last_post_at DESC,
     * id DESC прямо по индексу, без сортировки. Ярусы склеиваются по
     * счётчикам, поэтому страница и её номер совпадают с прежним CASE.
     *
     * Счётчики ярусов дешёвые: закреплённых единицы, горячие ограничены
     * окном свежести (last_post_at > cutoff). Остальные — вычет из общего
     * числа, отдельный скан не нужен.
     *
     * $sectionId = null — весь форум (лента); $requirePosts — только темы с
     * сообщениями (лента), как прежний WHERE last_post_id > 0.
     *
     * @return array{ids: array<int,int>, total: int, page: int, pages: int}
     */
    public static function pageSlice(?int $sectionId, int $page, bool $requirePosts): array
    {
        $rules   = HotTopics::rules();
        $now     = time();
        $enabled = $rules['enabled'] ? 1 : 0;
        $cutoff  = $now - (int)$rules['window'];

        $base   = [];
        $params = [];
        if ($sectionId !== null) {
            $base[]   = 'section_id = ?';
            $params[] = $sectionId;
        }
        if ($requirePosts) $base[] = 'last_post_id > 0';
        $where = $base === [] ? '1' : implode(' AND ', $base);

        $total = (int)Db::scalar('SELECT COUNT(*) FROM topics WHERE ' . $where, $params);
        $pages = max(1, (int)ceil($total / Paginator::PER_PAGE));
        $page  = min(max(1, $page), $pages);
        $limit = Paginator::PER_PAGE;
        $offset = ($page - 1) * $limit;

        $pinned = (int)Db::scalar(
            'SELECT COUNT(*) FROM topics WHERE ' . $where . ' AND is_pinned = 1',
            $params
        );

        $hot = 0;
        if ($enabled === 1) {
            $hot = (int)Db::scalar(
                'SELECT COUNT(*) FROM topics WHERE ' . $where
                . ' AND is_pinned = 0 AND hot_until > ? AND last_post_at > ?',
                array_merge($params, [$now, $cutoff])
            );
        }

        // Обычные: не закреплённые и не горячие. При выключенной горячести
        // яруса «горячие» нет вовсе — все незакреплённые идут третьим ярусом.
        $normalCond   = 'is_pinned = 0';
        $normalParams = [];
        if ($enabled === 1) {
            $normalCond   .= ' AND NOT (hot_until > ? AND last_post_at > ?)';
            $normalParams = [$now, $cutoff];
        }

        $tiers = [
            ['is_pinned = 1', [], $pinned],
            ['is_pinned = 0 AND hot_until > ? AND last_post_at > ?', [$now, $cutoff], $hot],
            [$normalCond, $normalParams, $total - $pinned - $hot],
        ];

        $ids  = [];
        $skip = $offset;
        $need = $limit;
        foreach ($tiers as [$cond, $tierParams, $count]) {
            if ($need <= 0) break;
            if ($count <= 0) continue;
            if ($skip >= $count) {
                $skip -= $count;
                continue;
            }
            $take = min($need, $count - $skip);
            $rows = Db::rows(
                'SELECT id FROM topics WHERE ' . $where . ' AND ' . $cond
                . ' ORDER BY last_post_at DESC, id DESC LIMIT ' . $take . ' OFFSET ' . $skip,
                array_merge($params, $tierParams)
            );
            foreach ($rows as $row) $ids[] = (int)$row['id'];
            $need -= count($rows);
            $skip = 0;
        }

        return ['ids' => $ids, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * Список раздела: ярусная страница id (pageSlice) + записи страницы одним
     * IN-запросом. Правила горячести берутся одним снимком внутри pageSlice.
     */
    public static function forSection(int $sectionId, int $page): array
    {
        $slice = self::pageSlice($sectionId, $page, false);

        return [
            'items' => self::findMany($slice['ids']),
            'total' => $slice['total'],
            'page'  => $slice['page'],
            'pages' => $slice['pages'],
        ];
    }
}