<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\FileDB;
use App\Core\Gate;

final class Role
{
    public static function all(): array
    {
        return Gate::roles();
    }

    public static function find(int $id): ?array
    {
        return FileDB::find('roles', $id);
    }

    public static function findByName(string $name): ?array
    {
        return Gate::findRole($name);
    }

    public static function create(string $name, string $label, int $position, array $permissions): array
    {
        return FileDB::insert('roles', [
            'name'        => $name,
            'label'       => $label,
            'position'    => $position,
            'is_system'   => false,
            'permissions' => $permissions,
        ]);
    }

    public static function update(int $id, array $changes): ?array
    {
        return FileDB::update('roles', $id, $changes);
    }

    public static function delete(int $id): bool
    {
        return FileDB::delete('roles', $id);
    }

    /**
     * Версия 2: читаем счётчик из индекса пользователей (role_counts),
     * а не из несуществующей legacy-коллекции 'users' (users.json мигрирован в users/{id}.json).
     */
    public static function countUsers(string $name): int
    {
        return (int)(User::roleCounts()[$name] ?? 0);
    }
}