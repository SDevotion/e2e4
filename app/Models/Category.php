<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;

final class Category
{
    public static function all(): array
    {
        $items = FileDB::all('categories');
        usort($items, fn (array $a, array $b): int => ($a['position'] ?? 0) <=> ($b['position'] ?? 0));
        return $items;
    }

    public static function find(int $id): ?array
    {
        return FileDB::find('categories', $id);
    }

    public static function create(string $title, string $description, int $position): array
    {
        return FileDB::insert('categories', [
            'title'       => $title,
            'description' => $description,
            'position'    => $position,
        ]);
    }

    public static function update(int $id, array $changes): ?array
    {
        return FileDB::update('categories', $id, $changes);
    }

    public static function delete(int $id): bool
    {
        return FileDB::delete('categories', $id);
    }
}
