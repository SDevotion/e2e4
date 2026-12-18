<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;

/**
 * Разделы в таблице sections (этап 3A).
 * grouped() сохраняет порядок all() внутри каждой категории.
 *
 * v6 (perf): per-request снапшот. all() наполняет карту find(), поэтому
 * лента/крошки/шапка читают таблицу разделов один раз за запрос, а не по
 * запросу на каждую карточку. Любая запись сбрасывает снапшот целиком —
 * порядок и состав в пределах запроса не расходятся с БД.
 */
final class Section
{
    /** @var array<int, array>|null список в порядке position (на запрос) */
    private static ?array $list = null;

    /** @var array<int, array|null> карта id => раздел (на запрос) */
    private static array $byId = [];

    /** @return array<int, array> */
    public static function all(): array
    {
        if (self::$list !== null) return self::$list;

        $list = [];
        foreach (Db::rows('SELECT * FROM sections ORDER BY position ASC, id ASC') as $r) {
            $section = self::hydrate($r);
            $list[] = $section;
            self::$byId[(int)$section['id']] = $section;
        }
        return self::$list = $list;
    }

    public static function find(int $id): ?array
    {
        if ($id <= 0) return null;
        if (array_key_exists($id, self::$byId)) return self::$byId[$id];

        $row = Db::row('SELECT * FROM sections WHERE id = ?', [$id]);
        $section = $row === null ? null : self::hydrate($row);
        return self::$byId[$id] = $section;
    }

    /** @return array<int, array<int, array>> categoryId => разделы */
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
        return (int)Db::scalar('SELECT COUNT(*) FROM sections WHERE category_id = ?', [$categoryId]);
    }

    public static function create(int $categoryId, string $title, string $description, int $position): array
    {
        Db::run(
            'INSERT INTO sections(category_id, title, description, position) VALUES(?, ?, ?, ?)',
            [$categoryId, $title, $description, $position]
        );
        $id = (int)Db::pdo()->lastInsertId();
        self::flush();

        return self::find($id) ?? [
            'id' => 0, 'category_id' => $categoryId, 'title' => $title,
            'description' => $description, 'position' => $position,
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
        foreach (['category_id', 'position'] as $key) {
            if (array_key_exists($key, $changes)) {
                $sets[] = $key . ' = ?';
                $params[] = (int)$changes[$key];
            }
        }

        if ($sets !== []) {
            $params[] = $id;
            Db::run('UPDATE sections SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
        }
        self::flush();

        return self::find($id);
    }

    public static function delete(int $id): bool
    {
        $deleted = Db::run('DELETE FROM sections WHERE id = ?', [$id]) > 0;
        self::flush();
        return $deleted;
    }

    /** Сброс per-request снапшота после записи. */
    private static function flush(): void
    {
        self::$list = null;
        self::$byId = [];
    }

    /** @return array<string, mixed> */
    private static function hydrate(array $r): array
    {
        return [
            'id'          => (int)$r['id'],
            'category_id' => (int)$r['category_id'],
            'title'       => (string)$r['title'],
            'description' => (string)$r['description'],
            'position'    => (int)$r['position'],
        ];
    }
}