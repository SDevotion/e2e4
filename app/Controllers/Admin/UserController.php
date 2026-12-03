<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Gate;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Session;
use App\Models\Role;
use App\Models\User;

final class UserController extends BaseController
{
    public function index(): void
    {
        $this->requirePermission('admin.users');
        $result = User::page(Paginator::currentPage());

        $this->view('admin/users', [
            'title'      => 'Пользователи',
            'users'      => $result['items'],
            'pagination' => $result,
            'roles'      => Role::all(),
        ]);
    }

    public function role(string $id): void
    {
        $this->requirePermission('admin.users');
        $user = $this->findTarget($id);

        $role = Request::input('role');
        if (Role::findByName($role) === null) {
            Session::flash('error', 'Неизвестная роль.');
            redirect('/admin/users');
        }

        User::setRole((int)$user['id'], $role);
        Session::flash('success', 'Роль пользователя ' . $user['username'] . ' → ' . Gate::roleLabel($role) . '.');
        redirect('/admin/users');
    }

    public function block(string $id): void
    {
        $this->requirePermission('admin.users');
        $user = $this->findTarget($id);

        $blocked = empty($user['is_blocked']);
        User::setBlocked((int)$user['id'], $blocked);
        Session::flash('success', $blocked ? 'Пользователь заблокирован.' : 'Пользователь разблокирован.');
        redirect('/admin/users');
    }

    private function findTarget(string $id): array
    {
        $user = User::find((int)$id);
        if (!$user) $this->abort(404, 'Пользователь не найден.');
        if ((int)$user['id'] === Auth::id()) {
            Session::flash('error', 'Нельзя менять роль или статус самому себе.');
            redirect('/admin/users');
        }
        return $user;
    }
}