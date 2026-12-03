<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Gate;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Session;
use App\Models\Role;
use App\Models\User;

final class RoleController extends BaseController
{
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

        $name     = strtolower(trim(Request::input('name')));
        $label    = trim(Request::input('label'));
        $position = (int)Request::input('position', '0');
        $permissions = Gate::normalize(Request::postArray('perm'));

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

        Role::create($name, $label, $position, $permissions);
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

        $label    = trim(Request::input('label'));
        $position = (int)Request::input('position', '0');
        $permissions = Gate::normalize(Request::postArray('perm'), (string)$role['name']);

        $errors = [];
        if (mb_strlen($label) < 2 || mb_strlen($label) > 50) $errors[] = 'Название: от 2 до 50 символов.';

        if ($errors) {
            foreach ($errors as $error) Session::flash('error', $error);
            Session::flashOld(['label' => $label, 'position' => $position, 'perm' => $permissions]);
            redirect('/admin/roles/' . $id . '/edit');
        }

        Role::update((int)$id, [
            'label'       => $label,
            'position'    => $position,
            'permissions' => $permissions,
        ]);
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
        Session::flash('success', 'Роль удалена.');
        redirect('/admin/roles');
    }
}