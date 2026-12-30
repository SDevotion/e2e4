<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Gate;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Session;
use App\Models\ModerationLog;
use App\Models\Role;
use App\Models\User;

final class RoleController extends BaseController
{
    private const ENCODING_ERROR = 'Текст содержит недопустимые символы: ожидается корректный UTF-8 без управляющих символов.';

    public function index(): void
    {
        $this->requirePermission('admin.roles');
        $result = Paginator::paginate(Role::all(), Paginator::currentPage());

        $this->view('admin/roles', [
            'title'      => 'Роли и права',
            'roles'      => $result['items'],
            'pagination' => $result,
            'counts'     => User::roleCounts(),
        ]);
    }

    public function create(): void
    {
        $this->requirePermission('admin.roles');
        $this->view('admin/role_form', ['title' => 'Новая роль', 'role' => null]);
    }

    public function store(): void
    {
        $this->requirePermission('admin.roles');

        $name     = strtolower(trim(Request::post('name')));
        $label    = trim(Request::postText('label'));
        $position = (int)Request::post('position', '0');
        $permissions = Gate::normalize(Request::postArray('perm'));

        if (Request::invalidText() !== []) {
            Session::flash('error', self::ENCODING_ERROR);
            Session::flashOld(['name' => $name, 'label' => $label, 'position' => $position, 'perm' => $permissions]);
            redirect('/admin/roles/new');
        }

        $errors = [];
        if (!preg_match('/^[a-z][a-z0-9_]{1,30}$/', $name)) {
            $errors[] = 'Системное имя: 2–31 символ, латиница в нижнем регистре, цифры, подчёркивание, начинается с буквы.';
        }
        if (Role::findByName($name) !== null) $errors[] = 'Роль с таким системным именем уже существует.';
        if (mb_strlen($label) < 2 || mb_strlen($label) > 50) $errors[] = 'Название: от 2 до 50 символов.';

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld(['name' => $name, 'label' => $label, 'position' => $position, 'perm' => $permissions]);
            redirect('/admin/roles/new');
        }

        $created = Role::create($name, $label, $position, $permissions);
        Gate::flush();

        ModerationLog::record(
            'role.create',
            'Роль «' . $label . '» (' . $name . '), позиция ' . $position
                . ', прав выдано: ' . self::grantedCount($permissions),
            0,
            ['role_id' => (int)$created['id'], 'name' => $name, 'permissions' => $permissions]
        );

        Session::flash('success', 'Роль создана.');
        redirect('/admin/roles');
    }

    public function edit(string $id): void
    {
        $this->requirePermission('admin.roles');
        $role = Role::find((int)$id);
        if (!$role) $this->abort(404, 'Роль не найдена.');
        $this->view('admin/role_form', ['title' => 'Роль: ' . $role['label'], 'role' => $role]);
    }

    public function update(string $id): void
    {
        $this->requirePermission('admin.roles');
        $role = Role::find((int)$id);
        if (!$role) $this->abort(404, 'Роль не найдена.');

        $label    = trim(Request::postText('label'));
        $position = (int)Request::post('position', '0');
        $permissions = Gate::normalize(Request::postArray('perm'), (string)$role['name']);

        if (Request::invalidText() !== []) {
            Session::flash('error', self::ENCODING_ERROR);
            Session::flashOld(['label' => $label, 'position' => $position, 'perm' => $permissions]);
            redirect('/admin/roles/' . $id . '/edit');
        }

        $errors = [];
        if (mb_strlen($label) < 2 || mb_strlen($label) > 50) $errors[] = 'Название: от 2 до 50 символов.';

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld(['label' => $label, 'position' => $position, 'perm' => $permissions]);
            redirect('/admin/roles/' . $id . '/edit');
        }

        $before  = (array)($role['permissions'] ?? []);
        $changes = self::permissionDiff($before, $permissions);
        if ((string)$role['label'] !== $label) {
            $changes[] = 'название: «' . $role['label'] . '» → «' . $label . '»';
        }
        if ((int)($role['position'] ?? 0) !== $position) {
            $changes[] = 'позиция: ' . (int)($role['position'] ?? 0) . ' → ' . $position;
        }

        Role::update((int)$id, [
            'label'       => $label,
            'position'    => $position,
            'permissions' => $permissions,
        ]);
        Gate::flush();

        ModerationLog::record(
            'role.update',
            'Роль «' . $label . '» (' . $role['name'] . '): '
                . ($changes === [] ? 'сохранена без изменений' : implode('; ', $changes)),
            0,
            ['role_id' => (int)$id, 'name' => (string)$role['name'], 'before' => $before, 'after' => $permissions]
        );

        Session::flash('success', 'Роль обновлена.');
        redirect('/admin/roles');
    }

    public function delete(string $id): void
    {
        $this->requirePermission('admin.roles');
        $role = Role::find((int)$id);
        if (!$role) $this->abort(404, 'Роль не найдена.');

        if (!empty($role['is_system'])) {
            Session::flash('error', 'Системную роль удалить нельзя.');
            redirect('/admin/roles');
        }
        if ((int)(User::roleCounts()[$role['name']] ?? 0) > 0) {
            Session::flash('error', 'В роли есть пользователи — сначала переведите их в другую роль.');
            redirect('/admin/roles');
        }

        Role::delete((int)$id);
        Gate::flush();

        ModerationLog::record(
            'role.delete',
            'Роль «' . $role['label'] . '» (' . $role['name'] . ') удалена; прав было: '
                . self::grantedCount((array)($role['permissions'] ?? [])),
            0,
            ['role_id' => (int)$id, 'name' => (string)$role['name'], 'permissions' => (array)($role['permissions'] ?? [])]
        );

        Session::flash('success', 'Роль удалена.');
        redirect('/admin/roles');
    }

    /** @return string[] человекочитаемый дифф прав */
    private static function permissionDiff(array $before, array $after): array
    {
        $out = [];
        foreach (Gate::definitions() as $key => $def) {
            $old = $before[$key] ?? ($def['type'] === 'level' ? 'none' : false);
            $new = $after[$key]  ?? ($def['type'] === 'level' ? 'none' : false);
            if ($old === $new) continue;

            if ($def['type'] === 'level') {
                $out[] = $def['label'] . ': ' . (Gate::LEVELS[(string)$old] ?? (string)$old)
                    . ' → ' . (Gate::LEVELS[(string)$new] ?? (string)$new);
            } else {
                $out[] = $def['label'] . ': ' . ($new ? 'включено' : 'выключено');
            }
        }
        return $out;
    }

    private static function grantedCount(array $permissions): int
    {
        $n = 0;
        foreach (Gate::definitions() as $key => $def) {
            $value = $permissions[$key] ?? null;
            $on = $def['type'] === 'level'
                ? (is_string($value) && $value !== 'none')
                : $value === true;
            if ($on) $n++;
        }
        return $n;
    }
}