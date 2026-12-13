<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;

/**
 * Агрегаты для главной и админки: считаются инкрементально,
 * полный пересчёт — только при удалении/переносе тем.
 *
 * v5 (perf): stats.json — восстановимый агрегат (есть rebuildAll), поэтому все
 * мутации пишутся без fsync; mutate() пропускает запись, если дельт нет.
 */
final class Stats
{
    private const FILE = 'stats';

    public static function data(): array
    {
        $data = FileDB::jsonRead(self::FILE);
        return [
            'sections' => $data['sections'] ?? [],
            'totals'   => [
                'topics' => (int)($data['totals']['topics'] ?? 0),
                'posts'  => (int)($data['totals']['posts'] ?? 0),
            ],
            'recent'   => $data['recent'] ?? [],
        ];
    }

    public static function sectionStats(): array { return self::data()['sections']; }
    public static function totals(): array { return self::data()['totals']; }
    public static function recent(int $limit = 5): array { return array_slice(self::data()['recent'], 0, $limit); }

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

    private static function touchRecent(array &$data, array $topic): void
    {
        $row = self::lastRow($topic);
        $recent = [];
        foreach ($data['recent'] ?? [] as $item) {
            if ((int)$item['id'] !== $row['id']) $recent[] = $item;
        }
        $recent[] = $row;
        usort($recent, fn (array $a, array $b): int => (int)$b['last_post_at'] <=> (int)$a['last_post_at']);
        $data['recent'] = array_slice($recent, 0, 10);
    }

    private static function recalcTotals(array &$data): void
    {
        $topics = $posts = 0;
        foreach ($data['sections'] ?? [] as $section) {
            $topics += (int)($section['topics'] ?? 0);
            $posts += (int)($section['posts'] ?? 0);
        }
        $data['totals'] = ['topics' => $topics, 'posts' => $posts];
    }

    public static function onTopicCreated(array $topic): void
    {
        FileDB::mutate(self::FILE, function (array &$data) use ($topic): void {
            $sid = (int)$topic['section_id'];
            $section = $data['sections'][$sid] ?? ['topics' => 0, 'posts' => 0, 'last' => null];
            $section['topics'] = (int)$section['topics'] + 1;
            $data['sections'][$sid] = $section;
            self::recalcTotals($data);
        }, false);
    }

    public static function onNewPost(array $topic): void
    {
        FileDB::mutate(self::FILE, function (array &$data) use ($topic): void {
            $sid = (int)$topic['section_id'];
            $section = $data['sections'][$sid] ?? ['topics' => 0, 'posts' => 0, 'last' => null];
            $section['posts'] = (int)$section['posts'] + 1;
            $section['last'] = self::lastRow($topic);
            $data['sections'][$sid] = $section;
            self::touchRecent($data, $topic);
            self::recalcTotals($data);
        }, false);
    }

    public static function refreshSection(int $sectionId): void
    {
        $rows = FileDB::logRead('topics/section_' . $sectionId);
        $topics = count($rows);
        $posts = 0;
        $lastRow = null;
        foreach ($rows as $row) {
            $posts += (int)($row['posts_count'] ?? 0);
            if ($lastRow === null || (int)$row['last_post_at'] > (int)$lastRow['last_post_at']) $lastRow = $row;
        }
        $last = null;
        if ($lastRow !== null) {
            $topic = FileDB::recordGet('topics', (int)$lastRow['id']);
            if ($topic) $last = self::lastRow($topic);
        }

        FileDB::mutate(self::FILE, function (array &$data) use ($sectionId, $topics, $posts, $last): void {
            $data['sections'][$sectionId] = ['topics' => $topics, 'posts' => $posts, 'last' => $last];
            self::recalcTotals($data);
        }, false);
    }

    public static function onTopicChanged(array $topic): void
    {
        self::refreshSection((int)$topic['section_id']);
        FileDB::mutate(self::FILE, function (array &$data) use ($topic): void {
            self::touchRecent($data, $topic);
        }, false);
    }

    public static function onTopicDeleted(array $topic): void
    {
        self::refreshSection((int)$topic['section_id']);
        FileDB::mutate(self::FILE, function (array &$data) use ($topic): void {
            $data['recent'] = array_values(array_filter(
                $data['recent'] ?? [],
                fn (array $row): bool => (int)$row['id'] !== (int)$topic['id']
            ));
        }, false);
    }

    public static function onTopicMoved(array $topic, int $fromSection): void
    {
        self::refreshSection($fromSection);
        self::refreshSection((int)$topic['section_id']);
    }

    public static function rebuildAll(): void
    {
        FileDB::mutate(self::FILE, function (array &$data): void {
            $data = ['sections' => [], 'totals' => ['topics' => 0, 'posts' => 0], 'recent' => []];
        }, false);

        foreach (Section::all() as $section) {
            self::refreshSection((int)$section['id']);
        }

        FileDB::mutate(self::FILE, function (array &$data): void {
            $recent = [];
            foreach ($data['sections'] ?? [] as $section) {
                if (!empty($section['last'])) $recent[] = $section['last'];
            }
            usort($recent, fn (array $a, array $b): int => (int)$b['last_post_at'] <=> (int)$a['last_post_at']);
            $data['recent'] = array_slice($recent, 0, 10);
        }, false);

        Authors::rebuild();
    }
}