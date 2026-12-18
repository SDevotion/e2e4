<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;

/**
 * Агрегаты для главной и админки: таблицы stats_sections и stats_recent (этап 5C).
 *
 * Файл storage/stats.json больше не создаётся и не читается: счётчики раздела —
 * строка stats_sections, лента «последних тем» — строки stats_recent с тем же
 * потолком в 10 записей. Инкременты (создание темы, новое сообщение) — UPSERT
 * в одной транзакции с обновлением ленты; полный пересчёт — только при
 * удалении/переносе тем и при rebuildAll().
 *
 * Порядок ленты совпадает с прежним usort по last_post_at: при равных отметках
 * сохраняется порядок касания (столбец touched), а не порядок id.
 *
 * v6 (perf): data() мемоизируется на запрос. Шапка/сайдбар/крошки зовут
 * sectionStats() и totals() по отдельности — раньше каждый вызов стоил трёх
 * запросов (список разделов, SUM, лента последних). Снапшот сбрасывается на
 * любой записи агрегата, поэтому счётчики в пределах запроса не отстают.
 */
final class Stats
{
    /** Сколько тем держим в ленте «последних» (как в прежнем stats.json). */
    private const RECENT_LIMIT = 10;

    /** @var array|null снапшот агрегата на запрос */
    private static ?array $snapshot = null;

    public static function data(): array
    {
        if (self::$snapshot !== null) return self::$snapshot;

        $sections = [];
        foreach (Db::rows('SELECT section_id, topics, posts, last FROM stats_sections ORDER BY section_id') as $row) {
            $sections[(int)$row['section_id']] = [
                'topics' => (int)$row['topics'],
                'posts'  => (int)$row['posts'],
                'last'   => self::decodeLast($row['last'] ?? null),
            ];
        }

        $totals = Db::row(
            'SELECT COALESCE(SUM(topics), 0) AS topics, COALESCE(SUM(posts), 0) AS posts FROM stats_sections'
        ) ?? [];

        return self::$snapshot = [
            'sections' => $sections,
            'totals'   => [
                'topics' => (int)($totals['topics'] ?? 0),
                'posts'  => (int)($totals['posts'] ?? 0),
            ],
            'recent'   => self::recent(self::RECENT_LIMIT),
        ];
    }

    /** Сброс снапшота: вызывается на каждой записи агрегата. */
    private static function forget(): void
    {
        self::$snapshot = null;
    }

    public static function sectionStats(): array { return self::data()['sections']; }
    public static function totals(): array { return self::data()['totals']; }

    /** Агрегат уже построен? Пустая таблица — повод пересчитать на boot. */
    public static function isEmpty(): bool
    {
        return (int)Db::scalar('SELECT COUNT(*) FROM stats_sections') === 0;
    }

    public static function recent(int $limit = 5): array
    {
        $limit = max(0, $limit);
        if ($limit === 0) return [];

        $out = [];
        foreach (Db::rows(
            'SELECT topic_id, title, posts_count, last_post_at, last_post_user_id
               FROM stats_recent ORDER BY last_post_at DESC, touched ASC LIMIT ' . $limit
        ) as $row) {
            $out[] = [
                'id'                => (int)$row['topic_id'],
                'title'             => (string)$row['title'],
                'posts_count'       => (int)$row['posts_count'],
                'last_post_at'      => (int)$row['last_post_at'],
                'last_post_user_id' => (int)$row['last_post_user_id'],
            ];
        }
        return $out;
    }

    private static function lastRow(array $topic): array
    {
        return [
            'id'                => (int)$topic['id'],
            'title'             => (string)$topic['title'],
            'posts_count'       => (int)$topic['posts_count'],
            'last_post_at'      => (int)$topic['last_post_at'],
            'last_post_user_id' => (int)$topic['last_post_user_id'],
        ];
    }

    private static function encodeLast(array $row): string
    {
        return json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, mixed>|null */
    private static function decodeLast(mixed $raw): ?array
    {
        if (!is_string($raw) || $raw === '') return null;
        $row = json_decode($raw, true);
        return is_array($row) ? self::lastRow($row) : null;
    }

    /** Тема коснулась ленты: одна строка на тему, хвост сверх потолка снимается. */
    private static function touchRecent(array $topic): void
    {
        $row = self::lastRow($topic);
        Db::run(
            'INSERT INTO stats_recent(topic_id, title, posts_count, last_post_at, last_post_user_id, touched)
             VALUES(?, ?, ?, ?, ?, (SELECT COALESCE(MAX(touched), 0) + 1 FROM stats_recent))
             ON CONFLICT(topic_id) DO UPDATE SET
                title = excluded.title, posts_count = excluded.posts_count,
                last_post_at = excluded.last_post_at, last_post_user_id = excluded.last_post_user_id,
                touched = excluded.touched',
            [$row['id'], $row['title'], $row['posts_count'], $row['last_post_at'], $row['last_post_user_id']]
        );

        Db::run(
            'DELETE FROM stats_recent WHERE topic_id NOT IN (
                SELECT topic_id FROM stats_recent ORDER BY last_post_at DESC, touched ASC LIMIT ' . self::RECENT_LIMIT . ')'
        );

        self::forget();
    }

