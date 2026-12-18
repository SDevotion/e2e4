<?php
declare(strict_types=1);

namespace App\Core;

final class Gate
{
    public const LEVELS = ['none' => 'Нет', 'own' => 'Свои', 'all' => 'Все'];
    public const GROUPS = ['forum' => 'Форум и модерация', 'moderation' => 'Модерация', 'admin' => 'Панель управления'];

    private static ?array $definitions = null;

    /** @var array<string, array>|null карта name → роль (на запрос) */
    private static ?array $roleMap = null;

    /** Реестр прав из конфига */
    public static function definitions(): array
    {
        if (self::$definitions === null) {
            self::$definitions = require APP_PATH . '/config/permissions.php';
        }
        return self::$definitions;
    }

    /** Сброс кэша ролей (после создания/изменения/удаления роли). */
    public static function flush(): void
    {
        self::$roleMap = null;
    }

    /** Строка таблицы roles → массив роли (permissions из JSON). */
    public static function hydrateRole(array $row): array
    {
        $permissions = json_decode((string)($row['permissions'] ?? '{}'), true);
        return [
            'id'          => (int)$row['id'],
            'name'        => (string)$row['name'],
            'label'       => (string)$row['label'],
            'position'    => (int)$row['position'],
            'is_system'   => !empty($row['is_system']),
            'permissions' => is_array($permissions) ? $permissions : [],
        ];
    }

    private static function roleMap(): array
    {
        if (self::$roleMap !== null) return self::$roleMap;
        $map = [];
        foreach (self::roles() as $role) {
            $map[(string)($role['name'] ?? '')] = $role;
        }
        return self::$roleMap = $map;
    }

    /** Все роли из БД, отсортированные по позиции */
    public static function roles(): array
    {
        $roles = array_map(
            [self::class, 'hydrateRole'],
            Db::rows('SELECT * FROM roles ORDER BY position ASC, id ASC')
        );
        return $roles;
    }

    public static function findRole(string $name): ?array
    {
        return self::roleMap()[$name] ?? null;
    }

    public static function roleLabel(string $name): string
    {
        return (string)(self::findRole($name)['label'] ?? $name);
    }

    /** Есть ли право вообще (для level: любой уровень кроме none) */
    public static function allows(?array $user, string $permission): bool
    {
        $value = self::value($user, $permission);
        if ($value === null) return false;
        $def = self::definitions()[$permission] ?? null;
        if ($def === null) return false;
        return $def['type'] === 'level' ? $value !== 'none' : $value === true;
    }

    /** Проверка с учётом владения: all — всегда, own — только для своих объектов */
    public static function allowsFor(?array $user, string $permission, int $ownerId): bool
    {
        $def = self::definitions()[$permission] ?? null;
        if ($def === null) return false;
        if ($def['type'] !== 'level') return self::allows($user, $permission);
        $value = self::value($user, $permission);
        if ($value === 'all') return true;
        if ($value === 'own') return $user !== null && $ownerId > 0 && (int)$user['id'] === $ownerId;
        return false;
    }

    /**
     * Уровень права пользователя: 'none' | 'own' | 'all'.
     * Для bool-прав включённое право эквивалентно 'all', выключенное — 'none'.
     */
    public static function level(?array $user, string $permission): string
    {
        $value = self::value($user, $permission);
        if ($value === null) return 'none';
        if (is_string($value)) return $value;
        return $value === true ? 'all' : 'none';
    }

    /** Нормализованное значение права; null — нет пользователя/роли/права */
    private static function value(?array $user, string $permission): mixed
    {
        if ($user === null || !empty($user['is_blocked'])) return null;
        $role = self::findRole((string)($user['role'] ?? ''));
        if ($role === null) return null;
        $def = self::definitions()[$permission] ?? null;
        if ($def === null) return null;

        $value = $role['permissions'][$permission] ?? null;
        if ($value === null) {
            // Право из реестра ещё не записано в роль (обновление кода без
            // миграции): admin — включено, остальные — выключено. Семантика
            // та же, что у Installer::syncRolePermissions(); при первом
            // сохранении роли ключ фиксируется в БД.
            $isAdmin = (string)($role['name'] ?? '') === 'admin';
            $value = $def['type'] === 'level'
                ? ($isAdmin ? 'all' : 'none')
                : $isAdmin;
        }

        if ($def['type'] === 'level') {
            return is_string($value) && isset(self::LEVELS[$value]) ? $value : 'none';
        }
        return $value === true;
    }

    /** Пустой набор прав (стартовое состояние новой роли) */
    public static function emptyPermissions(): array
    {
        $permissions = [];
        foreach (self::definitions() as $key => $def) {
            $permissions[$key] = $def['type'] === 'level' ? 'none' : false;
        }
        return $permissions;
    }

    /** Полный набор прав */
    public static function fullPermissions(): array
    {
        $permissions = [];
        foreach (self::definitions() as $key => $def) {
            $permissions[$key] = $def['type'] === 'level' ? 'all' : true;
        }
        return $permissions;
    }

    /**
     * Приведение данных формы к валидному набору прав.
     * Защита: у системной роли admin права группы admin принудительно включены.
     */
    public static function normalize(array $input, ?string $roleName = null): array
    {
        $permissions = [];
        foreach (self::definitions() as $key => $def) {
            if ($def['type'] === 'level') {
                $value = (string)($input[$key] ?? 'none');
                $permissions[$key] = isset(self::LEVELS[$value]) ? $value : 'none';
            } else {
                $permissions[$key] = !empty($input[$key]);
            }
        }
        if ($roleName === 'admin') {
            foreach (self::definitions() as $key => $def) {
                if ($def['group'] === 'admin') {
                    $permissions[$key] = $def['type'] === 'level' ? 'all' : true;
                }
            }
        }
        return $permissions;
    }
}