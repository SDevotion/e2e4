<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;

final class Section
{
    public static function all(): array
    {
        $items = FileDB::all('sections');
        usort($items, fn (array $a, array $b): int => ($a['position'] ?? 0) <=> ($b['position'] ?? 0));
        return $items;
    }

    public static function find(int $id): ?array
    {
        return FileDB::find('sections', $id);
    }

    public static function grouped(): array
    {
        $groups = [];
        foreach (self::all() as $section) {
            $groups[(int)$section['category_id']][] = $section;
        }
        return $groups;
    }

    public static function countByCategory(int $categoryId): int
    {
        return count(FileDB::where('sections', fn (array $s): bool => (int)$s['category_id'] === $categoryId));
    }

    public static function create(int $categoryId, string $title, string $description, int $position): array
    {
        return FileDB::insert('sections', [
            'category_id' => $categoryId,
            'title'       => $title,
            'description' => $description,
            'position'    => $position,
        ]);
    }

    public static function update(int $id, array $changes): ?array
    {
        return FileDB::update('sections', $id, $changes);
    }

    public static function delete(int $id): bool
    {
        return FileDB::delete('sections', $id);
    }
}