    private static function writeSection(int $sectionId, array $section): void
    {
        $last = is_array($section['last'] ?? null) ? self::encodeLast(self::lastRow($section['last'])) : null;
        Db::run(
            'INSERT INTO stats_sections(section_id, topics, posts, last) VALUES(?, ?, ?, ?)
             ON CONFLICT(section_id) DO UPDATE SET topics = excluded.topics, posts = excluded.posts, last = excluded.last',
            [$sectionId, (int)($section['topics'] ?? 0), (int)($section['posts'] ?? 0), $last]
        );

        self::forget();
    }

    public static function onTopicCreated(array $topic): void
    {
        Db::run(
            'INSERT INTO stats_sections(section_id, topics, posts) VALUES(?, 1, 0)
             ON CONFLICT(section_id) DO UPDATE SET topics = topics + 1',
            [(int)$topic['section_id']]
        );

        self::forget();
    }

    public static function onNewPost(array $topic): void
    {
        $sid = (int)$topic['section_id'];
        Db::tx(static function () use ($sid, $topic): void {
            Db::run(
                'INSERT INTO stats_sections(section_id, topics, posts, last) VALUES(?, 0, 1, ?)
                 ON CONFLICT(section_id) DO UPDATE SET posts = posts + 1, last = excluded.last',
                [$sid, Stats::encodeLast(Stats::lastRow($topic))]
            );
            Stats::touchRecent($topic);
        });

        self::forget();
    }

    /**
     * Чистый пересчёт агрегата раздела по таблице topics (этап 3C-1):
     * один агрегатный запрос + строка «последней» темы.
     */
    private static function sectionData(int $sectionId): array
    {
        $agg = Db::row(
            'SELECT COUNT(*) AS topics, COALESCE(SUM(posts_count), 0) AS posts FROM topics WHERE section_id = ?',
            [$sectionId]
        ) ?? [];
        $last = Db::row(
            'SELECT id, title, posts_count, last_post_at, last_post_user_id
               FROM topics WHERE section_id = ? ORDER BY last_post_at DESC, id DESC LIMIT 1',
            [$sectionId]
        );

        return [
            'topics' => (int)($agg['topics'] ?? 0),
            'posts'  => (int)($agg['posts'] ?? 0),
            'last'   => $last === null ? null : self::lastRow($last),
        ];
    }

    public static function refreshSection(int $sectionId): void
    {
        self::writeSection($sectionId, self::sectionData($sectionId));
    }

    public static function onTopicChanged(array $topic): void
    {
        $sid = (int)$topic['section_id'];
        Db::tx(static function () use ($sid, $topic): void {
            Stats::writeSection($sid, Stats::sectionData($sid));
            Stats::touchRecent($topic);
        });

        self::forget();
    }

    public static function onTopicDeleted(array $topic): void
    {
        $sid = (int)$topic['section_id'];
        Db::tx(static function () use ($sid, $topic): void {
            Stats::writeSection($sid, Stats::sectionData($sid));
            Db::run('DELETE FROM stats_recent WHERE topic_id = ?', [(int)$topic['id']]);
        });

        self::forget();
    }

    public static function onTopicMoved(array $topic, int $fromSection): void
    {
        $toSection = (int)$topic['section_id'];
        Db::tx(static function () use ($fromSection, $toSection): void {
            Stats::writeSection($fromSection, Stats::sectionData($fromSection));
            Stats::writeSection($toSection, Stats::sectionData($toSection));
        });

        self::forget();
    }

    public static function rebuildAll(): void
    {
        Db::tx(static function (): void {
            Db::run('DELETE FROM stats_sections');
            Db::run('DELETE FROM stats_recent');

            $recent = [];
            foreach (Section::all() as $section) {
                $id  = (int)$section['id'];
                $sec = Stats::sectionData($id);
                Stats::writeSection($id, $sec);
                if (is_array($sec['last'])) $recent[] = $sec['last'];
            }

            usort($recent, static fn (array $a, array $b): int => (int)$b['last_post_at'] <=> (int)$a['last_post_at']);
            foreach (array_slice($recent, 0, Stats::RECENT_LIMIT) as $row) {
                Stats::touchRecent($row);
            }
        });

        self::forget();
        Authors::rebuild();
    }
}