<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Db;
use App\Core\Gate;

/**
 * Роли в таблице roles (этап 2A). permissions — JSON-объект.
 * После записи сбрасываем per-request карту ролей в Gate.
 */
final class Role
{
    public static function all(): array
    {
        return Gate::roles();
    }

    public static function find(int $id): ?array
    {
        $row = Db::row('SELECT * FROM roles WHERE id = ?', [$id]);
        return $row === null ? null : Gate::hydrateRole($row);
    }

    public static function findByName(string $name): ?array
    {
        return Gate::findRole($name);
    }

    public static function create(string $name, string $label, int $position, array $permissions): array
    {
        Db::run(
            'INSERT INTO roles(name, label, position, is_system, permissions) VALUES(?, ?, ?, 0, ?)',
            [$name, $label, $position, json_encode($permissions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
        );
        Gate::flush();
        return self::find((int)Db::pdo()->lastInsertId()) ?? [
            'name' => $name, 'label' => $label, 'position' => $position,
            'is_system' => false, 'permissions' => $permissions,
        ];
    }

    public static function update(int $id, array $changes): ?array
    {
        $role = self::find($id);
        if ($role === null) return null;

        $sets = [];
        $params = [];
        foreach (['name', 'label'] as $key) {
            if (array_key_exists($key, $changes)) { $sets[] = $key . ' = ?'; $params[] = (string)$changes[$key]; }
        }
        if (array_key_exists('position', $changes)) { $sets[] = 'position = ?'; $params[] = (int)$changes['position']; }
        if (array_key_exists('is_system', $changes)) { $sets[] = 'is_system = ?'; $params[] = !empty($changes['is_system']) ? 1 : 0; }
        if (array_key_exists('permissions', $changes)) {
            $sets[] = 'permissions = ?';
            $params[] = json_encode((array)$changes['permissions'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if ($sets !== []) {
            $params[] = $id;
            Db::run('UPDATE roles SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
            Gate::flush();
        }
        return self::find($id);
    }

    public static function delete(int $id): bool
    {
        $deleted = Db::run('DELETE FROM roles WHERE id = ?', [$id]) > 0;
        if ($deleted) Gate::flush();
        return $deleted;
    }

    /** Счётчик пользователей роли — из meta.role_counts (семантика прежняя). */
    public static function countUsers(string $name): int
    {
        return (int)(User::roleCounts()[$name] ?? 0);
    }
}