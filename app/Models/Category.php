<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;

/**
 * Категории в таблице categories (этап 3A).
 * Порядок выдачи — position, затем id (детерминированно, в отличие от usort).
 */
final class Category
{
    /** @return array<int, array> */
    public static function all(): array
    {
        return array_map(
            [self::class, 'hydrate'],
            Db::rows('SELECT * FROM categories ORDER BY position ASC, id ASC')
        );
    }

    public static function find(int $id): ?array
    {
        if ($id <= 0) return null;
        $row = Db::row('SELECT * FROM categories WHERE id = ?', [$id]);
        return $row === null ? null : self::hydrate($row);
    }

    public static function create(string $title, string $description, int $position): array
    {
        Db::run(
            'INSERT INTO categories(title, description, position) VALUES(?, ?, ?)',
            [$title, $description, $position]
        );
        return self::find((int)Db::pdo()->lastInsertId()) ?? [
            'id' => 0, 'title' => $title, 'description' => $description, 'position' => $position,
        ];
    }

    public static function update(int $id, array $changes): ?array
    {
        if (self::find($id) === null) return null;

        $sets = [];
        $params = [];
        foreach (['title', 'description'] as $key) {
            if (array_key_exists($key, $changes)) {
                $sets[] = $key . ' = ?';
                $params[] = (string)$changes[$key];
            }
        }
        if (array_key_exists('position', $changes)) {
            $sets[] = 'position = ?';
            $params[] = (int)$changes['position'];
        }

        if ($sets !== []) {
            $params[] = $id;
            Db::run('UPDATE categories SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
        }
        return self::find($id);
    }

    public static function delete(int $id): bool
    {
        return Db::run('DELETE FROM categories WHERE id = ?', [$id]) > 0;
    }

    /** @return array<string, mixed> */
    private static function hydrate(array $r): array
    {
        return [
            'id'          => (int)$r['id'],
            'title'       => (string)$r['title'],
            'description' => (string)$r['description'],
            'position'    => (int)$r['position'],
        ];
    }
}